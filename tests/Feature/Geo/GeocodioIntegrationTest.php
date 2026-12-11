<?php

declare(strict_types=1);

namespace Tests\Feature\Geo;

use App\Enums\Capability;
use App\Livewire\System\Integrations\Geocodio;
use App\Models\DataSource;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;
use Tests\Traits\CreatesTeamUsers;

/**
 * The Geocodio tile on System -> Integrations.
 */
class GeocodioIntegrationTest extends TestCase
{
    use CreatesTeamUsers;
    use RefreshDatabase;

    private const URL = 'https://api.geocod.io/v2.2/geocode*';

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->team = $this->createSeededTeam();
        $this->actingAs($this->createUserWithRole($this->team, 'admin'));
    }

    public function test_the_tile_stores_the_key_encrypted(): void
    {
        Livewire::test(Geocodio::class)
            ->callAction('configure', [
                'geocodio_api_key' => 'geo-key-123',
                'geocodio_enabled' => true,
            ]);

        $datasource = DataSource::sole();
        $this->assertSame('geo-key-123', $datasource->geocodio_api_key);
        $this->assertNotSame('geo-key-123', $datasource->getRawOriginal('geocodio_api_key'));
        $this->assertTrue($datasource->geocodio_enabled);
    }

    public function test_a_blank_key_keeps_the_stored_one(): void
    {
        DataSource::create(['geocodio_api_key' => 'original-key', 'geocodio_enabled' => true]);

        Livewire::test(Geocodio::class)
            ->callAction('configure', [
                'geocodio_api_key' => '',
                'geocodio_enabled' => false,
            ]);

        $datasource = DataSource::sole();
        $this->assertSame('original-key', $datasource->geocodio_api_key);
        $this->assertFalse($datasource->geocodio_enabled);
    }

    public function test_saving_the_first_key_turns_lookups_on(): void
    {
        Livewire::test(Geocodio::class)
            ->callAction('configure', [
                'geocodio_api_key' => 'geo-key-123',
                'geocodio_enabled' => false,
            ]);

        $this->assertTrue(DataSource::sole()->geocodio_enabled);
    }

    public function test_saving_a_new_key_over_a_stored_one_leaves_the_toggle_alone(): void
    {
        DataSource::create(['geocodio_api_key' => 'original-key', 'geocodio_enabled' => false]);

        Livewire::test(Geocodio::class)
            ->callAction('configure', [
                'geocodio_api_key' => 'replacement-key',
                'geocodio_enabled' => false,
            ]);

        $datasource = DataSource::sole();
        $this->assertSame('replacement-key', $datasource->geocodio_api_key);
        $this->assertFalse($datasource->geocodio_enabled);
    }

    public function test_the_stored_key_is_never_rendered(): void
    {
        DataSource::create(['geocodio_api_key' => 'original-key']);

        Livewire::test(Geocodio::class)
            ->mountAction('configure')
            ->assertDontSee('original-key');
    }

    public function test_the_key_is_hidden_from_serialization(): void
    {
        $datasource = DataSource::create(['geocodio_api_key' => 'original-key']);

        $this->assertArrayNotHasKey('geocodio_api_key', $datasource->toArray());
    }

    public function test_the_tile_is_denied_without_the_integrations_capability(): void
    {
        $this->actingAs($this->createUserWithout($this->team, 'admin', Capability::SystemIntegrations));

        Livewire::test(Geocodio::class)->assertForbidden();
    }

    public function test_the_connection_test_reports_the_match(): void
    {
        DataSource::create(['geocodio_api_key' => 'geo-key-123', 'geocodio_enabled' => false]);
        Http::fake([self::URL => Http::response(['results' => [[
            'formatted_address' => '1600 Pennsylvania Ave NW, Washington, DC 20500',
            'location' => ['lat' => 38.897675, 'lng' => -77.036547],
            'accuracy' => 1,
            'accuracy_type' => 'rooftop',
        ]]])]);

        // Works while lookups are switched off, so a key can be checked before going live.
        Livewire::test(Geocodio::class)
            ->call('testConnection')
            ->assertSet('testError', null)
            ->assertSee('1600 Pennsylvania Ave NW, Washington, DC 20500');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer geo-key-123'));
    }

    public function test_the_connection_test_reports_a_rejected_key(): void
    {
        DataSource::create(['geocodio_api_key' => 'bad-key', 'geocodio_enabled' => true]);
        Http::fake([self::URL => Http::response(['error' => 'Invalid API key'], 403)]);

        Livewire::test(Geocodio::class)
            ->call('testConnection')
            ->assertSet('testResult', null)
            ->assertSee('API key is invalid or the daily lookup limit has been reached');
    }

    public function test_the_connection_test_bypasses_the_cache(): void
    {
        DataSource::create(['geocodio_api_key' => 'geo-key-123', 'geocodio_enabled' => true]);
        Http::fake([self::URL => Http::response(['results' => [[
            'formatted_address' => '1600 Pennsylvania Ave NW, Washington, DC 20500',
            'location' => ['lat' => 38.897675, 'lng' => -77.036547],
            'accuracy' => 1,
            'accuracy_type' => 'rooftop',
        ]]])]);

        Livewire::test(Geocodio::class)->call('testConnection')->call('testConnection');

        Http::assertSentCount(2);
    }

    public function test_the_integrations_page_shows_the_tile(): void
    {
        $this->get(route('system.integrations'))
            ->assertOk()
            ->assertSee('system.integrations.geocodio', false);
    }
}
