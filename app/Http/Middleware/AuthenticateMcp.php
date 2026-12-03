<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token authentication for the MCP endpoint, with the challenge MCP clients need.
 *
 * `auth:sanctum` answered a missing token with this app's generic error page (a 400).
 * An MCP client that gets a 401 carrying a WWW-Authenticate header naming the protected
 * resource metadata (RFC 9728) can discover the OAuth server and start the sign-in flow
 * on its own -- that header is what makes "add a connector by URL" work in Claude,
 * ChatGPT and the like.
 */
class AuthenticateMcp
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('sanctum')->user();

        if ($user === null) {
            $metadata = route('mcp.oauth.protected-resource', ['path' => 'api/mcp/protocol']);

            return response()->json(
                ['error' => 'unauthorized', 'error_description' => 'A bearer token is required.'],
                401,
                ['WWW-Authenticate' => 'Bearer resource_metadata="'.$metadata.'"'],
            );
        }

        Auth::setUser($user);

        return $next($request);
    }
}
