<?php

use App\Console\Commands\PruneStaleCache;
use App\Exceptions\BackupValidationException;
use App\Models\Person;
use App\Models\Unit;
use App\Models\UnitPopulation;
use App\Models\UnitType;
use App\Models\User;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use App\Services\CacheInvalidationServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #1776 — a restore replaces rows with RAW deletes and inserts, so no
 * model hook fires and the versioned caches would keep serving pre-restore
 * data. The restore must bump every registered cache namespace after the
 * commit, refuse a per-table parent restore that would orphan a live child
 * (owner decision Q1-(b)), and leave every row untouched when the archive
 * is rejected.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seedLookupTables();
});

/**
 * The smallest graph the full restore needs: a unit type, a unit, a person,
 * the account bound to that person, and a unit population row.
 *
 * The name is unique on purpose: Pest loads every test file into one process,
 * so a helper that collides with a global of another file is a fatal error.
 *
 * @return array{0: UnitType, 1: Unit, 2: Person, 3: User, 4: UnitPopulation}
 */
function seedRestoreCleanupGraph(): array
{
    $unitType = UnitType::create(['name' => 'بیمارستان']);
    $unit = Unit::create(['name' => 'واحد بازیابی', 'unit_type_id' => $unitType->id]);
    $person = Person::factory()->create(['n_code' => '1234567890', 'u_id' => $unit->id]);
    $user = User::factory()->create(['id' => 1001, 'n_code' => $person->n_code]);

    $population = UnitPopulation::create([
        'unit_id' => $unit->id,
        'year' => now()->year,
        'population' => 11111,
    ]);

    return [$unitType, $unit, $person, $user, $population];
}

test('a full restore keeps the rows its file carries and drops the rest', function () {
    [, $unit, , , $population] = seedRestoreCleanupGraph();

    $archive = app(BackupService::class)->exportAll();

    // Written AFTER the backup: no row of the file references this population row.
    $dropped = UnitPopulation::create([
        'unit_id' => $unit->id,
        'year' => now()->year - 1,
        'population' => 22222,
    ]);

    app(RestoreService::class)->restoreArchive($archive->path);

    expect(DB::table('unit_populations')->where('id', $population->id)->count())->toBe(1);
    expect(DB::table('unit_populations')->where('id', $dropped->id)->count())->toBe(0);
});

test('a full restore bumps every registered cache namespace once', function () {
    seedRestoreCleanupGraph();

    $archive = app(BackupService::class)->exportAll();

    $cache = app(CacheInvalidationServiceInterface::class);

    $before = [];
    foreach (PruneStaleCache::NAMESPACES as $namespace) {
        $before[$namespace] = $cache->getVersion($namespace);
    }

    app(RestoreService::class)->restoreArchive($archive->path);

    foreach (PruneStaleCache::NAMESPACES as $namespace) {
        expect($cache->getVersion($namespace))
            ->toBe($before[$namespace] + 1, "The «{$namespace}» namespace was not bumped exactly once.");
    }
});

test('a per-table units restore is refused when a live person references a dropped unit', function () {
    seedRestoreCleanupGraph();

    $archive = app(BackupService::class)->exportTable('units');

    $dropped = Unit::create(['name' => 'واحد حذف‌شدنی']);
    $person = Person::factory()->create(['n_code' => '1234567891', 'u_id' => $dropped->id]);

    // The live-child gate (owner decision Q1-(b)) refuses a parent restore
    // whose file would orphan a live child — BEFORE any write.
    expect(fn () => app(RestoreService::class)->restoreArchive($archive->path, 'units'))
        ->toThrow(BackupValidationException::class);

    expect(DB::table('units')->where('id', $dropped->id)->count())->toBe(1);
    expect(DB::table('persons')->where('id', $person->id)->count())->toBe(1);
});

test('a per-table unit_populations restore drops the rows it does not carry', function () {
    [, $unit, , , $population] = seedRestoreCleanupGraph();

    $archive = app(BackupService::class)->exportTable('unit_populations');

    $dropped = UnitPopulation::create([
        'unit_id' => $unit->id,
        'year' => now()->year - 1,
        'population' => 22222,
    ]);

    app(RestoreService::class)->restoreArchive($archive->path, 'unit_populations');

    expect(DB::table('unit_populations')->where('id', $dropped->id)->count())->toBe(0);
    expect(DB::table('unit_populations')->where('id', $population->id)->count())->toBe(1);
});

test('a per-table unit_types restore is refused when a live unit references a dropped type', function () {
    seedRestoreCleanupGraph();

    $archive = app(BackupService::class)->exportTable('unit_types');

    $dropped = UnitType::create(['name' => 'نوع حذف‌شدنی']);
    $child = Unit::create(['name' => 'واحد وابسته', 'unit_type_id' => $dropped->id]);

    expect(fn () => app(RestoreService::class)->restoreArchive($archive->path, 'unit_types'))
        ->toThrow(BackupValidationException::class);

    expect(DB::table('unit_types')->where('id', $dropped->id)->count())->toBe(1);
    expect(DB::table('units')->where('id', $child->id)->count())->toBe(1);
});

test('a rejected archive does not change any row', function () {
    [, , , , $population] = seedRestoreCleanupGraph();

    $archive = app(BackupService::class)->exportAll();
    $entries = $this->backupZipEntries($archive->path);

    $users = json_decode($entries['users.json'], true);
    $users[0]['n_code'] = '0000000000';
    $entries['users.json'] = json_encode($users);

    $broken = $this->backupMakeZip(
        storage_path('app/private/backup/full-rejected-'.Str::random(8).'.zip'),
        $entries
    );

    $before = DB::table('unit_populations')->count();

    expect(fn () => app(RestoreService::class)->restoreArchive($broken))
        ->toThrow(BackupValidationException::class);

    // Validation runs before the first write, so every row has to survive.
    expect(DB::table('unit_populations')->count())->toBe($before);
    expect(DB::table('unit_populations')->where('id', $population->id)->count())->toBe(1);
});
