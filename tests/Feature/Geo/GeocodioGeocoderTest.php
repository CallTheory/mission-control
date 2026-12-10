<?php

declare(strict_types=1);

namespace Tests\Feature\Geo;

use App\Enums\GeocodePrecision;
use App\Models\DataSource;
use App\Services\Geo\Exceptions\AddressNotFoundException;
use App\Services\Geo\Exceptions\GeocoderUnavailableException;
use App\Services\Geo\GeocodioGeocoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GeocodioGeocoderTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.geocod.io/v2.2/geocode*';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function geocodioBody(array $overrides = []): array
    {
        return ['results' => [array_merge([
            'formatted_address' => '1109 N Highland St, Arlington, VA 22201',
            'location' => ['lat' => 38.886665, 'lng' => -77.094733],
            'accuracy' => 1,
            'accuracy_type' => 'rooftop',
        ], $overrides)]];
    }

    private function geocoder(): GeocodioGeocoder
    {
        return new GeocodioGeocoder('test-key');
    }

    public function test_a_rooftop_match_is_returned(): void
    {
        Http::fake([self::URL => Http::response(self::geocodioBody())]);

        $result = $this->geocoder()->geocode('1109 N Highland St, Arlington VA');

        $this->assertSame(38.886665, $result->latitude);
        $this->assertSame(-77.094733, $result->longitude);
        $this->assertSame(GeocodePrecision::Rooftop, $result->precision);
        $this->assertSame('rooftop', $result->accuracyType);
        $this->assertSame(1.0, $result->accuracy);
        $this->assertSame('1109 N Highland St, Arlington, VA 22201', $result->formattedAddress);
        $this->assertFalse($result->cached);
    }

    public function test_the_key_is_sent_as_a_bearer_token_not_in_the_url(): void
    {
        Http::fake([self::URL => Http::response(self::geocodioBody())]);

        $this->geocoder()->geocode('1109 N Highland St, Arlington VA');

        Http::assertSent(function (Request $request): bool {
            return $request->hasHeader('Authorization', 'Bearer test-key')
                && ! str_contains($request->url(), 'test-key')
                && $request['q'] === '1109 N Highland St, Arlington VA'
                && $request['country'] === 'US'
                && (int) $request['limit'] === 1;
        });
    }

    public function test_canadian_lookups_name_canada_in_the_query(): void
    {
        Http::fake([self::URL => Http::response(self::geocodioBody())]);

        $this->geocoder()->geocode('301 Front St W, Toronto, ON', 'ca');

        Http::assertSent(fn (Request $request): bool => $request['country'] === 'CA'
            && $request['q'] === '301 Front St W, Toronto, ON, Canada');
    }

    public function test_canada_is_not_appended_twice(): void
    {
        Http::fake([self::URL => Http::response(self::geocodioBody())]);

        $this->geocoder()->geocode('301 Front St W, Toronto, ON, Canada', 'CA');

        Http::assertSent(fn (Request $request): bool => $request['q'] === '301 Front St W, Toronto, ON, Canada');
    }

    /**
     * @return array<string, array{string, GeocodePrecision}>
     */
    public static function acceptedTypes(): array
    {
        return [
            'rooftop' => ['rooftop', GeocodePrecision::Rooftop],
            'point' => ['point', GeocodePrecision::Rooftop],
            'range interpolation' => ['range_interpolation', GeocodePrecision::Address],
            'nearest rooftop' => ['nearest_rooftop_match', GeocodePrecision::Address],
            'street center' => ['street_center', GeocodePrecision::Street],
            'intersection' => ['intersection', GeocodePrecision::Street],
        ];
    }

    #[DataProvider('acceptedTypes')]
    public function test_accuracy_types_map_to_precision(string $type, GeocodePrecision $expected): void
    {
        Http::fake([self::URL => Http::response(self::geocodioBody(['accuracy_type' => $type]))]);

        $this->assertSame($expected, $this->geocoder()->geocode('somewhere')->precision);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notFoundTypes(): array
    {
        return [
            'place' => ['place'],
            'county' => ['county'],
            'state' => ['state'],
            'unknown future type' => ['something_new'],
        ];
    }

    #[DataProvider('notFoundTypes')]
    public function test_centroid_and_unknown_matches_are_not_found(string $type): void
    {
        Http::fake([self::URL => Http::response(self::geocodioBody(['accuracy_type' => $type]))]);

        $this->expectException(AddressNotFoundException::class);
        $this->geocoder()->geocode('Springfield');
    }

    public function test_an_empty_result_list_is_not_found(): void
    {
        // Geocodio answers a lookup it could not match with a 200, not an error.
        Http::fake([self::URL => Http::response(['results' => []])]);

        $this->expectException(AddressNotFoundException::class);
        $this->geocoder()->geocode('nowhere at all');
    }

    public function test_an_unparseable_address_is_not_found(): void
    {
        Http::fake([self::URL => Http::response(['error' => 'Could not parse'], 422)]);

        $this->expectException(AddressNotFoundException::class);
        $this->geocoder()->geocode('123 Main St');
    }

    public function test_a_blank_address_is_not_found_without_calling_geocodio(): void
    {
        Http::fake();

        try {
            $this->geocoder()->geocode('   ');
            $this->fail('Expected AddressNotFoundException.');
        } catch (AddressNotFoundException) {
            Http::assertNothingSent();
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function unavailableStatuses(): array
    {
        return [
            'bad key or daily limit' => [403],
            'rate limited' => [429],
            'server error' => [500],
            'bad gateway' => [502],
        ];
    }

    #[DataProvider('unavailableStatuses')]
    public function test_service_failures_are_unavailable(int $status): void
    {
        Http::fake([self::URL => Http::response(['error' => 'nope'], $status)]);

        $this->expectException(GeocoderUnavailableException::class);
        $this->geocoder()->geocode('1109 N Highland St, Arlington VA');
    }

    public function test_a_connection_failure_is_unavailable(): void
    {
        Http::fake([self::URL => fn () => throw new ConnectionException('timed out')]);

        $this->expectException(GeocoderUnavailableException::class);
        $this->geocoder()->geocode('1109 N Highland St, Arlington VA');
    }

    public function test_a_result_without_coordinates_is_unavailable(): void
    {
        Http::fake([self::URL => Http::response(self::geocodioBody(['location' => []]))]);

        $this->expectException(GeocoderUnavailableException::class);
        $this->geocoder()->geocode('1109 N Highland St, Arlington VA');
    }

    public function test_no_key_is_unavailable_without_calling_geocodio(): void
    {
        Http::fake();

        try {
            (new GeocodioGeocoder(null))->geocode('1109 N Highland St, Arlington VA');
            $this->fail('Expected GeocoderUnavailableException.');
        } catch (GeocoderUnavailableException) {
            Http::assertNothingSent();
        }
    }

    public function test_switched_off_is_unavailable_without_calling_geocodio(): void
    {
        Http::fake();

        try {
            (new GeocodioGeocoder('test-key', enabled: false))->geocode('1109 N Highland St, Arlington VA');
            $this->fail('Expected GeocoderUnavailableException.');
        } catch (GeocoderUnavailableException) {
            Http::assertNothingSent();
        }
    }

    public function test_from_data_source_reads_the_stored_key_and_switch(): void
    {
        DataSource::create(['geocodio_api_key' => 'stored-key', 'geocodio_enabled' => true]);
        Http::fake([self::URL => Http::response(self::geocodioBody())]);

        GeocodioGeocoder::fromDataSource()->geocode('1109 N Highland St, Arlington VA');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer stored-key'));
    }

    public function test_from_data_source_without_a_row_is_unconfigured(): void
    {
        $this->assertFalse(GeocodioGeocoder::fromDataSource()->configured());
    }
}
