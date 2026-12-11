<?php

declare(strict_types=1);

namespace App\Services\Geo\Exceptions;

use App\Enums\GeocodePrecision;
use App\Services\Geo\GeocodeResult;

/**
 * The address was found, but less precisely than the region requires (for
 * example only to the street, when the region asks for the house). A kind of
 * "not found", because a script should handle it the same way: ask the caller.
 */
class AddressTooImpreciseException extends AddressNotFoundException
{
    public function __construct(
        public readonly GeocodeResult $result,
        public readonly GeocodePrecision $required,
    ) {
        parent::__construct(sprintf(
            'The address was only located to %s precision; this region requires %s.',
            $result->precision->value,
            $required->value,
        ));
    }
}
