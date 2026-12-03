<?php

declare(strict_types=1);

namespace App\Models\Mcp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An MCP client that registered itself through dynamic client registration.
 *
 * @property int $id
 * @property string $client_id
 * @property string $name
 * @property list<string> $redirect_uris
 * @property Carbon|null $last_used_at
 */
class OAuthClient extends Model
{
    protected $table = 'mcp_oauth_clients';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * Exact string match, as OAuth 2.1 requires: no prefix or pattern matching, which is
     * how open-redirect bugs in OAuth servers usually start.
     *
     * The one exception is the port of a loopback redirect (http://127.0.0.1:PORT/...),
     * which RFC 8252 7.3 says must be accepted on any port: desktop and CLI clients
     * such as Claude Code pick a free port each time they sign in.
     */
    public function allowsRedirectUri(string $uri): bool
    {
        if (in_array($uri, $this->redirect_uris, true)) {
            return true;
        }

        $withoutPort = self::loopbackWithoutPort($uri);

        if ($withoutPort === null) {
            return false;
        }

        foreach ($this->redirect_uris as $registered) {
            if (self::loopbackWithoutPort($registered) === $withoutPort) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a URI may be registered as a redirect target at all: https anywhere,
     * http only to this machine, or a private-use scheme in reverse-domain form
     * (com.example.app:/callback, RFC 8252 7.1). No fragments, no credentials.
     */
    public static function isAcceptableRedirectUri(string $uri): bool
    {
        if (strlen($uri) > 2000 || str_contains($uri, '#')) {
            return false;
        }

        $parts = parse_url($uri);

        if ($parts === false || ! isset($parts['scheme']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);

        return match (true) {
            $scheme === 'https' => isset($parts['host']) && $parts['host'] !== '',
            $scheme === 'http' => self::isLoopbackHost($parts['host'] ?? ''),
            default => preg_match('/^[a-z][a-z0-9-]*(\.[a-z0-9-]+)+$/', $scheme) === 1,
        };
    }

    private static function loopbackWithoutPort(string $uri): ?string
    {
        $parts = parse_url($uri);

        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'http' || ! self::isLoopbackHost($parts['host'] ?? '')) {
            return null;
        }

        return strtolower($parts['host']).($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private static function isLoopbackHost(string $host): bool
    {
        return in_array(strtolower($host), ['localhost', '127.0.0.1', '[::1]'], true);
    }

    public function refreshTokens(): HasMany
    {
        return $this->hasMany(OAuthRefreshToken::class, 'mcp_oauth_client_id');
    }
}
