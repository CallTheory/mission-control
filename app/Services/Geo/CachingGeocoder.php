<?php

declare(strict_types=1);

namespace App\Services\Geo;

use App\Models\GeocodeCacheEntry;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Remembers successful lookups so a repeated address costs no Geocodio lookup and
 * no network wait.
 *
 * Only successes are stored. A failed lookup is not billed by Geocodio, and caching
 * "unavailable" would keep answering 503 after the outage ended.
 */
class CachingGeocoder implements Geocoder
{
    public const TTL_DAYS = 90;

    public function __construct(private readonly Geocoder $inner) {}

    public function name(): string
    {
        return $this->inner->name();
    }

    public function geocode(string $address, string $country = 'US'): GeocodeResult
    {
        $country = strtoupper($country);
        $hash = self::hash($this->inner->name(), $country, $address);

        $entry = GeocodeCacheEntry::query()
            ->where('query_hash', $hash)
            ->where('expires_at', '>', now())
            ->first();

        if ($entry !== null) {
            return new GeocodeResult(
                latitude: (float) $entry->latitude,
                longitude: (float) $entry->longitude,
                precision: $entry->precision,
                accuracyType: $entry->accuracy_type,
                accuracy: $entry->accuracy === null ? null : (float) $entry->accuracy,
                formattedAddress: $entry->formatted_address,
                cached: true,
            );
        }

        $result = $this->inner->geocode($address, $country);

        try {
            GeocodeCacheEntry::query()->updateOrCreate(
                ['query_hash' => $hash],
                [
                    'provider' => $this->inner->name(),
                    'country' => $country,
                    'latitude' => $result->latitude,
                    'longitude' => $result->longitude,
                    'formatted_address' => $result->formattedAddress === null
                        ? null
                        : mb_substr($result->formattedAddress, 0, 512),
                    'precision' => $result->precision,
                    'accuracy_type' => $result->accuracyType,
                    'accuracy' => $result->accuracy,
                    'expires_at' => now()->addDays(self::TTL_DAYS),
                ],
            );
        } catch (UniqueConstraintViolationException) {
            // Two requests for the same new address raced; the other one stored it.
        }

        return $result;
    }

    /**
     * Case, spacing and spacing around commas do not change the address, so they
     * should not change the cache key either.
     */
    public static function normalize(string $address): string
    {
        $address = mb_strtolower(trim($address));
        $address = (string) preg_replace('/\s*,\s*/u', ', ', $address);
        $address = (string) preg_replace('/\s+/u', ' ', $address);

        return trim($address, " ,.\t\n\r");
    }

    public static function hash(string $provider, string $country, string $address): string
    {
        return hash('sha256', $provider."\n".strtoupper($country)."\n".self::normalize($address));
    }
}
