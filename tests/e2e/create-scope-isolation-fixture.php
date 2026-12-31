<?php

/**
 * E2E fixture for issue #2390 — GIS and todo scope isolation.
 *
 * Creates two independent org units, each with its own user (direct
 * `organization` + `calendar` permissions and a single `user_units`
 * membership) and its own todo in that unit. Outputs JSON describing the
 * fixture.
 *
 * Usage:
 *   php tests/e2e/create-scope-isolation-fixture.php
 *   php tests/e2e/create-scope-isolation-fixture.php --delete < fixture.json
 *
 * Test-only data: names/codes are generated per invocation and are not real
 * people. The fixture is removed by the spec in `afterAll`.
 */

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;

require __DIR__.'/../../vendor/autoload.php';
$app = require_once __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/**
 * @param  array<string, mixed>  $data
 */
function deleteFixture(array $data): void
{
    $todoIds = array_values(array_filter([
        $data['todoA']['id'] ?? null,
        $data['todoB']['id'] ?? null,
    ], static fn ($id): bool => is_numeric($id)));

    $userIds = array_values(array_filter([
        $data['userA']['id'] ?? null,
        $data['userB']['id'] ?? null,
    ], static fn ($id): bool => is_numeric($id)));

    $nCodes = array_values(array_filter([
        $data['userA']['nCode'] ?? null,
        $data['userB']['nCode'] ?? null,
    ], static fn ($nCode): bool => is_string($nCode) && $nCode !== ''));

    $unitIds = array_values(array_filter([
        $data['unitA']['id'] ?? null,
        $data['unitB']['id'] ?? null,
    ], static fn ($id): bool => is_numeric($id)));

    DB::transaction(function () use ($todoIds, $userIds, $nCodes, $unitIds): void {
        if ($todoIds !== []) {
            DB::table('todos')->whereIn('id', $todoIds)->delete();
        }

        if ($userIds !== []) {
            DB::table('model_has_permissions')
                ->where('model_type', User::class)
                ->whereIn('model_id', $userIds)
                ->delete();
            DB::table('model_has_roles')
                ->where('model_type', User::class)
                ->whereIn('model_id', $userIds)
                ->delete();
            DB::table('user_units')->whereIn('user_id', $userIds)->delete();
            DB::table('users')->whereIn('id', $userIds)->delete();
        }

        if ($nCodes !== []) {
            DB::table('persons')->whereIn('n_code', $nCodes)->delete();
        }

        if ($unitIds !== []) {
            DB::table('units')->whereIn('id', $unitIds)->delete();
        }
    });

    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

function uniqueTenDigitCode(string $table, string $column): string
{
    do {
        $code = '9'.str_pad((string) random_int(0, 999_999_999), 9, '0', STR_PAD_LEFT);
    } while (DB::table($table)->where($column, $code)->exists());

    return $code;
}

if (($argv[1] ?? null) === '--delete') {
    $raw = stream_get_contents(STDIN);
    $data = json_decode($raw === false ? '' : $raw, true);

    if (! is_array($data)) {
        fwrite(STDERR, "Invalid fixture JSON on stdin\n");
        exit(1);
    }

    deleteFixture($data);
    echo "OK\n";
    exit(0);
}

$password = getenv('TEST_PASSWORD');
if (! is_string($password) || $password === '') {
    fwrite(STDERR, "TEST_PASSWORD is required\n");
    exit(1);
}

$token = bin2hex(random_bytes(4));
$today = now()->toDateString();

$tahsilId = (int) (DB::table('tahsils')->value('id') ?? 1);
$estekhdamId = (int) (DB::table('estekhdams')->value('id') ?? 1);
$radifId = (int) (DB::table('radifs')->value('id') ?? 1);
$sematId = (int) (DB::table('semats')->value('id') ?? 1);

$fixture = ['token' => $token];

DB::transaction(function () use (
    $token,
    $today,
    $password,
    $tahsilId,
    $estekhdamId,
    $radifId,
    $sematId,
    &$fixture
): void {
    $unitSpecs = [
        'unitA' => ['name' => "E2E-scope-A-{$token}", 'lat' => 36.6500, 'lng' => 48.4600],
        'unitB' => ['name' => "E2E-scope-B-{$token}", 'lat' => 36.6900, 'lng' => 48.4900],
    ];

    foreach ($unitSpecs as $key => $spec) {
        // Root parent_id keeps the two scopes independent; lat/lng put the
        // unit on the GIS surface.
        $unitId = (int) DB::table('units')->insertGetId([
            'region_id' => null,
            'parent_id' => null,
            'name' => $spec['name'],
            'unit_type_id' => 9,
            'lat' => $spec['lat'],
            'lng' => $spec['lng'],
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fixture[$key] = [
            'id' => $unitId,
            'name' => $spec['name'],
            'lat' => $spec['lat'],
            'lng' => $spec['lng'],
        ];
    }

    $identitySpecs = [
        'A' => ['unitKey' => 'unitA', 'userKey' => 'userA', 'todoKey' => 'todoA'],
        'B' => ['unitKey' => 'unitB', 'userKey' => 'userB', 'todoKey' => 'todoB'],
    ];

    foreach ($identitySpecs as $suffix => $spec) {
        $unitId = $fixture[$spec['unitKey']]['id'];
        $nCode = uniqueTenDigitCode('users', 'n_code');
        $displayName = "E2E Scope {$suffix} {$token}";

        DB::table('persons')->insert([
            'n_code' => $nCode,
            'f_name' => 'E2E',
            'l_name' => "Scope{$suffix}-{$token}",
            'u_id' => $unitId,
            't_id' => $tahsilId,
            's_id' => $sematId,
            'e_id' => $estekhdamId,
            'r_id' => $radifId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $userId = (int) DB::table('users')->insertGetId([
            'n_code' => $nCode,
            'password' => Hash::make($password),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('user_units')->insert([
            'user_id' => $userId,
            'unit_id' => $unitId,
            'role' => 'responsible',
            'is_primary' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fixture[$spec['userKey']] = [
            'id' => $userId,
            'nCode' => $nCode,
            'displayName' => $displayName,
            'unitId' => $unitId,
        ];

        $todoId = (int) DB::table('todos')->insertGetId([
            'title' => "E2E scope todo {$suffix} {$token}",
            'start_at' => now(),
            'unit_id' => $unitId,
            'user_id' => $userId,
            'is_completed' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fixture[$spec['todoKey']] = ['id' => $todoId];
    }
});

app(PermissionRegistrar::class)->forgetCachedPermissions();

foreach (['userA', 'userB'] as $userKey) {
    $user = User::query()->findOrFail($fixture[$userKey]['id']);
    $user->givePermissionTo(['organization', 'calendar']);
}

app(PermissionRegistrar::class)->forgetCachedPermissions();

echo json_encode($fixture, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
