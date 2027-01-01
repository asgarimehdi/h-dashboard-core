<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Unit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

#[CoversNothing]

class ReportsAdvancedLivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    public function test_advanced_report_renders_for_authorized_user(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Livewire::test('reports.advanced')
            ->assertStatus(200);
    }

    public function test_advanced_report_mounts_with_default_dates(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Livewire::test('reports.advanced')
            ->assertSet('reportType', 'persons')
            ->assertSet('statusFilter', 'all')
            ->assertSet('dateFrom', fn ($val) => ! empty($val) && preg_match('/^\d{4}\/\d{2}\/\d{2}$/', $val))
            ->assertSet('dateTo', fn ($val) => ! empty($val) && preg_match('/^\d{4}\/\d{2}\/\d{2}$/', $val));
    }

    public function test_advanced_report_has_units_loaded(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Livewire::test('reports.advanced')
            ->assertSet('units', fn ($units) => count($units) >= 1)
            ->assertSeeHtml('<option value="'.$unit->id.'">'.$unit->name.'</option>');
    }

    /**
     * Issue #1898 — the accessible unit list is view data, not public state.
     * While it was a public property every round trip serialized the whole list
     * into the snapshot (~834 units: ~97 KB JSON / ~130 KB `wire:snapshot`
     * attribute on the dev database). As a `#[Computed]` property it is never
     * dehydrated, so the snapshot stays flat regardless of unit count.
     */
    public function test_snapshot_stays_light_with_two_hundred_units(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);

        // Persian names: the real byte profile (`json_encode` escapes non-ASCII as \uXXXX).
        foreach (range(1, 200) as $i) {
            Unit::factory()->create(['name' => 'واحد آزمایشی شماره '.$i, 'parent_id' => $unit->id]);
        }

        $this->actingAs($user);

        $component = Livewire::test('reports.advanced');
        $snapshot = $component->snapshot;
        $snapshotJson = (string) json_encode($snapshot);

        // A computed property never lands in the snapshot (same pattern as #1040 —
        // UnitsIndexLivewireTest snapshot assertions).
        $this->assertArrayNotHasKey('units', $snapshot['data']);
        $this->assertStringNotContainsString('"units"', $snapshotJson);

        // Measured 724 B with this fixture; 2000 leaves headroom and is still
        // ~15x below the regression (30,909 B while `units` was public state).
        $this->assertLessThan(2000, strlen($snapshotJson), 'the snapshot payload grew — a heavy property slipped back into public state');
    }

    /**
     * Issue #1898 — the cascading selects must still filter after `units`
     * became a computed property, including across a second round trip
     * (`#[Computed]` memoizes per request, so a lost read would show up here).
     *
     * The root select renders EVERY accessible unit, so asserting a child name
     * in the HTML proves nothing — assert through `childUnits()` /
     * `grandChildUnits()` instead.
     */
    public function test_cascading_unit_selects_still_filter_after_a_round_trip(): void
    {
        ['user' => $user, 'unit' => $root] = $this->createUserWithUnit(['manage_personnel']);
        $child = Unit::factory()->create(['name' => 'فرعی-آزمایشی', 'parent_id' => $root->id]);
        $grand = Unit::factory()->create(['name' => 'نوه-آزمایشی', 'parent_id' => $child->id]);
        $this->actingAs($user);

        $component = Livewire::test('reports.advanced')
            ->assertSeeHtml('<option value="'.$child->id.'">فرعی-آزمایشی</option>');

        $this->assertSame([], $component->instance()->childUnits()->all());
        $this->assertSame([], $component->instance()->grandChildUnits()->all());

        $component->set('rootUnitId', $root->id);
        $this->assertContains($child->id, $component->instance()->childUnits()->pluck('id')->all());
        $this->assertSame([], $component->instance()->grandChildUnits()->all());

        $component->set('parentUnitId', $child->id);
        $this->assertSame([$grand->id], $component->instance()->grandChildUnits()->pluck('id')->all());

        // One more round trip: the memo must not be lost between renders.
        $component->set('statusFilter', 'all');
        $this->assertContains($child->id, $component->instance()->childUnits()->pluck('id')->all());
        $this->assertSame([$grand->id], $component->instance()->grandChildUnits()->pluck('id')->all());
    }

    /**
     * Issue #915 — `statusFilter` is public Livewire state with no
     * validation. An unknown value falls back to `'all'` instead of reaching
     * a column reference.
     */
    public function test_advanced_report_unknown_status_filter_falls_back_to_all(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Livewire::test('reports.advanced')
            ->set('statusFilter', 'nonsense')
            ->assertStatus(200)
            ->assertSet('statusFilter', 'all');
    }

    /**
     * Issue #915 — an unknown `reportType` (e.g. from a stale snapshot)
     * falls back to the `persons` report and resets `statusFilter` to
     * `'all'`, so a stale value never arrives at the `persons` predicates
     * and 500s on arrival.
     */
    public function test_advanced_report_unknown_report_type_falls_back_and_resets_status_filter(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Livewire::test('reports.advanced')
            ->set('statusFilter', 'inactive')
            ->set('reportType', 'unknown-type')
            ->assertStatus(200)
            ->assertSet('reportType', 'persons')
            ->assertSet('statusFilter', 'all');
    }

    /**
     * Issue #915 — `persons` has a real `status` column
     * (`active|inactive|retired`) but the old guard disabled the filter while
     * the UI kept offering it. The filter applies to `persons.status` now.
     */
    public function test_advanced_report_persons_status_filter_applies_to_persons_status(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        Person::factory()->create(['u_id' => $unit->id, 'status' => 'inactive']);
        Person::factory()->create(['u_id' => $unit->id, 'status' => 'retired']);

        $component = Livewire::test('reports.advanced')
            ->set('reportType', 'persons')
            ->set('statusFilter', 'inactive')
            ->assertStatus(200);

        $this->assertSame(1, $component->instance()->reportData()['total']);
    }

    /**
     * Issue #915 — the rendered select options and the whitelist must be the
     * same data. Every value the select renders is a known option for its
     * report type, and every status present in `persons` has an option, so
     * a new status cannot silently become unfilterable again.
     */
    public function test_advanced_report_status_options_round_trip_with_predicates(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        $reflection = new \ReflectionClass(Livewire::test('reports.advanced')->instance());
        /** @var array<string, array<string, string>> $options */
        $options = $reflection->getConstant('STATUS_OPTIONS');
        $this->assertSame(['persons'], array_keys($options));

        foreach (Person::distinct()->pluck('status') as $status) {
            $this->assertArrayHasKey($status, $options['persons'], "person status {$status} must have an option");
        }

        $component = Livewire::test('reports.advanced');

        foreach ($options as $reportType => $values) {
            $html = $component->set('reportType', $reportType)->html();

            foreach (array_keys($values) as $value) {
                $this->assertStringContainsString('value="'.$value.'"', $html, "{$value} must be rendered for {$reportType}");
            }
        }
    }
}
