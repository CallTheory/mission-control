<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Mcp;

use App\Models\System\Settings;
use App\Models\User;
use App\Services\Mcp\McpServer;
use App\Services\Mcp\Protocol\JsonRpcMessage;
use App\Services\Mcp\Tools\ToolException;
use App\Services\Mcp\Tools\ToolInterface;
use App\Services\Mcp\Tools\ToolResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class McpServerTest extends TestCase
{
    use RefreshDatabase;

    private McpServer $server;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Settings::create([]);

        $this->server = new McpServer;
        $this->user = User::factory()->create();
    }

    private function tool(string $name, \Closure $execute, bool $authorized = true): ToolInterface
    {
        return new class($name, $execute, $authorized) implements ToolInterface
        {
            public function __construct(private string $name, private \Closure $run, private bool $authorized) {}

            public function getName(): string
            {
                return $this->name;
            }

            public function getDescription(): string
            {
                return 'A test tool';
            }

            public function getInputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function authorize(User $user): bool
            {
                return $this->authorized;
            }

            public function execute(array $arguments, User $user): ToolResult
            {
                return ($this->run)($arguments, $user);
            }
        };
    }

    private function callTool(string $name, array $arguments = []): JsonRpcMessage
    {
        $response = $this->server->handleMessage(
            JsonRpcMessage::request('tools/call', ['name' => $name, 'arguments' => $arguments], 7),
            $this->user,
        );

        $this->assertNotNull($response);

        return $response;
    }

    public function test_every_tool_class_is_registered(): void
    {
        $this->assertSame(
            ['search_calls', 'get_call_details', 'get_call_transcript', 'get_call_recording', 'search_faxes'],
            array_keys($this->server->tools()),
        );
    }

    public function test_notifications_get_no_reply_whatever_the_method(): void
    {
        $this->assertNull($this->server->handleMessage(JsonRpcMessage::notification('notifications/initialized')));
        $this->assertNull($this->server->handleMessage(JsonRpcMessage::notification('notifications/cancelled')));
        $this->assertNull($this->server->handleMessage(JsonRpcMessage::notification('no/such/method')));
    }

    public function test_a_message_with_neither_method_nor_result_is_an_invalid_request(): void
    {
        $response = $this->server->handleMessage(new JsonRpcMessage(id: 5));

        $this->assertSame(-32600, $response?->error['code']);
    }

    public function test_tools_list_is_empty_without_a_user(): void
    {
        $response = $this->server->handleMessage(JsonRpcMessage::request('tools/list', null, 1));

        $this->assertSame([], $response?->result['tools']);
    }

    public function test_tools_list_leaves_out_tools_the_user_may_not_use(): void
    {
        $this->server->registerTool($this->tool('hidden_tool', fn () => ToolResult::text('x'), authorized: false));

        $response = $this->server->handleMessage(JsonRpcMessage::request('tools/list', null, 1), $this->user);
        $names = array_column($response?->result['tools'], 'name');

        $this->assertNotContains('hidden_tool', $names);
        $this->assertSame(-32602, $this->callTool('hidden_tool')->error['code']);
    }

    public function test_tools_list_marks_tools_read_only(): void
    {
        $response = $this->server->handleMessage(JsonRpcMessage::request('tools/list', null, 1), $this->user);

        foreach ($response?->result['tools'] as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint'], $tool['name']);
        }
    }

    public function test_an_explicit_empty_allow_list_allows_nothing(): void
    {
        Settings::query()->update(['mcp_allowed_tools' => '[]']);

        $response = $this->server->handleMessage(JsonRpcMessage::request('tools/list', null, 1), $this->user);

        $this->assertSame([], $response?->result['tools']);
    }

    public function test_an_allow_list_limits_tools(): void
    {
        Settings::query()->update(['mcp_allowed_tools' => json_encode(['get_call_details'])]);

        $response = $this->server->handleMessage(JsonRpcMessage::request('tools/list', null, 1), $this->user);

        $this->assertSame(['get_call_details'], array_column($response?->result['tools'], 'name'));
        $this->assertSame(-32602, $this->callTool('search_calls')->error['code']);
    }

    public function test_tool_receives_arguments_and_user(): void
    {
        $this->server->registerTool($this->tool('echo_tool', fn (array $args, User $user) => ToolResult::json([
            'args' => $args,
            'user' => $user->id,
        ])));

        $response = $this->callTool('echo_tool', ['a' => 1]);

        $this->assertFalse($response->result['isError']);
        $this->assertSame(['args' => ['a' => 1], 'user' => $this->user->id], json_decode($response->result['content'][0]['text'], true));
    }

    public function test_tool_exception_message_is_returned_as_an_error_result(): void
    {
        $this->server->registerTool($this->tool('picky_tool', fn () => throw new ToolException('Try a smaller range.')));

        $response = $this->callTool('picky_tool');

        $this->assertNull($response->error);
        $this->assertTrue($response->result['isError']);
        $this->assertSame('Try a smaller range.', $response->result['content'][0]['text']);
    }

    public function test_unexpected_exception_text_is_not_leaked(): void
    {
        $this->server->registerTool($this->tool('broken_tool', fn () => throw new RuntimeException('SQLSTATE[42S02] secret table name')));

        $response = $this->callTool('broken_tool');

        $this->assertTrue($response->result['isError']);
        $this->assertStringNotContainsString('SQLSTATE', $response->result['content'][0]['text']);
    }

    public function test_arguments_must_be_an_object(): void
    {
        $response = $this->server->handleMessage(
            JsonRpcMessage::request('tools/call', ['name' => 'search_calls', 'arguments' => 'nope'], 1),
            $this->user,
        );

        $this->assertSame(-32602, $response?->error['code']);
    }

    public function test_response_serialises_with_an_id_and_notifications_without(): void
    {
        $this->assertSame('{"jsonrpc":"2.0","error":{"code":-32700,"message":"Parse error"},"id":null}', JsonRpcMessage::error(-32700, 'Parse error')->toJson());
        $this->assertSame('{"jsonrpc":"2.0","method":"notifications/initialized"}', JsonRpcMessage::notification('notifications/initialized')->toJson());
    }

    public function test_parse_rejects_invalid_ids_and_methods(): void
    {
        $this->assertNull(JsonRpcMessage::parse('{"jsonrpc":"2.0","method":"ping","id":{"x":1}}'));
        $this->assertNull(JsonRpcMessage::parse('{"jsonrpc":"2.0","method":5,"id":1}'));
        $this->assertNull(JsonRpcMessage::parse('{"jsonrpc":"1.0","method":"ping","id":1}'));
        $this->assertSame(0, JsonRpcMessage::parse('{"jsonrpc":"2.0","method":"ping","id":0}')?->id);
    }
}
