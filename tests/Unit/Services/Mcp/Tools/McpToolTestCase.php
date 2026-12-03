<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Mcp\Tools;

use App\Models\Team;
use App\Models\User;
use App\Services\Mcp\Tools\ToolResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Shared setup for MCP tool tests: users on teams with each kind of account scope,
 * and a reader for a tool's JSON result.
 */
abstract class McpToolTestCase extends TestCase
{
    use RefreshDatabase;

    /**
     * A user on a shared team. With no lists and $unrestricted false, the team's scope
     * is undecided and it should reach nothing.
     */
    protected function sharedTeamUser(string $accounts = '', string $billing = '', bool $unrestricted = false): User
    {
        $user = User::factory()->create();
        $team = Team::factory()->create([
            'user_id' => $user->id,
            'personal_team' => false,
            'allowed_accounts' => $accounts,
            'allowed_billing' => $billing,
            'unrestricted_accounts' => $unrestricted,
        ]);

        $user->forceFill(['current_team_id' => $team->id])->save();

        return $user->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    protected function resultData(ToolResult $result): array
    {
        $this->assertFalse($result->isError, $result->content[0]['text'] ?? '');

        return json_decode($result->content[0]['text'], true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function callRow(string $client = '100', string $billing = 'B1', ?int $agent = 7): array
    {
        return ['CallId' => 42, 'ClientNumber' => $client, 'BillingCode' => $billing, 'agtId' => $agent];
    }
}
