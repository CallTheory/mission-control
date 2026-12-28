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
        return $this->evaluate($region, $this->geocoder->geocode($address, $region->country));
    }

    /**
     * "Is this address inside ANY of these regions?" — a client's service area made
     * of several regions. The address is looked up once per country, not once per
     * region.
     *
     * Inside one region is enough for a yes, even if another region refused the
     * match as too imprecise. A no needs every region to have accepted the match:
     * otherwise the address might be inside the region that refused it, so the
     * refusal is thrown and the caller asks the customer to confirm the address.
     *
     * @param  iterable<GeoRegion>  $regions  At least one.
     *
     * @throws AddressNotFoundException
     * @throws GeocoderUnavailableException
     * @throws InvalidGeometryException
     */
    public function checkAny(iterable $regions, string $address, string $clientNumber): ClientRegionCheckResult
    {
        /** @var array<string, GeocodeResult|AddressNotFoundException> $locations */
        $locations = [];
        $results = [];
        $refusal = null;

        foreach ($regions as $region) {
            try {
                $location = $locations[$region->country] ??= $this->geocodeOrRefusal($address, $region->country);

                if ($location instanceof AddressNotFoundException) {
                    throw $location;
                }

                $results[] = $this->evaluate($region, $location);
            } catch (AddressNotFoundException $e) {
                $refusal ??= $e;
            }
        }

        $result = $results === [] ? null : new ClientRegionCheckResult($clientNumber, $results);

        if ($result !== null && ($result->inside() || $refusal === null)) {
            return $result;
        }

        throw $refusal ?? new \InvalidArgumentException('checkAny() needs at least one region.');
    }

    /**
     * A not-found is kept, not thrown, so other countries still get looked up.
     *
     * @throws GeocoderUnavailableException
     */
    private function geocodeOrRefusal(string $address, string $country): GeocodeResult|AddressNotFoundException
    {
        try {
            return $this->geocoder->geocode($address, $country);
        } catch (AddressNotFoundException $e) {
            return $e;
        }
    }

    /**
     * @throws AddressTooImpreciseException
     * @throws InvalidGeometryException
     */
    private function evaluate(GeoRegion $region, GeocodeResult $location): RegionCheckResult
    {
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
