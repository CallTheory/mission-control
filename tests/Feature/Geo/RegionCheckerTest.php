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
     * @return Geocoder&object{calls: list<array{string, string}>}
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

    // checkAny(): a client's regions -----------------------------------------------

    /** A second box, east of the factory one: lng -77.07 to -77.05. */
    private static function eastBox(): array
    {
        return ['type' => 'MultiPolygon', 'coordinates' => [[[
            [-77.0700, 38.8800], [-77.0500, 38.8800], [-77.0500, 38.8900], [-77.0700, 38.8900], [-77.0700, 38.8800],
        ]]]];
    }

    public function test_check_any_is_inside_when_any_region_contains_the_address(): void
    {
        $west = GeoRegion::factory()->create(['slug' => 'west']);
        $east = GeoRegion::factory()->create(['slug' => 'east', 'geometry' => self::eastBox()]);
        $checker = new RegionChecker($this->geocoder(['x' => self::at(38.885, -77.06)]));

        $result = $checker->checkAny([$west, $east], 'x', '1234');

        $this->assertTrue($result->inside());
        $array = $result->toArray();
        $this->assertSame('1234', $array['client']);
        $this->assertSame(['east'], $array['regions']);
        $this->assertSame('east', $array['region']);
        $this->assertSame('rooftop', $array['precision']);
    }

    public function test_check_any_outside_every_region_names_the_nearest(): void
    {
        $west = GeoRegion::factory()->create(['slug' => 'west']);
        $east = GeoRegion::factory()->create(['slug' => 'east', 'geometry' => self::eastBox()]);
        // Just east of the east box.
        $checker = new RegionChecker($this->geocoder(['x' => self::at(38.885, -77.045)]));

        $result = $checker->checkAny([$west, $east], 'x', '1234');

        $this->assertFalse($result->inside());
        $this->assertSame([], $result->toArray()['regions']);
        $this->assertSame('east', $result->toArray()['region']);
        $this->assertEqualsWithDelta(433, $result->toArray()['distance_to_edge_m'], 3);
    }

    public function test_check_any_reports_the_region_it_is_deepest_in_when_regions_overlap(): void
    {
        $big = GeoRegion::factory()->create(['slug' => 'big', 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[[
            [-77.2, 38.8], [-77.0, 38.8], [-77.0, 39.0], [-77.2, 39.0], [-77.2, 38.8],
        ]]]]]);
        $small = GeoRegion::factory()->create(['slug' => 'small']);
        $checker = new RegionChecker($this->geocoder(['x' => self::at(38.885, -77.09)]));

        $array = $checker->checkAny([$small, $big], 'x', '1')->toArray();

        $this->assertSame(['small', 'big'], $array['regions']);
        $this->assertSame('big', $array['region']);
    }

    public function test_check_any_inside_one_region_beats_another_refusing_the_precision(): void
    {
        $strict = GeoRegion::factory()->create(['min_precision' => GeocodePrecision::Rooftop, 'geometry' => self::eastBox()]);
        $loose = GeoRegion::factory()->create(['min_precision' => GeocodePrecision::Address]);
        $checker = new RegionChecker($this->geocoder(['x' => self::at(38.885, -77.09, GeocodePrecision::Address)]));

        $this->assertTrue($checker->checkAny([$strict, $loose], 'x', '1')->inside());
    }

    public function test_check_any_will_not_say_outside_while_a_region_refused_the_precision(): void
    {
        // Outside the loose region; the strict one might contain it but cannot tell.
        $strict = GeoRegion::factory()->create(['min_precision' => GeocodePrecision::Rooftop, 'geometry' => self::eastBox()]);
        $loose = GeoRegion::factory()->create(['min_precision' => GeocodePrecision::Address]);
        $checker = new RegionChecker($this->geocoder(['x' => self::at(38.885, -77.06, GeocodePrecision::Address)]));

        $this->expectException(AddressTooImpreciseException::class);
        $checker->checkAny([$strict, $loose], 'x', '1');
    }

    public function test_check_any_looks_the_address_up_once_per_country(): void
    {
        $regions = [
            GeoRegion::factory()->create(),
            GeoRegion::factory()->create(['geometry' => self::eastBox()]),
            GeoRegion::factory()->create(['country' => 'CA']),
        ];
        $geocoder = $this->geocoder(['x' => self::at(38.95, -77.09)]);

        (new RegionChecker($geocoder))->checkAny($regions, 'x', '1');

        $this->assertSame([['x', 'US'], ['x', 'CA']], $geocoder->calls);
    }

    public function test_check_any_not_found_anywhere_is_not_found(): void
    {
        $checker = new RegionChecker($this->geocoder([]));

        $this->expectException(AddressNotFoundException::class);
        $checker->checkAny([GeoRegion::factory()->create(), GeoRegion::factory()->create()], 'nowhere', '1');
    }

    public function test_check_any_geocoder_failures_pass_through(): void
    {
        $checker = new RegionChecker($this->geocoder(['x' => new GeocoderUnavailableException('down')]));

        $this->expectException(GeocoderUnavailableException::class);
        $checker->checkAny([GeoRegion::factory()->create()], 'x', '1');
    }
}
