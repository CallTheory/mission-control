<?php

declare(strict_types=1);

namespace App\Livewire\System\Regions;

use App\Enums\Capability;
use App\Enums\GeocodePrecision;
use App\Livewire\Concerns\AuthorizesRegionsSection;
use App\Models\GeoRegion;
use App\Services\Geo\AddressCornerGeocoder;
use App\Services\Geo\Exceptions\AddressNotFoundException;
use App\Services\Geo\Exceptions\GeocoderUnavailableException;
use App\Services\Geo\Exceptions\InvalidGeometryException;
use App\Services\Geo\RegionChecker;
use App\Services\Geo\RegionGeometry;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Create or edit one region: its details, and its boundary drawn on the map or
 * built from a list of corner addresses.
 *
 * The map (resources/js/region-map.js) writes the drawn boundary into $geometry
 * as a GeoJSON MultiPolygon string; it is validated by RegionGeometry only on
 * save and test, so a half-drawn shape never blocks editing.
 */
class RegionEditor extends Component
{
    use AuthorizesRegionsSection;

    /** Upper bound on corner addresses: each one is a Geocodio lookup. */
    public const MAX_CORNER_ADDRESSES = 50;

    #[Locked]
    public ?int $regionId = null;

    public string $name = '';

    public string $slug = '';

    /** Once someone types a slug, stop deriving it from the name. */
    public bool $slugEdited = false;

    public string $description = '';

    /** Comma or space separated IS client numbers. */
    public string $clientNumbers = '';

    public string $country = 'US';

    public string $minPrecision = 'address';

    public bool $isActive = true;

    /** 'draw' or 'addresses'. */
    public string $mode = 'draw';

    /** GeoJSON MultiPolygon, or '' when nothing is drawn. Written by the map. */
    public string $geometry = '';

    /** One corner address per line, in order around the edge. */
    public string $addresses = '';

    /**
     * Results of the last corner lookup, for the per-address list.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $corners = [];

    public string $testAddress = '';

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $testResult = null;

    #[Locked]
    public ?string $testError = null;

    protected function regionsCapability(): Capability
    {
        // The whole editor is for people who can change regions.
        return Capability::RegionsManage;
    }

    public function mount(?GeoRegion $region = null): void
    {
        if ($region === null || ! $region->exists) {
            return;
        }

        $this->regionId = $region->id;
        $this->name = $region->name;
        $this->slug = $region->slug;
        $this->slugEdited = true;
        $this->description = (string) $region->description;
        $this->clientNumbers = implode(', ', $region->client_numbers ?? []);
        $this->country = $region->country;
        $this->minPrecision = $region->min_precision->value;
        $this->isActive = $region->is_active;
        $this->geometry = (string) json_encode($region->geometry);

        if (! empty($region->source_addresses)) {
            $this->mode = 'addresses';
            $this->addresses = implode("\n", array_column($region->source_addresses, 'address'));
            $this->corners = array_map(fn (array $corner): array => ['ok' => true, ...$corner], $region->source_addresses);
        }
    }

    public function updatedName(string $value): void
    {
        if (! $this->slugEdited) {
            $this->slug = Str::limit(Str::slug($value), 64, '');
        }
    }

    public function updatedSlug(): void
    {
        $this->slugEdited = true;
    }

    /**
     * Geocodes the corner addresses and, when every one is found, replaces the
     * boundary with the shape they outline.
     */
    public function lookUpAddresses(AddressCornerGeocoder $geocoder): void
    {
        $this->authorizeRegionsManage();
        $this->resetErrorBag('addresses');

        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/', $this->addresses) ?: []),
            fn (string $line): bool => $line !== '',
        ));

        if (count($lines) < 3) {
            $this->addError('addresses', 'List at least 3 addresses, one per line, in order around the edge.');

            return;
        }

        if (count($lines) > self::MAX_CORNER_ADDRESSES) {
            $this->addError('addresses', 'List at most '.self::MAX_CORNER_ADDRESSES.' addresses. For a detailed boundary, draw it on the map.');

            return;
        }

        $this->validateOnly('country');

        $this->corners = $geocoder->geocode($lines, $this->country);
        $failed = array_filter($this->corners, fn (array $corner): bool => ! $corner['ok']);

        if ($failed !== []) {
            $this->addError('addresses', count($failed).' of '.count($this->corners).' addresses could not be found. Fix them and look up again.');

            return;
        }

        try {
            $boundary = RegionGeometry::fromPoints(array_map(
                fn (array $corner): array => ['lat' => $corner['lat'], 'lng' => $corner['lng']],
                $this->corners,
            ));
        } catch (InvalidGeometryException $e) {
            $this->addError('addresses', $e->getMessage());

            return;
        }

        $this->geometry = (string) json_encode($boundary->toGeoJson());
        $this->dispatch('region-geometry-replaced', geometry: $this->geometry, corners: $this->corners);
    }

    /**
     * Runs an address against the boundary as it is on screen now, saved or not,
     * through the same checker the API uses.
     */
    public function runTest(RegionChecker $checker): void
    {
        $this->authorizeRegionsManage();
        $this->testResult = null;
        $this->testError = null;

        $address = trim($this->testAddress);

        if ($address === '') {
            $this->testError = 'Enter an address to test.';

            return;
        }

        try {
            $boundary = $this->validatedBoundary();
        } catch (InvalidGeometryException $e) {
            $this->testError = $e->getMessage();

            return;
        }

        // Unsaved: the checker only needs the boundary, country and minimum.
        $region = new GeoRegion([
            'slug' => $this->slug ?: 'unsaved',
            'country' => $this->country,
            'geometry' => $boundary->toGeoJson(),
            'min_precision' => GeocodePrecision::tryFrom($this->minPrecision) ?? GeocodePrecision::Address,
        ]);

        try {
            $result = $checker->check($region, $address);
        } catch (AddressNotFoundException $e) {
            $this->testError = 'A script would get 422: '.$e->getMessage();

            return;
        } catch (GeocoderUnavailableException $e) {
            $this->testError = 'A script would get 503: '.$e->getMessage();

            return;
        }

        $this->testResult = [
            'inside' => $result->inside,
            'address' => $result->location->formattedAddress ?? $address,
            'precision' => $result->location->precision->value,
            'distance' => (int) round($result->distanceToEdgeMeters),
        ];

        $this->dispatch(
            'region-test-pin',
            lat: $result->location->latitude,
            lng: $result->location->longitude,
            inside: $result->inside,
            label: ($result->inside ? 'Inside: ' : 'Outside: ').$this->testResult['address'],
        );
    }

    public function save(): mixed
    {
        $this->authorizeRegionsManage();

        $this->validate();

        try {
            $boundary = $this->validatedBoundary();
        } catch (InvalidGeometryException $e) {
            $this->addError('geometry', $e->getMessage());

            return null;
        }

        $sourceAddresses = $this->mode === 'addresses' && $this->corners !== []
            ? array_map(fn (array $corner): array => [
                'address' => $corner['address'],
                'lat' => $corner['lat'],
                'lng' => $corner['lng'],
                'formatted_address' => $corner['formatted_address'] ?? null,
                'precision' => $corner['precision'] ?? null,
            ], array_values(array_filter($this->corners, fn (array $corner): bool => (bool) $corner['ok'])))
            : null;

        $attributes = [
            'name' => trim($this->name),
            'slug' => $this->slug,
            'description' => trim($this->description) ?: null,
            'client_numbers' => $this->parsedClientNumbers() ?: null,
            'country' => $this->country,
            'geometry' => $boundary->toGeoJson(),
            'source_addresses' => $sourceAddresses,
            'min_precision' => GeocodePrecision::from($this->minPrecision),
            'is_active' => $this->isActive,
            'updated_by' => auth()->id(),
        ];

        if ($this->regionId === null) {
            $region = GeoRegion::create([...$attributes, 'created_by' => auth()->id()]);
        } else {
            $region = GeoRegion::query()->findOrFail($this->regionId);
            $region->update($attributes);
        }

        Notification::make()->title('Region "'.$region->name.'" saved.')->success()->send();

        return $this->redirectRoute('system.regions');
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => [
                'required', 'string', 'max:64', 'regex:'.GeoRegion::SLUG_PATTERN,
                Rule::unique('geo_regions', 'slug')->ignore($this->regionId),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'clientNumbers' => ['nullable', 'string', 'max:2000', 'regex:/^[0-9,\s]*$/'],
            'country' => ['required', Rule::in(array_keys(GeoRegion::COUNTRIES))],
            'minPrecision' => ['required', Rule::enum(GeocodePrecision::class)],
            'isActive' => ['boolean'],
            'geometry' => ['required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'slug.regex' => 'Use lowercase letters, numbers and single dashes, e.g. north-dispatch-zone.',
            'slug.unique' => 'Another region already uses this script name.',
            'clientNumbers.regex' => 'Client numbers are digits, separated by commas or spaces.',
            'geometry.required' => 'Draw the region on the map, or look up its corner addresses.',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'slug' => 'script name',
            'clientNumbers' => 'client numbers',
            'minPrecision' => 'minimum match',
        ];
    }

    /**
     * @throws InvalidGeometryException
     */
    private function validatedBoundary(): RegionGeometry
    {
        if (trim($this->geometry) === '') {
            throw new InvalidGeometryException('Draw the region on the map, or look up its corner addresses.');
        }

        $decoded = json_decode($this->geometry, true);

        if (! is_array($decoded)) {
            throw new InvalidGeometryException('The boundary could not be read. Redraw it on the map.');
        }

        return RegionGeometry::fromGeoJson($decoded);
    }

    /**
     * @return list<string>
     */
    private function parsedClientNumbers(): array
    {
        $numbers = preg_split('/[\s,]+/', $this->clientNumbers, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique($numbers));
    }

    public function render(): View
    {
        return view('livewire.system.regions.region-editor', [
            'precisions' => GeocodePrecision::cases(),
            'countries' => GeoRegion::COUNTRIES,
            'tiles' => [
                'url' => config('geo.tiles.url'),
                'attribution' => config('geo.tiles.attribution'),
                'maxZoom' => (int) config('geo.tiles.max_zoom'),
            ],
        ]);
    }
}
