<?php

namespace Tests\Feature;

use App\Models\Estekhdam;
use App\Models\Person;
use App\Models\Semat;
use App\Models\Tahsil;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use App\Services\CacheInvalidationServiceInterface;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Morilog\Jalali\Jalalian;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #1282 — the advanced report (todos/persons) pins its aggregate
 * numbers and the versioned cache behaviour around them.
 *
 * The expected numbers are written by hand from the fixture matrix, never
 * derived from the component itself, so a refactor that changes a bucket
 * fails here instead of agreeing with its own output.
 */
#[CoversNothing]
class ReportsAdvancedAggregateParityTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    private Testable $component;

    private Unit $root;

    private Unit $child;

    private Unit $grandchild;

    private Unit $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        // A frozen clock keeps "today", "yesterday" and the Jalali default
        // range stable even when the suite crosses midnight.
        $this->travelTo(Carbon::parse('2026-10-31 10:00:00'));
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
        Session::flush();

        $this->buildFixture();
    }

    /**
     * The matrix from the issue, created before the first reportData() call
     * so no `saveQuietly()` back-date can land behind a warm cache.
     */
    private function buildFixture(): void
    {
        $this->root = Unit::factory()->create(['name' => 'root-unit']);
        $this->child = Unit::factory()->create(['name' => 'child-unit', 'parent_id' => $this->root->id]);
        $this->grandchild = Unit::factory()->create(['name' => 'grandchild-unit', 'parent_id' => $this->child->id]);
        $this->foreign = Unit::factory()->create(['name' => 'foreign-unit']);

        $person = Person::factory()->create(['u_id' => $this->root->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->givePermissionTo('manage_personnel');
        $user->units()->attach($this->root->id, ['role' => 'staff', 'is_primary' => true]);
        $this->actingAs($user);
        Session::put('current_unit_id', $this->root->id);

        Todo::factory()->create([
            'title' => 'Todo1',
            'unit_id' => $this->root->id,
            'is_completed' => false,
            'start_at' => now()->subDays(2),
            'end_at' => now()->subDay(),
        ]);
        Todo::factory()->create([
            'title' => 'Todo2',
            'unit_id' => $this->child->id,
            'is_completed' => true,
            'start_at' => now()->subDays(2),
            'end_at' => null,
        ]);
        Todo::factory()->create([
            'title' => 'Todo3',
            'unit_id' => $this->foreign->id,
            'is_completed' => false,
            'start_at' => now()->subDays(2),
            'end_at' => now()->subDay(),
        ]);

        // Second person inside the scope; the user's own Person is the first.
        Person::factory()->create(['u_id' => $this->grandchild->id]);
        Person::factory()->create(['u_id' => $this->foreign->id]);

        $this->component = Livewire::test('reports.advanced');
    }

    /**
     * Run reportData() with an explicit filter state.
     *
     * @param  array<string, mixed>  $state
     * @return array{total: int, byDay: array, byUnit: array, details: array}
     */
    private function reportDataWith(string $type, array $state = []): array
    {
        $component = $this->component->instance();
        $component->reportType = $type;

        // Every call starts from the mount defaults, so a filter set by an
        // earlier call cannot leak into the next one.
        $component->dateFrom = $this->jalali(now()->subDays(30));
        $component->dateTo = $this->jalali(now());
        $component->unitId = null;
        $component->parentUnitId = null;
        $component->rootUnitId = null;
        $component->statusFilter = 'all';

        foreach ($state as $key => $value) {
            $component->{$key} = $value;
        }

        $data = $component->reportData();

        // `GROUP BY` does not promise an order; compare unit buckets as a map.
        ksort($data['byUnit']);

        return $data;
    }

    private function jalali(Carbon $date): string
    {
        return Jalalian::fromCarbon($date)->format('Y/m/d');
    }

    /**
     * @return array<int, string>
     */
    private function captureSql(\Closure $callback): array
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        $callback();

        return $sql;
    }

    /**
     * @param  array<int, string>  $sql
     * @return array<int, string>
     */
    private function tableSql(array $sql, string $table): array
    {
        return array_values(array_filter(
            $sql,
            fn (string $statement): bool => preg_match('/\bfrom\s+"?'.$table.'"?/i', $statement) === 1,
        ));
    }

    // ------------------------------------------------------------------
    // Characterization: numbers pinned by hand for every filter shape.
    // ------------------------------------------------------------------

    public function test_todos_matrix_matches_hand_counted_numbers(): void
    {
        $data = $this->reportDataWith('todos');

        $this->assertSame(2, $data['total'], 'Todo1 and Todo2; Todo3 is out of scope');
        $this->assertSame([], $data['details'], 'todos have no detail buckets');
        $this->assertSame(['child-unit ('.$this->child->id.')' => 1, 'root-unit ('.$this->root->id.')' => 1], $data['byUnit']);

        $byDay = collect($data['byDay'])->pluck('count', 'day')->toArray();
        $this->assertSame(2, $byDay[$this->jalali(now()->subDays(2))], 'both todos start two days ago');
        $this->assertSame(2, array_sum($byDay), 'byDay must agree with total on a ≤365-day range');
    }

    public function test_todos_unit_filter_uses_the_selected_subtree(): void
    {
        // The unit filter is hierarchical, so selecting root also selects its
        // child subtree: Todo1 and Todo2.
        $root = $this->reportDataWith('todos', ['unitId' => $this->root->id]);
        $this->assertSame(2, $root['total'], 'Todo1 and Todo2 belong to the root subtree');
        $this->assertSame(['child-unit ('.$this->child->id.')' => 1, 'root-unit ('.$this->root->id.')' => 1], $root['byUnit']);

        $child = $this->reportDataWith('todos', ['unitId' => $this->child->id]);
        $this->assertSame(1, $child['total'], 'Todo2 belongs to the child subtree');

        $outside = $this->reportDataWith('todos', ['unitId' => $this->foreign->id]);
        $this->assertSame(0, $outside['total'], 'a unit outside the scope must leak nothing');
        $this->assertSame([], $outside['byUnit']);
        $this->assertSame(0, array_sum(array_column($outside['byDay'], 'count')));
    }

    public function test_todos_status_filter_matches_only_that_status(): void
    {
        $completed = $this->reportDataWith('todos', ['statusFilter' => 'completed']);
        $this->assertSame(1, $completed['total'], 'Todo2 only');

        $overdue = $this->reportDataWith('todos', ['statusFilter' => 'overdue']);
        $this->assertSame(1, $overdue['total'], 'Todo1 only: pending past its end date');

        $pending = $this->reportDataWith('todos', ['statusFilter' => 'pending']);
        $this->assertSame(0, $pending['total'], 'Todo1 is overdue, not pending; Todo2 is completed');
    }

    public function test_a_wider_range_includes_the_older_todo(): void
    {
        Todo::factory()->create([
            'title' => 'OldTodo',
            'unit_id' => $this->grandchild->id,
            'is_completed' => true,
            'start_at' => now()->subDays(40),
            'end_at' => now()->subDays(39),
        ]);

        $default = $this->reportDataWith('todos');
        $this->assertSame(2, $default['total'], 'the 40-day-old todo is outside the default 30-day range');

        $data = $this->reportDataWith('todos', [
            'dateFrom' => $this->jalali(now()->subDays(60)),
            'dateTo' => $this->jalali(now()),
        ]);

        $this->assertSame(3, $data['total'], 'Todo1, Todo2 and OldTodo');
        $this->assertSame(3, array_sum(array_column($data['byDay'], 'count')));
    }

    public function test_a_single_day_range_contains_only_overlapping_rows(): void
    {
        Todo::factory()->create([
            'title' => 'TodayTodo',
            'unit_id' => $this->root->id,
            'is_completed' => false,
            'start_at' => now(),
            'end_at' => null,
        ]);

        $today = $this->jalali(now());
        $data = $this->reportDataWith('todos', ['dateFrom' => $today, 'dateTo' => $today]);

        // Overlap semantics (#1942): TodayTodo starts today and Todo2 is
        // open-ended (no end date), so both overlap today; Todo1 ended
        // yesterday and does not.
        $this->assertSame(2, $data['total'], 'TodayTodo and open-ended Todo2');
        $this->assertSame(1, array_sum(array_column($data['byDay'], 'count')), 'byDay counts start dates inside the range');
    }

    public function test_todos_matrix_and_filters_match_hand_counted_numbers(): void
    {
        $all = $this->reportDataWith('todos');
        $this->assertSame(2, $all['total'], 'Todo1 and Todo2; Todo3 is out of scope');
        $this->assertSame(['child-unit ('.$this->child->id.')' => 1, 'root-unit ('.$this->root->id.')' => 1], $all['byUnit']);
        $this->assertSame([], $all['details'], 'todos have no four-bucket detail block');

        $this->assertSame(1, $this->reportDataWith('todos', ['statusFilter' => 'completed'])['total']);
        $this->assertSame(1, $this->reportDataWith('todos', ['statusFilter' => 'overdue'])['total']);
    }

    public function test_persons_branch_keeps_its_scope_only_details(): void
    {
        // Two people share the scope: the user's own Person plus one in the
        // grandchild unit. The foreign person must not leak.
        $all = $this->reportDataWith('persons');
        $this->assertSame(2, $all['total']);
        $this->assertSame(2, array_sum($all['details']['byEstekhdam']));
        $this->assertSame(['grandchild-unit ('.$this->grandchild->id.')' => 1, 'root-unit ('.$this->root->id.')' => 1], $all['byUnit']);

        // Pre-existing inconsistency, pinned on purpose: the three lookup
        // payloads ignore the date and status filters while `total` honours
        // them. Issue #1282 does not "fix" this.
        $past = $this->reportDataWith('persons', [
            'dateFrom' => $this->jalali(now()->subDays(10)),
            'dateTo' => $this->jalali(now()->subDays(5)),
        ]);
        $this->assertSame(0, $past['total'], 'nobody was created in that past window');
        $this->assertSame(2, array_sum($past['details']['byEstekhdam']), 'details ignore the date filter');

        $inactive = $this->reportDataWith('persons', ['statusFilter' => 'inactive']);
        $this->assertSame(0, $inactive['total'], 'everyone is active');
        $this->assertSame(2, array_sum($inactive['details']['byEstekhdam']), 'details ignore the status filter');
    }

    public function test_same_named_units_keep_separate_by_unit_buckets(): void
    {
        // #1922 — byUnit used the bare unit name as its key, so a second unit
        // named «همنام» overwrote the first one's count. Two units with the
        // same name in different parents must stay two buckets in every branch.
        $dupA = Unit::factory()->create(['name' => 'همنام', 'parent_id' => $this->root->id]);
        $dupB = Unit::factory()->create(['name' => 'همنام', 'parent_id' => $this->child->id]);

        Todo::factory()->create(['unit_id' => $dupA->id, 'is_completed' => false, 'start_at' => now(), 'end_at' => null]);
        Todo::factory()->create(['unit_id' => $dupB->id, 'is_completed' => false, 'start_at' => now(), 'end_at' => null]);
        Person::factory()->create(['u_id' => $dupA->id]);
        Person::factory()->create(['u_id' => $dupB->id]);

        foreach (['todos', 'persons'] as $type) {
            $data = $this->reportDataWith($type);
            $this->assertSame(1, $data['byUnit']['همنام ('.$dupA->id.')'] ?? null, $type);
            $this->assertSame(1, $data['byUnit']['همنام ('.$dupB->id.')'] ?? null, $type);
            $this->assertSame($data['total'], array_sum($data['byUnit']), $type);
        }
    }

    public function test_persons_report_query_budget_is_calibrated_to_seven_report_queries(): void
    {
        // Step-1 measurement on the pre-change checkout: 7 report queries
        // (total, byDay, byUnit, eager units, three details lookups). Force
        // a cold entry without resetting the `unit_hierarchy` version, as
        // the todos budget test does.
        app(CacheInvalidationServiceInterface::class)->increment('report_persons');

        $measured = [];
        DB::listen(function ($query) use (&$measured): void {
            $measured[] = $query->sql;
        });

        $data = $this->reportDataWith('persons');

        $reportSql = array_merge(
            $this->tableSql($measured, 'persons'),
            $this->tableSql($measured, 'units'),
            $this->tableSql($measured, 'estekhdams'),
            $this->tableSql($measured, 'tahsils'),
            $this->tableSql($measured, 'semats'),
        );

        $this->assertSame(7, count($reportSql), 'persons report ran '.count($reportSql)." queries:\n".implode("\n---\n", $reportSql));
        $this->assertSame(2, $data['total']);
    }

    public function test_repeated_persons_report_reads_hit_the_cache_and_run_no_report_queries(): void
    {
        $this->reportDataWith('persons');

        $sql = $this->captureSql(fn () => $this->reportDataWith('persons'));
        $reportSql = array_merge(
            $this->tableSql($sql, 'persons'),
            $this->tableSql($sql, 'units'),
            $this->tableSql($sql, 'estekhdams'),
            $this->tableSql($sql, 'tahsils'),
            $this->tableSql($sql, 'semats'),
        );

        $this->assertSame([], $reportSql, 'a cache hit must not run a report query');
    }

    public function test_persons_cache_keys_distinguish_ranges_units_and_statuses(): void
    {
        // Two 11-day windows with the same day count but different totals.
        // `days` is never the sole distinguisher: from/to carry the range.
        $recent = $this->reportDataWith('persons', [
            'dateFrom' => $this->jalali(now()->subDays(10)),
            'dateTo' => $this->jalali(now()),
        ]);
        $older = $this->reportDataWith('persons', [
            'dateFrom' => $this->jalali(now()->subDays(30)),
            'dateTo' => $this->jalali(now()->subDays(20)),
        ]);
        $this->assertSame(2, $recent['total']);
        $this->assertSame(0, $older['total'], 'same day count, different range — must not reuse the entry');
        $this->assertSame(2, array_sum($older['details']['byEstekhdam']), 'details ignore the date filter, per entry');

        $root = $this->reportDataWith('persons', ['unitId' => $this->root->id]);
        $child = $this->reportDataWith('persons', ['unitId' => $this->child->id]);
        $this->assertSame(2, $root['total'], 'the root subtree includes the grandchild');
        $this->assertSame(1, $child['total'], 'same range, different unit');

        $inactive = $this->reportDataWith('persons', ['statusFilter' => 'inactive']);
        $this->assertSame(0, $inactive['total'], 'everyone is active — same range, different status');
        $this->assertSame(2, array_sum($inactive['details']['byEstekhdam']), 'details ignore the status filter, per entry');
    }

    public function test_person_writes_invalidate_the_cached_persons_report(): void
    {
        $this->assertSame(2, $this->reportDataWith('persons')['total']);

        $this->assertCacheInvalidated('report_persons', fn () => Person::factory()->create([
            'u_id' => $this->root->id,
        ]));
        $afterCreate = $this->reportDataWith('persons');
        $this->assertSame(3, $afterCreate['total'], 'a created person is visible on the next read');
        $this->assertSame(3, array_sum($afterCreate['details']['byEstekhdam']));

        $created = Person::query()->latest('id')->firstOrFail();
        $created->update(['u_id' => $this->foreign->id]);

        $afterMove = $this->reportDataWith('persons');
        $this->assertSame(2, $afterMove['total'], 'a person moved out of scope leaves the total');

        Person::query()->where('u_id', $this->grandchild->id)->firstOrFail()->delete();

        $this->assertSame(1, $this->reportDataWith('persons')['total'], 'a deleted person leaves the total');
    }

    public function test_estekhdam_rename_invalidates_the_cached_persons_report(): void
    {
        $type = Estekhdam::create(['name' => 'rename-me-estekhdam']);
        Person::factory()->create(['u_id' => $this->root->id, 'e_id' => $type->id]);

        $before = $this->reportDataWith('persons');
        $this->assertArrayHasKey('rename-me-estekhdam', $before['details']['byEstekhdam']);

        $this->assertCacheInvalidated('report_persons', fn () => $type->update(['name' => 'rename-me-estekhdam-renamed']));

        $after = $this->reportDataWith('persons');
        $this->assertArrayNotHasKey('rename-me-estekhdam', $after['details']['byEstekhdam'], 'the old label must not survive');
        $this->assertArrayHasKey('rename-me-estekhdam-renamed', $after['details']['byEstekhdam']);
    }

    public function test_tahsil_rename_invalidates_the_cached_persons_report(): void
    {
        $type = Tahsil::create(['name' => 'rename-me-tahsil']);
        Person::factory()->create(['u_id' => $this->root->id, 't_id' => $type->id]);

        $before = $this->reportDataWith('persons');
        $this->assertArrayHasKey('rename-me-tahsil', $before['details']['byTahsil']);

        $this->assertCacheInvalidated('report_persons', fn () => $type->update(['name' => 'rename-me-tahsil-renamed']));

        $after = $this->reportDataWith('persons');
        $this->assertArrayNotHasKey('rename-me-tahsil', $after['details']['byTahsil'], 'the old label must not survive');
        $this->assertArrayHasKey('rename-me-tahsil-renamed', $after['details']['byTahsil']);
    }

    public function test_semat_rename_invalidates_the_cached_persons_report(): void
    {
        $type = Semat::create(['name' => 'rename-me-semat']);
        Person::factory()->create(['u_id' => $this->root->id, 's_id' => $type->id]);

        $before = $this->reportDataWith('persons');
        $this->assertArrayHasKey('rename-me-semat', $before['details']['bySemat']);

        $this->assertCacheInvalidated('report_persons', fn () => $type->update(['name' => 'rename-me-semat-renamed']));

        $after = $this->reportDataWith('persons');
        $this->assertArrayNotHasKey('rename-me-semat', $after['details']['bySemat'], 'the old label must not survive');
        $this->assertArrayHasKey('rename-me-semat-renamed', $after['details']['bySemat']);
    }

    // ------------------------------------------------------------------
    // Aggregate shape: no cloned per-bucket counts.
    // ------------------------------------------------------------------

    public function test_todo_report_runs_no_cloned_counts(): void
    {
        // The mount render warms the default key; force the miss so the SQL is
        // observable.
        app(CacheInvalidationServiceInterface::class)->increment('report_todos');

        $sql = $this->captureSql(fn () => $this->reportDataWith('todos'));
        $todoSql = $this->tableSql($sql, 'todos');

        // byDay series + byUnit group-by + total count: three reads, and no
        // per-bucket cloned count() queries.
        $this->assertLessThanOrEqual(3, count($todoSql), 'daily series + byUnit + total');
        $this->assertSame([], array_values(array_filter(
            $todoSql,
            fn (string $statement): bool => preg_match('/count\(\*\)\s+filter\s*\(\s*where/i', $statement) === 1,
        )), 'todos have no conditional-aggregate buckets');
    }

    public function test_todo_report_query_budget_is_calibrated_to_the_aggregate_shape(): void
    {
        // Force a cold report entry without resetting the `unit_hierarchy`
        // version: that would invalidate AccessService's request memo and add
        // a recursive-CTE query to the measurement.
        app(CacheInvalidationServiceInterface::class)->increment('report_todos');

        $measured = [];
        DB::listen(function ($query) use (&$measured): void {
            $measured[] = $query->sql;
        });

        $data = $this->reportDataWith('todos');

        $reportSql = array_merge(
            $this->tableSql($measured, 'todos'),
            $this->tableSql($measured, 'units'),
        );

        // byDay series + byUnit group-by + eager unit labels + total count.
        $this->assertSame(4, count($reportSql), 'todo report ran '.count($reportSql)." queries:\n".implode("\n---\n", $reportSql));
        $this->assertSame(2, $data['total']);
    }

    // ------------------------------------------------------------------
    // Cache: hit, key completeness, invalidation.
    // ------------------------------------------------------------------

    public function test_repeated_todo_report_reads_hit_the_cache_and_run_no_report_queries(): void
    {
        $this->reportDataWith('todos');

        $sql = $this->captureSql(fn () => $this->reportDataWith('todos'));
        $reportSql = array_merge(
            $this->tableSql($sql, 'todos'),
            $this->tableSql($sql, 'units'),
        );

        $this->assertSame([], $reportSql, 'a cache hit must not run a report query');
    }

    public function test_equal_length_ranges_units_and_statuses_build_distinct_cache_keys(): void
    {
        // Two 11-day windows with the same day count but different totals.
        $recent = $this->reportDataWith('todos', [
            'dateFrom' => $this->jalali(now()->subDays(10)),
            'dateTo' => $this->jalali(now()),
        ]);
        $older = $this->reportDataWith('todos', [
            'dateFrom' => $this->jalali(now()->subDays(30)),
            'dateTo' => $this->jalali(now()->subDays(20)),
        ]);
        $this->assertSame(2, $recent['total']);
        $this->assertSame(0, $older['total'], 'same day count, different range — must not reuse the entry');

        $root = $this->reportDataWith('todos', ['unitId' => $this->root->id]);
        $child = $this->reportDataWith('todos', ['unitId' => $this->child->id]);
        $this->assertSame(2, $root['total'], 'the root subtree includes the child');
        $this->assertSame(1, $child['total'], 'same range, different unit');

        $completed = $this->reportDataWith('todos', ['statusFilter' => 'completed']);
        $overdue = $this->reportDataWith('todos', ['statusFilter' => 'overdue']);
        $this->assertSame(1, $completed['total'], 'Todo2');
        $this->assertSame(1, $overdue['total'], 'Todo1 — same range, different status');
    }

    public function test_todo_writes_invalidate_the_cached_report(): void
    {
        $this->assertSame(2, $this->reportDataWith('todos')['total']);

        $this->assertCacheInvalidated('report_todos', fn () => Todo::factory()->create([
            'unit_id' => $this->root->id,
            'is_completed' => false,
            'end_at' => null,
            'start_at' => now(),
        ]));

        $afterCreate = $this->reportDataWith('todos');
        $this->assertSame(3, $afterCreate['total']);
        $this->assertSame(2, $afterCreate['byUnit']['root-unit ('.$this->root->id.')']);

        Todo::query()->where('title', 'Todo2')->firstOrFail()->delete();
        $this->assertSame(2, $this->reportDataWith('todos')['total'], 'a deleted todo leaves the total');
    }

    public function test_renaming_a_unit_refreshes_the_cached_unit_labels(): void
    {
        $before = $this->reportDataWith('todos');
        $this->assertArrayHasKey('root-unit ('.$this->root->id.')', $before['byUnit']);

        $this->root->update(['name' => 'root-unit-renamed']);

        $after = $this->reportDataWith('todos');
        $this->assertArrayNotHasKey('root-unit ('.$this->root->id.')', $after['byUnit'], 'the old label must not survive');
        $this->assertSame(1, $after['byUnit']['root-unit-renamed ('.$this->root->id.')']);
    }
}
