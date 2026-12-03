<?php

declare(strict_types=1);

namespace App\Services\Mcp\OAuth;

use App\Models\Mcp\OAuthAuthorizationCode;
use App\Models\Mcp\OAuthClient;
use App\Models\Mcp\OAuthRefreshToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A deliberately small OAuth 2.1 authorization server, for MCP clients only.
 *
 * Supported: dynamic client registration of public clients, the authorization code
 * grant with mandatory PKCE (S256), and rotating refresh tokens. Nothing else -- no
 * implicit grant, no client secrets, no password grant, no scopes beyond "mcp".
 *
 * Why not Passport: Passport's HasApiTokens collides with Sanctum's on the User model
 * (tokens(), createToken(), tokenCan()), it needs RSA signing keys provisioned on every
 * server, and its tokens would sit outside the API Tokens page. Issuing Sanctum tokens
 * keeps one token system, one revocation page, and the existing auth on /api/mcp.
 */
class McpOAuthServer
{
    /**
     * The one ability an OAuth-issued token carries. AuthServiceProvider confines a
     * token holding only this ability to the MCP endpoint.
     */
    public const ABILITY = 'mcp';

    public const SCOPE = 'mcp';

    /**
     * Every OAuth-issued token's name starts with this. AuthServiceProvider confines
     * tokens by it, because unlike the abilities it cannot be edited on API Tokens.
     */
    public const TOKEN_NAME_PREFIX = 'MCP OAuth: ';

    public const ACCESS_TOKEN_TTL_MINUTES = 60;

    public const REFRESH_TOKEN_TTL_DAYS = 30;

    public const CODE_TTL_MINUTES = 5;

    /**
     * @param  list<string>  $redirectUris  already validated by the registration request
     */
    public function registerClient(string $name, array $redirectUris): OAuthClient
    {
        return OAuthClient::create([
            'client_id' => 'mcp_'.Str::random(40),
            'name' => $name,
            'redirect_uris' => $redirectUris,
        ]);
    }

    /**
     * Issue a single-use authorization code. Returns the plaintext; only its hash is kept.
     */
    public function issueCode(OAuthClient $client, User $user, string $redirectUri, string $codeChallenge): string
    {
        $code = Str::random(64);

        OAuthAuthorizationCode::create([
            'code_hash' => self::hash($code),
            'mcp_oauth_client_id' => $client->id,
            'user_id' => $user->id,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $codeChallenge,
            'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
        ]);

        return $code;
    }

    /**
     * Exchange an authorization code for tokens.
     *
     * @return array<string, mixed> the token response body
     *
     * @throws OAuthException
     */
    public function exchangeCode(string $clientId, string $code, string $redirectUri, string $codeVerifier): array
    {
        // Failures are returned out of the transaction, not thrown inside it: a throw would
        // roll back the delete below and leave a rejected code usable again.
        $outcome = DB::transaction(function () use ($clientId, $code, $redirectUri, $codeVerifier): array|OAuthException {
            $row = OAuthAuthorizationCode::query()
                ->where('code_hash', self::hash($code))
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return new OAuthException('invalid_grant', 'The authorization code is invalid or has already been used.');
            }

            // Single use: gone as soon as it is presented, whether or not the rest checks
            // out, so a leaked code cannot be retried with a guessed verifier.
            $row->delete();

            if ($row->expires_at->isPast()) {
                return new OAuthException('invalid_grant', 'The authorization code has expired.');
            }

            $client = $row->client;

            if ($client === null || ! hash_equals($client->client_id, $clientId)) {
                return new OAuthException('invalid_grant', 'The authorization code was issued to another client.');
            }

            if (! hash_equals($row->redirect_uri, $redirectUri)) {
                return new OAuthException('invalid_grant', 'redirect_uri does not match the authorization request.');
            }

            if (! self::verifierMatches($codeVerifier, $row->code_challenge)) {
                return new OAuthException('invalid_grant', 'code_verifier does not match the code challenge.');
            }

            $user = $row->user;

            if ($user === null) {
                return new OAuthException('invalid_grant', 'The user who approved this connection no longer exists.');
            }

            return $this->issueTokens($client, $user);
        });

        return $outcome instanceof OAuthException ? throw $outcome : $outcome;
    }

    /**
     * Swap a refresh token for a new access token and a new refresh token.
     *
     * @return array<string, mixed> the token response body
     *
     * @throws OAuthException
     */
    public function refresh(string $clientId, string $refreshToken): array
    {
        $outcome = DB::transaction(function () use ($clientId, $refreshToken): array|OAuthException {
            $row = OAuthRefreshToken::query()
                ->where('token_hash', self::hash($refreshToken))
                ->lockForUpdate()
                ->first();

            if ($row === null || $row->expires_at->isPast()) {
                return new OAuthException('invalid_grant', 'The refresh token is invalid or has expired.');
            }

            $client = $row->client;

            if ($client === null || ! hash_equals($client->client_id, $clientId)) {
                return new OAuthException('invalid_grant', 'The refresh token was issued to another client.');
            }

            // Deleting the access token on the API Tokens page is how a user disconnects a
            // client, so a refresh token whose access token is gone is revoked too. The
            // expired access token row is kept until this refresh replaces it, which is
            // why sanctum:prune-expired must not be scheduled with a short window: pruning
            // it would disconnect every client idle for longer than that window.
            $accessToken = $row->personal_access_token_id === null
                ? null
                : PersonalAccessToken::find($row->personal_access_token_id);

            $row->delete();

            if ($accessToken === null) {
                return new OAuthException('invalid_grant', 'This connection was revoked. Connect again.');
            }

            $accessToken->delete();

            $user = $row->user;

            if ($user === null) {
                return new OAuthException('invalid_grant', 'The user who approved this connection no longer exists.');
            }

            return $this->issueTokens($client, $user);
        });

        return $outcome instanceof OAuthException ? throw $outcome : $outcome;
    }

    /**
     * @return array<string, mixed>
     */
    private function issueTokens(OAuthClient $client, User $user): array
    {
        $accessToken = $user->createToken(
            self::TOKEN_NAME_PREFIX.$client->name,
            [self::ABILITY],
            now()->addMinutes(self::ACCESS_TOKEN_TTL_MINUTES),
        );

        $refreshToken = Str::random(80);

        OAuthRefreshToken::create([
            'token_hash' => self::hash($refreshToken),
            'mcp_oauth_client_id' => $client->id,
            'user_id' => $user->id,
            'personal_access_token_id' => $accessToken->accessToken->getKey(),
            'expires_at' => now()->addDays(self::REFRESH_TOKEN_TTL_DAYS),
        ]);

        $client->forceFill(['last_used_at' => now()])->save();

        return [
            'access_token' => $accessToken->plainTextToken,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TOKEN_TTL_MINUTES * 60,
            'refresh_token' => $refreshToken,
            'scope' => self::SCOPE,
        ];
    }

    /**
     * PKCE S256: BASE64URL(SHA256(verifier)) must equal the challenge (RFC 7636 4.6).
     */
    public static function verifierMatches(string $verifier, string $challenge): bool
    {
        if (preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier) !== 1) {
            return false;
        }

        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $computed);
    }

    private static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }
}
