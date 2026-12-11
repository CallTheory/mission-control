<?php

declare(strict_types=1);

namespace App\Livewire\System\Integrations;

use App\Enums\Capability;
use App\Livewire\Concerns\AuthorizesSystemComponent;
use App\Livewire\Concerns\ConfiguresDataSource;
use App\Models\DataSource;
use App\Services\Geo\Exceptions\GeocodingException;
use App\Services\Geo\GeocodioGeocoder;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Database\Eloquent\Model;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The customer's own Geocodio key, which turns addresses into coordinates for map
 * regions. Geocodio covers the US and Canada, allows 2,500 free lookups a day, and
 * permits storing its results (which the lookup cache relies on).
 */
class Geocodio extends Component implements HasActions, HasSchemas
{
    use AuthorizesSystemComponent;
    use ConfiguresDataSource;
    use InteractsWithActions;
    use InteractsWithSchemas;

    /**
     * A fixed, well-known address, so a failed test points at the key and not at
     * the address typed in.
     */
    public const TEST_ADDRESS = '1600 Pennsylvania Ave NW, Washington, DC 20500';

    #[Locked]
    public ?string $testResult = null;

    #[Locked]
    public ?string $testError = null;

    protected function requiredCapability(): Capability
    {
        return Capability::SystemIntegrations;
    }

    protected function settingsFields(): array
    {
        return ['geocodio_api_key', 'geocodio_enabled'];
    }

    protected function preservedFields(): array
    {
        return ['geocodio_api_key'];
    }

    protected function settingsHeading(): string
    {
        return 'Geocodio Configuration';
    }

    protected function settingsDescription(): string
    {
        return 'Your Geocodio API key, used to look up addresses for map regions. Create one at '
            .'dash.geocod.io; the first 2,500 lookups each day are free. Leave the key blank to '
            .'keep the value already stored.';
    }

    protected function settingsSchema(): array
    {
        $hasKey = DataSource::firstOrNew()->geocodio_api_key !== null;

        return [
            TextInput::make('geocodio_api_key')
                ->label('API Key')
                ->password()
                ->revealable()
                ->maxLength(255)
                ->helperText($hasKey ? 'A key is stored. Leave blank to keep it.' : 'No key stored yet.'),

            Toggle::make('geocodio_enabled')
                ->label('Address lookups')
                ->helperText('When off, the key stays stored but no addresses are sent to Geocodio.'),
        ];
    }

    /**
     * Turns lookups on the first time a key is saved, so a fresh setup is not
     * silently left switched off (every region check would get a 503). Saving
     * again with a key already stored leaves the toggle as set.
     */
    protected function persistSettings(array $data): Model
    {
        $wasConfigured = DataSource::firstOrNew()->geocodio_api_key !== null;

        $datasource = $this->persistDataSourceSettings($data);

        if (! $wasConfigured && filled($data['geocodio_api_key'] ?? null)) {
            $datasource->forceFill(['geocodio_enabled' => true])->save();
        }

        return $datasource;
    }

    public function isConfigured(): bool
    {
        return GeocodioGeocoder::fromDataSource()->configured();
    }

    public function isEnabled(): bool
    {
        return (bool) DataSource::first()?->geocodio_enabled;
    }

    /**
     * Looks up a known address with the stored key, bypassing the cache, so a bad
     * key or a used-up daily limit shows here rather than as a 503 in a script.
     * Works while lookups are switched off, so a key can be checked before going live.
     */
    public function testConnection(): void
    {
        $this->authorize($this->requiredCapability()->value);

        $this->testResult = null;
        $this->testError = null;

        $geocoder = new GeocodioGeocoder(DataSource::first()?->geocodio_api_key, enabled: true);

        try {
            $result = $geocoder->geocode(self::TEST_ADDRESS);

            $this->testResult = 'Geocodio answered: '.($result->formattedAddress ?? self::TEST_ADDRESS)
                .' ('.$result->precision->label().').';
        } catch (GeocodingException $e) {
            $this->testError = $e->getMessage();
        }
    }

    public function render(): View
    {
        return view('livewire.system.integrations.geocodio');
    }
}
