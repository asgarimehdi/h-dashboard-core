<?php

namespace Tests\Feature;

use App\Models\MaintenanceSchedule;
use App\Models\Todo;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(Todo::class);

/**
 * The dashboard's todo tiles must agree: total = pending + completed, over
 * the same scoped set. The regression shape is a maintenance schedule coming
 * due — the unattended command writes its todo into the scope — alongside a
 * manually created pending todo and a completed one, so the equality is not
 * vacuously true for a single-row scope.
 */
class DashboardPriorityBucketsTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    public function test_todo_tiles_sum_to_total_with_a_generated_maintenance_todo(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createUserWithUnit();
        $this->actingAs($user);

        MaintenanceSchedule::create([
            'unit_id' => $unit->id,
            'title' => 'Nightly generator check',
            'frequency' => 'monthly',
            'next_due_at' => now()->subDay(),
        ]);
        $this->artisan('maintenance:generate-due')->assertExitCode(0);

        // A second pending todo, so the equality is not vacuous.
        Todo::factory()->pending()->create(['unit_id' => $unit->id]);

        // A completed todo: counted in the total and the completed tile only.
        Todo::factory()->completed()->create(['unit_id' => $unit->id]);

        $component = Livewire::test('dashboard');

        $this->assertSame(3, $component->get('totalTodos'));
        $this->assertSame(2, $component->get('pendingTodos'));
        $this->assertSame(1, $component->get('completedTodos'));
        $this->assertSame(
            $component->get('totalTodos'),
            $component->get('pendingTodos') + $component->get('completedTodos')
        );
    }
}
