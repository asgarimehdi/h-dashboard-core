<?php

use App\Models\MaintenanceSchedule;
use App\Models\Person;
use App\Models\Todo;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Services\Backup\BackupService;
use App\Support\Backup\TableRegistry;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2270 — the documented restore drill, automated: a full backup is
 * restored into a brand-new PostgreSQL database and a brand-new storage root,
 * then the row counts, Spatie grants and business rows are verified there.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seedLookupTables();

    $this->useIsolatedBackupStorage();
});

afterEach(function () {
    $this->removeIsolatedBackupStorage();
});

/**
 * @return array{0: User, 1: Todo}
 */
function seedBackupRestoreDrillGraph(): array
{
    $unitType = UnitType::create(['name' => 'بیمارستان']);
    $unit = Unit::create(['name' => 'واحد تمرین بازیابی', 'unit_type_id' => $unitType->id]);
    $person = Person::factory()->create(['n_code' => '2234567890', 'u_id' => $unit->id]);

    $user = User::factory()->create(['id' => 1902, 'n_code' => $person->n_code]);
    $user->assignRole('admin');
    $user->givePermissionTo('manage_maintenance');

    $schedule = MaintenanceSchedule::create([
        'unit_id' => $unit->id,
        'title' => 'زمان‌بندی تمرین بازیابی',
        'frequency' => 'monthly',
        'recurrence_interval' => 1,
    ]);

    $todo = Todo::create([
        'title' => 'وظیفه تمرین بازیابی',
        'unit_id' => $unit->id,
        'user_id' => $user->id,
        'schedule_id' => $schedule->id,
        'is_completed' => false,
    ]);

    return [$user, $todo];
}

/**
 * @param  array<string, mixed>  $connection
 */
function backupRestoreDrillMaintenanceConnection(array $connection): PDO
{
    return new PDO(
        sprintf(
            'pgsql:host=%s;port=%s;dbname=postgres',
            (string) $connection['host'],
            (string) ($connection['port'] ?? 5432),
        ),
        (string) $connection['username'],
        (string) $connection['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

/**
 * @param  array<string, mixed>  $connection
 */
function backupRestoreDrillConnection(array $connection, string $database): PDO
{
    return new PDO(
        sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            (string) $connection['host'],
            (string) ($connection['port'] ?? 5432),
            $database,
        ),
        (string) $connection['username'],
        (string) $connection['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

test('a full backup restores into a temporary database and path with its rows and grants', function () {
    [$user, $todo] = seedBackupRestoreDrillGraph();

    $expectedCounts = [];
    foreach (app(TableRegistry::class)->tables() as $table) {
        $expectedCounts[$table] = DB::table($table)->count();
    }

    $expectedRoles = DB::table('roles')->orderBy('id')->pluck('name')->all();
    $expectedPermissions = DB::table('permissions')->orderBy('id')->pluck('name')->all();
    $expectedRolePermissions = DB::table('role_has_permissions')->count();

    $archive = app(BackupService::class)->exportAll();

    $connection = config('database.connections.pgsql');
    $database = 'h_dashboard_drill_'.bin2hex(random_bytes(5));

    $maintenance = backupRestoreDrillMaintenanceConnection($connection);
    $targetRoot = storage_path('framework/testing/restore-drill-'.bin2hex(random_bytes(6)));
    $script = $targetRoot.'/restore-drill.php';
    $drill = null;

    try {
        $maintenance->exec('CREATE DATABASE "'.$database.'"');

        foreach (['app/private', 'framework/cache', 'framework/sessions', 'framework/views', 'logs'] as $directory) {
            File::ensureDirectoryExists($targetRoot.'/'.$directory);
        }

        $basePath = base_path();
        $scriptContents = "<?php\n"
            .'require '.var_export($basePath.'/vendor/autoload.php', true).";\n"
            .'$app = require '.var_export($basePath.'/bootstrap/app.php', true).";\n"
            ."\$app->useStoragePath(\$argv[2]);\n"
            ."\$app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();\n"
            ."\$result = app(\\App\\Services\\Backup\\RestoreService::class)->restoreArchive(\$argv[1]);\n"
            ."echo json_encode(['tables' => \$result->tables, 'rowCount' => \$result->rowCount], JSON_THROW_ON_ERROR);\n";

        expect(file_put_contents($script, $scriptContents))->not->toBeFalse();

        $env = [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql',
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) ($connection['port'] ?? 5432),
            'DB_DATABASE' => $database,
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'CACHE_STORE' => 'array',
            'CACHE_DRIVER' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'LOG_CHANNEL' => 'errorlog',
        ];

        $migrate = Process::env($env)
            ->path(base_path())
            ->timeout(180)
            ->run([PHP_BINARY, 'artisan', 'migrate', '--force', '--no-interaction']);

        expect($migrate->exitCode())->toBe(
            0,
            "Temporary database migration failed:\n".$migrate->errorOutput()."\n".$migrate->output()
        );

        $restore = Process::env($env)
            ->path(base_path())
            ->timeout(120)
            ->run([PHP_BINARY, $script, $archive->path, $targetRoot]);

        expect($restore->exitCode())->toBe(
            0,
            "Restore drill failed:\n".$restore->errorOutput()."\n".$restore->output()
        );

        $result = json_decode($restore->output(), true);
        if (! is_array($result)) {
            throw new RuntimeException(
                "Restore drill did not print JSON.\nSTDOUT: ".$restore->output()."\nSTDERR: ".$restore->errorOutput()
            );
        }

        expect($result['tables'])->toHaveCount(24);
        expect($result['rowCount'])->toBe(array_sum($expectedCounts));

        $drill = backupRestoreDrillConnection($connection, $database);

        foreach ($expectedCounts as $table => $count) {
            $actual = (int) $drill->query('SELECT COUNT(*) FROM "'.$table.'"')->fetchColumn();
            expect($actual)->toBe($count, "Table «{$table}» has the wrong row count after the drill restore.");
        }

        expect($drill->query('SELECT name FROM roles ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))
            ->toBe($expectedRoles);
        expect($drill->query('SELECT name FROM permissions ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))
            ->toBe($expectedPermissions);
        expect((int) $drill->query('SELECT COUNT(*) FROM role_has_permissions')->fetchColumn())
            ->toBe($expectedRolePermissions);

        $statement = $drill->prepare(
            'SELECT COUNT(*) FROM model_has_roles WHERE model_type = ? AND model_id = ? AND role_id = (SELECT id FROM roles WHERE name = ?)'
        );
        $statement->execute([User::class, $user->id, 'admin']);
        expect((int) $statement->fetchColumn())->toBe(1);

        $statement = $drill->prepare(
            'SELECT COUNT(*) FROM model_has_permissions WHERE model_type = ? AND model_id = ? AND permission_id = (SELECT id FROM permissions WHERE name = ?)'
        );
        $statement->execute([User::class, $user->id, 'manage_maintenance']);
        expect((int) $statement->fetchColumn())->toBe(1);

        $statement = $drill->prepare('SELECT title FROM todos WHERE id = ?');
        $statement->execute([$todo->id]);
        expect($statement->fetchColumn())->toBe('وظیفه تمرین بازیابی');
    } finally {
        $drill = null;

        try {
            $maintenance->exec('DROP DATABASE IF EXISTS "'.$database.'" WITH (FORCE)');
        } finally {
            File::deleteDirectory($targetRoot);
        }
    }
});
