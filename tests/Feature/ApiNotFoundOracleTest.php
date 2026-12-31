<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\HrStatsController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OrgChartController;
use App\Http\Controllers\Api\PersonController;
use App\Http\Controllers\Api\TodoController;
use App\Http\Controllers\Api\UnitController;
use App\Models\Notification;
use App\Models\Person;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Testing\TestResponse;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2287: API 404 must not be a record-existence oracle.
 *
 * An out-of-scope READ answered 404 with a resource-specific message
 * ("Unit not accessible.", ...) while a missing
 * record answered 404 "Not Found", letting a caller tell the two apart.
 * Every API 404 now carries the identical generic body, in debug too.
 */
covers(
    UnitController::class,
    PersonController::class,
    TodoController::class,
    NotificationController::class,
    OrgChartController::class,
    HrStatsController::class,
);

class ApiNotFoundOracleTest extends TestCase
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
     * @return array{0: User, 1: string}
     */
    private function caller(array $permissions, array $abilities): array
    {
        ['user' => $user] = $this->createUserWithUnit($permissions);

        return [$user, $this->createApiToken($user, $abilities)];
    }

    /**
     * Pin both the status and the exact body: out-of-scope and missing must
     * be byte-for-byte the same generic 404.
     */
    private function assertSameGenericNotFound(TestResponse $outOfScope, TestResponse $missing): void
    {
        $outOfScope->assertNotFound();
        $missing->assertNotFound();

        $outOfScope->assertExactJson(['message' => 'Not Found']);
        $missing->assertExactJson(['message' => 'Not Found']);

        $this->assertSame($missing->json(), $outOfScope->json());
    }

    public function test_unit_show_out_of_scope_is_indistinguishable_from_missing(): void
    {
        [, $token] = $this->caller(['organization'], ['units:read']);
        $foreignUnit = Unit::factory()->create();

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/units/{$foreignUnit->id}", $token),
            $this->apiGet('/api/units/999999', $token),
        );
    }

    public function test_person_show_out_of_scope_is_indistinguishable_from_missing(): void
    {
        [, $token] = $this->caller(['manage_personnel'], ['persons:read']);
        $foreignUnit = Unit::factory()->create();
        $foreignPerson = Person::factory()->create(['u_id' => $foreignUnit->id]);

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/persons/{$foreignPerson->n_code}", $token),
            $this->apiGet('/api/persons/9999999999', $token),
        );
    }

    public function test_todo_show_out_of_scope_is_indistinguishable_from_missing(): void
    {
        [, $token] = $this->caller(['calendar'], ['todos:read']);
        $foreignUnit = Unit::factory()->create();
        $foreignTodo = Todo::factory()->create(['unit_id' => $foreignUnit->id]);

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/todos/{$foreignTodo->id}", $token),
            $this->apiGet('/api/todos/999999', $token),
        );
    }

    public function test_notification_mark_read_foreign_is_indistinguishable_from_missing(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['calendar']);
        $token = $this->createApiToken($user, ['notifications:write']);

        $foreign = Notification::factory()->create(['is_read' => false]);
        $this->assertNotSame($user->id, $foreign->user_id);

        $this->assertSameGenericNotFound(
            $this->apiPost("/api/notifications/{$foreign->id}/read", [], $token),
            $this->apiPost('/api/notifications/999999/read', [], $token),
        );

        $this->assertFalse($foreign->fresh()->is_read);
    }

    public function test_hr_reads_out_of_scope_are_indistinguishable_from_missing(): void
    {
        [, $token] = $this->caller(['view_hr_dashboard'], ['hr:read']);
        $foreignUnit = Unit::factory()->create();
        $foreignPerson = Person::factory()->create(['u_id' => $foreignUnit->id]);

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/hr/org-chart/subtree/{$foreignUnit->id}", $token),
            $this->apiGet('/api/hr/org-chart/subtree/999999', $token),
        );

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/hr/personnel/{$foreignPerson->n_code}", $token),
            $this->apiGet('/api/hr/personnel/9999999999', $token),
        );
    }

    /**
     * #2287 follow-up: write-path race branches that re-check the row under a
     * lock must not become an existence oracle either. Simulate the race
     * deterministically by removing the bound row right after the route
     * model binding SELECT, before the controller's locked re-read.
     */
    public function test_person_update_locked_missing_branch_answers_generic_404(): void
    {
        ['user' => $user, 'unit' => $ownUnit] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->createApiToken($user, ['persons:read', 'persons:write']);
        $person = Person::factory()->create(['u_id' => $ownUnit->id]);

        $response = $this->deleteRowAfterBindingSelect(
            'persons',
            $person->id,
            fn () => $this->apiPut("/api/persons/{$person->n_code}", ['f_name' => 'Edited after delete'], $token),
        );

        $response->assertNotFound()
            ->assertExactJson(['message' => 'Not Found']);
        $this->assertDatabaseMissing('persons', ['id' => $person->id]);
    }

    public function test_todo_update_locked_missing_branch_answers_pinned_422(): void
    {
        ['user' => $user, 'unit' => $ownUnit] = $this->createUserWithUnit(['calendar']);
        $token = $this->createApiToken($user, ['todos:read', 'todos:write']);
        $todo = Todo::factory()->create(['unit_id' => $ownUnit->id, 'user_id' => $user->id]);

        $response = $this->deleteRowAfterBindingSelect(
            'todos',
            $todo->id,
            fn () => $this->apiPut("/api/todos/{$todo->id}", ['title' => 'Edited after delete'], $token),
        );

        // Preserved contract: a todo deleted under the lock is a 422, and it
        // is the same answer whatever the row held before it vanished.
        $response->assertStatus(422)
            ->assertExactJson(['message' => 'Todo no longer exists.']);
        $this->assertDatabaseMissing('todos', ['id' => $todo->id]);
    }

    public function test_todo_toggle_locked_missing_branch_answers_pinned_422(): void
    {
        ['user' => $user, 'unit' => $ownUnit] = $this->createUserWithUnit(['calendar']);
        $token = $this->createApiToken($user, ['todos:read', 'todos:write']);
        $todo = Todo::factory()->create(['unit_id' => $ownUnit->id, 'user_id' => $user->id]);

        $response = $this->deleteRowAfterBindingSelect(
            'todos',
            $todo->id,
            fn () => $this->apiPost("/api/todos/{$todo->id}/toggle-complete", [], $token),
        );

        $response->assertStatus(422)
            ->assertExactJson(['message' => 'Todo no longer exists.']);
        $this->assertDatabaseMissing('todos', ['id' => $todo->id]);
    }

    public function test_todo_destroy_locked_missing_branch_stays_idempotent(): void
    {
        ['user' => $user, 'unit' => $ownUnit] = $this->createUserWithUnit(['calendar']);
        $token = $this->createApiToken($user, ['todos:read', 'todos:write']);
        $todo = Todo::factory()->create(['unit_id' => $ownUnit->id, 'user_id' => $user->id]);

        $response = $this->deleteRowAfterBindingSelect(
            'todos',
            $todo->id,
            fn () => $this->apiDelete("/api/todos/{$todo->id}", $token),
        );

        // Already gone is the destroy goal state: idempotent success, the
        // same answer a completed delete gives.
        $response->assertOk()
            ->assertExactJson(['success' => true, 'message' => 'Todo deleted successfully']);
        $this->assertDatabaseMissing('todos', ['id' => $todo->id]);
    }

    private function deleteRowAfterBindingSelect(string $table, int $id, \Closure $request): TestResponse
    {
        $deleted = false;
        DB::listen(function ($query) use (&$deleted, $table, $id): void {
            if ($deleted) {
                return;
            }

            $sql = strtolower(ltrim($query->sql));
            if (! str_starts_with($sql, 'select') || ! str_contains($sql, 'from "'.$table.'"')) {
                return;
            }

            $deleted = true;
            DB::table($table)->where('id', $id)->delete();
        });

        $this->forgetGuards();
        $response = $request();

        $this->assertTrue($deleted, "the binding SELECT on {$table} never ran");

        return $response;
    }

    /**
     * Debug mode must not re-open the oracle: previously the API 404 handler
     * returned the exception message plus class in debug, and abort(404, ...)
     * call sites passed resource-specific messages.
     */
    public function test_api_404_stays_generic_in_debug_mode(): void
    {
        config(['app.debug' => true]);

        ['user' => $user] = $this->createUserWithUnit(['organization', 'manage_personnel']);
        $unitsToken = $this->createApiToken($user, ['units:read']);
        $personsToken = $this->createApiToken($user, ['persons:read']);

        $foreignUnit = Unit::factory()->create();
        $foreignPerson = Person::factory()->create(['u_id' => $foreignUnit->id]);

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/units/{$foreignUnit->id}", $unitsToken),
            $this->apiGet('/api/units/999999', $unitsToken),
        );

        $this->assertSameGenericNotFound(
            $this->apiGet("/api/persons/{$foreignPerson->n_code}", $personsToken),
            $this->apiGet('/api/persons/9999999999', $personsToken),
        );
    }
}
