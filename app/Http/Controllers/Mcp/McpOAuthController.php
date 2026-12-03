<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Enums\Utility;
use App\Http\Controllers\Controller;
use App\Models\Mcp\OAuthClient;
use App\Models\User;
use App\Services\Mcp\OAuth\McpOAuthServer;
use App\Services\Mcp\OAuth\OAuthException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The HTTP side of the MCP OAuth flow. What an MCP client does, in order:
 *
 *  1. POSTs to /api/mcp/protocol with no token and gets a 401 whose WWW-Authenticate
 *     header points at protectedResource() (AuthenticateMcp).
 *  2. Reads protectedResource(), then authorizationServer(), to find the endpoints.
 *  3. Registers itself at register() and gets a client_id.
 *  4. Opens authorize in the user's browser. The user signs in to Mission Control as
 *     usual (password, SAML, 2FA -- the web middleware applies), sees the consent page,
 *     and approves; the browser goes back to the client with a code.
 *  5. Exchanges the code (plus its PKCE verifier) at token() for an access token and a
 *     refresh token, and calls /api/mcp/protocol with the access token.
 *
 * Nobody registers anything with Anthropic, OpenAI or anyone else: those products are
 * the OAuth *client* here, and Mission Control is the server.
 */
class McpOAuthController extends Controller
{
    public function __construct(private readonly McpOAuthServer $oauth) {}

    /**
     * RFC 9728 protected resource metadata.
     */
    public function protectedResource(): JsonResponse
    {
        return $this->publicJson([
            'resource' => self::resource(),
            'authorization_servers' => [self::issuer()],
            'scopes_supported' => [McpOAuthServer::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => config('app.name').' MCP',
        ]);
    }

    /**
     * RFC 8414 authorization server metadata.
     */
    public function authorizationServer(): JsonResponse
    {
        return $this->publicJson([
            'issuer' => self::issuer(),
            'authorization_endpoint' => route('mcp.oauth.authorize'),
            'token_endpoint' => route('api.mcp.oauth.token'),
            'registration_endpoint' => route('api.mcp.oauth.register'),
            'scopes_supported' => [McpOAuthServer::SCOPE],
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    /**
     * RFC 7591 dynamic client registration, public clients only.
     */
    public function register(Request $request): JsonResponse
    {
        $redirectUris = $request->input('redirect_uris');

        if (! is_array($redirectUris) || $redirectUris === [] || count($redirectUris) > 10) {
            return $this->registrationError('invalid_redirect_uri', 'redirect_uris must list between 1 and 10 URIs.');
        }

        foreach ($redirectUris as $uri) {
            if (! is_string($uri) || ! OAuthClient::isAcceptableRedirectUri($uri)) {
                return $this->registrationError(
                    'invalid_redirect_uri',
                    'Each redirect URI must be https, http to localhost/127.0.0.1, or a reverse-domain app scheme, without a fragment.',
                );
            }
        }

        $name = $request->input('client_name');
        $name = is_string($name) && trim($name) !== '' ? mb_substr(trim(strip_tags($name)), 0, 120) : 'MCP client';

        $client = $this->oauth->registerClient($name, array_values(array_unique($redirectUris)));

        // Whatever authentication method was asked for, the answer is "none": this server
        // issues no client secrets, and PKCE is what binds a code to its client.
        return response()->json([
            'client_id' => $client->client_id,
            'client_id_issued_at' => $client->created_at?->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => McpOAuthServer::SCOPE,
        ], 201, ['Cache-Control' => 'no-store']);
    }

    /**
     * The consent page. The route requires a signed-in user, so an anonymous visitor is
     * sent through login and brought back here.
     */
    public function showAuthorization(Request $request): Response|RedirectResponse
    {
        $validated = $this->validateAuthorizationRequest($request);

        if ($validated instanceof Response || $validated instanceof RedirectResponse) {
            return $validated;
        }

        /** @var User $user */
        $user = $request->user();

        return $this->consentResponse(response()->view('mcp.oauth.authorize', [
            'client' => $validated['client'],
            'params' => $validated['params'],
            'redirectHost' => self::displayHost($validated['params']['redirect_uri']),
            'team' => $user->currentTeam,
            'allowed' => $this->userMayConnect($user),
        ]));
    }

    public function decideAuthorization(Request $request): Response|RedirectResponse
    {
        $validated = $this->validateAuthorizationRequest($request);

        if ($validated instanceof Response || $validated instanceof RedirectResponse) {
            return $validated;
        }

        /** @var User $user */
        $user = $request->user();
        $params = $validated['params'];

        if ($request->input('decision') !== 'approve' || ! $this->userMayConnect($user)) {
            return $this->redirectWithError($params, 'access_denied', 'The user declined the connection.');
        }

        $code = $this->oauth->issueCode(
            $validated['client'],
            $user,
            $params['redirect_uri'],
            $params['code_challenge'],
        );

        return redirect()->away(self::appendQuery($params['redirect_uri'], array_filter([
            'code' => $code,
            'state' => $params['state'],
            'iss' => self::issuer(),
        ], static fn ($value): bool => $value !== null)));
    }

    /**
     * RFC 6749 token endpoint: authorization_code and refresh_token grants.
     */
    public function token(Request $request): JsonResponse
    {
        $clientId = self::stringInput($request, 'client_id');

        try {
            $body = match (self::stringInput($request, 'grant_type')) {
                'authorization_code' => $this->oauth->exchangeCode(
                    $clientId ?? throw new OAuthException('invalid_request', 'client_id is required.'),
                    self::stringInput($request, 'code') ?? throw new OAuthException('invalid_request', 'code is required.'),
                    self::stringInput($request, 'redirect_uri') ?? throw new OAuthException('invalid_request', 'redirect_uri is required.'),
                    self::stringInput($request, 'code_verifier') ?? throw new OAuthException('invalid_request', 'code_verifier is required.'),
                ),
                'refresh_token' => $this->oauth->refresh(
                    $clientId ?? throw new OAuthException('invalid_request', 'client_id is required.'),
                    self::stringInput($request, 'refresh_token') ?? throw new OAuthException('invalid_request', 'refresh_token is required.'),
                ),
                null => throw new OAuthException('invalid_request', 'grant_type is required.'),
                default => throw new OAuthException('unsupported_grant_type', 'Only authorization_code and refresh_token are supported.'),
            };
        } catch (OAuthException $e) {
            return response()->json(
                ['error' => $e->error, 'error_description' => $e->getMessage()],
                $e->status,
                ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'],
            );
        }

        return response()->json($body, 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    /**
     * Validate an authorization request, from the query string (GET) or the consent
     * form's hidden fields (POST) -- the POST is checked again in full, never trusted.
     *
     * Errors in client_id or redirect_uri are shown here and never redirected: sending
     * the browser to an unverified redirect URI is an open redirect. Everything after
     * that goes back to the client as an OAuth error redirect.
     *
     * @return array{client: OAuthClient, params: array{client_id: string, redirect_uri: string, code_challenge: string, state: ?string}}|Response|RedirectResponse
     */
    private function validateAuthorizationRequest(Request $request): array|Response|RedirectResponse
    {
        $clientId = self::stringInput($request, 'client_id');
        $client = $clientId === null ? null : OAuthClient::where('client_id', $clientId)->first();

        if ($client === null) {
            return $this->authorizationErrorPage('This application is not registered with '.config('app.name').'. Try connecting it again from the application.');
        }

        $redirectUri = self::stringInput($request, 'redirect_uri');

        if ($redirectUri === null && count($client->redirect_uris) === 1) {
            $redirectUri = $client->redirect_uris[0];
        }

        if ($redirectUri === null || ! $client->allowsRedirectUri($redirectUri)) {
            return $this->authorizationErrorPage('The application asked to return to an address it did not register. The connection was stopped.');
        }

        $params = [
            'client_id' => $client->client_id,
            'redirect_uri' => $redirectUri,
            'code_challenge' => (string) self::stringInput($request, 'code_challenge'),
            'state' => self::stringInput($request, 'state'),
        ];

        if (self::stringInput($request, 'response_type') !== 'code') {
            return $this->redirectWithError($params, 'unsupported_response_type', 'Only response_type=code is supported.');
        }

        if (preg_match('/^[A-Za-z0-9\-_]{43,128}$/', $params['code_challenge']) !== 1
            || self::stringInput($request, 'code_challenge_method') !== 'S256') {
            return $this->redirectWithError($params, 'invalid_request', 'PKCE with code_challenge_method=S256 is required.');
        }

        // RFC 8707: a client that names the resource it wants a token for must name this one.
        $resource = self::stringInput($request, 'resource');

        if ($resource !== null && rtrim($resource, '/') !== rtrim(self::resource(), '/')) {
            return $this->redirectWithError($params, 'invalid_target', 'This server only issues tokens for '.self::resource().'.');
        }

        return ['client' => $client, 'params' => $params];
    }

    private function userMayConnect(User $user): bool
    {
        return Gate::forUser($user)->allows(Utility::McpServer->capability()->value);
    }

    private function authorizationErrorPage(string $message): Response
    {
        return $this->consentResponse(response()->view('mcp.oauth.error', ['message' => $message], 400));
    }

    /**
     * The consent page must never render inside another site's frame: a framed "Allow"
     * button is a clickjacking target.
     */
    private function consentResponse(Response $response): Response
    {
        return $response->withHeaders([
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "frame-ancestors 'none'",
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @param  array{redirect_uri: string, state: ?string}  $params
     */
    private function redirectWithError(array $params, string $error, string $description): RedirectResponse
    {
        return redirect()->away(self::appendQuery($params['redirect_uri'], array_filter([
            'error' => $error,
            'error_description' => $description,
            'state' => $params['state'],
            'iss' => self::issuer(),
        ], static fn ($value): bool => $value !== null)));
    }

    private function registrationError(string $error, string $description): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], 400);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function publicJson(array $body): JsonResponse
    {
        // Public, static documents: browser-based MCP clients fetch them cross-origin.
        return response()->json($body, 200, [
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=3600',
        ], JSON_UNESCAPED_SLASHES);
    }

    private static function issuer(): string
    {
        return rtrim(url('/'), '/');
    }

    private static function resource(): string
    {
        return url('/api/mcp/protocol');
    }

    private static function stringInput(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<string, string>  $query
     */
    private static function appendQuery(string $uri, array $query): string
    {
        return $uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private static function displayHost(string $uri): string
    {
        $parts = parse_url($uri);

        return isset($parts['host'])
            ? $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '')
            : ($parts['scheme'] ?? $uri).':';
    }
}
