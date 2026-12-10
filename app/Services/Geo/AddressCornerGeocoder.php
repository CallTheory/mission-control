<?php

declare(strict_types=1);

namespace App\Services\Geo;

use App\Services\Geo\Exceptions\GeocodingException;

/**
 * Looks up the addresses someone listed as a region's corners, one result per
 * address in the order given, so the page can flag exactly which ones failed
 * instead of refusing the whole list.
 */
class AddressCornerGeocoder
{
    public function __construct(private readonly Geocoder $geocoder) {}

    /**
     * @param  list<string>  $addresses
     * @return list<array{address: string, ok: bool, lat?: float, lng?: float, formatted_address?: string|null, precision?: string, error?: string}>
     */
    public function geocode(array $addresses, string $country): array
    {
        $corners = [];

        foreach ($addresses as $address) {
            $address = trim($address);

            if ($address === '') {
                continue;
            }

            try {
                $result = $this->geocoder->geocode($address, $country);

                $corners[] = [
                    'address' => $address,
                    'ok' => true,
                    'lat' => $result->latitude,
                    'lng' => $result->longitude,
                    'formatted_address' => $result->formattedAddress,
                    'precision' => $result->precision->value,
                ];
            } catch (GeocodingException $e) {
                $corners[] = ['address' => $address, 'ok' => false, 'error' => $e->getMessage()];
            }
        }

        return $corners;
    }
}
