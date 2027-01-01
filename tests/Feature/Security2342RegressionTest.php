<?php

use App\Models\MaintenanceSchedule;
use App\Models\Unit;
use App\Models\User;
use App\Services\AccessService;
use App\Support\ImportPreviewStore;
use App\Support\ImportStatus;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();
});

// ==================== #2342 F4: session unit membership re-check ====================
// (The F2 duplicate-oracle cases covered a removed module and have no
// preserved equivalent: the person n_code uniqueness check is global by
// design, so there is no scoped duplicate response left to pin.)

test('maintenance create refuses a stale session unit instead of recording it', function () {
    ['user' => $actor, 'unit' => $actorUnit] = $this->createUserWithUnit(['manage_maintenance']);
    $this->actingAs($actor);

    // The actor holds the unit when the page mounts, then membership is
    // revoked without a session-epoch bump — the session still names it.
    $staleUnit = Unit::factory()->create();
    $actor->units()->attach($staleUnit->id, ['role' => 'staff', 'is_primary' => false]);
    Session::put('current_unit_id', $staleUnit->id);
    app(AccessService::class)->clearCache($actor);

    $component = Livewire::test('maintenance.index')
        ->set('title', 'نگهداری جلسه قدیمی')
        ->set('frequency', 'monthly')
        ->set('recurrenceInterval', 1)
        ->set('unitId', $staleUnit->id);

    $actor->units()->detach($staleUnit->id);
    app(AccessService::class)->clearCache($actor);

    $component->call('createSchedule');

    expect(MaintenanceSchedule::query()->count())->toBe(0);
    $this->assertDatabaseMissing('maintenance_schedules', ['unit_id' => $staleUnit->id]);
});

test('maintenance create still records the held session unit on the normal path', function () {
    ['user' => $actor, 'unit' => $actorUnit] = $this->createUserWithUnit(['manage_maintenance']);
    $this->actingAs($actor);
    Session::put('current_unit_id', $actorUnit->id);
    app(AccessService::class)->clearCache($actor);

    Livewire::test('maintenance.index')
        ->set('title', 'نگهداری عادی جلسه')
        ->set('frequency', 'monthly')
        ->set('recurrenceInterval', 1)
        ->set('unitId', $actorUnit->id)
        ->call('createSchedule')
        ->assertHasNoErrors();

    $this->assertDatabaseHas('maintenance_schedules', [
        'title' => 'نگهداری عادی جلسه',
        'unit_id' => $actorUnit->id,
    ]);
});

// ==================== #2342 F3: import wizard read-after-revoke ====================

/**
 * @return array{0: string, 1: string}
 */
function sec2342_wizard(string $wizard): array
{
    return match ($wizard) {
        'persons' => ['kargozini.import-persons.import-persons', 'manage_personnel'],
        'units' => ['units.import-units.import-units', 'organization'],
    };
}

function sec2342_wizardUser(string $wizard): User
{
    return match ($wizard) {
        'persons' => test()->createUserWithUnit(['manage_personnel'])['user'],
        'units' => test()->createUserWithUnit(['organization'], 'admin')['user'],
    };
}

function sec2342_revokeWizardPermission(string $wizard, User $user): void
{
    [, $permission] = sec2342_wizard($wizard);
    $user->revokePermissionTo($permission);
}

function sec2342_storeWizardPreview(string $wizard, User $owner, int $rows = 60): string
{
    $token = (string) Str::uuid();
    $preview = [];

    for ($i = 0; $i < $rows; $i++) {
        $marker = 'SECRET-ROW-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT);

        $preview[] = match ($wizard) {
            'persons' => [
                'n_code' => $marker,
                'status' => 'create',
                'data' => [
                    'n_code' => $marker,
                    'f_name' => 'نام',
                    'l_name' => 'خانواده',
                    't_id' => 1,
                    'e_id' => 1,
                    's_id' => 1,
                    'r_id' => 1,
                    'u_id' => 1,
                ],
            ],
            'units' => [
                'full_path' => $marker,
                'status' => 'create',
                'data' => [
                    'full_path' => $marker,
                    'unit_type' => 'شبکه بهداشت',
                    'province' => 'استان',
                    'county' => 'شهرستان',
                    'is_active' => 'فعال',
                ],
            ],
        };
    }

    ImportPreviewStore::put($token, [
        'created' => 0,
        'updated' => 0,
        'skipped' => 0,
        'errors' => [],
        'changes' => [],
        'preview' => $preview,
    ], hash('sha256', $token), $owner->id);

    return $token;
}

/**
 * @return array<string, array{0: string, 1: string}>
 */
function sec2342_wizardDataset(): array
{
    return [
        'persons' => ['kargozini.import-persons.import-persons', 'persons'],
        'units' => ['units.import-units.import-units', 'units'],
    ];
}

test('import wizard denies pagination and status after permission revoke', function (string $component, string $wizard) {
    $user = sec2342_wizardUser($wizard);
    $this->actingAs($user);

    $token = sec2342_storeWizardPreview($wizard, $user);
    $statusToken = ImportStatus::token($user->id);
    ImportStatus::publish($user->id, $statusToken, ['created' => 2, 'updated' => 0, 'skipped' => 0, 'errors' => []]);

    $mount = fn () => Livewire::test($component)
        ->set('previewToken', $token)
        ->set('showPreview', true)
        ->set('statusToken', $statusToken);

    $live = $mount()->assertStatus(200);
    $live->assertSee('SECRET-ROW-000')->assertDontSee('SECRET-ROW-050');
    expect($live->instance()->previewStats['total'])->toBe(60);

    // Each forbidden update terminates the client snapshot, so prepare one
    // mounted tab per read surface before the permission is revoked.
    $pager = $mount();
    $poller = $mount();
    $rowSetter = $mount();
    $bulk = $mount();
    $previewer = $mount();
    $confirmer = $mount();

    sec2342_revokeWizardPermission($wizard, $user);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $pager->call('setPage', 2)->assertForbidden()->assertDontSee('SECRET-ROW-050');
    $poller->call('checkImportStatus')->assertForbidden()->assertDontSee('SECRET-ROW-000');
    $rowSetter->call('setRowAction', 2, 'skip')->assertForbidden();
    $bulk->call('applyBulkAction', 'skip')->assertForbidden();
    $previewer->call('importPreview')->assertForbidden();
    $confirmer->call('confirmImport')->assertForbidden();

    // Even a fresh mount is refused and renders no preview rows.
    Livewire::test($component)->assertForbidden()->assertDontSee('SECRET-ROW-000');
})->with(sec2342_wizardDataset());

test('import wizard preview and status stay available to a permission holder', function (string $component, string $wizard) {
    $user = sec2342_wizardUser($wizard);
    $this->actingAs($user);

    $token = sec2342_storeWizardPreview($wizard, $user);
    $statusToken = ImportStatus::token($user->id);
    ImportStatus::publish($user->id, $statusToken, ['created' => 2, 'updated' => 0, 'skipped' => 0, 'errors' => []]);

    $live = Livewire::test($component)
        ->set('previewToken', $token)
        ->set('showPreview', true)
        ->set('statusToken', $statusToken)
        ->assertStatus(200);

    $live->assertSee('SECRET-ROW-000')->assertDontSee('SECRET-ROW-050');
    expect($live->instance()->previewStats['total'])->toBe(60);

    $live->call('setPage', 2)
        ->assertSee('SECRET-ROW-050')
        ->assertDontSee('SECRET-ROW-000');

    $live->call('checkImportStatus')->assertStatus(200);
    expect($live->instance()->importStats['new'])->toBe(2);
})->with(sec2342_wizardDataset());

test('import wizard foreign preview token stays indistinguishable', function (string $component, string $wizard) {
    $owner = sec2342_wizardUser($wizard);
    $this->actingAs($owner);
    $token = sec2342_storeWizardPreview($wizard, $owner);

    $intruder = sec2342_wizardUser($wizard);
    $this->actingAs($intruder);

    $live = Livewire::test($component)
        ->set('previewToken', $token)
        ->set('showPreview', true)
        ->assertStatus(200);

    expect($live->instance()->previewStats['total'])->toBe(0);
    $live->assertDontSee('SECRET-ROW-000');
})->with(sec2342_wizardDataset());
