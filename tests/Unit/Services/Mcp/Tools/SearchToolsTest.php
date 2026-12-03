<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Mcp\Tools;

use App\Actions\Roles\SeedDefaultRolesForTeam;
use App\Models\PendingFax;
use App\Models\System\Settings;
use App\Models\User;
use App\Services\Mcp\CallRecords;
use App\Services\Mcp\Tools\SearchCallsTool;
use App\Services\Mcp\Tools\SearchFaxesTool;
use App\Services\Mcp\Tools\ToolException;
use Mockery\MockInterface;
use Tests\Traits\InteractsWithFeatureFlags;

class SearchToolsTest extends McpToolTestCase
{
    use InteractsWithFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();

        Settings::create(['switch_data_timezone' => 'America/Chicago']);
    }

    /**
     * @return array<int, array{0: array<string, mixed>, 1: array<string, mixed>}> criteria and scope of each search() call
     */
    private function captureSearches(array $rows = []): \ArrayObject
    {
        $calls = new \ArrayObject;

        $this->mock(CallRecords::class, function (MockInterface $mock) use ($calls, $rows): void {
            $mock->shouldReceive('search')->andReturnUsing(function (array $criteria, array $scope) use ($calls, $rows): array {
                $calls[] = [$criteria, $scope];

                return $rows;
            });
        });

        return $calls;
    }

    public function test_search_passes_the_teams_account_scope_into_the_query(): void
    {
        $searches = $this->captureSearches();

        app(SearchCallsTool::class)->execute(
            ['start' => '2026-12-01 08:00:00', 'end' => '2026-12-01 12:00:00', 'clientNumber' => '100'],
            $this->sharedTeamUser("100\n200-299", 'B1'),
        );

        [$criteria, $scope] = $searches[0];
        $this->assertSame("100\n200-299", $scope['allowed_accounts']);
        $this->assertSame('B1', $scope['allowed_billing']);
        $this->assertSame('2026-12-01 08:00:00', $criteria['start']);
        $this->assertSame('America/Chicago', $criteria['timezone']);
        $this->assertSame('100', $criteria['client_number']);
        $this->assertNull($criteria['has_messages']);
    }

    public function test_search_is_refused_for_a_team_with_an_undecided_scope(): void
    {
        $searches = $this->captureSearches();

        try {
            app(SearchCallsTool::class)->execute(['start' => '2026-12-01 08:00:00'], $this->sharedTeamUser());
            $this->fail('Expected a ToolException.');
        } catch (ToolException) {
        }

        $this->assertCount(0, $searches);
    }

    public function test_a_personal_team_is_pinned_to_its_own_agent(): void
    {
        $searches = $this->captureSearches();
        $user = User::factory()->withPersonalTeam()->create(['agtId' => 55]);
        $user->forceFill(['current_team_id' => $user->ownedTeams()->first()->id])->save();

        app(SearchCallsTool::class)->execute(['start' => '2026-12-01 08:00:00', 'agentId' => 99], $user->fresh());

        $this->assertSame(55, $searches[0][0]['agent']);
    }

    public function test_the_window_is_capped(): void
    {
        $this->captureSearches();

        $this->expectExceptionMessage('at most 31 days');

        app(SearchCallsTool::class)->execute(
            ['start' => '2026-01-01 00:00:00', 'end' => '2026-03-01 00:00:00'],
            $this->sharedTeamUser(unrestricted: true),
        );
    }

    public function test_end_must_follow_start(): void
    {
        $this->captureSearches();

        $this->expectExceptionMessage('end must be after start');

        app(SearchCallsTool::class)->execute(
            ['start' => '2026-12-02 00:00:00', 'end' => '2026-12-01 00:00:00'],
            $this->sharedTeamUser(unrestricted: true),
        );
    }

    public function test_results_are_summarised_and_limited(): void
    {
        $rows = array_map(fn (int $i): array => [
            'CallId' => $i,
            'ClientNumber' => '100',
            'CallerANI' => '5551234',
            'CallDuration' => '90',
            'hasMessages' => 1,
            'hasRecordings' => 0,
            'AgentNames' => 'Pat (PL)',
        ], range(1, 5));
        $this->captureSearches($rows);

        $result = app(SearchCallsTool::class)->execute(
            ['start' => '2026-12-01 08:00:00', 'end' => '2026-12-01 12:00:00', 'limit' => 2],
            $this->sharedTeamUser(unrestricted: true),
        );
        $data = $this->resultData($result);

        $this->assertSame(5, $data['totalMatches']);
        $this->assertTrue($data['truncated']);
        $this->assertCount(2, $data['calls']);
        $this->assertSame('1', $data['calls'][0]['isCallId']);
        $this->assertSame(90, $data['calls'][0]['durationSeconds']);
        $this->assertTrue($data['calls'][0]['hasMessages']);
        $this->assertFalse($data['calls'][0]['hasRecording']);
    }

    public function test_message_field_needs_message_text(): void
    {
        $this->captureSearches();

        $this->expectExceptionMessage('messageField needs messageText');

        app(SearchCallsTool::class)->execute(
            ['start' => '2026-12-01 08:00:00', 'messageField' => 'Name'],
            $this->sharedTeamUser(unrestricted: true),
        );
    }

    private function faxUser(string $accounts = '', string $billing = '', bool $unrestricted = true): User
    {
        $this->enableSystemFeature('cloud-faxing');

        $user = $this->sharedTeamUser($accounts, $billing, $unrestricted);
        $team = $user->currentTeam;
        $team->forceFill(['utility_cloud_faxing' => true])->save();
        (new SeedDefaultRolesForTeam)($team);
        $user->assignRole($team->roles()->where('key', 'admin')->firstOrFail());

        return $user->fresh();
    }

    private function fax(array $attributes): PendingFax
    {
        return PendingFax::create($attributes + [
            'api_fax_id' => (string) random_int(1, PHP_INT_MAX),
            'job_id' => 1,
            'fs_file_name' => 'f.fs',
            'cap_file' => 'f.cap',
            'filename' => 'f.pdf',
            'phone' => '5551234567',
            'original_status' => 'x',
            'delivery_status' => 'pending',
            'fax_provider' => 'mfax',
            'client_number' => '100',
        ]);
    }

    public function test_fax_search_needs_the_cloud_faxing_utility(): void
    {
        $this->assertFalse(app(SearchFaxesTool::class)->authorize($this->sharedTeamUser(unrestricted: true)));
        $this->assertTrue(app(SearchFaxesTool::class)->authorize($this->faxUser()));
    }

    public function test_fax_search_shows_only_the_teams_accounts(): void
    {
        $this->fax(['client_number' => '100', 'delivery_status' => 'failed', 'failure_reason' => 'Busy']);
        $this->fax(['client_number' => '200']);
        $this->fax(['client_number' => null]);

        $data = $this->resultData(app(SearchFaxesTool::class)->execute([], $this->faxUser('100', unrestricted: false)));

        $this->assertSame(['100'], array_column($data['faxes'], 'clientNumber'));
        $this->assertSame('Busy', $data['faxes'][0]['failureReason']);
    }

    public function test_fax_search_fails_closed_for_a_billing_scoped_team(): void
    {
        $this->fax(['client_number' => '100']);

        $data = $this->resultData(app(SearchFaxesTool::class)->execute([], $this->faxUser(billing: 'B1', unrestricted: false)));

        $this->assertSame([], $data['faxes']);
    }

    public function test_fax_search_filters_by_status_and_number(): void
    {
        $this->fax(['delivery_status' => 'failed', 'phone' => '15559998888']);
        $this->fax(['delivery_status' => 'success', 'phone' => '15559998888']);
        $this->fax(['delivery_status' => 'failed', 'phone' => '15551112222']);

        $data = $this->resultData(app(SearchFaxesTool::class)->execute(
            ['status' => 'failed', 'faxNumber' => '(555) 999-8888'],
            $this->faxUser(),
        ));

        $this->assertCount(1, $data['faxes']);
        $this->assertSame('15559998888', $data['faxes'][0]['faxNumber']);
    }
}
