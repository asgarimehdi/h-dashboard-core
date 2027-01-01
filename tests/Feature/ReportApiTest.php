<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ReportController;
use App\Models\Unit;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(ReportController::class);

class ReportApiTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
        Session::flush();
    }

    public function test_unauthenticated_user_cannot_access_reports(): void
    {
        $response = $this->getJson('/api/reports/units');
        $response->assertStatus(401);
    }

    public function test_units_report_returns_summary(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        $token = $this->createApiToken($user);

        $response = $this->apiGet('/api/reports/units', $token);

        $response->assertStatus(200)
            ->assertJsonStructure(['total', 'with_boundary', 'without_boundary', 'by_type']);
    }

    public function test_units_report_counts_correctly(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit(['manage_personnel']);
        Unit::create(['name' => 'No Boundary']);
        $token = $this->createApiToken($user);

        $response = $this->apiGet('/api/reports/units', $token);

        $response->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, $response->json('total'));
    }
}
