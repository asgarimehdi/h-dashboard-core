<?php

use App\Console\Commands\CreateBackup;
use App\Models\BackupRun;
use App\Services\Backup\BackupService;
use App\Support\Backup\TableRegistry;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2056 — backup creation used to be manual-only while pruning was
 * already scheduled. These tests pin the scheduled path: one archive per run,
 * a dedicated directory, a 14-archive retention window, a real lock, and a
 * failure that is recorded and logged instead of swallowed.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();

    $this->useIsolatedBackupStorage();
});

afterEach(function () {
    $this->removeIsolatedBackupStorage();
});

/**
 * Every archive the scheduled command has written.
 *
 * @return list<string>
 */
function scheduledBackupFiles(): array
{
    return glob(storage_path('app/private/backup/scheduled').'/backup-*') ?: [];
}

/**
 * Drop a real file in the scheduled backup directory, back-dated.
 *
 * A `.zip` name gets a COMPLETE archive: retention only counts archives that
 * are actually readable (review on #2071).
 */
function seedScheduledBackupFile(string $name, int $ageInDays, ?string $contents = null): string
{
    $directory = storage_path('app/private/backup/scheduled');

    if (! is_dir($directory)) {
        mkdir($directory, 0775, true);
    }

    $path = $directory.'/'.$name;

    if (str_ends_with($name, '.zip') && $contents === null) {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('users.json', '[]');
        $zip->close();
    } else {
        file_put_contents($path, $contents ?? 'PK');
    }

    touch($path, now()->subDays($ageInDays)->getTimestamp());

    return $path;
}

/**
 * Make the scheduled directory impossible to create: the export then fails
 * with the service's own RuntimeException, which is the real failure path.
 */
function blockScheduledBackupDirectory(): string
{
    $path = storage_path('app/private/backup/scheduled');

    File::deleteDirectory($path);
    file_put_contents($path, 'not a directory');

    return $path;
}

test('the command writes one full archive into the scheduled directory only', function () {
    $this->artisan('backup:create')->assertExitCode(0);

    expect(glob(storage_path('app/private/backup/scheduled').'/backup-full-*.zip'))->toHaveCount(1);
    expect(glob(storage_path('app/private/backup').'/backup-*'))->toBe([]);

    $run = BackupRun::query()->latest('id')->first();

    expect($run->status)->toBe(BackupRun::STATUS_SUCCESS);
    expect($run->archive)->toContain('backup-full-');
});

test('a dry run reports the target and writes nothing', function () {
    $this->artisan('backup:create', ['--dry-run' => true])
        ->expectsOutputToContain('scheduled')
        ->assertExitCode(0);

    expect(scheduledBackupFiles())->toBe([]);
    expect(BackupRun::query()->count())->toBe(0);
});

test('the retention window keeps the fourteen newest scheduled archives', function () {
    $oldest = seedScheduledBackupFile('backup-full-20250101-000000-aaaaaaaa.zip', 30);

    for ($index = 1; $index <= 13; $index++) {
        seedScheduledBackupFile(sprintf('backup-full-202501%02d-000000-bbbbbbbb.zip', $index), $index);
    }

    // 14 seeded + 1 new = 15; exactly the oldest has to go.
    $this->artisan('backup:create')->assertExitCode(0);

    expect(file_exists($oldest))->toBeFalse();
    expect(scheduledBackupFiles())->toHaveCount(14);
});

test('a prune failure after a successful export keeps the success row and exits zero', function () {
    Log::spy();

    $backups = new class(app(TableRegistry::class)) extends BackupService
    {
        public function pruneScheduledArchives(int $keep = self::SCHEDULED_RETENTION, bool $dryRun = false): array
        {
            throw new RuntimeException('prune exploded');
        }
    };

    $this->app->instance(BackupService::class, $backups);

    $this->artisan('backup:create')->assertExitCode(0);

    expect(scheduledBackupFiles())->toHaveCount(1);

    $run = BackupRun::query()->latest('id')->first();

    expect($run->status)->toBe(BackupRun::STATUS_SUCCESS);
    expect($run->archive)->toContain('backup-full-');
    expect(BackupRun::query()->where('status', BackupRun::STATUS_FAILURE)->count())->toBe(0);

    Log::shouldHaveReceived('error')
        ->with(Mockery::pattern('/prune failed/'))
        ->once();
});

test('a success-row write failure keeps the archive and exits zero', function () {
    Log::spy();

    // `backup_runs` is deliberately outside the TableRegistry, so the export
    // still succeeds; only the bookkeeping insert fails.
    Schema::drop('backup_runs');

    $this->artisan('backup:create')->assertExitCode(0);

    expect(scheduledBackupFiles())->toHaveCount(1);

    Log::shouldHaveReceived('error')
        ->with(Mockery::pattern('/could not record the successful run/'))
        ->once();
    Log::shouldNotHaveReceived('error', [Mockery::pattern('/backup:create failed/')]);
});

test('a success-row write failure is also reported to the exception handler', function () {
    Exceptions::fake();

    // `backup_runs` is deliberately outside the TableRegistry, so the export
    // still succeeds; only the bookkeeping insert fails.
    Schema::drop('backup_runs');

    $this->artisan('backup:create')->assertExitCode(0);

    // #2110: the log line alone is invisible for a scheduled run (its output
    // goes to /dev/null), so the failure must also reach the exception
    // handler — a no-op without a Sentry DSN, an alert with one.
    Exceptions::assertReported(QueryException::class);
    Exceptions::assertReportedCount(1);
});

test('consecutive failures are each recorded and logged', function () {
    Log::spy();
    blockScheduledBackupDirectory();

    $this->artisan('backup:create')->assertExitCode(1);

    expect(BackupRun::query()->latest('id')->first()->status)->toBe(BackupRun::STATUS_FAILURE);
    expect(BackupRun::query()->where('status', BackupRun::STATUS_FAILURE)->count())->toBe(1);

    $this->artisan('backup:create')->assertExitCode(1);

    expect(BackupRun::query()->where('status', BackupRun::STATUS_FAILURE)->count())->toBe(2);
    Log::shouldHaveReceived('error')->twice();
});

test('a success after failures is recorded and a later failure starts a new run row', function () {
    $scheduled = blockScheduledBackupDirectory();

    $this->artisan('backup:create')->assertExitCode(1);
    $this->artisan('backup:create')->assertExitCode(1);

    // Recovery: the directory becomes creatable again.
    File::delete($scheduled);
    $this->artisan('backup:create')->assertExitCode(0);

    expect(BackupRun::query()->latest('id')->first()->status)->toBe(BackupRun::STATUS_SUCCESS);

    blockScheduledBackupDirectory();
    $this->artisan('backup:create')->assertExitCode(1);

    expect(BackupRun::query()->orderBy('id')->pluck('status')->all())->toBe([
        BackupRun::STATUS_FAILURE,
        BackupRun::STATUS_FAILURE,
        BackupRun::STATUS_SUCCESS,
        BackupRun::STATUS_FAILURE,
    ]);
});

test('a single failure is recorded and logged', function () {
    Log::spy();
    blockScheduledBackupDirectory();

    $this->artisan('backup:create')->assertExitCode(1);

    expect(BackupRun::query()->where('status', BackupRun::STATUS_FAILURE)->count())->toBe(1);
    Log::shouldHaveReceived('error')->once();
});

test('the in-command lock stops a manual run racing the scheduled one', function () {
    $lock = Cache::lock(CreateBackup::LOCK_KEY, 60);

    expect($lock->get())->toBeTrue();

    try {
        $this->artisan('backup:create')
            ->expectsOutputToContain('is in progress')
            ->assertExitCode(0);
    } finally {
        $lock->release();
    }

    expect(scheduledBackupFiles())->toBe([]);
    expect(BackupRun::query()->count())->toBe(0);
});

test('pruning scheduled archives leaves the manual directory untouched', function () {
    $manual = storage_path('app/private/backup/backup-full-20250101-000000-manual01.zip');
    $zip = new ZipArchive;
    $zip->open($manual, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('users.json', '[]');
    $zip->close();

    $scheduled = seedScheduledBackupFile('backup-full-20250101-000000-cccccccc.zip', 40);

    app(BackupService::class)->pruneScheduledArchives(14);

    expect(file_exists($manual))->toBeTrue();
    expect(file_exists($scheduled))->toBeTrue();
});

test('pruning a missing scheduled directory is a safe no-op', function () {
    expect(app(BackupService::class)->pruneScheduledArchives(14))->toBe([]);
});
