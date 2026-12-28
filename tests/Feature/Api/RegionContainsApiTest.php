<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\DataSource;
use App\Models\GeoRegion;
use App\Models\System\Settings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Jetstream\Jetstream;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\InteractsWithFeatureFlags;

/**
 * The status-code contract IS scripts rely on: an error's status is all a script
 * can see, so each case below must keep its own code.
 */
class RegionContainsApiTest extends TestCase
{
    use InteractsWithFeatureFlags;
    use RefreshDatabase;

    private const GEOCODIO = 'https://api.geocod.io/v2.2/geocode*';

    private const URL = '/api/regions/area/arlington-box/contains';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        $this->app->forgetInstance('cache');
        $this->app->forgetInstance('cache.store');

        $this->enableSystemFeature('api-gateway');
        $this->enableSystemFeature('geo-regions');

        // The real route file, reloaded now the api-gateway flag is on (it is read
        // at registration time, before a test can set it).
        Route::middleware('api')->prefix('api')->group(base_path('routes/api.php'));
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();

        DataSource::create(['geocodio_api_key' => 'geo-key']);
        GeoRegion::factory()->create(['slug' => 'arlington-box']);

        $this->user = User::factory()->create();
    }

    private function token(array $abilities = ['regions:check']): string
    {
        return $this->user->createToken('IS script', $abilities)->plainTextToken;
    }

    private function geocodesTo(float $lat, float $lng, string $type = 'rooftop'): void
    {
        Http::fake([self::GEOCODIO => Http::response(['results' => [[
            'formatted_address' => 'Matched Address',
            'location' => ['lat' => $lat, 'lng' => $lng],
            'accuracy' => 1,
            'accuracy_type' => $type,
        ]]])]);
    }

    // 200 ---------------------------------------------------------------------

    public function test_inside_as_json(): void
    {
        $this->geocodesTo(38.885, -77.09);

        $this->withToken($this->token())
            ->get(self::URL.'?address='.urlencode('1 Inside St, Arlington VA'))
            ->assertOk()
            ->assertJsonPath('inside', true)
            ->assertJsonPath('region', 'arlington-box')
            ->assertJsonPath('matched_address', 'Matched Address')
            ->assertJsonPath('precision', 'rooftop')
            ->assertJsonStructure(['inside', 'region', 'matched_address', 'latitude', 'longitude', 'precision', 'distance_to_edge_m']);
    }

    public function test_outside_as_json(): void
    {
        $this->geocodesTo(38.95, -77.09);

        $this->withToken($this->token())
            ->get(self::URL.'?address=far+away')
            ->assertOk()
            ->assertJsonPath('inside', false);
    }

    public function test_text_format_is_a_bare_one_or_zero(): void
    {
        $match = fn (float $lat): array => ['results' => [[
            'location' => ['lat' => $lat, 'lng' => -77.09],
            'accuracy_type' => 'rooftop',
        ]]];
        Http::fakeSequence(self::GEOCODIO)->push($match(38.885))->push($match(38.95));

        $response = $this->withToken($this->token())->get(self::URL.'?format=text&address=inside');
        $response->assertOk();
        $this->assertSame('1', $response->getContent());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));

        $this->assertSame('0', $this->withToken($this->token())->get(self::URL.'?format=text&address=outside')->getContent());
    }

    public function test_post_with_form_fields_works(): void
    {
        $this->geocodesTo(38.885, -77.09);

        $response = $this->withToken($this->token())->post(self::URL, ['address' => 'inside', 'format' => 'text']);

        $response->assertOk();
        $this->assertSame('1', $response->getContent());
    }

    // 400 ---------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function badRequests(): array
    {
        return [
            'no address' => [''],
            'blank address' => ['?address=%20%20'],
            'unknown format' => ['?address=x&format=xml'],
            'address too long' => ['?address='.str_repeat('a', 501)],
        ];
    }

    #[DataProvider('badRequests')]
    public function test_bad_requests_are_400(string $query): void
    {
        Http::fake();

        $this->withToken($this->token())->get(self::URL.$query)->assertBadRequest();

        Http::assertNothingSent();
    }

    // 401 ---------------------------------------------------------------------

    public function test_no_token_is_401(): void
    {
        $this->get(self::URL.'?address=x')->assertUnauthorized();
    }

    public function test_no_token_is_401_even_when_the_gateway_does_not_require_tokens(): void
    {
        (new Settings)->forceFill(['require_api_tokens' => false, 'api_whitelist' => null])->save();

        $this->get(self::URL.'?address=x')->assertUnauthorized();
    }

    public function test_a_bad_token_is_401(): void
    {
        $this->withToken('1|nonsense')->get(self::URL.'?address=x')->assertUnauthorized();
    }

    public function test_a_browser_session_is_not_a_token(): void
    {
        $this->actingAs($this->user)->get(self::URL.'?address=x')->assertForbidden();
    }

    // 403 ---------------------------------------------------------------------

    public function test_a_token_without_the_permission_is_403(): void
    {
        Http::fake();

        $this->withToken($this->token(['read']))->get(self::URL.'?address=x')->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_a_wildcard_token_is_403(): void
    {
        // createToken() defaults to ['*'], which tokenCan() would accept.
        $token = $this->user->createToken('legacy')->plainTextToken;

        $this->withToken($token)->get(self::URL.'?address=x')->assertForbidden();
    }

    public function test_the_permission_is_offered_on_the_api_tokens_page(): void
    {
        $this->assertContains('regions:check', Jetstream::$permissions);
        $this->assertNotContains('regions:check', Jetstream::$defaultPermissions);
    }

    public function test_an_ip_outside_the_whitelist_is_403(): void
    {
        (new Settings)->forceFill(['api_whitelist' => json_encode(['10.0.0.0/8'])])->save();

        $this->withToken($this->token())
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->get(self::URL.'?address=x')
            ->assertForbidden();
    }

    public function test_an_ip_inside_the_whitelist_is_answered(): void
    {
        (new Settings)->forceFill(['api_whitelist' => json_encode(['10.0.0.0/8'])])->save();
        $this->geocodesTo(38.885, -77.09);

        $this->withToken($this->token())
            ->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
            ->get(self::URL.'?address=x')
            ->assertOk();
    }

    // 404 ---------------------------------------------------------------------

    public function test_an_unknown_region_is_404(): void
    {
        $this->withToken($this->token())->get('/api/regions/area/nope/contains?address=x')->assertNotFound();
    }

    public function test_the_old_path_without_area_is_gone(): void
    {
        $this->withToken($this->token())->get('/api/regions/arlington-box/contains?address=x')->assertNotFound();
    }

    public function test_an_inactive_region_is_404(): void
    {
        GeoRegion::factory()->inactive()->create(['slug' => 'paused']);

        $this->withToken($this->token())->get('/api/regions/area/paused/contains?address=x')->assertNotFound();
    }

    public function test_a_deleted_region_is_404(): void
    {
        GeoRegion::where('slug', 'arlington-box')->sole()->delete();

        $this->withToken($this->token())->get(self::URL.'?address=x')->assertNotFound();
    }

    public function test_map_regions_switched_off_is_404(): void
    {
        $this->disableSystemFeature('geo-regions');

        $this->withToken($this->token())->get(self::URL.'?address=x')->assertNotFound();
    }

    // 422 ---------------------------------------------------------------------

    public function test_an_address_that_is_not_found_is_422(): void
    {
        Http::fake([self::GEOCODIO => Http::response(['results' => []])]);

        $this->withToken($this->token())->get(self::URL.'?address=nowhere')->assertUnprocessable();
    }

    public function test_a_city_only_match_is_422(): void
    {
        $this->geocodesTo(38.885, -77.09, 'place');

        $this->withToken($this->token())->get(self::URL.'?address=Arlington')->assertUnprocessable();
    }

    public function test_a_match_below_the_region_minimum_is_422(): void
    {
        $this->geocodesTo(38.885, -77.09, 'street_center');

        $this->withToken($this->token())->get(self::URL.'?address=N+Highland+St')->assertUnprocessable();
    }

    // 429 ---------------------------------------------------------------------

    public function test_rate_limited_per_token_is_429(): void
    {
        $this->geocodesTo(38.885, -77.09);
        $busy = $this->token();

        for ($i = 0; $i < 60; $i++) {
            $this->withToken($busy)->get(self::URL.'?format=text&address=inside')->assertOk();
        }

        $this->withToken($busy)->get(self::URL.'?format=text&address=inside')->assertTooManyRequests();
    }

    // 503 ---------------------------------------------------------------------

    public function test_geocodio_down_is_503(): void
    {
        Http::fake([self::GEOCODIO => Http::response('oops', 500)]);

        $this->withToken($this->token())->get(self::URL.'?address=x')->assertServiceUnavailable();
    }

    public function test_a_rejected_geocodio_key_is_503(): void
    {
        Http::fake([self::GEOCODIO => Http::response(['error' => 'Invalid API key'], 403)]);

        $this->withToken($this->token())->get(self::URL.'?address=x')->assertServiceUnavailable();
    }

    public function test_a_removed_geocodio_key_is_503(): void
    {
        DataSource::query()->update(['geocodio_api_key' => null]);
        Http::fake();

        $this->withToken($this->token())->get(self::URL.'?address=x')->assertServiceUnavailable();

        Http::assertNothingSent();
    }

    // Caching -------------------------------------------------------------------

    public function test_a_repeated_address_is_looked_up_once(): void
    {
        $this->geocodesTo(38.885, -77.09);
        $token = $this->token();

        $this->withToken($token)->get(self::URL.'?address=1+Inside+St')->assertOk();
        $this->withToken($token)->get(self::URL.'?address=1+inside+st')->assertOk();

        Http::assertSentCount(1);
    }
}
