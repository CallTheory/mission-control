<?php

namespace App\Providers;

use App\Enums\Capability;
use App\Enums\Utility;
use App\Models\Stats\Helpers;
use App\Models\Team;
use App\Models\User;
use App\Policies\TeamPolicy;
use App\Services\Mcp\OAuth\McpOAuthServer;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        Team::class => TeamPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerCapabilityGates();
        $this->confineMcpTokens();
    }

    /**
     * A token issued by the MCP OAuth flow works on the MCP endpoint and nowhere else.
     *
     * No API route checks token abilities, so without this a token an AI client obtained
     * for MCP would also open every other /api route its user can reach. The rule lives
     * in Sanctum's token check, the one place every bearer token passes through, rather
     * than on each route. Tokens made on the API Tokens page are unaffected unless named
     * with the MCP prefix, which only narrows a user's own token.
     */
    protected function confineMcpTokens(): void
    {
        Sanctum::authenticateAccessTokensUsing(
            static function (PersonalAccessToken $token, bool $isValid): bool {
                if (! $isValid) {
                    return false;
                }

                // By name as well as ability: the API Tokens page can edit a token's
                // permissions, but not its name, so the name is what a user cannot undo.
                $issuedByMcpOAuth = str_starts_with((string) $token->name, McpOAuthServer::TOKEN_NAME_PREFIX)
                    || (array) $token->abilities === [McpOAuthServer::ABILITY];

                if (! $issuedByMcpOAuth) {
                    return true;
                }

                return request()->routeIs('api.mcp.protocol');
            }
        );
    }

    /**
     * Define a Gate ability per capability so @can(...) and authorize(...) work
     * everywhere. Utility capabilities additionally enforce the system + team
     * feature-flag layers and the personal-team block, collapsing the compound
     * condition that used to be hand-written at every utility call site.
     */
    protected function registerCapabilityGates(): void
    {
        // Non-utility capabilities: a straight capability check.
        foreach (Capability::cases() as $capability) {
            if ($capability->isUtility()) {
                continue;
            }

            Gate::define(
                $capability->value,
                fn (User $user) => $user->hasCapability($capability)
            );
        }

        // Utility capabilities: system flag AND team flag AND not a personal
        // team AND the role/suffix capability.
        foreach (Utility::cases() as $utility) {
            Gate::define($utility->capability()->value, function (User $user) use ($utility) {
                $team = $user->currentTeam;

                return $team !== null
                    && $team->personal_team !== true
                    && Helpers::isSystemFeatureEnabled($utility->systemFlag())
                    && (bool) ($team->{$utility->teamColumn()})
                    && $user->hasCapability($utility->capability());
            });
        }
    }
}
