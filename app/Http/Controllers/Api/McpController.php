<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\Utility;
use App\Http\Controllers\Controller;
use App\Models\System\Settings;
use App\Models\User;
use App\Services\Mcp\McpServer;
use App\Services\Mcp\Protocol\JsonRpcMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * MCP Streamable HTTP transport.
 *
 * - POST carries one JSON-RPC message (or a batch) and gets plain JSON back. This server
 *   never streams, so it never answers with text/event-stream.
 * - A POST holding only notifications or responses gets 202 Accepted with no body.
 * - GET would open a server-to-client stream, which this server has no use for: 405.
 *
 * Authentication happens before this runs, in AuthenticateMcp (a Sanctum token, whether
 * from API Tokens or issued by the MCP OAuth flow).
 *
 * @see https://modelcontextprotocol.io/specification/2025-06-18/basic/transports
 */
class McpController extends Controller
{
    public function protocol(Request $request): Response|JsonResponse
    {
        $settings = Settings::first();

        if (! $settings || ! $settings->mcp_enabled) {
            return response()->json(['error' => 'MCP server is disabled'], 503);
        }

        $corsHeaders = $this->corsHeaders($request, $settings);

        /** @var User $user */
        $user = $request->user();
        $key = 'mcp:'.$user->id;

        if (! RateLimiter::attempt($key, $settings->mcp_rate_limit ?? 100, function () {}, 60)) {
            return response()->json(['error' => 'Rate limit exceeded'], 429)
                ->withHeaders($corsHeaders + ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        if ($request->isMethod('GET')) {
            return response()->json([
                'error' => 'Method not allowed',
                'message' => 'Server-initiated messages are not supported. Use POST for JSON-RPC requests.',
            ], 405)->withHeaders($corsHeaders + ['Allow' => 'POST']);
        }

        if ($settings->mcp_require_team_context && ! $user->current_team_id) {
            return $this->rpc(
                JsonRpcMessage::error(-32603, 'Team context required', 'User must have a current team selected')->toArray(),
                $corsHeaders,
            );
        }

        // The per-team MCP utility gate: system + team feature flags, the personal-team
        // block, and the caller's role/suffix capability. A valid token alone is not
        // enough to reach the protocol.
        if (! Gate::forUser($user)->allows(Utility::McpServer->capability()->value)) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'The MCP Server utility is not enabled for your team or role.',
            ], 403)->withHeaders($corsHeaders);
        }

        $decoded = json_decode($request->getContent(), true);

        if (! is_array($decoded) || $decoded === []) {
            return $this->rpc(JsonRpcMessage::error(-32700, 'Parse error', 'Invalid JSON')->toArray(), $corsHeaders);
        }

        set_time_limit($settings->mcp_timeout ?? 30);

        $server = new McpServer;
        $isBatch = array_is_list($decoded);
        $replies = [];

        foreach ($isBatch ? $decoded : [$decoded] as $item) {
            $message = is_array($item) ? JsonRpcMessage::fromArray($item) : null;

            if ($message === null) {
                $replies[] = JsonRpcMessage::error(-32600, 'Invalid Request')->toArray();

                continue;
            }

            $this->log($settings, '[MCP Request]', ['user' => $user->id, 'method' => $message->method]);

            $reply = $server->handleMessage($message, $user);

            if ($reply !== null) {
                $replies[] = $reply->toArray();
            }
        }

        if ($replies === []) {
            return response('', 202)->withHeaders($corsHeaders);
        }

        $body = (string) json_encode(
            $isBatch ? $replies : $replies[0],
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        $maxSize = $settings->mcp_max_response_size ?? 1048576;

        if (strlen($body) > $maxSize) {
            // Report it against the request's own id so the client can match it up.
            $id = $isBatch ? null : ($replies[0]['id'] ?? null);
            $body = (string) json_encode(JsonRpcMessage::error(
                -32603,
                'Response too large',
                'The response exceeds this server\'s maximum size. Ask for less data.',
                $id,
            )->toArray());
        }

        $this->log($settings, '[MCP Response]', ['user' => $user->id, 'response_size' => strlen($body)]);

        return $this->rpc($body, $corsHeaders);
    }

    /**
     * A JSON-RPC body, sent as-is.
     *
     * Not response()->json(): decoding and re-encoding through PHP arrays turns an empty
     * object ({} -- ping's result) into an empty list ([]), which is not valid there.
     *
     * @param  string|array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function rpc(string|array $body, array $headers): Response
    {
        return response(
            is_string($body) ? $body : (string) json_encode($body, JSON_UNESCAPED_SLASHES),
            200,
            ['Content-Type' => 'application/json'] + $headers,
        );
    }

    /**
     * @return array<string, string>
     */
    private function corsHeaders(Request $request, Settings $settings): array
    {
        $origin = $request->header('Origin');

        if (! is_string($origin) || ! in_array($origin, $settings->mcpCorsOrigins(), true)) {
            return [];
        }

        return [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Methods' => 'POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization, Mcp-Protocol-Version, Mcp-Session-Id',
            'Vary' => 'Origin',
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function log(Settings $settings, string $message, array $context): void
    {
        if (! $settings->mcp_logging_enabled) {
            return;
        }

        $level = in_array($settings->mcp_log_level, ['error', 'warning', 'info', 'debug'], true)
            ? $settings->mcp_log_level
            : 'info';

        Log::log($level, $message, $context);
    }
}
