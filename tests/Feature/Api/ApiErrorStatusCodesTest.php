<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Tests\TestCase;

/**
 * Intelligent Series scripting can read a response body only on a 200; on an error
 * it sees the status code alone. These pin down that /api/* errors keep their real
 * status instead of all collapsing to 400.
 */
class ApiErrorStatusCodesTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_token_is_401(): void
    {
        Route::middleware(['api', 'auth:sanctum'])->get('/api/test-status', fn () => 'ok');

        $this->get('/api/test-status')->assertUnauthorized();
        $this->getJson('/api/test-status')->assertUnauthorized();
    }

    public function test_missing_token_without_json_accept_header_is_401_not_a_login_redirect(): void
    {
        // IS scripting does not send Accept: application/json.
        Route::middleware(['api', 'auth:sanctum'])->get('/api/test-status', fn () => 'ok');

        $this->get('/api/test-status', ['Accept' => 'text/plain'])->assertUnauthorized();
    }

    public function test_invalid_token_is_401(): void
    {
        Route::middleware(['api', 'auth:sanctum'])->get('/api/test-status', fn () => 'ok');

        $this->withToken('1|not-a-real-token')->getJson('/api/test-status')->assertUnauthorized();
    }

    public function test_valid_token_still_succeeds(): void
    {
        $token = User::factory()->create()->createToken('script', ['read'])->plainTextToken;
        Route::middleware(['api', 'auth:sanctum'])->get('/api/test-status', fn () => 'ok');

        $this->withToken($token)->get('/api/test-status')->assertOk()->assertSee('ok');
    }

    public function test_abort_403_is_403(): void
    {
        Route::middleware('api')->get('/api/test-status', fn () => abort(403, 'Forbidden'));

        $this->get('/api/test-status')->assertForbidden();
    }

    public function test_authorization_exception_is_403(): void
    {
        Route::middleware('api')->get('/api/test-status', fn () => throw new AuthorizationException);

        $this->get('/api/test-status')->assertForbidden();
    }

    public function test_unknown_route_is_still_404(): void
    {
        $this->get('/api/does-not-exist')->assertNotFound();
    }

    public function test_model_not_found_is_404(): void
    {
        Route::middleware('api')->get('/api/test-status', fn () => throw new ModelNotFoundException);

        $this->get('/api/test-status')->assertNotFound();
    }

    public function test_validation_exception_is_422(): void
    {
        Route::middleware('api')->get('/api/test-status', function () {
            Validator::make([], ['address' => 'required'])->validate();
        });

        $this->get('/api/test-status')->assertUnprocessable();
    }

    public function test_throttling_is_429(): void
    {
        Route::middleware(['api', 'throttle:1,1'])->get('/api/test-status', fn () => 'ok');

        $this->get('/api/test-status')->assertOk();
        $this->get('/api/test-status')->assertTooManyRequests();
    }

    public function test_abort_503_is_503(): void
    {
        Route::middleware('api')->get('/api/test-status', fn () => abort(503));

        $this->get('/api/test-status')->assertServiceUnavailable();
    }

    public function test_explicit_400_is_still_400(): void
    {
        Route::middleware('api')->get('/api/test-status', fn () => abort(400, 'Bad input'));

        $this->get('/api/test-status')->assertBadRequest();
    }

    public function test_unclassified_exceptions_stay_400_for_existing_scripts(): void
    {
        Route::middleware('api')->get('/api/test-status', fn () => throw new RuntimeException('boom'));

        $this->get('/api/test-status')
            ->assertBadRequest()
            ->assertJsonPath('error', 'An unclassified error occurred.');
    }

    public function test_a_deliberately_built_error_response_passes_through_unchanged(): void
    {
        Route::middleware('api')->get('/api/test-status', fn () => abort(response('custom', 409)));

        $this->get('/api/test-status')->assertStatus(409)->assertSee('custom');
    }

    public function test_error_bodies_name_the_status_without_leaking_detail(): void
    {
        Route::middleware('api')->get('/api/test-status', fn () => abort(403, 'secret detail'));

        $this->getJson('/api/test-status')
            ->assertForbidden()
            ->assertJsonPath('error', 'Forbidden');
    }
}
