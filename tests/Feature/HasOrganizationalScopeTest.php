<?php

namespace Tests\Feature;

use App\Models\Person;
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

        $myPerson = Person::factory()->create(['u_id' => $unit->id]);
        Person::factory()->create(['u_id' => $otherUnit->id]);

        $this->actingAs($user);
        $persons = Person::accessible(unitColumn: 'u_id')->get();

        // The acting user's own person row is in scope too.
        $this->assertCount(2, $persons);
        $this->assertTrue($persons->contains('id', $myPerson->id));
    }

    public function test_accessible_scope_filters_persons_by_unit(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $unit = $user->units()->first();
        Session::put('current_unit_id', $unit->id);

        $otherUnit = Unit::create(['name' => 'واحد دیگر']);
        Person::factory()->create(['u_id' => $unit->id]);
        Person::factory()->create(['u_id' => $otherUnit->id]);

        $this->actingAs($user);
        $persons = Person::accessible(unitColumn: 'u_id')->get();

        $this->assertCount(2, $persons);
    }

    public function test_accessible_scope_includes_child_units(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $unit = $user->units()->first();
        $childUnit = Unit::create(['name' => 'فرزند', 'parent_id' => $unit->id]);
        Session::put('current_unit_id', $unit->id);

        Person::factory()->create(['u_id' => $unit->id]);
        Person::factory()->create(['u_id' => $childUnit->id]);

        $this->actingAs($user);
        $persons = Person::accessible(unitColumn: 'u_id')->get();

        $this->assertCount(3, $persons);
    }

    public function test_accessible_scope_excludes_other_branches(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $unit = $user->units()->first();
        $otherUnit = Unit::create(['name' => 'شاخه دیگر']);
        Session::put('current_unit_id', $unit->id);

        Person::factory()->create(['u_id' => $unit->id]);
        Person::factory()->create(['u_id' => $otherUnit->id]);

        $this->actingAs($user);
        $persons = Person::accessible(unitColumn: 'u_id')->get();

        $this->assertCount(2, $persons);
    }

    public function test_accessible_scope_with_related_loading(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $unit = $user->units()->first();
        Session::put('current_unit_id', $unit->id);

        Person::factory()->create(['u_id' => $unit->id]);

        $this->actingAs($user);
        $persons = Person::accessible(unitColumn: 'u_id', withRelated: true)->get();

        $this->assertCount(2, $persons);
        $this->assertTrue($persons->first()->relationLoaded('unit'));
    }
}
