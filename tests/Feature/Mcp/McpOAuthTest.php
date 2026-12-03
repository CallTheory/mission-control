<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Actions\Roles\SeedDefaultRolesForTeam;
use App\Http\Middleware\AuthenticateMcp;
use App\Models\Mcp\OAuthClient;
use App\Models\System\Settings;
use App\Models\Team;
use App\Models\User;
use App\Services\Mcp\OAuth\McpOAuthServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;
use Tests\Traits\RegistersMcpRoutes;

/**
 * The OAuth flow an MCP client (Claude, ChatGPT, Claude Code) runs to connect, walked
 * end to end through the real routes.
 */
class McpOAuthTest extends TestCase
{
    use RefreshDatabase;
    use RegistersMcpRoutes;

    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    private User $user;

    private string $verifier;

    private string $challenge;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerMcpRoutes();

        Settings::create(['mcp_enabled' => true, 'mcp_require_team_context' => false]);

        $this->user = User::factory()->create();
        $team = Team::factory()->create([
            'user_id' => $this->user->id,
            'personal_team' => false,
            'utility_mcp_server' => true,
        ]);
        (new SeedDefaultRolesForTeam)($team);
        $this->user->forceFill(['current_team_id' => $team->id])->save();
        $this->user->assignRole($team->roles()->where('key', 'admin')->firstOrFail());

        $this->verifier = str_repeat('a1B2c3D4e5', 5);
        $this->challenge = rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '=');
    }

    protected function tearDown(): void
    {
        set_time_limit(0);

        parent::tearDown();
    }

    private function registerClient(array $redirectUris = [self::REDIRECT]): string
    {
        return $this->postJson('/api/mcp/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => $redirectUris,
            'token_endpoint_auth_method' => 'client_secret_basic',
        ])->assertCreated()->json('client_id');
    }

    /**
     * @return array<string, string>
     */
    private function authorizeParams(string $clientId, array $overrides = []): array
    {
        return array_merge([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
            'resource' => url('/api/mcp/protocol'),
        ], $overrides);
    }

    /**
     * Approve on the consent page and return the code from the redirect.
     */
    private function approve(string $clientId): string
    {
        $response = $this->actingAs($this->user)
            ->post('/mcp/oauth/authorize', $this->authorizeParams($clientId) + ['decision' => 'approve']);

        $response->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('xyz', $query['state']);
        $this->assertSame(url('/'), $query['iss']);

        return $query['code'];
    }

    /**
     * @return array<string, mixed>
     */
    private function exchange(string $clientId, string $code, ?string $verifier = null): TestResponse
    {
        return $this->post('/api/mcp/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $code,
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier ?? $this->verifier,
        ]);
    }

    public function test_the_real_route_definitions(): void
    {
        $routes = Route::getRoutes();

        $this->assertSame('api/mcp/protocol', $routes->getByName('api.mcp.protocol')?->uri());
        $this->assertContains(AuthenticateMcp::class, $routes->getByName('api.mcp.protocol')->gatherMiddleware());
        $this->assertContains('auth:sanctum', $routes->getByName('mcp.oauth.authorize')->gatherMiddleware());
        $this->assertContains('web', $routes->getByName('mcp.oauth.authorize.decide')->gatherMiddleware());
        $this->assertContains('api', $routes->getByName('api.mcp.oauth.token')->gatherMiddleware());
    }

    public function test_discovery_documents(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/api/mcp/protocol')
            ->assertOk()
            ->assertJsonPath('resource', url('/api/mcp/protocol'))
            ->assertJsonPath('authorization_servers.0', url('/'));

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('issuer', url('/'))
            ->assertJsonPath('authorization_endpoint', url('/mcp/oauth/authorize'))
            ->assertJsonPath('token_endpoint', url('/api/mcp/oauth/token'))
            ->assertJsonPath('registration_endpoint', url('/api/mcp/oauth/register'))
            ->assertJsonPath('code_challenge_methods_supported', ['S256']);
    }

    public function test_full_flow_issues_a_token_that_works_on_the_mcp_endpoint(): void
    {
        $clientId = $this->registerClient();
        $code = $this->approve($clientId);

        $tokens = $this->exchange($clientId, $code)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('token_type', 'Bearer')
            ->json();

        $this->app['auth']->forgetGuards();

        $this->withToken($tokens['access_token'])
            ->postJson('/api/mcp/protocol', ['jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1])
            ->assertOk()
            ->assertJsonPath('id', 1);

        $this->assertSame(
            McpOAuthServer::TOKEN_NAME_PREFIX.'Claude',
            PersonalAccessToken::findToken($tokens['access_token'])?->name,
        );
    }

    public function test_oauth_tokens_do_not_work_on_other_api_routes(): void
    {
        $token = $this->user->createToken(McpOAuthServer::TOKEN_NAME_PREFIX.'Claude', [McpOAuthServer::ABILITY])->plainTextToken;
        Route::middleware(['api', 'auth:sanctum'])->get('/api/test-other-route', fn () => 'ok');

        // Rejected as unauthenticated: this app renders that as a 400 on /api/*.
        $this->withToken($token)->getJson('/api/test-other-route')->assertStatus(400);
    }

    public function test_confinement_survives_editing_the_tokens_permissions(): void
    {
        // The API Tokens page can change abilities but not names.
        $token = $this->user->createToken(McpOAuthServer::TOKEN_NAME_PREFIX.'Claude', ['read'])->plainTextToken;
        Route::middleware(['api', 'auth:sanctum'])->get('/api/test-other-route', fn () => 'ok');

        // Rejected as unauthenticated: this app renders that as a 400 on /api/*.
        $this->withToken($token)->getJson('/api/test-other-route')->assertStatus(400);
    }

    public function test_ordinary_api_tokens_are_unaffected(): void
    {
        $token = $this->user->createToken('My script', ['read'])->plainTextToken;
        Route::middleware(['api', 'auth:sanctum'])->get('/api/test-other-route', fn () => 'ok');

        $this->withToken($token)->getJson('/api/test-other-route')->assertOk();
    }

    public function test_a_code_is_single_use_even_when_the_first_attempt_fails(): void
    {
        $clientId = $this->registerClient();
        $code = $this->approve($clientId);

        $this->exchange($clientId, $code, str_repeat('wrong-verifier', 4))
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        // The right verifier now fails too: presenting the code consumed it.
        $this->exchange($clientId, $code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_code_is_bound_to_its_client(): void
    {
        $code = $this->approve($this->registerClient());

        $this->exchange($this->registerClient(), $code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_refresh_rotates_both_tokens(): void
    {
        $clientId = $this->registerClient();
        $first = $this->exchange($clientId, $this->approve($clientId))->json();

        $second = $this->post('/api/mcp/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $first['refresh_token'],
        ])->assertOk()->json();

        $this->assertNotSame($first['access_token'], $second['access_token']);
        $this->assertNull(PersonalAccessToken::findToken($first['access_token']));

        // The old refresh token is spent.
        $this->post('/api/mcp/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $first['refresh_token'],
        ])->assertStatus(400);
    }

    public function test_deleting_the_token_on_api_tokens_revokes_the_refresh_token(): void
    {
        $clientId = $this->registerClient();
        $tokens = $this->exchange($clientId, $this->approve($clientId))->json();

        PersonalAccessToken::findToken($tokens['access_token'])?->delete();

        $this->post('/api/mcp/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_consent_page_requires_sign_in(): void
    {
        $clientId = $this->registerClient();

        $this->get('/mcp/oauth/authorize?'.http_build_query($this->authorizeParams($clientId)))
            ->assertRedirect(route('login'));
    }

    public function test_consent_page_names_the_client_and_cannot_be_framed(): void
    {
        $clientId = $this->registerClient();

        $this->actingAs($this->user)
            ->get('/mcp/oauth/authorize?'.http_build_query($this->authorizeParams($clientId)))
            ->assertOk()
            ->assertSee('Connect Claude')
            ->assertSee('claude.ai')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_an_unregistered_redirect_uri_is_shown_not_followed(): void
    {
        $clientId = $this->registerClient();

        $this->actingAs($this->user)
            ->get('/mcp/oauth/authorize?'.http_build_query($this->authorizeParams($clientId, ['redirect_uri' => 'https://evil.example/cb'])))
            ->assertStatus(400)
            ->assertSee('did not register');
    }

    public function test_pkce_is_required(): void
    {
        $clientId = $this->registerClient();

        $response = $this->actingAs($this->user)
            ->get('/mcp/oauth/authorize?'.http_build_query($this->authorizeParams($clientId, ['code_challenge_method' => 'plain'])));

        $response->assertRedirect();
        $this->assertStringContainsString('error=invalid_request', $response->headers->get('Location'));
    }

    public function test_a_user_without_the_mcp_utility_cannot_approve(): void
    {
        $clientId = $this->registerClient();
        $outsider = User::factory()->withPersonalTeam()->create();

        $this->actingAs($outsider)
            ->get('/mcp/oauth/authorize?'.http_build_query($this->authorizeParams($clientId)))
            ->assertOk()
            ->assertDontSee('Approve');

        $response = $this->actingAs($outsider)
            ->post('/mcp/oauth/authorize', $this->authorizeParams($clientId) + ['decision' => 'approve']);

        $this->assertStringContainsString('error=access_denied', $response->headers->get('Location'));
    }

    public function test_deny_redirects_with_access_denied(): void
    {
        $clientId = $this->registerClient();

        $response = $this->actingAs($this->user)
            ->post('/mcp/oauth/authorize', $this->authorizeParams($clientId) + ['decision' => 'deny']);

        $this->assertStringStartsWith(self::REDIRECT.'?error=access_denied', $response->headers->get('Location'));
    }

    public function test_registration_rejects_unsafe_redirect_uris(): void
    {
        foreach (['http://evil.example/cb', 'javascript:alert(1)', 'https://ok.example/cb#frag', 'https://user:pw@ok.example/cb'] as $uri) {
            $this->postJson('/api/mcp/oauth/register', ['redirect_uris' => [$uri]])
                ->assertStatus(400)
                ->assertJsonPath('error', 'invalid_redirect_uri');
        }
    }

    public function test_loopback_redirects_match_on_any_port(): void
    {
        $client = OAuthClient::create([
            'client_id' => 'mcp_test',
            'name' => 'Claude Code',
            'redirect_uris' => ['http://localhost:33418/callback'],
        ]);

        $this->assertTrue($client->allowsRedirectUri('http://localhost:51234/callback'));
        $this->assertFalse($client->allowsRedirectUri('http://localhost:51234/other'));
        $this->assertFalse($client->allowsRedirectUri('http://evil.example:33418/callback'));
    }

    public function test_unsupported_grant_type(): void
    {
        $this->post('/api/mcp/oauth/token', ['grant_type' => 'password'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'unsupported_grant_type');
    }
}
