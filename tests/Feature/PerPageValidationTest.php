<?php

namespace Tests\Feature;

use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #894 — every paginated API endpoint capped `per_page` from ABOVE only.
 *
 * `min((int) $per_page, 100)` bounds the upper side and nothing else. A negative
 * value is truthy, so it passes `Eloquent\Builder::paginate()`'s
 * `?: $this->model->getPerPage()` fallback, reaches `forPage()`, and
 * `limit(-1)` is dropped by the query builder — the emitted SQL loses its LIMIT
 * clause entirely and returns the whole scoped table.
 *
 * The contract is **422, not a silent clamp**, matching the house pattern in
 * `ReportController::days()` + `app/Rules/ReportDays.php`. The existing
 * `min(...)` expressions stay as defence in depth.
 *
 * These live in their own file rather than the per-controller API tests so one
 * place documents the shared rule; the named existing test
 * (`UnitApiTest::test_pagination_per_page_is_limited`) is extended
 * separately with a row-count assertion, which is the weakness it had.
 */
class PerPageValidationTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * Every endpoint that reads `per_page`, with the permission + token ability
     * its route requires and the cap it enforces.
     *
     * The notifications list is exercised separately because its route has
     * no permission gate, only the `notifications:read` ability.
     *
     * @return array<string, array{0: string, 1: string, 2: array<int, string>}>
     */
    public static function endpointProvider(): array
    {
        return [
            'units' => ['/api/units', 'organization', ['units:read']],
            'todos' => ['/api/todos', 'calendar', ['todos:read']],
            'persons' => ['/api/persons', 'kargozini', ['persons:read']],
            'hr personnel' => ['/api/hr/personnel', 'view_hr_dashboard', ['hr:read']],
        ];
    }

    /**
     * A negative `per_page` must be refused with 422, not silently answer with
     * the whole scoped table.
     */
    #[DataProvider('endpointProvider')]
    public function test_negative_per_page_is_rejected(string $endpoint, string $permission, array $abilities): void
    {
        $this->createUserWithUnit([$permission]);
        $token = $this->createApiToken(User::first(), $abilities);

        $response = $this->apiGet("{$endpoint}?per_page=-1", $token);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['per_page']);
    }

    /**
     * `per_page=0` is out of the same 1..MAX contract. Before the fix it was a
     * silent non-event (the model default of 15 won via `?:`); now the client
     * is told.
     */
    #[DataProvider('endpointProvider')]
    public function test_zero_per_page_is_rejected(string $endpoint, string $permission, array $abilities): void
    {
        $this->createUserWithUnit([$permission]);
        $token = $this->createApiToken(User::first(), $abilities);

        $this->apiGet("{$endpoint}?per_page=0", $token)->assertStatus(422);
    }

    /**
     * Above the cap is 422 too — the 422 contract replaces the silent clamp,
     * it does not merely add a lower bound.
     */
    #[DataProvider('endpointProvider')]
    public function test_per_page_above_the_cap_is_rejected(string $endpoint, string $permission, array $abilities): void
    {
        $this->createUserWithUnit([$permission]);
        $token = $this->createApiToken(User::first(), $abilities);

        $this->apiGet("{$endpoint}?per_page=1000", $token)->assertStatus(422);
    }

    /**
     * Every `per_page` endpoint rejects junk instead of falling back: units and
     * persons moved to the strict T4 contract in #2211, and #2293 completed the
     * remaining endpoints (todos, hr personnel, notifications).
     *
     * @return array<string, array{0: string, 1: string, 2: array<int, string>}>
     */
    public static function strictEndpointProvider(): array
    {
        return [
            'units' => ['/api/units', 'organization', ['units:read']],
            'todos' => ['/api/todos', 'calendar', ['todos:read']],
            'persons' => ['/api/persons', 'kargozini', ['persons:read']],
            'hr personnel' => ['/api/hr/personnel', 'view_hr_dashboard', ['hr:read']],
        ];
    }

    /**
     * Non-integer query values that used to slip through `PerPage` because
     * `is_numeric(true)` / `(int)` coercion or a silent fallback accepted them.
     *
     * @return array<string, array{0: string}>
     */
    public static function invalidPerPageQueryProvider(): array
    {
        return [
            'boolean true' => ['per_page=true'],
            'float' => ['per_page=1.5'],
            'quoted decimal' => ['per_page='.urlencode('"1.5"')],
            'malformed string' => ['per_page=abc'],
            'scientific notation' => ['per_page=1e2'],
            'array' => ['per_page[]=1'],
        ];
    }

    /**
     * T4 (#2211, #2293): every endpoint rejects boolean/float/decimal/exponent/
     * malformed/array input with 422 instead of falling back or coercing.
     */
    #[DataProvider('strictEndpointProvider')]
    public function test_non_strict_per_page_is_rejected_on_strict_endpoints(string $endpoint, string $permission, array $abilities): void
    {
        $this->createUserWithUnit([$permission]);
        $token = $this->createApiToken(User::first(), $abilities);

        foreach (self::invalidPerPageQueryProvider() as $label => [$query]) {
            $response = $this->apiGet("{$endpoint}?{$query}", $token);

            $this->assertSame(422, $response->status(), "{$endpoint} accepted {$label}");
            $response->assertJsonValidationErrors(['per_page']);
        }
    }

    /**
     * #2293: the notifications list has no permission gate, so it is
     * exercised separately from the flat endpoint provider.
     */
    #[DataProvider('invalidPerPageQueryProvider')]
    public function test_notifications_reject_non_strict_per_page(string $query): void
    {
        ['user' => $user] = $this->createUserWithUnit([]);
        $token = $this->createApiToken($user, ['notifications:read']);

        $response = $this->apiGet("/api/notifications?{$query}", $token);

        $this->assertSame(422, $response->status(), "notifications accepted {$query}");
        $response->assertJsonValidationErrors(['per_page']);
    }

    /**
     * The value that used to break it: `-1` returned the entire scoped table
     * with `meta.per_page = -1`. Pin the row count, not just the status — the
     * original tests asserted neither, which is how the defect survived.
     */
    public function test_negative_per_page_returns_no_rows_rather_than_the_whole_table(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['organization']);

        for ($i = 0; $i < 30; $i++) {
            Unit::create(['name' => "Unit {$i}", 'parent_id' => $unit->id]);
        }

        $token = $this->createApiToken(User::first(), ['units:read']);

        $this->apiGet('/api/units?per_page=-1', $token)
            ->assertStatus(422);

        // And a legitimate page is still bounded.
        $ok = $this->apiGet('/api/units?per_page=5', $token);
        $ok->assertStatus(200);
        $this->assertCount(5, $ok->json('data'));
    }

    /**
     * `initial_limit` carries the same defect and is the more dangerous site:
     * it calls `->limit()` directly, and the value is hashed into the cache key,
     * so each distinct negative minted a fresh full-scope entry.
     */
    public function test_negative_initial_limit_is_rejected(): void
    {
        ['unit' => $unit] = $this->createUserWithUnit(['view_hr_dashboard']);

        // Inside the caller's scope, so a `limit(-1)` really would return more
        // rows than the cap allows — the tree is rooted at reachable units.
        for ($i = 0; $i < 10; $i++) {
            Unit::create(['name' => "Child {$i}", 'parent_id' => $unit->id]);
        }

        $token = $this->createApiToken(User::first(), ['hr:read']);

        $this->apiGet('/api/hr/org-chart/expandable?initial_limit=-1', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['initial_limit']);
    }

    public function test_valid_initial_limit_is_unchanged(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['view_hr_dashboard']);

        // #1793: `initial_limit` counts scope-roots, and with current_unit_id
        // set the scope holds a single root. Attach extra root units and forget
        // the session unit so more than one root is in scope.
        foreach (['واحد ۲', 'واحد ۳'] as $name) {
            $extra = Unit::create(['name' => $name]);
            $user->units()->attach($extra->id, ['role' => 'staff', 'is_primary' => false]);
        }
        Session::forget('current_unit_id');

        $token = $this->createApiToken($user, ['hr:read']);

        $response = $this->apiGet('/api/hr/org-chart/expandable?initial_limit=2', $token);

        $response->assertStatus(200);
        $this->assertCount(2, $response->json('data'));
        $this->assertEquals(2, $response->json('meta.initial_limit'));
    }

    /**
     * The notifications list caps at 100, so it carries its own rule instance.
     */
    public function test_notifications_reject_an_out_of_range_per_page(): void
    {
        ['user' => $user] = $this->createUserWithUnit([]);
        $token = $this->createApiToken($user, ['notifications:read']);

        $this->apiGet('/api/notifications?per_page=-1', $token)
            ->assertStatus(422);

        // 101 is inside the rule but above this endpoint's own cap of 100.
        $this->apiGet('/api/notifications?per_page=101', $token)
            ->assertStatus(422);

        $this->apiGet('/api/notifications?per_page=10000', $token)
            ->assertStatus(422);

        $this->apiGet('/api/notifications?per_page=100', $token)
            ->assertStatus(200);
    }
}
