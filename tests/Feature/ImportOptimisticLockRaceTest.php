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
use Illuminate\Support\Facades\Process as ProcessFacade;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2311 (review follow-up): the optimistic-lock snapshot check alone was
 * not enough.
 *
 * `verifyOptimisticSnapshots()` used to look records up in the preview-time
 * `loadExistingRecords()` index and then `FOR UPDATE` only the ids it found.
 * PostgreSQL row locks attach to rows that already exist — there is no
 * predicate/gap lock — so a writer that INSERTed a NEW matching row after the
 * load and before the lock was invisible: the confirm still saw
 * `currentId = null`, passed the snapshot check, and created a second row.
 *
 * This test reproduces exactly that interleaving with a real second process on
 * a second connection, for the match key without a unique index (the
 * `units` derived `full_path`):
 *
 *   1. the child confirm runs `loadExistingRecords()` and parks on a file
 *      barrier (the exact window the review names);
 *   2. the parent INSERTs a matching row and commits;
 *   3. the child takes its matching-key serialization lock
 *      (`LOCK TABLE ... IN SHARE ROW EXCLUSIVE MODE`) and parks on a second
 *      barrier, so the parent can prove from `pg_locks` that the lock is
 *      really held for the whole lookup/flush section;
 *   4. the child re-reads the matching state, sees the new row, and rejects
 *      the whole sheet before any write.
 *
 * A second test proves the lock is not merely declared: a writer trying to
 * INSERT a matching unit while the confirm holds the lock is visibly blocked
 * on it and only proceeds after the confirm commits.
 *
 * The class opts out of `RefreshDatabase`'s wrapping transaction: a second
 * database session can only see committed rows, and the race must run against
 * real committed rows. Clean-up is explicit, mirroring
 * `ApiLoginRevocationConcurrencyTest`.
 */
class ImportOptimisticLockRaceTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    /** @var array<int, string> */
    protected $connectionsToTransact = [];

    private const FRESH_PC_NAME = 'PC-RACE-FRESH';

    private const SERIALIZED_PC_NAME = 'PC-RACE-SERIALIZED';

    public function test_a_matching_unit_row_inserted_after_the_load_rejects_the_whole_sheet(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $fixture = $this->createUnitsRaceFixture();
        $token = 'race-2311-units-'.Str::random(20);
        $dir = storage_path('framework/testing/import-units-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $childName = 'فرزند هم‌زمان '.$fixture['suffix'];
        $freshName = 'فرزند تازه '.$fixture['suffix'];
        $sheet = $dir.'/units.csv';
        file_put_contents($sheet, $this->unitsSheetCsv(
            $fixture['root']->name,
            $childName,
            $fixture['child_type']->name,
            $freshName,
        ));

        $process = null;

        try {
            $preview = new UnitsImport;
            $preview->setAccessibleUnitIds([$fixture['root']->id]);
            $preview->setCanCreateRoot(false);
            Excel::import($preview, $sheet);

            $previewResults = $preview->getImportResults(true);
            $snapshot = $previewResults['optimistic_snapshots'];

            $this->assertSame('create', $previewResults['preview'][0]['status']);
            $this->assertSame('create', $previewResults['preview'][1]['status']);
            $this->assertSame([], $snapshot['rows'], 'a create-only preview matches no unit');
            $this->assertSame([], $snapshot['records']);

            $process = $this->startUnitsConfirmProcess($dir, $sheet, $snapshot, $fixture, $token);

            // (1) Park after loadExistingRecords(), before the lock.
            $pid = (int) $this->awaitFile($dir.'/ready');

            // (2) A new matching unit lands in that window.
            $raced = Unit::factory()->create([
                'name' => $childName,
                'unit_type_id' => $fixture['child_type']->id,
                'parent_id' => $fixture['root']->id,
                'region_id' => null,
                'is_active' => true,
                    'description' => 'توضیح هم‌زمان',
            ]);

            touch($dir.'/go');

            // (3) The child holds the units serialization lock before it
            // re-reads the tree.
            $this->awaitFile($dir.'/locked');
            $this->assertChildHoldsTableLock($pid, 'units');

            touch($dir.'/release');

            $result = $process->wait();

            // (4) Whole-sheet rejection: the raced unit wins, nothing else is written.
            $this->assertSame(0, $result->exitCode(), 'units confirm child failed: '.$result->errorOutput());
            $this->assertStringContainsString('REJECTED', $result->output());
            $this->assertStringContainsString('تغییر', $result->output());

            $this->assertSame(1, Unit::where('name', $childName)->count(), 'the confirm must not create a duplicate path');
            $this->assertSame('توضیح هم‌زمان', $raced->fresh()->description);
            $this->assertSame(
                0,
                Unit::where('name', $freshName)->count(),
                'the unrelated create row proves the WHOLE sheet was rejected',
            );
            $this->assertSame(0, DB::table('import_runs')->where('token', $token)->count());
        } finally {
            $process?->stop(1);

            $this->removeDir($dir);
            $this->cleanUpUnitsFixture($fixture, $token, $childName, $freshName, $emptyLookupTables);
        }
    }

    public function test_the_confirm_lock_serializes_a_current_writer_between_fresh_lookup_and_flush(): void
    {
        $emptyLookupTables = array_values(array_filter(
            ['tahsils', 'estekhdams', 'radifs', 'semats'],
            static fn (string $table): bool => DB::table($table)->doesntExist(),
        ));

        $fixture = $this->createUnitsRaceFixture();
        $token = 'race-2311-writer-'.Str::random(20);
        $dir = storage_path('framework/testing/import-writer-race-'.Str::random(12));
        mkdir($dir, 0777, true);

        $childName = 'فرزند سریال '.$fixture['suffix'];
        $sheet = $dir.'/units.csv';
        file_put_contents($sheet, $this->serializedWriterSheetCsv(
            $fixture['root']->name,
            $childName,
            $fixture['child_type']->name,
        ));

        $process = null;
        $writer = null;

        try {
            $preview = new UnitsImport;
            $preview->setAccessibleUnitIds([$fixture['root']->id]);
            $preview->setCanCreateRoot(false);
            Excel::import($preview, $sheet);

            $previewResults = $preview->getImportResults(true);
            $snapshot = $previewResults['optimistic_snapshots'];

            $this->assertSame('create', $previewResults['preview'][0]['status']);
            $this->assertSame([], $snapshot['rows']);

            $process = $this->startSerializedConfirmProcess($dir, $sheet, $snapshot, $fixture, $token);

            // (1) The child has taken the lock and finished its fresh lookup,
            // but has not flushed yet.
            $pid = (int) $this->awaitFile($dir.'/ready');
            $this->assertChildHoldsTableLock($pid, 'units');

            // (2) A writer tries to create a matching unit in that window.
            // It must block on the table lock.
            $writer = $this->startWriterProcess($dir, $fixture, $childName);
            $writerPid = (int) $this->awaitFile($dir.'/writer.pid');

            $this->assertProcessBlockedOnTable($writerPid, 'units', 'RowExclusiveLock');
            $this->assertSame(0, Unit::where('name', $childName)->count());
            $this->assertFileDoesNotExist($dir.'/writer.done');

            // (3) Releasing the confirm commits its row first; the waiting
            // writer then proceeds sequentially instead of slipping in.
            touch($dir.'/release');

            $childResult = $process->wait();
            $writerResult = $writer->wait();

            $this->assertSame(0, $childResult->exitCode(), 'confirm child failed: '.$childResult->errorOutput());
            $this->assertStringContainsString('COMMITTED', $childResult->output());
            $this->assertSame(0, $writerResult->exitCode(), 'writer child failed: '.$writerResult->errorOutput());
            $this->assertStringContainsString('CREATED', $writerResult->output());

            $this->assertSame(2, Unit::where('name', $childName)->count());
            $this->assertSame(
                1,
                Unit::where('name', $childName)->where('description', 'توضیح ایمپورتی')->count(),
            );
            $this->assertSame(
                1,
                Unit::where('name', $childName)->where('description', 'توضیح نویسنده هم‌زمان')->count(),
            );
            $this->assertSame(1, DB::table('import_runs')->where('token', $token)->count());
        } finally {
            $process?->stop(1);
            $writer?->stop(1);

            $this->removeDir($dir);
            $this->cleanUpUnitsFixture($fixture, $token, $childName, $childName, $emptyLookupTables);
        }
    }

    /**
     * @return array{root: Unit, root_type: UnitType, child_type: UnitType, person: Person, user: User, suffix: string}
     */
    private function createUnitsRaceFixture(): array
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

        $person = Person::factory()->create(['u_id' => $root->id]);
        $user = User::factory()->create(['n_code' => $person->n_code]);
        $user->units()->attach($root->id, ['role' => 'staff', 'is_primary' => true]);

        return [
            'root' => $root,
            'root_type' => $rootType,
            'child_type' => $childType,
            'person' => $person,
            'user' => $user,
            'suffix' => $suffix,
        ];
    }

    private function unitsSheetCsv(string $rootName, string $childName, string $childTypeName, string $freshName): string
    {
        $header = implode("\t", [
            'full_path', 'name', 'unit_type', 'province', 'county', 'parent_name',
            'depth', 'status', 'is_active', 'description', 'lat', 'lng',
        ]);

        return $header."\n"
            ."{$rootName} > {$childName}\t{$childName}\t{$childTypeName}\t\t\t{$rootName}\t1\tفعال\t\tتوضیح ایمپورتی\t\t\n"
            ."{$rootName} > {$freshName}\t{$freshName}\t{$childTypeName}\t\t\t{$rootName}\t1\tفعال\t\tتوضیح تازه\t\t\n";
    }

    private function serializedWriterSheetCsv(string $rootName, string $childName, string $childTypeName): string
    {
        $header = implode("\t", [
            'full_path', 'name', 'unit_type', 'province', 'county', 'parent_name',
            'depth', 'status', 'is_active', 'description', 'lat', 'lng',
        ]);

        return $header."\n"
            ."{$rootName} > {$childName}\t{$childName}\t{$childTypeName}\t\t\t{$rootName}\t1\tفعال\t\tتوضیح ایمپورتی\t\t\n";
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array{root: Unit, root_type: UnitType, child_type: UnitType, person: Person, user: User, suffix: string}  $fixture
     */
    private function startUnitsConfirmProcess(
        string $dir,
        string $sheet,
        array $snapshot,
        array $fixture,
        string $token,
    ): InvokedProcess {
        $config = $dir.'/units-config.json';
        file_put_contents($config, json_encode([
            'ready' => $dir.'/ready',
            'go' => $dir.'/go',
            'locked' => $dir.'/locked',
            'release' => $dir.'/release',
            'sheet' => $sheet,
            'snapshot' => $snapshot,
            'user_id' => (int) $fixture['user']->id,
            'unit_id' => (int) $fixture['root']->id,
            'token' => $token,
        ], JSON_THROW_ON_ERROR));

        $script = $dir.'/units-confirm.php';
        file_put_contents($script, $this->unitsConfirmScript());

        return ProcessFacade::env($this->childEnv())
            ->path(base_path())
            ->timeout(120)
            ->start([PHP_BINARY, $script, base_path(), $config]);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array{root: Unit, root_type: UnitType, child_type: UnitType, person: Person, user: User, suffix: string}  $fixture
     */
    private function startSerializedConfirmProcess(
        string $dir,
        string $sheet,
        array $snapshot,
        array $fixture,
        string $token,
    ): InvokedProcess {
        $config = $dir.'/serialized-config.json';
        file_put_contents($config, json_encode([
            'ready' => $dir.'/ready',
            'release' => $dir.'/release',
            'sheet' => $sheet,
            'snapshot' => $snapshot,
            'user_id' => (int) $fixture['user']->id,
            'unit_id' => (int) $fixture['root']->id,
            'token' => $token,
        ], JSON_THROW_ON_ERROR));

        $script = $dir.'/serialized-confirm.php';
        file_put_contents($script, $this->serializedConfirmScript());

        return ProcessFacade::env($this->childEnv())
            ->path(base_path())
            ->timeout(120)
            ->start([PHP_BINARY, $script, base_path(), $config]);
    }

    /**
     * @param  array{root: Unit, root_type: UnitType, child_type: UnitType, person: Person, user: User, suffix: string}  $fixture
     */
    private function startWriterProcess(string $dir, array $fixture, string $childName): InvokedProcess
    {
        $config = $dir.'/writer-config.json';
        file_put_contents($config, json_encode([
            'pid' => $dir.'/writer.pid',
            'done' => $dir.'/writer.done',
            'name' => $childName,
            'parent_id' => (int) $fixture['root']->id,
            'unit_type_id' => (int) $fixture['child_type']->id,
        ], JSON_THROW_ON_ERROR));

        $script = $dir.'/writer.php';
        file_put_contents($script, $this->writerScript());

        return ProcessFacade::env($this->childEnv())
            ->path(base_path())
            ->timeout(120)
            ->start([PHP_BINARY, $script, base_path(), $config]);
    }

    /**
     * @return array<string, string>
     */
    private function childEnv(): array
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
     * The `UnitsImport` confirm child: parks after the preload and after the
     * table lock.
     */
    private function unitsConfirmScript(): string
    {
        return <<<'PHP'
<?php

$base = $argv[1];
$config = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);

require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$import = new class($config['ready'], $config['go'], $config['locked'], $config['release']) extends App\Imports\UnitsImport
{
    private bool $loaded = false;

    private bool $locked = false;

    public function __construct(
        private string $readyFile,
        private string $goFile,
        private string $lockedFile,
        private string $releaseFile,
    ) {
        parent::__construct();
    }

    protected function loadExistingRecords(array $dataByRow): void
    {
        parent::loadExistingRecords($dataByRow);

        if ($this->loaded) {
            return;
        }

        $this->loaded = true;

        file_put_contents($this->readyFile, (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);
        $this->awaitMarker($this->goFile);
    }

    protected function lockMatchingTables(): void
    {
        parent::lockMatchingTables();

        if ($this->locked) {
            return;
        }

        $this->locked = true;

        file_put_contents($this->lockedFile, (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);
        $this->awaitMarker($this->releaseFile);
    }

    private function awaitMarker(string $marker): void
    {
        $deadline = microtime(true) + 30;

        while (! is_file($marker) && microtime(true) < $deadline) {
            usleep(20_000);
        }

        if (! is_file($marker)) {
            fwrite(STDERR, 'barrier timeout: '.$marker);

            exit(3);
        }
    }
};

$import->setAccessibleUnitIds([(int) $config['unit_id']]);
$import->setCanCreateRoot(false);
$import->setSelectedActions(['row_2' => 'create', 'row_3' => 'create']);
$import->setRunContext(
    $config['token'],
    (int) $config['user_id'],
    'units',
    $config['sheet'],
    $config['snapshot'],
);

try {
    Maatwebsite\Excel\Facades\Excel::import($import, $config['sheet']);
} catch (App\Exceptions\ImportStaleRecordException $exception) {
    echo 'REJECTED:'.$exception->getMessage();

    exit(0);
}

echo 'COMMITTED:'.json_encode($import->getImportResults());
PHP;
    }

    /**
     * Units confirm child that parks after the fresh lookup (still holding
     * the matching-table lock) so a current writer can be shown waiting on it.
     */
    private function serializedConfirmScript(): string
    {
        return <<<'PHP'
<?php

$base = $argv[1];
$config = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);

require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$import = new class($config['ready'], $config['release']) extends App\Imports\UnitsImport
{
    private bool $parked = false;

    public function __construct(
        private string $readyFile,
        private string $releaseFile,
    ) {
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
        $this->awaitMarker($this->releaseFile);
    }

    private function awaitMarker(string $marker): void
    {
        $deadline = microtime(true) + 30;

        while (! is_file($marker) && microtime(true) < $deadline) {
            usleep(20_000);
        }

        if (! is_file($marker)) {
            fwrite(STDERR, 'barrier timeout: '.$marker);

            exit(3);
        }
    }
};

$import->setAccessibleUnitIds([(int) $config['unit_id']]);
$import->setCanCreateRoot(false);
$import->setSelectedActions(['row_2' => 'create']);
$import->setRunContext(
    $config['token'],
    (int) $config['user_id'],
    'units',
    $config['sheet'],
    $config['snapshot'],
);

try {
    Maatwebsite\Excel\Facades\Excel::import($import, $config['sheet']);
} catch (App\Exceptions\ImportStaleRecordException $exception) {
    echo 'REJECTED:'.$exception->getMessage();

    exit(0);
}

echo 'COMMITTED:'.json_encode($import->getImportResults());
PHP;
    }

    /**
     * A concurrent writer INSERTing a unit. While the confirm holds its table
     * lock the INSERT must wait.
     */
    private function writerScript(): string
    {
        return <<<'PHP'
<?php

$base = $argv[1];
$config = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);

require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

file_put_contents($config['pid'], (string) Illuminate\Support\Facades\DB::selectOne('select pg_backend_pid() as pid')->pid);

$unit = App\Models\Unit::create([
    'name' => $config['name'],
    'parent_id' => (int) $config['parent_id'],
    'unit_type_id' => (int) $config['unit_type_id'],
    'description' => 'توضیح نویسنده هم‌زمان',
]);

file_put_contents($config['done'], (string) $unit->id);

echo 'CREATED:'.$unit->id;
PHP;
    }

    /**
     * Poll `pg_locks` until the child holds the table lock the confirm takes.
     * A `ShareRowExclusiveLock` conflicts with the `RowExclusiveLock` every
     * INSERT/UPDATE/DELETE takes, which is what stops a new matching row from
     * landing between the fresh lookup and the flush.
     */
    private function assertChildHoldsTableLock(int $pid, string $table = 'units'): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            $held = (int) DB::selectOne(
                'select count(*) as c
                   from pg_locks l
                   join pg_class c on c.oid = l.relation
                  where l.pid = ? and l.granted = true
                    and l.mode = ? and c.relname = ?',
                [$pid, 'ShareRowExclusiveLock', $table],
            )->c;

            if ($held > 0) {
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

        $this->fail('Confirm child '.$pid.' never took the '.$table.' serialization lock. locks='.json_encode($locks));
    }

    /**
     * Poll `pg_locks` until the writer process is visibly waiting on the same
     * table lock (an ungranted table-level lock in the requested mode).
     */
    private function assertProcessBlockedOnTable(int $pid, string $table, string $mode): void
    {
        $deadline = microtime(true) + 30;

        while (microtime(true) <= $deadline) {
            $blocked = (int) DB::selectOne(
                'select count(*) as c
                   from pg_locks l
                   join pg_class c on c.oid = l.relation
                  where l.pid = ? and l.granted = false
                    and l.mode = ? and c.relname = ?',
                [$pid, $mode, $table],
            )->c;

            if ($blocked > 0) {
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

        $this->fail('Writer '.$pid.' never waited on the '.$table.' '.$mode.'. locks='.json_encode($locks));
    }

    /**
     * @return string contents of the file (the child writes its pid)
     */
    private function awaitFile(string $path): string
    {
        $deadline = microtime(true) + 30;

        while (! is_file($path)) {
            if (microtime(true) > $deadline) {
                $this->fail('Timed out waiting for the import child barrier ('.$path.').');
            }

            usleep(20_000);
        }

        return (string) file_get_contents($path);
    }

    /**
     * @param  array{root: Unit, root_type: UnitType, child_type: UnitType, person: Person, user: User, suffix: string}  $fixture
     * @param  list<string>  $emptyLookupTables
     */
    private function cleanUpUnitsFixture(
        array $fixture,
        string $token,
        string $childName,
        string $freshName,
        array $emptyLookupTables,
    ): void {
        Unit::whereIn('name', [$childName, $freshName])->delete();

        DB::table('import_runs')->where('token', $token)->delete();
        DB::table('notifications')->where('user_id', $fixture['user']->id)->delete();
        DB::table('personal_access_tokens')
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $fixture['user']->id)
            ->delete();
        DB::table('model_has_permissions')
            ->where('model_type', User::class)
            ->where('model_id', $fixture['user']->id)
            ->delete();
        DB::table('model_has_roles')
            ->where('model_type', User::class)
            ->where('model_id', $fixture['user']->id)
            ->delete();
        DB::table('user_units')->where('user_id', $fixture['user']->id)->delete();

        User::withTrashed()->find($fixture['user']->id)?->forceDelete();
        $fixture['person']->delete();

        Unit::whereKey($fixture['root']->id)->delete();
        DB::table('unit_type_relationships')
            ->where('child_unit_type_id', $fixture['child_type']->id)
            ->orWhere('child_unit_type_id', $fixture['root_type']->id)
            ->delete();
        UnitType::whereIn('id', [$fixture['root_type']->id, $fixture['child_type']->id])->delete();

        foreach ($emptyLookupTables as $table) {
            DB::table($table)->delete();
        }

        cache()->flush();
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}
