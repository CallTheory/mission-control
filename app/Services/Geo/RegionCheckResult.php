<?php

declare(strict_types=1);

namespace App\Services\Geo;

use App\Models\GeoRegion;

final readonly class RegionCheckResult
{
    public function __construct(
        public GeoRegion $region,
        public GeocodeResult $location,
        public bool $inside,
        public float $distanceToEdgeMeters,
    ) {}

    /**
     * The JSON body the API returns on a 200.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'inside' => $this->inside,
            'region' => $this->region->slug,
            'matched_address' => $this->location->formattedAddress,
            'latitude' => $this->location->latitude,
            'longitude' => $this->location->longitude,
            'precision' => $this->location->precision->value,
            'distance_to_edge_m' => round($this->distanceToEdgeMeters, 1),
        ];
    }
}
