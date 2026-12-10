<?php

declare(strict_types=1);

namespace App\Services\Geo;

use App\Models\GeoRegion;
use App\Services\Geo\Exceptions\AddressNotFoundException;
use App\Services\Geo\Exceptions\AddressTooImpreciseException;
use App\Services\Geo\Exceptions\GeocoderUnavailableException;
use App\Services\Geo\Exceptions\InvalidGeometryException;

/**
 * "Is this address inside this region?" The one path both the API and the
 * management page's test box go through, so they can never disagree.
 */
class RegionChecker
{
    public function __construct(private readonly Geocoder $geocoder) {}

    /**
     * @throws AddressNotFoundException Not found, or (AddressTooImpreciseException) found too loosely.
     * @throws GeocoderUnavailableException
     * @throws InvalidGeometryException The stored boundary is unusable (edited outside the app).
     */
    public function check(GeoRegion $region, string $address): RegionCheckResult
    {
        $location = $this->geocoder->geocode($address, $region->country);

        if (! $location->precision->meets($region->min_precision)) {
            throw new AddressTooImpreciseException($location, $region->min_precision);
        }

        $boundary = $region->boundary();

        return new RegionCheckResult(
            region: $region,
            location: $location,
            inside: $boundary->contains($location->latitude, $location->longitude),
            distanceToEdgeMeters: $boundary->distanceToEdgeMeters($location->latitude, $location->longitude),
        );
    }
}
