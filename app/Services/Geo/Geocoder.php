<?php

declare(strict_types=1);

namespace App\Services\Geo;

use App\Services\Geo\Exceptions\AddressNotFoundException;
use App\Services\Geo\Exceptions\GeocoderUnavailableException;

/**
 * Turns a free-form address into a point.
 *
 * The two failures are kept apart on purpose, because a script does different
 * things with them: an address that cannot be found means "ask the caller again",
 * while an unavailable geocoder means asking again will not help.
 */
interface Geocoder
{
    /**
     * @param  string  $country  ISO 3166-1 alpha-2: 'US' or 'CA'.
     *
     * @throws AddressNotFoundException The address could not be located to at least street level.
     * @throws GeocoderUnavailableException The geocoder is not configured, rejected the key, or did not answer.
     */
    public function geocode(string $address, string $country = 'US'): GeocodeResult;

    /**
     * Short identifier stored with cached results.
     */
    public function name(): string;
}
