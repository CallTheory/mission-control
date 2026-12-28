<?php

declare(strict_types=1);

namespace Tests\Feature\Geo;

use App\Enums\Capability;
use App\Livewire\System\Integrations\Geocodio;
use App\Models\DataSource;
use App\Models\Team;
use App\Services\Geo\GeocodioGeocoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ]);

        $datasource = DataSource::sole();
        $this->assertSame('geo-key-123', $datasource->geocodio_api_key);
        $this->assertNotSame('geo-key-123', $datasource->getRawOriginal('geocodio_api_key'));
    }

    public function test_a_blank_key_keeps_the_stored_one(): void
    {
        DataSource::create(['geocodio_api_key' => 'original-key']);

        Livewire::test(Geocodio::class)
            ->callAction('configure', [
                'geocodio_api_key' => '',
            ]);

        $this->assertSame('original-key', DataSource::sole()->geocodio_api_key);
    }

    public function test_remove_key_clears_the_stored_key(): void
    {
        DataSource::create(['geocodio_api_key' => 'original-key']);

        Livewire::test(Geocodio::class)
            ->assertActionVisible(['configure', 'removeKey'])
            ->callAction(['configure', 'removeKey']);

        $this->assertNull(DataSource::sole()->geocodio_api_key);
        $this->assertFalse(GeocodioGeocoder::fromDataSource()->configured());
    }

    public function test_remove_key_is_not_offered_when_no_key_is_stored(): void
    {
        Livewire::test(Geocodio::class)
            ->assertActionHidden(['configure', 'removeKey']);
    }

    public function test_the_tile_shows_only_the_logo_and_status(): void
    {
        DataSource::create(['geocodio_api_key' => 'original-key']);

        Livewire::test(Geocodio::class)
            ->assertSee('Address lookups enabled')
            ->assertDontSee('remove key')
            ->assertDontSeeHtml('wire:click="testConnection"');
    }

    public function test_remove_key_is_denied_without_the_integrations_capability(): void
    {
        DataSource::create(['geocodio_api_key' => 'original-key']);
        $this->actingAs($this->createUserWithout($this->team, 'admin', Capability::SystemIntegrations));

        Livewire::test(Geocodio::class)->assertForbidden();

        $this->assertSame('original-key', DataSource::sole()->geocodio_api_key);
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

    public function test_the_integrations_page_shows_the_tile(): void
    {
        $this->get(route('system.integrations'))
            ->assertOk()
            ->assertSee('system.integrations.geocodio', false);
    }
}
