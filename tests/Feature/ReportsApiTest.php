<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ReportController;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(ReportController::class);

class ReportsApiTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    protected function createApiUser(): array
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(permissions: ['manage_personnel']);
        Session::put('current_unit_id', $unit->id);

        return ['user' => $user, 'unit' => $unit];
    }

    protected function authenticateAsUser(User $user): string
    {
        return $user->createToken('test-token', $user->getApiTokenAbilities())->plainTextToken;
    }

    // --- /api/reports/units ---

    public function test_units_report_requires_auth(): void
    {
        $this->getJson('/api/reports/units')->assertStatus(401);
    }

    public function test_units_report_returns_statistics(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createApiUser();
        $token = $this->authenticateAsUser($user);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/reports/units');

        $response->assertOk()
            ->assertJsonStructure([
                'total',
                'with_boundary',
                'without_boundary',
                'by_type',
            ]);
    }

    public function test_units_report_respects_organizational_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createApiUser();
        $otherUnit = Unit::create(['name' => 'واحد دیگر']);
        $token = $this->authenticateAsUser($user);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/reports/units');

        $data = $response->json();
        $this->assertEquals(1, $data['total']);
    }

    // --- /api/reports/todos ---

    public function test_todos_report_requires_auth(): void
    {
        $this->getJson('/api/reports/todos')->assertStatus(401);
    }

    public function test_todos_report_returns_statistics(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createApiUser();
        Todo::factory()->completed()->create(['unit_id' => $unit->id]);
        Todo::factory()->pending()->create(['unit_id' => $unit->id]);
        $token = $this->authenticateAsUser($user);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/reports/todos');

        $response->assertOk()
            ->assertJsonStructure([
                'completed',
                'pending',
                'overdue',
                'by_day',
                'by_unit',
            ]);

        $data = $response->json();
        $this->assertEquals(1, $data['completed']);
        $this->assertEquals(1, $data['pending']);
    }

    public function test_todos_report_counts_overdue(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createApiUser();
        Todo::factory()->overdue()->create(['unit_id' => $unit->id]);
        $token = $this->authenticateAsUser($user);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/reports/todos');

        $data = $response->json();
        $this->assertGreaterThanOrEqual(1, $data['overdue']);
    }

    public function test_todos_report_respects_scope(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createApiUser();
        $otherUnit = Unit::create(['name' => 'واحد دیگر']);

        Todo::factory()->pending()->create(['unit_id' => $unit->id]);
        Todo::factory()->pending()->create(['unit_id' => $otherUnit->id]);

        $token = $this->authenticateAsUser($user);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/reports/todos');

        $response->assertOk();
        $data = $response->json();
        $this->assertEquals(1, $data['pending']);
        $this->assertEquals(0, $data['completed']);
        $this->assertSame(1, array_sum($data['by_unit']));
    }

    public function test_todos_report_by_day_covers_the_default_window(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createApiUser();
        Todo::factory()->pending()->create([
            'unit_id' => $unit->id,
            'start_at' => now(),
            'end_at' => now()->addDay(),
        ]);
        $token = $this->authenticateAsUser($user);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/reports/todos');

        $response->assertOk();
        $byDay = $response->json('by_day');
        $this->assertCount(30, $byDay);
        $this->assertSame(1, array_sum(array_column($byDay, 'count')));
    }
}
