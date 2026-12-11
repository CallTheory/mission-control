<?php

declare(strict_types=1);

namespace Tests\Feature\Geo;

use App\Enums\GeocodePrecision;
use App\Models\GeoRegion;
use App\Services\Geo\AddressCornerGeocoder;
use App\Services\Geo\Exceptions\AddressNotFoundException;
use App\Services\Geo\Exceptions\AddressTooImpreciseException;
use App\Services\Geo\Exceptions\GeocoderUnavailableException;
use App\Services\Geo\Geocoder;
use App\Services\Geo\GeocodeResult;
use App\Services\Geo\RegionChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegionCheckerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A geocoder answering from a fixed table; anything not listed is not found.
     *
     * @param  array<string, GeocodeResult|\Throwable>  $answers
     */
    private function geocoder(array $answers): Geocoder
    {
        return new class($answers) implements Geocoder
        {
            /** @var list<array{string, string}> */
            public array $calls = [];

            public function __construct(private array $answers) {}

            public function geocode(string $address, string $country = 'US'): GeocodeResult
            {
                $this->calls[] = [$address, $country];
                $answer = $this->answers[$address] ?? new AddressNotFoundException('not found');

                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            }

            public function name(): string
            {
                return 'fake';
            }
        };
    }

    private static function at(float $lat, float $lng, GeocodePrecision $precision = GeocodePrecision::Rooftop): GeocodeResult
    {
        return new GeocodeResult($lat, $lng, $precision, $precision->value, 1.0, 'Matched '.$lat.','.$lng);
    }

    public function test_an_address_inside_the_region(): void
    {
        $region = GeoRegion::factory()->create(['slug' => 'arlington-box']);
        $checker = new RegionChecker($this->geocoder(['inside st' => self::at(38.885, -77.09)]));

        $result = $checker->check($region, 'inside st');

        $this->assertTrue($result->inside);
        $this->assertEqualsWithDelta(556, $result->distanceToEdgeMeters, 2);
        $this->assertSame([
            'inside' => true,
            'region' => 'arlington-box',
            'matched_address' => 'Matched 38.885,-77.09',
            'latitude' => 38.885,
            'longitude' => -77.09,
            'precision' => 'rooftop',
            'distance_to_edge_m' => round($result->distanceToEdgeMeters, 1),
        ], $result->toArray());
    }

    public function test_an_address_outside_the_region(): void
    {
        $region = GeoRegion::factory()->create();
        $checker = new RegionChecker($this->geocoder(['outside st' => self::at(38.95, -77.09)]));

        $this->assertFalse($checker->check($region, 'outside st')->inside);
    }

    public function test_the_region_country_is_used_for_the_lookup(): void
    {
        $region = GeoRegion::factory()->create(['country' => 'CA']);
        $geocoder = $this->geocoder(['somewhere' => self::at(38.885, -77.09)]);

        (new RegionChecker($geocoder))->check($region, 'somewhere');

        $this->assertSame([['somewhere', 'CA']], $geocoder->calls);
    }

    public function test_a_match_below_the_region_minimum_is_too_imprecise(): void
    {
        $region = GeoRegion::factory()->create(['min_precision' => GeocodePrecision::Address]);
        $checker = new RegionChecker($this->geocoder(['main st' => self::at(38.885, -77.09, GeocodePrecision::Street)]));

        try {
            $checker->check($region, 'main st');
            $this->fail('Expected AddressTooImpreciseException.');
        } catch (AddressTooImpreciseException $e) {
            // Handled by scripts exactly like "not found".
            $this->assertInstanceOf(AddressNotFoundException::class, $e);
            $this->assertSame(GeocodePrecision::Street, $e->result->precision);
            $this->assertStringContainsString('street precision', $e->getMessage());
        }
    }

    public function test_a_street_minimum_accepts_a_street_match(): void
    {
        $region = GeoRegion::factory()->create(['min_precision' => GeocodePrecision::Street]);
        $checker = new RegionChecker($this->geocoder(['main st' => self::at(38.885, -77.09, GeocodePrecision::Street)]));

        $this->assertTrue($checker->check($region, 'main st')->inside);
    }

    public function test_a_rooftop_minimum_rejects_an_interpolated_match(): void
    {
        $region = GeoRegion::factory()->create(['min_precision' => GeocodePrecision::Rooftop]);
        $checker = new RegionChecker($this->geocoder(['main st' => self::at(38.885, -77.09, GeocodePrecision::Address)]));

        $this->expectException(AddressTooImpreciseException::class);
        $checker->check($region, 'main st');
    }

    public function test_geocoder_failures_pass_through(): void
    {
        $region = GeoRegion::factory()->create();
        $checker = new RegionChecker($this->geocoder(['x' => new GeocoderUnavailableException('down')]));

        $this->expectException(GeocoderUnavailableException::class);
        $checker->check($region, 'x');
    }

    public function test_corner_addresses_are_reported_one_by_one(): void
    {
        $corners = (new AddressCornerGeocoder($this->geocoder([
            'a' => self::at(38.88, -77.10),
            'c' => self::at(38.89, -77.08, GeocodePrecision::Address),
        ])))->geocode(['a', '  ', 'b', 'c'], 'US');

        $this->assertCount(3, $corners);   // the blank line is skipped
        $this->assertTrue($corners[0]['ok']);
        $this->assertSame(38.88, $corners[0]['lat']);
        $this->assertFalse($corners[1]['ok']);
        $this->assertSame('b', $corners[1]['address']);
        $this->assertSame('not found', $corners[1]['error']);
        $this->assertSame('address', $corners[2]['precision']);
    }

    public function test_deleting_a_region_frees_its_slug(): void
    {
        $old = GeoRegion::factory()->create(['slug' => 'north-zone']);
        $old->delete();

        $this->assertStringStartsWith('north-zone--deleted-', $old->fresh()->slug);

        $new = GeoRegion::factory()->create(['slug' => 'north-zone']);
        $this->assertSame('north-zone', $new->slug);
    }

    public function test_the_active_scope(): void
    {
        GeoRegion::factory()->create(['slug' => 'on']);
        GeoRegion::factory()->inactive()->create(['slug' => 'off']);

        $this->assertSame(['on'], GeoRegion::query()->active()->pluck('slug')->all());
    }
}
