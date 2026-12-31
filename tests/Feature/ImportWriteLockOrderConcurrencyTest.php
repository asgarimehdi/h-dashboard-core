<?php

namespace Tests\Feature;

use App\Imports\UnitsImport;
use App\Models\Person;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * #2331 (audit #2266 F7): the optimistic-lock confirm took a
 * `LOCK TABLE ... IN SHARE ROW EXCLUSIVE MODE` early and held it for the whole
 * sheet transaction, while the row locks the flush needs were taken later.
 * Single-row writers (a unit create/update and
 * `UnitDeletionService::delete()`) take the opposite order: row lock first,
 * then DML that needs `ROW EXCLUSIVE`, which conflicts with the import table
 * lock. PostgreSQL then detects the cycle (40P01) and aborts the whole sheet or
 * the single write.
 *
 * These are real two-connection contention tests: the confirm child parks
 * after its fresh lookup while still holding its sheet transaction open; a
 * second process performs a current-beta single-row write against the same
 * sheet row; then the confirm is released. With the lock order aligned the
 * single writer waits on the row lock before it ever needs `ROW EXCLUSIVE`,
 * the confirm commits first, and both sides commit. Without the fix the two
 * sessions deadlock and one aborts.
 *
 * The fixture is committed (the class opts out of `RefreshDatabase`'s wrapping
 * transaction) because a second process must see it. Clean-up is explicit.
 */
class ImportWriteLockOrderConcurrencyTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    private const CHILD_SCRIPT = <<<'PHP'
$base = $argv[1];
$config = json_decode((string) file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);

require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$mode = (string) $config['mode'];
$pid = (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid;

if ($mode === 'units-confirm') {
    $ready = (string) $config['ready'];
    $release = (string) $config['release'];
    $scope = array_map('intval', $config['scope']);
    $actions = $config['actions'];

    $import = new class($ready, $release) extends App\Imports\UnitsImport
    {
        private bool $parked = false;

        public function __construct(private string $readyFile, private string $releaseFile)
        {
            parent::__construct();
        }

        protected function refreshExistingRecords(array $dataByRow): void
        {
            parent::refreshExistingRecords($dataByRow);

            if ($this->parked) {
                return;
            }

            $this->parked = true;
            file_put_contents($this->readyFile, (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

            $deadline = microtime(true) + 30;
            while (! is_file($this->releaseFile) && microtime(true) < $deadline) {
                usleep(10_000);
            }

            if (! is_file($this->releaseFile)) {
                fwrite(STDERR, 'release timeout');
                exit(3);
            }
        }
    };

    $import->setAccessibleUnitIds($scope);
    $import->setCanCreateRoot(false);
    $import->setSelectedActions($actions);
    $import->setRunContext((string) $config['token'], null, 'units', (string) $config['sheet'], $config['snapshot']);

    try {
        Maatwebsite\Excel\Facades\Excel::import($import, (string) $config['sheet']);
    } catch (App\Exceptions\ImportStaleRecordException $exception) {
        echo 'REJECTED:'.$exception->getMessage();
        exit(0);
    }

    echo 'COMMITTED:'.json_encode($import->getImportResults());
    exit(0);
}

if ($mode === 'unit-writer') {
    file_put_contents((string) $config['pid'], $pid);

    if ($config['action'] === 'create') {
        $unit = App\Models\Unit::create([
            'name' => (string) $config['name'],
            'parent_id' => (int) $config['parent_id'],
            'unit_type_id' => (int) $config['unit_type_id'],
            'is_active' => true,
        ]);
        echo 'CREATED:'.$unit->id;
    } else {
        // Single-row writer lock order: row lock first, then the DML that
        // needs ROW EXCLUSIVE on `units`.
        $updated = Illuminate\Support\Facades\DB::transaction(function () use ($config) {
            $unit = App\Models\Unit::query()
                ->whereKey((int) $config['unit_id'])
                ->lockForUpdate()
                ->firstOrFail();
            $unit->update(['description' => 'Concurrent Update']);

            return $unit;
        });
        echo 'UPDATED:'.$updated->id;
    }

    file_put_contents((string) $config['done'], '1');
    exit(0);
}

if ($mode === 'unit-delete') {
    file_put_contents((string) $config['pid'], $pid);

    $unit = App\Models\Unit::findOrFail((int) $config['unit_id']);
    $actor = App\Models\User::findOrFail((int) $config['actor_id']);
    $impact = $app->make(App\Services\UnitDeletionService::class)->delete($unit, $actor);
    echo 'DELETED:'.($impact->isClear() ? 'clear' : 'blocked');

    file_put_contents((string) $config['done'], '1');
    exit(0);
}

fwrite(STDERR, 'unknown mode: '.$mode);
exit(4);
PHP;

    private string $dir = '';


    private function unitsSheet(array $rows): string
    {
        $sheet = implode("\t", [
            'full_path', 'name', 'unit_type', 'province', 'county', 'parent_name',
            'depth', 'status', 'description', 'lat', 'lng',
        ])."\n";
        foreach ($rows as $row) {
            $sheet .= implode("\t", $row)."\n";
        }

        return $sheet;
    }

    public function test_units_import_confirm_and_concurrent_unit_create_do_not_deadlock(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $this->makeDir();

        $fixture = $this->createUnitsFixture();
        $suffix = Str::random(8);
        $importName = 'فرزند ایمپورت '.$suffix;
        $writerName = 'فرزند نویسنده '.$suffix;
        $token = 'race-2331-units-create-'.Str::random(20);
        $sheet = $this->dir.'/units-create.csv';
        file_put_contents($sheet, $this->unitsSheet([[
            $fixture['root']->name.' > '.$importName, $importName,
            $fixture['child_type']->name, '', '', $fixture['root']->name,
            '1', 'فعال', 'توضیح ایمپورت', '', '',
        ]]));

        $confirm = null;
        $writer = null;

        try {
            $preview = new UnitsImport;
            $preview->setAccessibleUnitIds([$fixture['root']->id]);
            $preview->setCanCreateRoot(false);
            Excel::import($preview, $sheet);

            $previewResults = $preview->getImportResults(true);
            $this->assertSame('create', $previewResults['preview'][0]['status']);
            $this->assertSame([], $previewResults['optimistic_snapshots']['rows']);

            $confirm = $this->startChild([
                'mode' => 'units-confirm',
                'ready' => $this->dir.'/ready',
                'release' => $this->dir.'/release',
                'sheet' => $sheet,
                'snapshot' => $previewResults['optimistic_snapshots'],
                'scope' => [$fixture['root']->id],
                'actions' => ['row_2' => 'create'],
                'token' => $token,
            ], 'confirm');

            $this->awaitFile($this->dir.'/ready');

            // The concurrent single-row create inserts into the same table
            // while the import holds its sheet transaction (and the matching
            // table lock) open.
            $writer = $this->startChild([
                'mode' => 'unit-writer',
                'action' => 'create',
                'pid' => $this->dir.'/writer.pid',
                'done' => $this->dir.'/writer.done',
                'name' => $writerName,
                'parent_id' => $fixture['root']->id,
                'unit_type_id' => $fixture['child_type']->id,
            ], 'writer');

            $writerPid = (int) $this->awaitFile($this->dir.'/writer.pid');
            $this->awaitProcessBlocked($writerPid);
            $this->assertFileDoesNotExist($this->dir.'/writer.done', 'the single writer must wait for the import');

            touch($this->dir.'/release');

            $confirmResult = $confirm->wait();
            $writerResult = $writer->wait();

            $this->assertSame(0, $confirmResult->exitCode(), 'confirm failed: '.$confirmResult->errorOutput().$confirmResult->output());
            $this->assertSame(0, $writerResult->exitCode(), 'writer failed: '.$writerResult->errorOutput().$writerResult->output());
            $this->assertStringNotContainsString('40P01', $confirmResult->errorOutput().$confirmResult->output());
            $this->assertStringNotContainsString('40P01', $writerResult->errorOutput().$writerResult->output());
            $this->assertStringContainsString('COMMITTED', $confirmResult->output());
            $this->assertStringContainsString('CREATED', $writerResult->output());

            $this->assertSame(1, Unit::where('name', $importName)->count());
            $this->assertSame(1, Unit::where('name', $writerName)->count());
            $this->assertSame(1, DB::table('import_runs')->where('token', $token)->count());
        } finally {
            $confirm?->stop(1);
            $writer?->stop(1);
            Unit::whereIn('name', [$importName, $writerName])->delete();
            $this->cleanUpUnits($fixture, $token, null, null, $emptyLookupTables);
        }
    }

    public function test_units_import_confirm_and_concurrent_update_of_sheet_unit_do_not_deadlock(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $this->makeDir();

        $fixture = $this->createUnitsFixture();
        $token = 'race-2331-units-update-'.Str::random(20);
        $sheet = $this->dir.'/units-update-row.csv';
        file_put_contents($sheet, $this->unitsSheet([[
            $fixture['root']->name.' > '.$fixture['child']->name, $fixture['child']->name,
            $fixture['child_type']->name, '', '', $fixture['root']->name,
            '1', 'فعال', 'توضیح ایمپورت', '', '',
        ]]));

        $confirm = null;
        $writer = null;

        try {
            $preview = new UnitsImport;
            $preview->setAccessibleUnitIds([$fixture['root']->id, $fixture['child']->id]);
            $preview->setCanCreateRoot(false);
            Excel::import($preview, $sheet);

            $previewResults = $preview->getImportResults(true);
            $this->assertSame('update', $previewResults['preview'][0]['status']);
            $this->assertSame($fixture['child']->id, $previewResults['optimistic_snapshots']['rows'][2]);

            $confirm = $this->startChild([
                'mode' => 'units-confirm',
                'ready' => $this->dir.'/ready',
                'release' => $this->dir.'/release',
                'sheet' => $sheet,
                'snapshot' => $previewResults['optimistic_snapshots'],
                'scope' => [$fixture['root']->id, $fixture['child']->id],
                'actions' => ['row_2' => 'update'],
                'token' => $token,
            ], 'confirm');

            $this->awaitFile($this->dir.'/ready');

            $writer = $this->startChild([
                'mode' => 'unit-writer',
                'action' => 'update',
                'pid' => $this->dir.'/writer.pid',
                'done' => $this->dir.'/writer.done',
                'unit_id' => $fixture['child']->id,
            ], 'writer');

            $writerPid = (int) $this->awaitFile($this->dir.'/writer.pid');
            $this->awaitProcessBlocked($writerPid);
            $this->assertFileDoesNotExist($this->dir.'/writer.done', 'the single update must wait for the import');

            touch($this->dir.'/release');

            $confirmResult = $confirm->wait();
            $writerResult = $writer->wait();

            $this->assertSame(0, $confirmResult->exitCode(), 'confirm failed: '.$confirmResult->errorOutput().$confirmResult->output());
            $this->assertSame(0, $writerResult->exitCode(), 'writer failed: '.$writerResult->errorOutput().$writerResult->output());
            $this->assertStringNotContainsString('40P01', $confirmResult->errorOutput().$confirmResult->output());
            $this->assertStringNotContainsString('40P01', $writerResult->errorOutput().$writerResult->output());
            $this->assertStringContainsString('COMMITTED', $confirmResult->output());
            $this->assertStringContainsString('UPDATED', $writerResult->output());

            $fresh = $fixture['child']->fresh();
            $this->assertSame($fixture['child']->name, $fresh->name);
            $this->assertSame('Concurrent Update', $fresh->description);
            $this->assertSame(1, DB::table('import_runs')->where('token', $token)->count());
        } finally {
            $confirm?->stop(1);
            $writer?->stop(1);
            $this->cleanUpUnits($fixture, $token, null, null, $emptyLookupTables);
        }
    }

    public function test_units_import_confirm_and_concurrent_unit_delete_do_not_deadlock(): void
    {
        $emptyLookupTables = $this->emptyLookupTables();
        $this->makeDir();

        $fixture = $this->createUnitsFixture();
        $token = 'race-2331-units-'.Str::random(20);
        $sheet = $this->dir.'/units-update.csv';
        $header = implode("\t", [
            'full_path', 'name', 'unit_type', 'province', 'county', 'parent_name',
            'depth', 'status', 'description', 'lat', 'lng',
        ]);
        file_put_contents(
            $sheet,
            $header."\n"
            ."{$fixture['root']->name} > {$fixture['child']->name}\t{$fixture['child']->name}\t{$fixture['child_type']->name}\t\t\t{$fixture['root']->name}\t1\tفعال\tتوضیح جدید\t\t\n"
        );

        $confirm = null;
        $deleter = null;
        $actor = null;
        $actorPerson = null;

        try {
            $actorPerson = Person::factory()->create(['u_id' => $fixture['root']->id]);
            $actor = User::factory()->create(['n_code' => $actorPerson->n_code]);
            $actor->units()->attach($fixture['root']->id, ['role' => 'staff', 'is_primary' => true]);

            $preview = new UnitsImport;
            $preview->setAccessibleUnitIds([$fixture['root']->id, $fixture['child']->id]);
            $preview->setCanCreateRoot(false);
            Excel::import($preview, $sheet);

            $previewResults = $preview->getImportResults(true);
            $this->assertSame('update', $previewResults['preview'][0]['status']);
            $this->assertSame($fixture['child']->id, $previewResults['optimistic_snapshots']['rows'][2]);

            $confirm = $this->startChild([
                'mode' => 'units-confirm',
                'ready' => $this->dir.'/ready',
                'release' => $this->dir.'/release',
                'sheet' => $sheet,
                'snapshot' => $previewResults['optimistic_snapshots'],
                'scope' => [$fixture['root']->id, $fixture['child']->id],
                'actions' => ['row_2' => 'update'],
                'token' => $token,
            ], 'confirm');

            $this->awaitFile($this->dir.'/ready');

            $deleter = $this->startChild([
                'mode' => 'unit-delete',
                'unit_id' => $fixture['child']->id,
                'actor_id' => $actor->id,
                'pid' => $this->dir.'/delete.pid',
                'done' => $this->dir.'/delete.done',
            ], 'delete');

            $deletePid = (int) $this->awaitFile($this->dir.'/delete.pid');
            $this->awaitProcessBlocked($deletePid);
            $this->assertFileDoesNotExist($this->dir.'/delete.done', 'the unit delete must wait for the import');

            touch($this->dir.'/release');

            $confirmResult = $confirm->wait();
            $deleteResult = $deleter->wait();

            $this->assertSame(0, $confirmResult->exitCode(), 'confirm failed: '.$confirmResult->errorOutput().$confirmResult->output());
            $this->assertSame(0, $deleteResult->exitCode(), 'delete failed: '.$deleteResult->errorOutput().$deleteResult->output());
            $this->assertStringNotContainsString('40P01', $confirmResult->errorOutput().$confirmResult->output());
            $this->assertStringNotContainsString('40P01', $deleteResult->errorOutput().$deleteResult->output());
            $this->assertStringContainsString('COMMITTED', $confirmResult->output());
            $this->assertStringContainsString('DELETED:clear', $deleteResult->output());

            $this->assertNull(Unit::find($fixture['child']->id));
            $this->assertSame(1, DB::table('import_runs')->where('token', $token)->count());
        } finally {
            $confirm?->stop(1);
            $deleter?->stop(1);
            $this->cleanUpUnits($fixture, $token, $actor, $actorPerson, $emptyLookupTables);
        }

        // Regression: PersonFactory commits one row per lookup table because
        // this class opts out of the wrapping transaction. Leaving those four
        // rows behind makes the next test in the worker see a non-empty
        // database (BackupFullRestoreTest's empty-database restore, for one).
        foreach ($emptyLookupTables as $table) {
            $this->assertSame(0, DB::table($table)->count(), "Lookup table {$table} was left behind after the units concurrency test.");
        }
    }

    /**
     * @return list<string>
     */
    private function emptyLookupTables(): array
    {
        return array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));
    }

    /**
     * @return array{root: Unit, child: Unit, root_type: UnitType, child_type: UnitType}
     */
    private function createUnitsFixture(): array
    {
        $suffix = Str::random(8);
        $rootType = UnitType::create(['name' => 'نوع ریشه '.$suffix]);
        $childType = UnitType::create(['name' => 'نوع فرزند '.$suffix]);

        DB::table('unit_type_relationships')->insert([
            'child_unit_type_id' => $childType->id,
            'allowed_parent_unit_type_id' => $rootType->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $root = Unit::factory()->create([
            'name' => 'ریشه '.$suffix,
            'unit_type_id' => $rootType->id,
            'parent_id' => null,
            'region_id' => null,
            'is_active' => true,
        ]);

        $child = Unit::factory()->create([
            'name' => 'فرزند '.$suffix,
            'unit_type_id' => $childType->id,
            'parent_id' => $root->id,
            'region_id' => null,
            'is_active' => true,
            'description' => 'توضیح اولیه',
        ]);

        return [
            'root' => $root,
            'child' => $child,
            'root_type' => $rootType,
            'child_type' => $childType,
        ];
    }

    private function makeDir(): void
    {
        $this->dir = storage_path('framework/testing/import-lock-order-'.Str::random(12));
        mkdir($this->dir, 0777, true);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function startChild(array $config, string $name): InvokedProcess
    {
        $configPath = $this->dir.'/'.$name.'.json';
        file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));

        return Process::env($this->childEnvironment())
            ->path(base_path())
            ->timeout(60)
            ->start([PHP_BINARY, '-r', self::CHILD_SCRIPT, base_path(), $configPath]);
    }

    private function awaitProcessBlocked(int $pid): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            $waiting = (int) DB::selectOne(
                "select count(*) as c from pg_stat_activity where pid = ? and wait_event_type = 'Lock'",
                [$pid],
            )->c;

            if ($waiting > 0) {
                return;
            }

            usleep(20_000);
        }

        $locks = DB::select(
            'select l.granted, l.mode, l.locktype, c.relname
               from pg_locks l left join pg_class c on c.oid = l.relation
              where l.pid = ?',
            [$pid],
        );

        $this->fail('Child '.$pid.' never blocked on a lock. locks='.json_encode($locks));
    }

    private function awaitFile(string $path): string
    {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                $this->fail('Timed out waiting for child barrier ('.$path.').');
            }

            usleep(20_000);
        }

        return (string) file_get_contents($path);
    }

    /**
     * @return array<string, string>
     */
    private function childEnvironment(): array
    {
        $connection = config('database.connections.pgsql');

        return [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => $connection['database'],
            'DB_USERNAME' => $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ];
    }

    /**
     * @param  array{root: Unit, child: Unit, root_type: UnitType, child_type: UnitType}  $fixture
     * @param  list<string>  $emptyLookupTables
     */
    private function cleanUpUnits(
        array $fixture,
        string $token,
        ?User $actor = null,
        ?Person $actorPerson = null,
        array $emptyLookupTables = [],
    ): void {
        DB::table('import_runs')->where('token', $token)->delete();
        DB::table('unit_type_relationships')->where('child_unit_type_id', $fixture['child_type']->id)->delete();
        Unit::whereIn('id', [$fixture['child']->id, $fixture['root']->id])->delete();
        UnitType::whereIn('id', [$fixture['root_type']->id, $fixture['child_type']->id])->delete();

        if ($actor !== null) {
            DB::table('user_units')->where('user_id', $actor->id)->delete();
            $actor->forceDelete();
        }

        if ($actorPerson !== null) {
            $actorPerson->delete();
        }

        foreach ($emptyLookupTables as $table) {
            DB::table($table)->delete();
        }

        cache()->flush();
        $this->removeDir();
    }

    private function removeDir(): void
    {
        if ($this->dir === '') {
            return;
        }

        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->dir);
        $this->dir = '';
    }
}
