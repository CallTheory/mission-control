<?php

declare(strict_types=1);

namespace App\Services\Geo\Exceptions;

/**
 * The address could not be located, or only to a city, postal code, county or
 * state. The address is the problem; trying again with the same input will not help.
 */
class AddressNotFoundException extends GeocodingException {}
