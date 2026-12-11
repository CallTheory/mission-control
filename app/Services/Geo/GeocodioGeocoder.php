<?php

declare(strict_types=1);

namespace App\Services\Geo;

use App\Enums\GeocodePrecision;
use App\Models\DataSource;
use App\Services\Geo\Exceptions\AddressNotFoundException;
use App\Services\Geo\Exceptions\GeocoderUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Forward geocoding through Geocodio (https://www.geocod.io/docs/), using the
 * customer's own API key.
 *
 * Geocodio answers a lookup it could not match with a 200 and an empty result list
 * rather than an error, and answers one it could only place in a town, county or
 * state with a 200 whose accuracy_type says so. Both are "not found" here.
 */
class GeocodioGeocoder implements Geocoder
{
    public const BASE_URL = 'https://api.geocod.io/v2.2';

    /**
     * Seconds. An IS script is waiting on the answer with a caller on the line, so
     * a slow lookup fails fast and the script falls back rather than hanging.
     */
    private const TIMEOUT = 6;

    private const CONNECT_TIMEOUT = 3;

    /**
     * Geocodio accuracy_type values that locate the address itself, mapped to how
     * precisely. Anything not listed (place, county, state, or a type Geocodio adds
     * later) is treated as not found.
     */
    private const PRECISION = [
        'rooftop' => GeocodePrecision::Rooftop,
        'point' => GeocodePrecision::Rooftop,
        'range_interpolation' => GeocodePrecision::Address,
        'nearest_rooftop_match' => GeocodePrecision::Address,
        'street_center' => GeocodePrecision::Street,
        'intersection' => GeocodePrecision::Street,
    ];

    /**
     * Types Geocodio documents as "the address was NOT found".
     */
    private const NOT_FOUND_TYPES = ['place', 'county', 'state'];

    public function __construct(
        private readonly ?string $apiKey,
        private readonly bool $enabled = true,
    ) {}

    public static function fromDataSource(): self
    {
        $datasource = DataSource::first();

        return new self(
            $datasource?->geocodio_api_key,
            (bool) $datasource?->geocodio_enabled,
        );
    }

    public function name(): string
    {
        return 'geocodio';
    }

    public function configured(): bool
    {
        return filled($this->apiKey);
    }

    public function geocode(string $address, string $country = 'US'): GeocodeResult
    {
        if (! $this->configured()) {
            throw new GeocoderUnavailableException('No Geocodio API key is configured. Add one under System → Integrations → Geocodio.');
        }

        if (! $this->enabled) {
            throw new GeocoderUnavailableException('Geocodio lookups are switched off. Turn on Address lookups under System → Integrations → Geocodio.');
        }

        $address = trim($address);
        $country = strtoupper($country);

        if ($address === '') {
            throw new AddressNotFoundException('No address was given.');
        }

        // Geocodio needs the word "Canada" in a Canadian query, not only the
        // country parameter.
        if ($country === 'CA' && ! preg_match('/\bcanada\b/i', $address)) {
            $address .= ', Canada';
        }

        try {
            $response = Http::baseUrl(self::BASE_URL)
                ->withToken((string) $this->apiKey)
                ->acceptJson()
                ->timeout(self::TIMEOUT)
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->get('/geocode', [
                    'q' => $address,
                    'country' => $country,
                    'limit' => 1,
                ]);
        } catch (ConnectionException $e) {
            throw new GeocoderUnavailableException('Could not reach Geocodio: '.$e->getMessage(), previous: $e);
        }

        if ($response->status() === 422) {
            throw new AddressNotFoundException('Geocodio could not parse the address.');
        }

        if ($response->status() === 403) {
            throw new GeocoderUnavailableException(
                'Geocodio rejected the request: the API key is invalid or the daily lookup limit has been reached.'
            );
        }

        if ($response->status() === 429) {
            throw new GeocoderUnavailableException('Geocodio is rate limiting requests.');
        }

        if (! $response->successful()) {
            throw new GeocoderUnavailableException('Geocodio returned HTTP '.$response->status().'.');
        }

        // Results are ordered most accurate first, so the first is the answer.
        $result = $response->json('results.0');

        if (! is_array($result)) {
            throw new AddressNotFoundException('Geocodio found no match for the address.');
        }

        $type = (string) ($result['accuracy_type'] ?? '');
        $precision = self::PRECISION[$type] ?? null;

        if ($precision === null) {
            if (! in_array($type, self::NOT_FOUND_TYPES, true)) {
                Log::warning('Geocodio returned an unrecognised accuracy_type; treating it as not found.', [
                    'accuracy_type' => $type,
                ]);
            }

            throw new AddressNotFoundException('Geocodio could only locate the address to '.($type ?: 'an unknown level').'.');
        }

        $lat = $result['location']['lat'] ?? null;
        $lng = $result['location']['lng'] ?? null;

        if (! is_numeric($lat) || ! is_numeric($lng)) {
            throw new GeocoderUnavailableException('Geocodio returned a result without coordinates.');
        }

        return new GeocodeResult(
            latitude: (float) $lat,
            longitude: (float) $lng,
            precision: $precision,
            accuracyType: $type,
            accuracy: isset($result['accuracy']) && is_numeric($result['accuracy']) ? (float) $result['accuracy'] : null,
            formattedAddress: isset($result['formatted_address']) ? (string) $result['formatted_address'] : null,
        );
    }
}
