<?php

declare(strict_types=1);

namespace Tests\Feature\Geo;

use App\Enums\GeocodePrecision;
use App\Models\DataSource;
use App\Models\GeocodeCacheEntry;
use App\Services\Geo\CachingGeocoder;
use App\Services\Geo\Exceptions\AddressNotFoundException;
use App\Services\Geo\Exceptions\GeocoderUnavailableException;
use App\Services\Geo\Geocoder;
use App\Services\Geo\GeocodioGeocoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CachingGeocoderTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.geocod.io/v2.2/geocode*';

    private const ADDRESS = '1109 N Highland St, Arlington VA';

    private function okResponse(): array
    {
        return ['results' => [[
            'formatted_address' => '1109 N Highland St, Arlington, VA 22201',
            'location' => ['lat' => 38.886665, 'lng' => -77.094733],
            'accuracy' => 0.9,
            'accuracy_type' => 'range_interpolation',
        ]]];
    }

    private function geocoder(): CachingGeocoder
    {
        return new CachingGeocoder(new GeocodioGeocoder('test-key'));
    }

    public function test_a_repeat_lookup_is_served_from_the_cache(): void
    {
        Http::fake([self::URL => Http::response($this->okResponse())]);

        $first = $this->geocoder()->geocode(self::ADDRESS);
        $second = $this->geocoder()->geocode(self::ADDRESS);

        Http::assertSentCount(1);
        $this->assertFalse($first->cached);
        $this->assertTrue($second->cached);
        $this->assertEqualsWithDelta(38.886665, $second->latitude, 0.0000001);
        $this->assertEqualsWithDelta(-77.094733, $second->longitude, 0.0000001);
        $this->assertSame(GeocodePrecision::Address, $second->precision);
        $this->assertSame('range_interpolation', $second->accuracyType);
        $this->assertSame(0.9, $second->accuracy);
        $this->assertSame('1109 N Highland St, Arlington, VA 22201', $second->formattedAddress);
    }

    public function test_case_and_spacing_do_not_defeat_the_cache(): void
    {
        Http::fake([self::URL => Http::response($this->okResponse())]);

        $this->geocoder()->geocode(self::ADDRESS);
        $this->geocoder()->geocode('  1109 n highland st ,   ARLINGTON   va. ');

        Http::assertSentCount(1);
    }

    public function test_the_country_is_part_of_the_key(): void
    {
        Http::fake([self::URL => Http::response($this->okResponse())]);

        $this->geocoder()->geocode('100 Main St, Springfield', 'US');
        $this->geocoder()->geocode('100 Main St, Springfield', 'CA');

        Http::assertSentCount(2);
    }

    public function test_the_address_itself_is_not_stored(): void
    {
        Http::fake([self::URL => Http::response($this->okResponse())]);

        $this->geocoder()->geocode('742 Evergreen Terrace, Springfield');

        $entry = GeocodeCacheEntry::sole();
        $this->assertSame(64, strlen($entry->query_hash));
        $this->assertStringNotContainsStringIgnoringCase('evergreen', json_encode($entry->getAttributes()) ?: '');
    }

    public function test_an_expired_entry_is_looked_up_again(): void
    {
        Http::fake([self::URL => Http::response($this->okResponse())]);

        $this->geocoder()->geocode(self::ADDRESS);
        $this->travel(CachingGeocoder::TTL_DAYS + 1)->days();
        $this->geocoder()->geocode(self::ADDRESS);

        Http::assertSentCount(2);
        $this->assertSame(1, GeocodeCacheEntry::count());
    }

    public function test_not_found_is_not_cached(): void
    {
        Http::fake([self::URL => Http::response(['results' => []])]);

        foreach ([1, 2] as $attempt) {
            try {
                $this->geocoder()->geocode('nowhere');
            } catch (AddressNotFoundException) {
            }
        }

        Http::assertSentCount(2);
        $this->assertSame(0, GeocodeCacheEntry::count());
    }

    public function test_an_outage_is_not_cached(): void
    {
        Http::fakeSequence(self::URL)
            ->push(['error' => 'down'], 500)
            ->push($this->okResponse());

        try {
            $this->geocoder()->geocode(self::ADDRESS);
            $this->fail('Expected GeocoderUnavailableException.');
        } catch (GeocoderUnavailableException) {
        }

        $this->assertFalse($this->geocoder()->geocode(self::ADDRESS)->cached);
    }

    public function test_expired_entries_are_pruned(): void
    {
        Http::fake([self::URL => Http::response($this->okResponse())]);

        $this->geocoder()->geocode(self::ADDRESS);
        $this->travel(CachingGeocoder::TTL_DAYS + 1)->days();

        $this->artisan('model:prune', ['--model' => [GeocodeCacheEntry::class]])->assertExitCode(0);

        $this->assertSame(0, GeocodeCacheEntry::count());
    }

    public function test_the_container_hands_out_the_cached_geocodio_lookup(): void
    {
        DataSource::create(['geocodio_api_key' => 'stored-key', 'geocodio_enabled' => true]);
        Http::fake([self::URL => Http::response($this->okResponse())]);

        $geocoder = app(Geocoder::class);

        $this->assertInstanceOf(CachingGeocoder::class, $geocoder);
        $this->assertSame('geocodio', $geocoder->name());

        app(Geocoder::class)->geocode(self::ADDRESS);
        app(Geocoder::class)->geocode(self::ADDRESS);
        Http::assertSentCount(1);
    }
}
