<?php

declare(strict_types=1);

namespace App\Livewire\System\Integrations;

use App\Enums\Capability;
use App\Livewire\Concerns\AuthorizesSystemComponent;
use App\Livewire\Concerns\ConfiguresDataSource;
use App\Models\DataSource;
use App\Services\Geo\Exceptions\GeocodingException;
use App\Services\Geo\GeocodioGeocoder;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The customer's own Geocodio key, which turns addresses into coordinates for map
 * regions. A stored key means lookups are on; removing it turns them off (the Map
 * Regions feature flag is the switch for the whole feature). Geocodio covers the US and Canada, allows 2,500 free lookups a day, and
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
        return ['geocodio_api_key'];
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
            .'keep the value already stored, or use "remove key" on the tile to stop lookups.';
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
        ];
    }

    public function isConfigured(): bool
    {
        return GeocodioGeocoder::fromDataSource()->configured();
    }

    /**
     * Looks up a known address with the stored key, bypassing the cache, so a bad
     * key or a used-up daily limit shows here rather than as a 503 in a script.
     */
    public function testConnection(): void
    {
        $this->authorize($this->requiredCapability()->value);

        $this->testResult = null;
        $this->testError = null;

        $geocoder = new GeocodioGeocoder(DataSource::first()?->geocodio_api_key);

        try {
            $result = $geocoder->geocode(self::TEST_ADDRESS);

            $this->testResult = 'Geocodio answered: '.($result->formattedAddress ?? self::TEST_ADDRESS)
                .' ('.$result->precision->label().').';
        } catch (GeocodingException $e) {
            $this->testError = $e->getMessage();
        }
    }

    /**
     * Clears the stored key, which stops every lookup: region checks get a 503 until
     * a key is added again. Addresses already in the lookup cache keep answering,
     * since they send nothing to Geocodio.
     */
    public function removeKeyAction(): Action
    {
        return Action::make('removeKey')
            ->label('Remove key')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Remove the Geocodio key?')
            ->modalDescription('No more addresses will be sent to Geocodio. Region checks get a 503 '
                .'(addresses looked up in the last 90 days still answer from the cache) until a key is added again.')
            ->modalSubmitActionLabel('Remove')
            ->action(function (): void {
                $this->authorize($this->requiredCapability()->value);

                DataSource::first()?->forceFill(['geocodio_api_key' => null])->save();

                $this->testResult = null;
                $this->testError = null;

                Notification::make()->title('Geocodio key removed')->success()->send();
            });
    }

    public function render(): View
    {
        return view('livewire.system.integrations.geocodio');
    }
}
