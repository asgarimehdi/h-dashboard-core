<?php

use App\Models\Unit;
use App\Models\UnitType;
use App\Services\AccessService;
use App\Support\OptionCatalog;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();

    ['user' => $this->actor, 'unit' => $this->actorUnit] = $this->createUserWithUnit([
        'manage_maintenance',
    ]);

    $this->actingAs($this->actor);
});

/**
 * Count SQL statements whose exact select list matches $sqlPrefix, and return a
 * reader. The select list is the discriminator: other reads of the same table
 * with a different column list must not be counted here.
 */
function option_cache_reads(string $sqlPrefix): Closure
{
    $reads = 0;

    DB::listen(function ($query) use (&$reads, $sqlPrefix): void {
        if (str_starts_with($query->sql, $sqlPrefix)) {
            $reads++;
        }
    });

    return static function () use (&$reads): int {
        return $reads;
    };
}

test('a warm maintenance search render does not re-read unit options', function () {
    $reads = option_cache_reads('select "id", "name", "is_active" from "units"');

    $component = Livewire::test('maintenance.index');
    $cold = $reads();
    expect($cold)->toBeGreaterThan(0);

    $component->set('search', 'تعمیر');

    expect($reads())->toBe($cold);
});

test('a warm maintenance re-render does not re-read unit options', function () {
    $reads = option_cache_reads('select "id", "name", "is_active" from "units"');

    $component = Livewire::test('maintenance.index');
    $cold = $reads();
    expect($cold)->toBeGreaterThan(0);

    $component->call('$refresh');

    expect($reads())->toBe($cold);
});

test('the active-only unit catalogue excludes an inactive base unit but keeps active descendants', function () {
    $child = Unit::factory()->create(['name' => 'واحد فعال ۱۷۶۱', 'parent_id' => $this->actorUnit->id]);
    Unit::factory()->create(['name' => 'واحد بیرون ۱۷۶۱']);

    $this->actorUnit->update(['name' => 'واحد خودی ۱۷۶۱', 'is_active' => false]);

    $ids = app(AccessService::class)->accessibleUnitIds();
    $labels = array_column(OptionCatalog::units($ids, true), 'label');

    expect($labels)->toContain($child->name)
        ->and($labels)->not->toContain('واحد خودی ۱۷۶۱')
        ->and($labels)->not->toContain('واحد بیرون ۱۷۶۱');
});

test('the maintenance unit picker keeps an inactive base unit', function () {
    $this->actorUnit->update(['name' => 'واحد خودی ۱۷۶۲', 'is_active' => false]);

    Livewire::test('maintenance.index')
        ->assertViewHas('unitOptions', fn ($options) => collect($options)->contains('label', 'واحد خودی ۱۷۶۲'));
});

test('a unit written after the cache is warm appears on the next maintenance render', function () {
    $component = Livewire::test('maintenance.index');

    Unit::create(['name' => 'واحد تازه ۱۷۶۲', 'parent_id' => $this->actorUnit->id]);

    $component->call('$refresh')
        ->assertViewHas('unitOptions', fn ($options) => collect($options)->contains('label', 'واحد تازه ۱۷۶۲'));
});

test('a unit renamed after the cache is warm appears in the direct catalogue', function () {
    $ids = [$this->actorUnit->id];
    OptionCatalog::units($ids, false);

    $this->actorUnit->update(['name' => 'واحد تازه ۱۷۶۱']);

    $labels = array_column(OptionCatalog::units($ids, false), 'label');

    expect($labels)->toContain('واحد تازه ۱۷۶۱');
});

test('a warmed wide scope never leaks unit options into a narrower scope', function () {
    ['user' => $wide, 'unit' => $wideUnit] = $this->createUserWithUnit(['manage_maintenance']);
    ['user' => $narrow, 'unit' => $narrowUnit] = $this->createUserWithUnit(['manage_maintenance']);

    $wideUnit->update(['name' => 'واحد گسترده ۱۷۶۱']);
    $narrowUnit->update(['name' => 'واحد محدود ۱۷۶۱']);

    $this->actingAs($wide);
    Session::put('current_unit_id', $wideUnit->id);
    Livewire::test('maintenance.index')->assertSee('واحد گسترده ۱۷۶۱');

    $this->actingAs($narrow);
    Session::put('current_unit_id', $narrowUnit->id);
    Livewire::test('maintenance.index')
        ->assertSee('واحد محدود ۱۷۶۱')
        ->assertDontSee('واحد گسترده ۱۷۶۱');
});

test('an empty scope does not inherit a warmed wider scope', function () {
    Livewire::test('maintenance.index')->assertSee($this->actorUnit->name);

    $this->actor->units()->detach();
    $this->actor->person?->update(['u_id' => null]);
    Session::forget('current_unit_id');
    app(AccessService::class)->clearCache($this->actor);

    expect(OptionCatalog::units([], false))->toBe([]);

    Livewire::test('maintenance.index')
        ->assertDontSee($this->actorUnit->name);
});

test('a unit write invalidates the catalogue and the two pickers stay separate', function () {
    $active = Unit::create(['name' => 'واحد فعال تازه ۱۷۶۱', 'parent_id' => $this->actorUnit->id, 'is_active' => true]);
    $retired = Unit::create(['name' => 'واحد بازنشسته ۱۷۶۱', 'parent_id' => $this->actorUnit->id, 'is_active' => false]);
    $ids = [$active->id, $retired->id];

    $allValues = array_column(OptionCatalog::units($ids, false), 'value');
    $activeValues = array_column(OptionCatalog::units($ids, true), 'value');

    expect($allValues)->toContain($active->id)
        ->and($allValues)->toContain($retired->id);
    expect($activeValues)->toContain($active->id)
        ->and($activeValues)->not->toContain($retired->id);
});

test('a unit write bumps the unit_hierarchy namespace', function () {
    $this->assertCacheInvalidated('unit_hierarchy', fn () => Unit::create([
        'name' => 'واحد نسخه کش ۱۷۶۱',
        'parent_id' => $this->actorUnit->id,
    ]));
});

test('a warm unit picker does not re-read units on the second call', function () {
    $reads = option_cache_reads('select "id", "name", "parent_id", "unit_type_id" from "units"');
    $ids = app(AccessService::class)->accessibleUnitIds();

    OptionCatalog::unitsForPicker($ids);
    $cold = $reads();
    expect($cold)->toBeGreaterThan(0);

    OptionCatalog::unitsForPicker($ids);
    expect($reads())->toBe($cold);
});

test('a warm maintenance render does not re-read picker rows', function () {
    $reads = option_cache_reads('select "id", "name", "parent_id", "unit_type_id" from "units"');
    $ids = app(AccessService::class)->accessibleUnitIds();
    OptionCatalog::unitsForPicker($ids);
    $cold = $reads();
    expect($cold)->toBeGreaterThan(0);

    Livewire::test('maintenance.index')->call('$refresh');
    OptionCatalog::unitsForPicker($ids);

    expect($reads())->toBe($cold);
});

test('a unit renamed while the picker is warm appears on the next picker render', function () {
    $ids = [$this->actorUnit->id];
    OptionCatalog::unitsForPicker($ids);

    $this->actorUnit->update(['name' => 'واحد تازه ۱۹۵۵']);

    $names = array_column(OptionCatalog::unitsForPicker($ids), 'name');
    expect($names)->toContain('واحد تازه ۱۹۵۵');
});

test('a unit-type rename is reflected in the picker rows', function () {
    $type = UnitType::create(['name' => 'نوع الف ۱۹۵۵']);
    $unit = Unit::factory()->create([
        'name' => 'واحد نوع‌دار ۱۹۵۵',
        'parent_id' => $this->actorUnit->id,
        'unit_type_id' => $type->id,
    ]);

    $ids = [$unit->id];
    OptionCatalog::unitsForPicker($ids);

    $type->update(['name' => 'نوع ب ۱۹۵۵']);

    $rows = collect(OptionCatalog::unitsForPicker($ids));
    expect($rows->firstWhere('id', $unit->id)['unit_type_name'])->toBe('نوع ب ۱۹۵۵');
});

test('the unit picker excludes inactive units', function () {
    $this->actorUnit->update(['name' => 'واحد غیرفعال پیکر ۱۹۵۵', 'is_active' => false]);
    $child = Unit::factory()->create(['name' => 'واحد فعال پیکر ۱۹۵۵', 'parent_id' => $this->actorUnit->id]);

    $names = array_column(OptionCatalog::unitsForPicker([$this->actorUnit->id, $child->id]), 'name');

    expect($names)->toContain($child->name)
        ->and($names)->not->toContain('واحد غیرفعال پیکر ۱۹۵۵');
});

test('an empty scope picker returns no rows', function () {
    expect(OptionCatalog::unitsForPicker([]))->toBe([]);
});
