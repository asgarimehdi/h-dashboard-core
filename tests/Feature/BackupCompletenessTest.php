<?php

use App\Console\Commands\PruneStaleCache;
use App\Exceptions\BackupValidationException;
use App\Models\BackupRun;
use App\Models\ActivityLog;
use App\Models\Person;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Services\Backup\BackupImportValidator;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use App\Services\CacheInvalidationServiceInterface;
use App\Support\Backup\TableRegistry;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2270 — a backup that omits the Spatie role/permission tables is not
 * a complete backup: a full restore used to bring accounts back without
 * roles. The archive is one JSON document per registered table plus a
 * manifest; nested entries are never tables and never extracted.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seedLookupTables();

    $this->useIsolatedBackupStorage();
    File::ensureDirectoryExists(storage_path('framework/testing/disks/local'));
    Storage::fake('local');
});

afterEach(function () {
    $this->removeIsolatedBackupStorage();
});

/**
 * Smallest complete graph the restore service requires, with a real direct
 * user permission so every Spatie table carries at least one row.
 *
 * @return array{0: Unit, 1: Person, 2: User, 3: ActivityLog}
 */
function seedBackupCompletenessGraph(): array
{
    $unitType = UnitType::create(['name' => 'بیمارستان']);
    $unit = Unit::create(['name' => 'واحد کامل بودن بک‌آپ', 'unit_type_id' => $unitType->id]);
    $person = Person::factory()->create(['n_code' => '1234567890', 'u_id' => $unit->id]);

    $user = User::factory()->create(['id' => 1901, 'n_code' => $person->n_code]);
    $user->assignRole('admin');
    $user->givePermissionTo('op-cache');

    $activityLog = ActivityLog::create([
        'type' => 'backup_completeness',
        'description' => 'رویداد کامل بودن بک‌آپ',
        'user_id' => $user->id,
    ]);

    return [$unit, $person, $user, $activityLog];
}

/**
 * @return array<string, int>
 */
function backupCompletenessTableCounts(): array
{
    $counts = [];

    foreach (app(TableRegistry::class)->tables() as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

test('a full export carries every registered table including the spatie tables', function () {
    seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);

    foreach (app(TableRegistry::class)->tables() as $table) {
        expect($entries)->toHaveKey($table.'.json');
    }

    foreach (['permissions', 'roles', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
        expect($this->backupZipJson($archive->path, $table.'.json'))->not->toBeEmpty();
    }

    // Table documents live at the archive root; nothing nested is exported.
    foreach (array_keys($entries) as $entry) {
        expect(str_contains($entry, '/'))->toBeFalse("Archive entry «{$entry}» must not be nested.");
    }
});

test('a full restore brings every spatie grant back', function () {
    [, , $user] = seedBackupCompletenessGraph();

    $before = backupCompletenessTableCounts();
    $archive = app(BackupService::class)->exportAll();

    // Simulate losing the grants after the backup.
    DB::table('model_has_permissions')->delete();
    DB::table('model_has_roles')->delete();
    DB::table('role_has_permissions')->delete();
    DB::table('roles')->delete();
    DB::table('permissions')->delete();

    expect(DB::table('model_has_roles')->count())->toBe(0);
    expect(DB::table('role_has_permissions')->count())->toBe(0);

    app(RestoreService::class)->restoreArchive($archive->path);

    foreach ($before as $table => $count) {
        expect(DB::table($table)->count())->toBe($count, "Table «{$table}» was not restored to its backed-up row count.");
    }

    expect(DB::table('model_has_roles')
        ->where('model_type', User::class)
        ->where('model_id', $user->id)
        ->count())->toBe(1);
    expect(DB::table('model_has_permissions')
        ->where('model_type', User::class)
        ->where('model_id', $user->id)
        ->count())->toBe(1);
    expect(DB::table('role_has_permissions')->count())->toBeGreaterThan(0);

    // The restoration cleared Spatie's permission cache: restored grants take
    // effect immediately instead of waiting for the cache TTL.
    expect(User::find($user->id)?->hasRole('admin'))->toBeTrue();
    expect(User::find($user->id)?->can('op-cache'))->toBeTrue();
});

test('a restore removes stale rows and invalidates caches after commit', function () {
    [, , $user] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();

    // A row written after the export is stale on restore.
    $stale = ActivityLog::create(['type' => 'stale', 'description' => 'رویداد کهنه', 'user_id' => $user->id]);

    $cache = app(CacheInvalidationServiceInterface::class);
    $before = [];
    foreach (PruneStaleCache::NAMESPACES as $namespace) {
        $before[$namespace] = $cache->getVersion($namespace);
    }

    $registrar = app(PermissionRegistrar::class);
    $registrar->forgetCachedPermissions();
    $registrar->getPermissions();
    expect(Cache::has($registrar->cacheKey))->toBeTrue();

    app(RestoreService::class)->restoreArchive($archive->path);

    expect(DB::table('activity_logs')->where('id', $stale->id)->count())->toBe(0);

    foreach ($before as $namespace => $version) {
        expect($cache->getVersion($namespace))
            ->toBe($version + 1, "The «{$namespace}» namespace was not bumped after the restore.");
    }

    expect(Cache::has($registrar->cacheKey))->toBeFalse();
});

test('a per-table activity_logs backup carries and restores its rows', function () {
    [, , , $activityLog] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportTable('activity_logs');
    $entries = $this->backupZipEntries($archive->path);

    expect($entries)->toHaveKey('activity_logs.json');
    // A one-table archive stays per-table: it carries no manifest, so the
    // reader does not mistake it for a full backup.
    expect($entries)->not->toHaveKey('manifest.json');

    DB::table('activity_logs')->where('id', $activityLog->id)->delete();
    expect(DB::table('activity_logs')->where('id', $activityLog->id)->count())->toBe(0);

    app(RestoreService::class)->restoreArchive($archive->path);

    expect(DB::table('activity_logs')->where('id', $activityLog->id)->value('description'))->toBe($activityLog->description);
});

test('nested archive entries are never extracted or written', function () {
    [, , $user] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);
    $entries['files/extra/unreferenced.pdf'] = 'must-not-be-written';
    $entries['files/../escape.pdf'] = 'escape';
    $entries['files/outside/escape.pdf'] = 'escape';

    $forged = $this->backupMakeZip(
        storage_path('app/private/backup/forged-'.Str::random(8).'.zip'),
        $entries
    );

    // Changes after the archive was created: the restore still replaces the
    // registered tables, but the nested payloads go nowhere.
    DB::table('model_has_roles')->where('model_id', $user->id)->delete();

    app(RestoreService::class)->restoreArchive($forged);

    expect(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(1);
    Storage::disk('local')->assertMissing('extra/unreferenced.pdf');
    Storage::disk('local')->assertMissing('outside/escape.pdf');
    expect(file_exists(storage_path('app/private/escape.pdf')))->toBeFalse();
    expect(file_exists(storage_path('framework/testing/disks/local/../escape.pdf')))->toBeFalse();
});

test('a restore refuses an archive missing a manifest table before any write', function () {
    [, , $user] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);

    expect($entries)->toHaveKey('activity_logs.json');
    unset($entries['activity_logs.json']);

    $incomplete = $this->backupMakeZip(
        storage_path('app/private/backup/incomplete-'.Str::random(8).'.zip'),
        $entries
    );

    // Changes made after the export: a refused restore must leave the
    // database exactly as it is.
    DB::table('model_has_roles')->where('model_id', $user->id)->delete();

    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|create|drop|alter|truncate|setval)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    expect(fn () => app(RestoreService::class)->restoreArchive($incomplete))
        ->toThrow(BackupValidationException::class, 'activity_logs');

    expect($writes)->toBeEmpty('The incomplete archive must be refused before ANY database write.');
    expect(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(0);
});

test('a restore refuses an unregistered table entry before any write', function () {
    [, , $user] = seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);
    $entries['widgets.json'] = '[]';

    $forged = $this->backupMakeZip(
        storage_path('app/private/backup/unregistered-'.Str::random(8).'.zip'),
        $entries
    );

    DB::table('model_has_roles')->where('model_id', $user->id)->delete();

    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|create|drop|alter|truncate|setval)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    expect(fn () => app(RestoreService::class)->restoreArchive($forged))
        ->toThrow(BackupValidationException::class, 'widgets');

    expect($writes)->toBeEmpty('The unregistered table must be refused before ANY database write.');
    expect(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(0);
});

test('the export manifest records every table with its exact row count', function () {
    seedBackupCompletenessGraph();

    $counts = backupCompletenessTableCounts();
    $archive = app(BackupService::class)->exportAll();
    $manifest = $this->backupZipJson($archive->path, 'manifest.json');

    expect($manifest['version'])->toBe(1);

    $manifestCounts = [];
    foreach ($manifest['tables'] as $table) {
        $manifestCounts[$table['table']] = $table['rows'];
    }

    expect($manifestCounts)->toEqual($counts);

    $archiveCounts = [];
    foreach ($archive->tables as $table) {
        $archiveCounts[$table['table']] = $table['rows'];
    }

    expect($archiveCounts)->toEqual($counts);
    expect($archive->rowCount())->toBe(array_sum($counts));
});

test('a scheduled backup records a successful run and a complete manifest', function () {
    seedBackupCompletenessGraph();

    $counts = backupCompletenessTableCounts();

    $this->artisan('backup:create')->assertExitCode(0);

    $run = BackupRun::query()->latest('id')->firstOrFail();

    expect($run->status)->toBe(BackupRun::STATUS_SUCCESS);
    expect($run->archive)->toBeString();
    expect($run->message)->toBeNull();

    $archivePath = storage_path('app/private/backup/scheduled').'/'.$run->archive;
    expect(file_exists($archivePath))->toBeTrue();

    $manifest = $this->backupZipJson($archivePath, 'manifest.json');
    $manifestCounts = [];
    foreach ($manifest['tables'] as $table) {
        $manifestCounts[$table['table']] = $table['rows'];
    }

    expect($manifestCounts)->toEqual($counts);
});

test('a per-table export records its exact row count', function () {
    seedBackupCompletenessGraph();

    $archive = app(BackupService::class)->exportTable('activity_logs');

    expect($archive->tables)->toBe([['table' => 'activity_logs', 'rows' => DB::table('activity_logs')->count()]]);
    expect($archive->rowCount())->toBe(DB::table('activity_logs')->count());
});

test('per-table composite-key spatie tables restore exactly', function (string $table) {
    seedBackupCompletenessGraph();

    $keys = app(TableRegistry::class)->primaryKey($table);
    $keyOf = static function (array $row) use ($keys): string {
        return implode('|', array_map(static fn (string $key): string => (string) ($row[$key] ?? ''), $keys));
    };

    $expected = [];
    foreach (DB::table($table)->get() as $row) {
        $row = (array) $row;
        $expected[$keyOf($row)] = $row;
    }
    expect($expected)->not->toBeEmpty();

    $archive = app(BackupService::class)->exportTable($table);

    DB::table($table)->delete();
    expect(DB::table($table)->count())->toBe(0);

    app(RestoreService::class)->restoreArchive($archive->path);

    $actual = [];
    foreach (DB::table($table)->get() as $row) {
        $row = (array) $row;
        $actual[$keyOf($row)] = $row;
    }

    expect(array_keys($actual))->toEqualCanonicalizing(array_keys($expected));
    foreach ($expected as $key => $row) {
        expect($actual[$key])->toEqual($row);
    }
})->with([
    'permissions' => ['permissions'],
    'roles' => ['roles'],
    'model_has_roles' => ['model_has_roles'],
    'model_has_permissions' => ['model_has_permissions'],
    'role_has_permissions' => ['role_has_permissions'],
]);

test('a duplicate composite key row is reported by the validator', function () {
    seedBackupCompletenessGraph();

    $rows = DB::table('model_has_roles')->get()->map(static fn (object $row): array => (array) $row)->all();
    expect($rows)->not->toBeEmpty();

    expect(fn () => app(BackupImportValidator::class)->validateTable('model_has_roles', [...$rows, $rows[0]]))
        ->toThrow(BackupValidationException::class);
});
