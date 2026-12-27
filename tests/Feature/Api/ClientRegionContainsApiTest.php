<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\GeocodePrecision;
use App\Models\DataSource;
use App\Models\GeoRegion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\InteractsWithFeatureFlags;

/**
 * /api/regions/client/{clientNumber}/contains: inside ANY active region tagged
 * with the client number. Shares the token rule and the failure codes with the
 * single-region endpoint (RegionContainsApiTest covers those in depth); this
 * covers what is different.
 */
class ClientRegionContainsApiTest extends TestCase
{
    use InteractsWithFeatureFlags;
    use RefreshDatabase;

    private const GEOCODIO = 'https://api.geocod.io/v2.2/geocode*';

    private const URL = '/api/regions/client/1234/contains';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        $this->app->forgetInstance('cache');
        $this->app->forgetInstance('cache.store');

        $this->enableSystemFeature('api-gateway');
        $this->enableSystemFeature('geo-regions');

        Route::middleware('api')->prefix('api')->group(base_path('routes/api.php'));
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();

        DataSource::create(['geocodio_api_key' => 'geo-key']);

        // Client 1234's service area: two boxes side by side (lng -77.10 to -77.08,
        // and -77.07 to -77.05), with a gap between them.
        GeoRegion::factory()->create(['slug' => 'west-zone', 'client_numbers' => ['1234']]);
        GeoRegion::factory()->create([
            'slug' => 'east-zone',
            'client_numbers' => ['999', '1234'],
            'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[[
                [-77.0700, 38.8800], [-77.0500, 38.8800], [-77.0500, 38.8900], [-77.0700, 38.8900], [-77.0700, 38.8800],
            ]]]],
        ]);

        $this->user = User::factory()->create();
    }

    private function token(array $abilities = ['regions:check']): string
    {
        return $this->user->createToken('IS script', $abilities)->plainTextToken;
    }

    private function geocodesTo(float $lat, float $lng, string $type = 'rooftop'): void
    {
        Http::fake([self::GEOCODIO => Http::response(['results' => [[
            'formatted_address' => 'Matched Address',
            'location' => ['lat' => $lat, 'lng' => $lng],
            'accuracy' => 1,
            'accuracy_type' => $type,
        ]]])]);
    }

    // 200 ---------------------------------------------------------------------

    public function test_inside_any_of_the_clients_regions_as_json(): void
    {
        $this->geocodesTo(38.885, -77.06);

        $response = $this->withToken($this->token())
            ->get(self::URL.'?address='.urlencode('1 East St, Arlington VA'))
            ->assertOk()
            ->assertJsonPath('inside', true)
            ->assertJsonPath('client', '1234')
            ->assertJsonPath('regions', ['east-zone'])
            ->assertJsonPath('region', 'east-zone')
            ->assertJsonPath('matched_address', 'Matched Address')
            ->assertJsonPath('precision', 'rooftop')
            ->assertJsonStructure(['inside', 'client', 'regions', 'region', 'matched_address', 'latitude', 'longitude', 'precision', 'distance_to_edge_m']);

        // Centre of the east box: 0.005 degrees of latitude from its top and bottom.
        $this->assertEqualsWithDelta(556, $response->json('distance_to_edge_m'), 2);
    }

    public function test_in_the_gap_between_regions_is_outside(): void
    {
        $this->geocodesTo(38.885, -77.075);

        $this->withToken($this->token())
            ->get(self::URL.'?address=gap')
            ->assertOk()
            ->assertJsonPath('inside', false)
            ->assertJsonPath('regions', []);
    }

    public function test_text_format_is_a_bare_one_or_zero(): void
    {
        $match = fn (float $lng): array => ['results' => [[
            'location' => ['lat' => 38.885, 'lng' => $lng],
            'accuracy_type' => 'rooftop',
        ]]];
        Http::fakeSequence(self::GEOCODIO)->push($match(-77.09))->push($match(-77.075));

        $response = $this->withToken($this->token())->get(self::URL.'?format=text&address=west');
        $response->assertOk();
        $this->assertSame('1', $response->getContent());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));

        $this->assertSame('0', $this->withToken($this->token())->get(self::URL.'?format=text&address=gap')->getContent());
    }

    public function test_post_with_form_fields_works(): void
    {
        $this->geocodesTo(38.885, -77.09);

        $response = $this->withToken($this->token())->post(self::URL, ['address' => 'west', 'format' => 'text']);

        $response->assertOk();
        $this->assertSame('1', $response->getContent());
    }

    public function test_the_address_is_looked_up_once_for_all_the_regions(): void
    {
        $this->geocodesTo(38.885, -77.075);

        $this->withToken($this->token())->get(self::URL.'?address=gap')->assertOk();

        Http::assertSentCount(1);
    }

    public function test_only_regions_tagged_with_the_client_count(): void
    {
        // Client 999 has only the east zone, so the west zone's address is outside.
        $this->geocodesTo(38.885, -77.09);

        $this->withToken($this->token())
            ->get('/api/regions/client/999/contains?address=west')
            ->assertOk()
            ->assertJsonPath('inside', false)
            ->assertJsonPath('region', 'east-zone');
    }

    public function test_inactive_regions_do_not_count(): void
    {
        GeoRegion::where('slug', 'east-zone')->update(['is_active' => false]);
        $this->geocodesTo(38.885, -77.06);

        $this->withToken($this->token())->get(self::URL.'?address=east')->assertOk()->assertJsonPath('inside', false);
    }

    public function test_a_region_whose_slug_is_client_still_works_on_the_single_region_endpoint(): void
    {
        GeoRegion::factory()->create(['slug' => 'client']);
        $this->geocodesTo(38.885, -77.09);

        $this->withToken($this->token())->get('/api/regions/area/client/contains?address=x')->assertOk()->assertJsonPath('region', 'client');
    }

    // 400 / 401 / 403 -----------------------------------------------------------

    public function test_a_missing_address_is_400(): void
    {
        Http::fake();

        $this->withToken($this->token())->get(self::URL)->assertBadRequest();

        Http::assertNothingSent();
    }

    public function test_no_token_is_401(): void
    {
        $this->get(self::URL.'?address=x')->assertUnauthorized();
    }

    public function test_a_token_without_the_permission_is_403(): void
    {
        Http::fake();

        $this->withToken($this->token(['read']))->get(self::URL.'?address=x')->assertForbidden();

        Http::assertNothingSent();
    }

    // 404 ---------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function notFound(): array
    {
        return [
            'client with no regions' => ['/api/regions/client/5555/contains?address=x'],
            'client number that is not digits' => ['/api/regions/client/abc/contains?address=x'],
        ];
    }

    #[DataProvider('notFound')]
    public function test_not_found_is_404(string $url): void
    {
        Http::fake();

        $this->withToken($this->token())->get($url)->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_a_client_whose_regions_are_all_inactive_is_404(): void
    {
        GeoRegion::query()->update(['is_active' => false]);

        $this->withToken($this->token())->get(self::URL.'?address=x')->assertNotFound();
    }

    public function test_map_regions_switched_off_is_404(): void
    {
        $this->disableSystemFeature('geo-regions');

        $this->withToken($this->token())->get(self::URL.'?address=x')->assertNotFound();
    }

    // 422 ---------------------------------------------------------------------

    public function test_an_address_that_is_not_found_is_422(): void
    {
        Http::fake([self::GEOCODIO => Http::response(['results' => []])]);

        $this->withToken($this->token())->get(self::URL.'?address=nowhere')->assertUnprocessable();
    }

    public function test_outside_but_too_imprecise_for_one_region_is_422(): void
    {
        GeoRegion::where('slug', 'east-zone')->update(['min_precision' => GeocodePrecision::Rooftop]);
        $this->geocodesTo(38.885, -77.075, 'range_interpolation');

        $this->withToken($this->token())->get(self::URL.'?address=gap')->assertUnprocessable();
    }

    public function test_inside_one_region_is_answered_even_if_another_refused_the_precision(): void
    {
        GeoRegion::where('slug', 'east-zone')->update(['min_precision' => GeocodePrecision::Rooftop]);
        $this->geocodesTo(38.885, -77.09, 'range_interpolation');

        $this->withToken($this->token())
            ->get(self::URL.'?address=west')
            ->assertOk()
            ->assertJsonPath('inside', true)
            ->assertJsonPath('regions', ['west-zone']);
    }

    // 503 ---------------------------------------------------------------------

    public function test_geocodio_down_is_503(): void
    {
        Http::fake([self::GEOCODIO => Http::response('oops', 500)]);

        $this->withToken($this->token())->get(self::URL.'?address=x')->assertServiceUnavailable();
    }
}
