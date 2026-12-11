<?php

declare(strict_types=1);

namespace App\Services\Geo;

use App\Enums\GeocodePrecision;

final readonly class GeocodeResult
{
    public function __construct(
        public float $latitude,
        public float $longitude,
        public GeocodePrecision $precision,
        public string $accuracyType,
        public ?float $accuracy,
        public ?string $formattedAddress,
        public bool $cached = false,
    ) {}

    public function asCached(): self
    {
        return new self(
            $this->latitude,
            $this->longitude,
            $this->precision,
            $this->accuracyType,
            $this->accuracy,
            $this->formattedAddress,
            cached: true,
        );
    }
}
