<?php

declare(strict_types=1);

namespace Tests\Feature\Geo;

use App\Enums\Capability;
use App\Enums\GeocodePrecision;
use App\Livewire\System\Regions\RegionEditor;
use App\Livewire\System\Regions\RegionList;
use App\Models\DataSource;
use App\Models\GeoRegion;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use Database\Factories\GeoRegionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\CreatesTeamUsers;
use Tests\Traits\InteractsWithFeatureFlags;

/**
 * The Map Regions management screens: page gates, the list's actions, and the
 * editor (drawn and address-built boundaries, validation, the test box).
 */
class RegionScreensTest extends TestCase
{
    use CreatesTeamUsers;
    use InteractsWithFeatureFlags;
    use RefreshDatabase;

    private const GEOCODIO = 'https://api.geocod.io/v2.2/geocode*';

    private Team $team;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableSystemFeature('geo-regions');
        $this->team = $this->createSeededTeam();
        $this->admin = $this->createUserWithRole($this->team, 'admin');

        DataSource::create(['geocodio_api_key' => 'geo-key', 'geocodio_enabled' => true]);
    }

    /** A supervisor who has been given regions.view only. */
    private function viewer(): User
    {
        $user = $this->createUserWithRole($this->team, 'supervisor');

        /** @var Role $role */
        $role = $this->team->roles()->where('key', 'supervisor')->firstOrFail();
        $role->capabilities()->create(['capability' => Capability::RegionsView->value]);

        return $user->fresh();
    }

    private static function box(): string
    {
        return (string) json_encode(['type' => 'MultiPolygon', 'coordinates' => [[GeoRegionFactory::BOX]]]);
    }

    /**
     * @param  array<int, array{float, float, string}>  $points  lat, lng, accuracy_type
     */
    private function geocodioAnswers(array $points): void
    {
        $sequence = Http::fakeSequence(self::GEOCODIO);

        foreach ($points as [$lat, $lng, $type]) {
            $sequence->push($type === 'none'
                ? ['results' => []]
                : ['results' => [[
                    'formatted_address' => "Point {$lat},{$lng}",
                    'location' => ['lat' => $lat, 'lng' => $lng],
                    'accuracy' => 1,
                    'accuracy_type' => $type,
                ]]]);
        }
    }

    // Page gates ---------------------------------------------------------------

    public function test_admin_can_open_every_page(): void
    {
        $region = GeoRegion::factory()->create();

        $this->actingAs($this->admin);
        $this->get(route('system.regions'))->assertOk()->assertSee('Map Regions');
        $this->get(route('system.regions.create'))->assertOk()->assertSee('regionMap', false);
        $this->get(route('system.regions.edit', $region))->assertOk()->assertSee($region->name);
    }

    public function test_technical_role_can_manage(): void
    {
        $this->actingAs($this->createUserWithRole($this->team, 'technical'));

        $this->get(route('system.regions'))->assertOk();
        $this->get(route('system.regions.create'))->assertOk();
    }

    public function test_the_feature_switched_off_is_404(): void
    {
        $this->disableSystemFeature('geo-regions');
        $region = GeoRegion::factory()->create();

        $this->actingAs($this->admin);
        $this->get(route('system.regions'))->assertNotFound();
        $this->get(route('system.regions.create'))->assertNotFound();
        $this->get(route('system.regions.edit', $region))->assertNotFound();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesWithoutRegions(): array
    {
        return ['manager' => ['manager'], 'supervisor' => ['supervisor'], 'dispatcher' => ['dispatcher'], 'agent' => ['agent']];
    }

    /**
     * One role per test: switching users between requests inside one test leaves
     * Sanctum's guard holding the first user.
     */
    #[DataProvider('rolesWithoutRegions')]
    public function test_roles_without_the_capability_are_403(string $role): void
    {
        $this->actingAs($this->createUserWithRole($this->team, $role));

        $this->get(route('system.regions'))->assertForbidden();
        $this->get(route('system.regions.create'))->assertForbidden();
    }

    public function test_a_viewer_can_list_but_not_edit(): void
    {
        $region = GeoRegion::factory()->create();

        $this->actingAs($this->viewer());

        $this->get(route('system.regions'))->assertOk();
        $this->get(route('system.regions.create'))->assertForbidden();
        $this->get(route('system.regions.edit', $region))->assertForbidden();
    }

    public function test_a_deleted_region_cannot_be_edited(): void
    {
        $region = GeoRegion::factory()->create();
        $region->delete();

        $this->actingAs($this->admin)->get(route('system.regions.edit', $region->id))->assertNotFound();
    }

    public function test_navigation_offers_the_section(): void
    {
        $this->actingAs($this->createUserWithRole($this->team, 'technical'));

        $this->get(route('system.regions'))->assertSee(route('system.regions'), false);
    }

    // List ---------------------------------------------------------------------

    public function test_the_list_shows_regions(): void
    {
        $regions = GeoRegion::factory()->count(2)->create();

        Livewire::actingAs($this->admin)
            ->test(RegionList::class)
            ->assertCanSeeTableRecords($regions);
    }

    public function test_a_viewer_does_not_get_the_edit_actions(): void
    {
        $region = GeoRegion::factory()->create();

        Livewire::actingAs($this->viewer())
            ->test(RegionList::class)
            ->assertTableActionVisible('test', $region)
            ->assertTableActionHidden('edit', $region)
            ->assertTableActionHidden('toggleActive', $region)
            ->assertTableActionHidden('delete', $region);
    }

    public function test_delete_soft_deletes_and_frees_the_slug(): void
    {
        $region = GeoRegion::factory()->create(['slug' => 'north']);

        Livewire::actingAs($this->admin)
            ->test(RegionList::class)
            ->callTableAction('delete', $region);

        $this->assertSoftDeleted($region);
        $this->assertStringStartsWith('north--deleted-', (string) $region->fresh()?->slug);
    }

    public function test_toggle_active(): void
    {
        $region = GeoRegion::factory()->create();

        Livewire::actingAs($this->admin)
            ->test(RegionList::class)
            ->callTableAction('toggleActive', $region);

        $this->assertFalse($region->fresh()->is_active);
        $this->assertSame($this->admin->id, $region->fresh()->updated_by);
    }

    public function test_the_list_test_action_reports_the_answer(): void
    {
        $region = GeoRegion::factory()->create();
        $this->geocodioAnswers([[38.885, -77.09, 'rooftop']]);

        Livewire::actingAs($this->viewer())
            ->test(RegionList::class)
            ->callTableAction('test', $region, ['address' => '1 Inside St'])
            ->assertNotified('Inside (1)');
    }

    public function test_the_list_test_action_reports_a_422(): void
    {
        $region = GeoRegion::factory()->create();
        $this->geocodioAnswers([[0, 0, 'none']]);

        Livewire::actingAs($this->admin)
            ->test(RegionList::class)
            ->callTableAction('test', $region, ['address' => 'nowhere'])
            ->assertNotified('422 — address not usable');
    }

    public function test_the_list_is_refused_to_someone_without_the_capability(): void
    {
        Livewire::actingAs($this->createUserWithRole($this->team, 'agent'))
            ->test(RegionList::class)
            ->assertForbidden();
    }

    // Editor: drawn boundaries -------------------------------------------------------

    public function test_creating_a_drawn_region(): void
    {
        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('name', 'North Dispatch Zone')
            ->assertSet('slug', 'north-dispatch-zone')
            ->set('clientNumbers', '1001, 1002 1001')
            ->set('country', 'US')
            ->set('minPrecision', 'rooftop')
            ->set('geometry', self::box())
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('system.regions'));

        $region = GeoRegion::sole();
        $this->assertSame('North Dispatch Zone', $region->name);
        $this->assertSame('north-dispatch-zone', $region->slug);
        $this->assertSame(['1001', '1002'], $region->client_numbers);
        $this->assertSame(GeocodePrecision::Rooftop, $region->min_precision);
        $this->assertSame('MultiPolygon', $region->geometry['type']);
        $this->assertNull($region->source_addresses);
        $this->assertSame($this->admin->id, $region->created_by);
        $this->assertTrue($region->boundary()->contains(38.885, -77.09));
    }

    public function test_a_typed_slug_is_not_overwritten_by_the_name(): void
    {
        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('slug', 'custom-name')
            ->set('name', 'Something Else')
            ->assertSet('slug', 'custom-name');
    }

    public function test_editing_loads_and_updates_a_region(): void
    {
        $region = GeoRegion::factory()->create(['name' => 'Old', 'slug' => 'old', 'client_numbers' => ['7']]);

        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class, ['region' => $region])
            ->assertSet('name', 'Old')
            ->assertSet('clientNumbers', '7')
            ->set('name', 'New')
            ->assertSet('slug', 'old')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('New', $region->fresh()->name);
        $this->assertSame('old', $region->fresh()->slug);
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function invalidFields(): array
    {
        return [
            'no name' => ['name', '', 'name'],
            'bad slug' => ['slug', 'North Zone!', 'slug'],
            'bad client numbers' => ['clientNumbers', 'abc', 'clientNumbers'],
            'bad country' => ['country', 'MX', 'country'],
            'bad precision' => ['minPrecision', 'city', 'minPrecision'],
            'no boundary' => ['geometry', '', 'geometry'],
        ];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_input_is_rejected(string $field, mixed $value, string $errorKey): void
    {
        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('name', 'Zone')
            ->set('slug', 'zone')
            ->set('geometry', self::box())
            ->set($field, $value)
            ->call('save')
            ->assertHasErrors($errorKey);

        $this->assertSame(0, GeoRegion::count());
    }

    public function test_a_duplicate_slug_is_rejected(): void
    {
        GeoRegion::factory()->create(['slug' => 'taken']);

        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('name', 'Zone')
            ->set('slug', 'taken')
            ->set('geometry', self::box())
            ->call('save')
            ->assertHasErrors(['slug' => 'unique']);
    }

    public function test_a_self_crossing_boundary_is_rejected_with_a_useful_message(): void
    {
        $bowTie = json_encode(['type' => 'MultiPolygon', 'coordinates' => [[[[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]]]]);

        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('name', 'Zone')
            ->set('geometry', (string) $bowTie)
            ->call('save')
            ->assertHasErrors('geometry')
            ->assertSee('crosses itself');

        $this->assertSame(0, GeoRegion::count());
    }

    public function test_unreadable_geometry_is_rejected(): void
    {
        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('name', 'Zone')
            ->set('geometry', '{not json')
            ->call('save')
            ->assertHasErrors('geometry');
    }

    // Editor: address-built boundaries -------------------------------------------------

    public function test_corner_addresses_build_the_boundary(): void
    {
        $this->geocodioAnswers([
            [38.88, -77.10, 'rooftop'],
            [38.88, -77.08, 'rooftop'],
            [38.89, -77.08, 'range_interpolation'],
            [38.89, -77.10, 'rooftop'],
        ]);

        $component = Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('mode', 'addresses')
            ->set('addresses', "1 A St\n2 B St\n\n3 C St\n4 D St")
            ->call('lookUpAddresses')
            ->assertHasNoErrors()
            ->assertDispatched('region-geometry-replaced');

        $geometry = json_decode($component->get('geometry'), true);
        $this->assertSame('MultiPolygon', $geometry['type']);
        $this->assertCount(5, $geometry['coordinates'][0][0]);   // 4 corners, closed
        $this->assertCount(4, $component->get('corners'));

        $component->set('name', 'Address Zone')->call('save')->assertHasNoErrors();

        $region = GeoRegion::sole();
        $this->assertCount(4, $region->source_addresses);
        $this->assertSame('1 A St', $region->source_addresses[0]['address']);
        $this->assertSame('address', $region->source_addresses[2]['precision']);
    }

    public function test_fewer_than_three_addresses_are_refused_without_lookups(): void
    {
        Http::fake();

        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('addresses', "1 A St\n2 B St")
            ->call('lookUpAddresses')
            ->assertHasErrors('addresses');

        Http::assertNothingSent();
    }

    public function test_a_failed_corner_is_flagged_and_the_boundary_left_alone(): void
    {
        $this->geocodioAnswers([
            [38.88, -77.10, 'rooftop'],
            [0, 0, 'none'],
            [38.89, -77.08, 'rooftop'],
        ]);

        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('geometry', self::box())
            ->set('mode', 'addresses')
            ->set('addresses', "1 A St\nnowhere\n3 C St")
            ->call('lookUpAddresses')
            ->assertHasErrors('addresses')
            ->assertSet('geometry', self::box())
            ->assertNotDispatched('region-geometry-replaced')
            ->assertSee('nowhere');
    }

    public function test_corners_out_of_order_explain_the_crossing(): void
    {
        // Diagonal order: a bow tie.
        $this->geocodioAnswers([
            [38.88, -77.10, 'rooftop'],
            [38.89, -77.08, 'rooftop'],
            [38.88, -77.08, 'rooftop'],
            [38.89, -77.10, 'rooftop'],
        ]);

        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('mode', 'addresses')
            ->set('addresses', "a\nb\nc\nd")
            ->call('lookUpAddresses')
            ->assertHasErrors('addresses')
            ->assertSee('Check the points are in order');
    }

    // Editor: test box ---------------------------------------------------------------

    public function test_the_test_box_checks_the_unsaved_boundary(): void
    {
        $this->geocodioAnswers([[38.885, -77.09, 'rooftop']]);

        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('geometry', self::box())
            ->set('testAddress', '1 Inside St')
            ->call('runTest')
            ->assertSet('testError', null)
            ->assertSet('testResult.inside', true)
            ->assertDispatched('region-test-pin');

        $this->assertSame(0, GeoRegion::count());
    }

    public function test_the_test_box_explains_a_422(): void
    {
        $this->geocodioAnswers([[38.885, -77.09, 'street_center']]);

        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('geometry', self::box())
            ->set('minPrecision', 'address')
            ->set('testAddress', 'Main St')
            ->call('runTest')
            ->assertSet('testResult', null)
            ->assertSee('A script would get 422');
    }

    public function test_the_test_box_without_a_boundary(): void
    {
        Http::fake();

        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->set('testAddress', '1 Main St')
            ->call('runTest')
            ->assertSee('Draw the region on the map');

        Http::assertNothingSent();
    }

    // Editor: authorization on every request ---------------------------------------------

    public function test_the_editor_is_refused_to_a_viewer(): void
    {
        Livewire::actingAs($this->viewer())
            ->test(RegionEditor::class)
            ->assertForbidden();
    }

    public function test_the_editor_is_refused_when_the_feature_is_off(): void
    {
        $this->disableSystemFeature('geo-regions');

        Livewire::actingAs($this->admin)
            ->test(RegionEditor::class)
            ->assertNotFound();
    }
}
