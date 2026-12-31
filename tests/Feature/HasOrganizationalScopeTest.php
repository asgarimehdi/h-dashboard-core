<?php

namespace Tests\Feature;

use App\Models\Todo;
use App\Models\Unit;
use App\Traits\HasOrganizationalScope;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(HasOrganizationalScope::class);

class HasOrganizationalScopeTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    public function test_accessible_scope_returns_only_the_in_scope_row(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $unit = $user->units()->first();
        Session::put('current_unit_id', $unit->id);

        $otherUnit = Unit::create(['name' => 'واحد دیگر']);

        $myTodo = Todo::factory()->create(['unit_id' => $unit->id, 'title' => 'وظیفه من']);
        Todo::factory()->create(['unit_id' => $otherUnit->id, 'title' => 'وظیفه دیگری']);

        $this->actingAs($user);
        $todos = Todo::accessible()->get();

        $this->assertCount(1, $todos);
        $this->assertEquals($myTodo->id, $todos->first()->id);
    }

    public function test_accessible_scope_filters_todos_by_unit(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $unit = $user->units()->first();
        Session::put('current_unit_id', $unit->id);

        $otherUnit = Unit::create(['name' => 'واحد دیگر']);
        Todo::factory()->create(['unit_id' => $unit->id, 'title' => 'وظیفه من']);
        Todo::factory()->create(['unit_id' => $otherUnit->id, 'title' => 'وظیفه دیگری']);

        $this->actingAs($user);
        $todos = Todo::accessible()->get();

        $this->assertCount(1, $todos);
    }

    public function test_accessible_scope_includes_child_units(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $unit = $user->units()->first();
        $childUnit = Unit::create(['name' => 'فرزند', 'parent_id' => $unit->id]);
        Session::put('current_unit_id', $unit->id);

        Todo::factory()->create(['unit_id' => $unit->id, 'title' => 'والد']);
        Todo::factory()->create(['unit_id' => $childUnit->id, 'title' => 'فرزند']);

        $this->actingAs($user);
        $todos = Todo::accessible()->get();

        $this->assertCount(2, $todos);
    }

    public function test_accessible_scope_excludes_other_branches(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $unit = $user->units()->first();
        $otherUnit = Unit::create(['name' => 'شاخه دیگر']);
        Session::put('current_unit_id', $unit->id);

        Todo::factory()->create(['unit_id' => $unit->id, 'title' => 'واحد من']);
        Todo::factory()->create(['unit_id' => $otherUnit->id, 'title' => 'واحد دیگر']);

        $this->actingAs($user);
        $todos = Todo::accessible()->get();

        $this->assertCount(1, $todos);
    }

    public function test_accessible_scope_with_related_loading(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $unit = $user->units()->first();
        Session::put('current_unit_id', $unit->id);

        Todo::factory()->create(['unit_id' => $unit->id, 'title' => 'وظیفه']);

        $this->actingAs($user);
        $todos = Todo::accessible(unitColumn: 'unit_id', withRelated: true)->get();

        $this->assertCount(1, $todos);
        $this->assertTrue($todos->first()->relationLoaded('unit'));
    }
}
