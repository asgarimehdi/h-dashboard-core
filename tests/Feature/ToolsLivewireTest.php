<?php

namespace Tests\Feature;

use App\Jobs\ArchiveActivityLogsJob;
use App\Models\ActivityLog;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

#[CoversNothing]

class ToolsLivewireTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    // ==================== Page load ====================

    public function test_tools_page_loads_for_authorized_user(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_users']);
        $this->actingAs($user);

        Livewire::test('tools.tools')
            ->assertStatus(200);
    }

    public function test_tools_page_requires_auth(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_users']);
        $this->actingAs($user);

        // /tools is protected by unit_context middleware (requires session unit)
        $this->get('/tools')->assertStatus(200);
    }

    public function test_guest_redirected_from_tools(): void
    {
        $this->get('/tools')->assertRedirect('/login');
    }

    // ==================== Mount / stats ====================

    public function test_tools_mount_populates_stats(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_users']);
        $this->actingAs($user);

        Livewire::test('tools.tools')
            ->assertSet('stats.old_activities', 0)
            ->assertSet('stats.total_activities', 0);
    }

    public function test_tools_mount_reflects_old_activities(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_users']);

        // An activity log past the 90-day window, owned by a user inside
        // the scope.
        ActivityLog::create([
            'user_id' => $user->id,
            'type' => 'test',
            'description' => 'قدیمی',
        ]);
        DB::table('activity_logs')->where('description', 'قدیمی')->update(['created_at' => now()->subDays(120)]);

        $this->actingAs($user);

        Livewire::test('tools.tools')
            ->assertSet('stats.old_activities', 1)
            ->assertSet('stats.total_activities', 1);
    }

    // ==================== Clean activities ====================

    public function test_clean_activities_deletes_old_logs(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_users']);
        $this->actingAs($user);

        ActivityLog::create([
            'user_id' => $user->id,
            'type' => 'test',
            'description' => 'قدیمی',
        ]);
        // Manually backdate because ActivityLogService sets now()
        DB::table('activity_logs')->where('description', 'قدیمی')->update(['created_at' => now()->subDays(120)]);

        Livewire::test('tools.tools')
            ->set('activityDays', 90)
            ->call('cleanActivities');

        $this->assertDatabaseMissing('activity_logs', ['description' => 'قدیمی']);
    }

    // Issue #950 — the button's blast radius must match the counters above it.
    //
    // Both counters on this page are computed from `accessibleUnitIds()`, but
    // `cleanActivities()` dispatched the job with NO $unitIds, and the job's
    // `$unitIds ?: allUnitIds()` fallback (#836) turned a click on ONE unit's
    // number into a delete across EVERY unit in the organization.
    //
    // Two independent units (UnitFactory always writes parent_id = null, so B
    // is not a descendant of A and cannot leak into A's scope).

    public function test_clean_activities_leaves_other_units_logs_untouched(): void
    {
        ['user' => $actor, 'unit' => $unitA] = $this->createUserWithUnit(['manage_users']);
        ['user' => $otherUser, 'unit' => $unitB] = $this->createUserWithUnit();

        // createUserWithUnit() re-points the session at the unit it just made;
        // put the actor back in charge of unit A only.
        Session::put('current_unit_id', $unitA->id);
        $this->assertNotSame($unitA->id, $unitB->id);

        ActivityLog::create(['user_id' => $actor->id, 'type' => 'test', 'description' => 'لاگ واحد الف']);
        ActivityLog::create(['user_id' => $otherUser->id, 'type' => 'test', 'description' => 'لاگ واحد ب']);
        DB::table('activity_logs')->update(['created_at' => now()->subDays(120)]);

        $this->actingAs($actor);

        Livewire::test('tools.tools')
            ->set('activityDays', 90)
            ->call('cleanActivities');

        // In scope → deleted.
        $this->assertDatabaseMissing('activity_logs', ['description' => 'لاگ واحد الف']);
        // Out of scope → must survive. This is the assertion that fails today.
        $this->assertDatabaseHas('activity_logs', ['description' => 'لاگ واحد ب']);
    }

    // Issue #950, git-confirm constraint (1): an EMPTY scope must not dispatch.
    // The job treats an empty array as "org-wide" (#836), so passing `[]` would
    // delete the whole organization's logs — the exact fail-open trap this repo
    // already has three spellings of (see AGENTS.md, Access Control).

    public function test_clean_activities_does_not_dispatch_without_unit_scope(): void
    {
        Queue::fake();

        ['user' => $user] = $this->createUserWithUnit(['manage_users']);
        $this->actingAsScopelessUser($user);

        ActivityLog::create(['user_id' => $user->id, 'type' => 'test', 'description' => 'قدیمی']);
        DB::table('activity_logs')->where('description', 'قدیمی')->update(['created_at' => now()->subDays(120)]);

        Livewire::test('tools.tools')
            ->set('activityDays', 90)
            ->call('cleanActivities');

        Queue::assertNotPushed(ArchiveActivityLogsJob::class);
        $this->assertDatabaseHas('activity_logs', ['description' => 'قدیمی']);
    }

    /**
     * Issue #1887 / #950 — the counters and the purge must use the same user
     * set: `person.u_id` OR a `user_units` membership row, soft-deleted
     * accounts included. A pivot-only member of the scoped unit is counted
     * and swept even when their `person.u_id` points elsewhere.
     */
    public function test_tools_stats_and_purge_cover_user_units_only_member(): void
    {
        ['user' => $actor, 'unit' => $unitA] = $this->createUserWithUnit(['manage_users']);
        $unitB = Unit::factory()->create();

        $member = User::factory()->create();
        $member->person->update(['u_id' => $unitB->id]);
        $member->units()->attach($unitA->id, ['role' => 'staff', 'is_primary' => false]);

        ActivityLog::create(['user_id' => $member->id, 'type' => 'test', 'description' => 'لاگ عضو پیوت']);
        DB::table('activity_logs')->where('description', 'لاگ عضو پیوت')->update(['created_at' => now()->subDays(120)]);

        Session::put('current_unit_id', $unitA->id);
        $this->actingAs($actor);

        Livewire::test('tools.tools')
            ->assertSet('stats.old_activities', 1)
            ->set('activityDays', 90)
            ->call('cleanActivities');

        $this->assertDatabaseMissing('activity_logs', ['description' => 'لاگ عضو پیوت']);
    }

    /**
     * Issue #1887 / #950 — the union must not over-count: a member of a
     * different unit (person.u_id and pivot both point at unit B) stays out
     * of unit A's counters and out of unit A's purge.
     */
    public function test_tools_stats_do_not_count_other_units_pivot_only_member(): void
    {
        ['user' => $actor, 'unit' => $unitA] = $this->createUserWithUnit(['manage_users']);
        $unitB = Unit::factory()->create();

        $member = User::factory()->create();
        $member->person->update(['u_id' => $unitB->id]);
        $member->units()->attach($unitB->id, ['role' => 'staff', 'is_primary' => false]);

        ActivityLog::create(['user_id' => $member->id, 'type' => 'test', 'description' => 'لاگ عضو واحد ب']);
        DB::table('activity_logs')->where('description', 'لاگ عضو واحد ب')->update(['created_at' => now()->subDays(120)]);

        Session::put('current_unit_id', $unitA->id);
        $this->actingAs($actor);

        Livewire::test('tools.tools')
            ->assertSet('stats.old_activities', 0)
            ->set('activityDays', 90)
            ->call('cleanActivities');

        $this->assertDatabaseHas('activity_logs', ['description' => 'لاگ عضو واحد ب']);
    }

    /**
     * Issue #950 — act as a user that holds `manage_users` but has NO unit scope.
     *
     * `accessibleUnitIds()` legitimately returns `[]` when there is no session
     * unit, no `user_units` row and no `person.u_id`. That account is allowed
     * through `ValidateUnitContext`, so the page renders — with all-zero
     * counters — and its buttons must refuse to fire rather than fall through
     * to the job's org-wide branch.
     */
    private function actingAsScopelessUser(User $user): void
    {
        $user->units()->detach();
        $user->person->update(['u_id' => null]);
        Session::forget('current_unit_id');

        $this->assertSame([], app(AccessService::class)->accessibleUnitIds(),
            'Precondition: the actor really has an empty unit scope.');

        $this->actingAs($user->fresh());
    }

    // ==================== Validation ====================

    public function test_clean_activities_validates_days_range(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_users']);
        $this->actingAs($user);

        Livewire::test('tools.tools')
            ->set('activityDays', 5)
            ->call('cleanActivities')
            ->assertHasErrors(['activityDays']);
    }
}
