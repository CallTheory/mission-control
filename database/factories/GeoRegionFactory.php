<?php

namespace Database\Factories;

use App\Enums\GeocodePrecision;
use App\Models\GeoRegion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<GeoRegion>
 */
class GeoRegionFactory extends Factory
{
    protected $model = GeoRegion::class;

    /**
     * A box over downtown Arlington, VA: roughly 1.7 km east-west by 1.1 km
     * north-south.
     */
    public const BOX = [
        [-77.1000, 38.8800],
        [-77.0800, 38.8800],
        [-77.0800, 38.8900],
        [-77.1000, 38.8900],
        [-77.1000, 38.8800],
    ];

    public function definition(): array
    {
        $name = Str::title($this->faker->unique()->words(2, true)).' Zone';

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => null,
            'client_numbers' => null,
            'country' => 'US',
            'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[self::BOX]]],
            'source_addresses' => null,
            'min_precision' => GeocodePrecision::Address,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
