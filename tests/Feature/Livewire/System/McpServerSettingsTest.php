<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\System;

use App\Livewire\System\McpServer;
use App\Models\System\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;
use Tests\Traits\CreatesTeamUsers;

/**
 * System > MCP Server used to json_encode() its two list settings into columns that
 * already carry an `array` cast. Once saved, the page could not mount again
 * (implode() and an array property both handed a string) and tools/list threw.
 */
class McpServerSettingsTest extends TestCase
{
    use CreatesTeamUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs($this->createUserWithRole($this->createSeededTeam(), 'admin'));
    }

    public function test_a_never_configured_allow_list_shows_every_tool_on(): void
    {
        Settings::create([]);

        Livewire::test(McpServer::class)
            ->assertSet('mcp_allowed_tools', ['search_calls', 'get_call_details', 'get_call_transcript', 'get_call_recording', 'search_faxes']);
    }

    public function test_mounts_over_values_saved_double_encoded(): void
    {
        Settings::create([]);
        DB::table('settings')->update([
            'mcp_allowed_tools' => json_encode(json_encode(['search_calls'])),
            'mcp_cors_origins' => json_encode(json_encode(['https://a.example'])),
        ]);

        Livewire::test(McpServer::class)
            ->assertSet('mcp_allowed_tools', ['search_calls'])
            ->assertSet('mcp_cors_origins', 'https://a.example');
    }

    public function test_saves_lists_as_arrays(): void
    {
        Settings::create([]);

        Livewire::test(McpServer::class)
            ->call('toggleTool', 'search_faxes')
            ->set('mcp_cors_origins', "https://a.example\nhttps://b.example")
            ->call('saveMcpSettings');

        $settings = Settings::first();
        $this->assertSame(['search_calls', 'get_call_details', 'get_call_transcript', 'get_call_recording'], $settings->mcp_allowed_tools);
        $this->assertSame(['https://a.example', 'https://b.example'], $settings->mcp_cors_origins);
    }

    public function test_turning_every_tool_off_offers_none(): void
    {
        Settings::create(['mcp_allowed_tools' => ['search_calls']]);

        Livewire::test(McpServer::class)
            ->call('toggleTool', 'search_calls')
            ->call('saveMcpSettings');

        $this->assertSame([], Settings::first()->mcpAllowedTools());
    }
}
