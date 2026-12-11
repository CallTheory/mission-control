<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How exactly a geocoded point locates the address it came from, best first.
 *
 * Only these three count as finding the address at all. A result that lands on a
 * city, postal code, county or state centroid is treated as "not found": a point
 * in the middle of a town says nothing about which side of a region boundary the
 * caller is on.
 */
enum GeocodePrecision: string
{
    /** The building itself. */
    case Rooftop = 'rooftop';

    /** Estimated along the street from the house number; usually within tens of meters. */
    case Address = 'address';

    /** The street or an intersection, not the house. */
    case Street = 'street';

    public function label(): string
    {
        return match ($this) {
            self::Rooftop => 'Rooftop (exact building)',
            self::Address => 'Address (estimated from the house number)',
            self::Street => 'Street (street or intersection only)',
        };
    }

    /**
     * Higher is more precise.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Rooftop => 3,
            self::Address => 2,
            self::Street => 1,
        };
    }

    public function meets(self $minimum): bool
    {
        return $this->rank() >= $minimum->rank();
    }
}
