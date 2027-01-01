<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ReportController;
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
}
