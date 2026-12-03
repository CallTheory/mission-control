<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Actions\Roles\SeedDefaultRolesForTeam;
use App\Models\System\Settings;
use App\Models\Team;
use App\Models\User;
use App\Services\Mcp\CallRecords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;
use Tests\Traits\RegistersMcpRoutes;

class McpControllerTest extends TestCase
{
    use RefreshDatabase;
    use RegistersMcpRoutes;

    private User $user;

    private Team $team;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerMcpRoutes();

        Settings::create([
            'mcp_enabled' => true,
            'mcp_rate_limit' => 100,
            'mcp_timeout' => 30,
            'mcp_logging_enabled' => false,
            'mcp_log_level' => 'error',
            'mcp_max_response_size' => 1048576,
            'mcp_require_team_context' => false,
        ]);

        // The protocol endpoint sits behind the utility permission gate, so the
        // default user needs a non-personal team with the MCP utility enabled
        // and a role granting the utility.mcp_server capability.
        $this->user = User::factory()->create();
        $this->team = Team::factory()->create([
            'user_id' => $this->user->id,
            'personal_team' => false,
            'utility_mcp_server' => true,
            'unrestricted_accounts' => true,
        ]);
        (new SeedDefaultRolesForTeam)($this->team);
        $this->user->current_team_id = $this->team->id;
        $this->user->save();
        $this->user->assignRole($this->team->roles()->where('key', 'admin')->firstOrFail());

        $this->token = $this->user->createToken('test-token')->plainTextToken;
    }

    protected function tearDown(): void
    {
        // The MCP controller calls set_time_limit().
        set_time_limit(0);

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>|list<array<string, mixed>>  $body
     */
    private function rpc(array $body): TestResponse
    {
        return $this->postJson('/api/mcp/protocol', $body);
    }

    public function test_unauthenticated_request_gets_a_401_challenge_pointing_at_oauth_metadata(): void
    {
        $response = $this->rpc(['jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1]);

        $response->assertStatus(401);
        $this->assertSame(
            'Bearer resource_metadata="'.url('/.well-known/oauth-protected-resource/api/mcp/protocol').'"',
            $response->headers->get('WWW-Authenticate'),
        );
    }

    public function test_get_returns_405(): void
    {
        Sanctum::actingAs($this->user);

        $this->get('/api/mcp/protocol')
            ->assertStatus(405)
            ->assertHeader('Allow', 'POST');
    }

    public function test_initialize_echoes_a_supported_protocol_version_and_advertises_only_tools(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->rpc([
            'jsonrpc' => '2.0',
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass],
            'id' => 1,
        ]);

        $response->assertOk()
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.serverInfo.name', 'mission-control-mcp')
            ->assertJsonPath('id', 1);

        $this->assertSame(['tools'], array_keys($response->json('result.capabilities')));
    }

    public function test_initialize_answers_an_unknown_protocol_version_with_the_newest(): void
    {
        Sanctum::actingAs($this->user);

        $this->rpc([
            'jsonrpc' => '2.0',
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2024-11-05'],
            'id' => 1,
        ])->assertJsonPath('result.protocolVersion', '2025-11-25');
    }

    public function test_notification_gets_202_with_no_body(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->rpc(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $response->assertStatus(202);
        $this->assertSame('', $response->getContent());
    }

    public function test_ping_result_is_an_empty_object(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->rpc(['jsonrpc' => '2.0', 'method' => 'ping', 'id' => 3]);

        $response->assertOk();
        // {} -- not [] -- is what the spec requires; a decode/re-encode through PHP
        // arrays used to turn one into the other.
        $this->assertSame('{"jsonrpc":"2.0","result":{},"id":3}', $response->getContent());
    }

    public function test_tools_list_returns_every_tool_when_the_allow_list_was_never_set(): void
    {
        Sanctum::actingAs($this->user);

        $names = array_column($this->rpc(['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 2])->json('result.tools'), 'name');

        $this->assertContains('search_calls', $names);
        $this->assertContains('get_call_details', $names);
        $this->assertContains('get_call_transcript', $names);
        $this->assertContains('get_call_recording', $names);
        $this->assertNotContains('get_vcon_record', $names);
    }

    public function test_tools_list_survives_an_allow_list_saved_double_encoded(): void
    {
        // What System > MCP Server stored before the fix: a JSON string inside the
        // array-cast column. tools/list used to throw a TypeError on it.
        Settings::query()->update(['mcp_allowed_tools' => json_encode(json_encode(['search_calls']))]);
        Sanctum::actingAs($this->user);

        $names = array_column($this->rpc(['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 2])->json('result.tools'), 'name');

        $this->assertSame(['search_calls'], $names);
    }

    public function test_batch_returns_replies_for_requests_only(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->rpc([
            ['jsonrpc' => '2.0', 'method' => 'ping', 'id' => 'a'],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'method' => 'ping', 'id' => 'b'],
        ]);

        $response->assertOk();
        $this->assertSame(['a', 'b'], array_column($response->json(), 'id'));
    }

    public function test_invalid_json_is_a_parse_error_with_a_null_id(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->call('POST', '/api/mcp/protocol', [], [], [], ['CONTENT_TYPE' => 'application/json'], 'invalid json');

        $response->assertOk()
            ->assertJsonPath('error.code', -32700)
            ->assertJsonPath('id', null);
        $this->assertArrayHasKey('id', $response->json());
    }

    public function test_unknown_method_is_method_not_found(): void
    {
        Sanctum::actingAs($this->user);

        $this->rpc(['jsonrpc' => '2.0', 'method' => 'resources/list', 'id' => 4])
            ->assertJsonPath('error.code', -32601)
            ->assertJsonPath('id', 4);
    }

    public function test_unknown_tool_is_invalid_params(): void
    {
        Sanctum::actingAs($this->user);

        $this->rpc([
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => ['name' => 'get_vcon_record', 'arguments' => ['callId' => '1']],
            'id' => 6,
        ])->assertJsonPath('error.code', -32602);
    }

    public function test_a_tool_failure_is_a_result_with_is_error_not_a_protocol_error(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->rpc([
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => ['name' => 'get_call_details', 'arguments' => ['isCallId' => 'not-a-number']],
            'id' => 9,
        ]);

        $response->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonMissingPath('error');
        $this->assertStringContainsString('positive whole number', $response->json('result.content.0.text'));
    }

    public function test_a_tool_call_runs_with_the_authenticated_user(): void
    {
        $this->mock(CallRecords::class, function (MockInterface $mock): void {
            $mock->shouldReceive('find')->with('42')->andReturn(['CallId' => 42, 'ClientNumber' => '100', 'BillingCode' => '', 'agtId' => 1]);
            $mock->shouldReceive('related')->andReturn(['messages' => [], 'history' => [], 'tracker' => []]);
            $mock->shouldReceive('hasRecording')->andReturn(false);
            $mock->shouldReceive('transcript')->andReturn(null);
        });

        $response = $this->withToken($this->token)->rpc([
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => ['name' => 'get_call_details', 'arguments' => ['isCallId' => '42']],
            'id' => 10,
        ]);

        $response->assertOk()->assertJsonPath('result.isError', false);
        $this->assertSame('42', json_decode($response->json('result.content.0.text'), true)['isCallId']);
    }

    public function test_an_oversized_response_becomes_an_error_against_the_request_id(): void
    {
        Settings::query()->update(['mcp_max_response_size' => 1024]);
        $this->mock(CallRecords::class, function (MockInterface $mock): void {
            $mock->shouldReceive('find')->andReturn(['CallId' => 42, 'ClientNumber' => '100', 'BillingCode' => '', 'agtId' => 1]);
            $mock->shouldReceive('related')->andReturn(['messages' => [['Summary' => str_repeat('x', 4000)]], 'history' => [], 'tracker' => []]);
            $mock->shouldReceive('hasRecording')->andReturn(false);
            $mock->shouldReceive('transcript')->andReturn(null);
        });
        Sanctum::actingAs($this->user);

        $this->rpc([
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => ['name' => 'get_call_details', 'arguments' => ['isCallId' => '42']],
            'id' => 11,
        ])->assertJsonPath('error.message', 'Response too large')->assertJsonPath('id', 11);
    }

    public function test_denied_without_mcp_capability(): void
    {
        // A team member with no role resolves to no capabilities, so the utility gate
        // must reject them even though their token is valid.
        $member = User::factory()->create();
        $this->team->users()->attach($member);
        $member->current_team_id = $this->team->id;
        $member->save();

        Sanctum::actingAs($member);

        $this->rpc(['jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1])
            ->assertStatus(403)
            ->assertJson(['error' => 'Forbidden']);
    }

    public function test_denied_when_team_utility_disabled(): void
    {
        $this->team->utility_mcp_server = false;
        $this->team->save();

        Sanctum::actingAs($this->user->fresh());

        $this->rpc(['jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1])->assertStatus(403);
    }

    public function test_denied_for_personal_team(): void
    {
        Sanctum::actingAs(User::factory()->withPersonalTeam()->create());

        $this->rpc(['jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1])->assertStatus(403);
    }

    public function test_disabled_server_returns_503(): void
    {
        Settings::query()->update(['mcp_enabled' => false]);
        Sanctum::actingAs($this->user);

        $this->rpc(['jsonrpc' => '2.0', 'method' => 'ping', 'id' => 1])->assertStatus(503);
    }
}
