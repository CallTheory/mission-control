<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\System\Settings;
use App\Models\User;
use App\Services\Mcp\Protocol\JsonRpcMessage;
use App\Services\Mcp\Tools\CallDetailsTool;
use App\Services\Mcp\Tools\CallRecordingTool;
use App\Services\Mcp\Tools\CallTranscriptTool;
use App\Services\Mcp\Tools\SearchCallsTool;
use App\Services\Mcp\Tools\SearchFaxesTool;
use App\Services\Mcp\Tools\ToolException;
use App\Services\Mcp\Tools\ToolInterface;
use App\Services\Mcp\Tools\ToolResult;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

class McpServer
{
    /**
     * Protocol revisions this server speaks, newest first.
     *
     * The server only offers tools, whose shape is the same in all three. A client asking
     * for one of these gets it back; any other request gets the newest, and the client
     * decides whether it can live with that (the spec's negotiation rule).
     */
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    /**
     * Every tool the server offers. Resolved through the container, so a tool can take
     * its dependencies in its constructor.
     *
     * @var list<class-string<ToolInterface>>
     */
    public const TOOLS = [
        SearchCallsTool::class,
        CallDetailsTool::class,
        CallTranscriptTool::class,
        CallRecordingTool::class,
        SearchFaxesTool::class,
    ];

    /**
     * @var array<string, ToolInterface>
     */
    private array $tools = [];

    public function __construct()
    {
        foreach (self::TOOLS as $class) {
            $this->registerTool(app($class));
        }
    }

    public function registerTool(ToolInterface $tool): void
    {
        $this->tools[$tool->getName()] = $tool;
    }

    /**
     * Every registered tool, enabled or not -- System > MCP Server lists these.
     *
     * @return array<string, ToolInterface>
     */
    public function tools(): array
    {
        return $this->tools;
    }

    /**
     * Handle one JSON-RPC message. Returns null when there is nothing to send back,
     * which is always the case for a notification (a message without an id).
     */
    public function handleMessage(JsonRpcMessage $message, ?User $user = null): ?JsonRpcMessage
    {
        if ($message->method === null && $message->result === null && $message->error === null) {
            return JsonRpcMessage::error(-32600, 'Invalid Request', null, $message->id);
        }

        if ($message->isResponse()) {
            // A client's reply to a server request. This server never sends any.
            return null;
        }

        if ($message->isNotification()) {
            // notifications/initialized, notifications/cancelled, ... none needs a reply,
            // and replying to a notification is a protocol violation. (The old switch
            // matched 'initialized' -- not the real method name -- and answered
            // everything else with a "Method not found" error.)
            return null;
        }

        try {
            return match ($message->method) {
                'initialize' => $this->handleInitialize($message),
                'ping' => JsonRpcMessage::success(new stdClass, $message->id),
                'tools/list' => $this->handleToolsList($message, $user),
                'tools/call' => $this->handleToolCall($message, $user),
                default => JsonRpcMessage::error(-32601, 'Method not found', null, $message->id),
            };
        } catch (Throwable $e) {
            report($e);

            return JsonRpcMessage::error(-32603, 'Internal error', null, $message->id);
        }
    }

    private function handleInitialize(JsonRpcMessage $message): JsonRpcMessage
    {
        $requested = is_array($message->params) ? ($message->params['protocolVersion'] ?? null) : null;

        return JsonRpcMessage::success([
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true)
                ? $requested
                : self::PROTOCOL_VERSIONS[0],
            // Only what is implemented. This used to advertise resources, prompts and
            // logging too, and clients that then asked for resources/list got an error.
            'capabilities' => [
                'tools' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'mission-control-mcp',
                'title' => 'Mission Control',
                'version' => '2.0.0',
            ],
            'instructions' => 'Read-only access to Amtelco Intelligent Series call center data. '
                .'Start with search_calls to find calls, then get_call_details or '
                .'get_call_transcript for one call.',
        ], $message->id);
    }

    private function handleToolsList(JsonRpcMessage $message, ?User $user): JsonRpcMessage
    {
        $tools = [];

        foreach ($this->availableTools($user) as $tool) {
            $tools[] = [
                'name' => $tool->getName(),
                'description' => $tool->getDescription(),
                'inputSchema' => $tool->getInputSchema(),
                'annotations' => [
                    'readOnlyHint' => true,
                    'openWorldHint' => false,
                ],
            ];
        }

        return JsonRpcMessage::success(['tools' => $tools], $message->id);
    }

    private function handleToolCall(JsonRpcMessage $message, ?User $user): JsonRpcMessage
    {
        $params = $message->params;

        if (! is_array($params) || ! isset($params['name']) || ! is_string($params['name'])) {
            return JsonRpcMessage::error(-32602, 'Invalid params', 'Tool name is required', $message->id);
        }

        $name = $params['name'];
        $arguments = $params['arguments'] ?? [];

        if (! is_array($arguments)) {
            return JsonRpcMessage::error(-32602, 'Invalid params', 'arguments must be an object', $message->id);
        }

        // Disabled, unauthorised and nonexistent all read the same to the caller.
        $tool = $this->availableTools($user)[$name] ?? null;

        if ($tool === null || $user === null) {
            return JsonRpcMessage::error(-32602, 'Invalid params', "Tool '{$name}' not found", $message->id);
        }

        try {
            $result = $tool->execute($arguments, $user);
        } catch (ToolException $e) {
            $result = ToolResult::error($e->getMessage());
        } catch (Throwable $e) {
            report($e);
            Log::warning('[MCP] Tool failed', ['tool' => $name, 'user' => $user->id, 'exception' => $e::class]);

            $result = ToolResult::error('The tool failed unexpectedly. The error has been logged for an administrator.');
        }

        return JsonRpcMessage::success($result->toArray(), $message->id);
    }

    /**
     * Tools enabled in settings that this user may use, keyed by name.
     *
     * @return array<string, ToolInterface>
     */
    private function availableTools(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $allowed = Settings::first()?->mcpAllowedTools();

        return array_filter(
            $this->tools,
            fn (ToolInterface $tool): bool => ($allowed === null || in_array($tool->getName(), $allowed, true))
                && $tool->authorize($user),
        );
    }
}
