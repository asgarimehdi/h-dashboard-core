<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\UnitType;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(User::class);

class ApiAbilityTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * Create a user with a real Sanctum token bearing specific abilities.
     * Optionally assign Spatie permissions so role_or_permission middleware passes,
     * and/or a Spatie role (issue #1864: root writes need the `admin` role).
     */
    private function createTokenWithAbilities(array $abilities, array $permissions = [], ?string $role = null): string
    {
        $args = [];
        if ($permissions) {
            $args['permissions'] = $permissions;
        }
        if ($role) {
            $args['role'] = $role;
        }
        ['user' => $user] = $this->createUserWithUnit(...$args);

        return $user->createToken('test-token', $abilities)->plainTextToken;
    }

    private function apiGet(string $url, string $token): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->getJson($url);
    }

    private function apiPost(string $url, array $data, string $token): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->postJson($url, $data);
    }

    private function apiPut(string $url, array $data, string $token): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ])->putJson($url, $data);
    }

    private function apiDelete(string $url, string $token): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->deleteJson($url);
    }

    private function flutterAbilities(): array
    {
        return [
            'units:read', 'units:write',
            'persons:read', 'persons:write',
            'hr:read',
            'notifications:read', 'notifications:write',
            'gis:read',
            'reports:read',
        ];
    }

    // ──────────────────────────────────────────────
    // Units
    // ──────────────────────────────────────────────

    public function test_units_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['notifications:read']);
        $this->apiGet('/api/units', $token)->assertForbidden();
    }

    public function test_units_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['units:read'], ['organization']);
        $this->apiGet('/api/units', $token)->assertOk();
    }

    public function test_units_write_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['units:read'], ['organization']);
        $this->apiPost('/api/units', ['name' => 'Test'], $token)->assertForbidden();
    }

    public function test_units_write_allowed_with_ability(): void
    {
        // Issue #1864: creating a root is admin-only.
        $this->seed(RoleSeeder::class);

        // Issue #1649: non-root units need an allowed parent, so pin the root
        // type id instead of relying on the sequence.
        DB::table('unit_types')->insert([
            'id' => UnitType::ROOT_ID,
            'name' => 'Test Type',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->resyncSequence('unit_types');
        $token = $this->createTokenWithAbilities(['units:read', 'units:write'], ['organization'], 'admin');
        $this->apiPost('/api/units', [
            'name' => 'Test Unit',
            'unit_type_id' => UnitType::ROOT_ID,
        ], $token)->assertCreated();
    }

    // ──────────────────────────────────────────────
    // Persons
    // ──────────────────────────────────────────────

    public function test_persons_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['notifications:read']);
        $this->apiGet('/api/persons', $token)->assertForbidden();
    }

    public function test_persons_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['persons:read'], ['kargozini']);
        $this->apiGet('/api/persons', $token)->assertOk();
    }

    public function test_persons_write_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['persons:read'], ['manage_personnel']);
        $this->apiPost('/api/persons', ['n_code' => '123'], $token)->assertForbidden();
    }

    // ──────────────────────────────────────────────
    // HR
    // ──────────────────────────────────────────────

    public function test_hr_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['notifications:read'], ['view_hr_dashboard']);
        $this->apiGet('/api/hr/stats', $token)->assertForbidden();
    }

    public function test_hr_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['hr:read'], ['view_hr_dashboard']);
        $this->apiGet('/api/hr/stats', $token)->assertOk();
    }

    public function test_hr_read_denied_without_permission(): void
    {
        $token = $this->createTokenWithAbilities(['hr:read']);
        $this->apiGet('/api/hr/stats', $token)->assertForbidden();
    }

    // ──────────────────────────────────────────────
    // Reports
    // ──────────────────────────────────────────────

    public function test_reports_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['notifications:read']);
        $this->apiGet('/api/reports/units', $token)->assertForbidden();
    }

    public function test_reports_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['reports:read'], ['manage_personnel']);
        $this->apiGet('/api/reports/units', $token)->assertOk();
    }

    // ──────────────────────────────────────────────
    // Notifications
    // ──────────────────────────────────────────────

    public function test_notifications_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['units:read']);
        $this->apiGet('/api/notifications', $token)->assertForbidden();
    }

    public function test_notifications_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['notifications:read']);
        $this->apiGet('/api/notifications', $token)->assertOk();
    }

    /**
     * Issue #1002: mutations are gated behind their own `notifications:write`
     * ability, so a read-only token keeps its 200s on the two GETs and gets
     * a 403 on both POSTs — the endpoint group stays bifurcated like persons
     * already is.
     */
    public function test_notifications_read_only_token_denied_on_writes(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Test',
            'body' => 'Body',
            'is_read' => false,
        ]);

        $token = $user->createToken('test-token', ['notifications:read'])->plainTextToken;

        $this->apiGet('/api/notifications', $token)->assertOk();
        $this->apiGet('/api/notifications/unread-count', $token)->assertOk();
        $this->apiPost("/api/notifications/{$notification->id}/read", [], $token)->assertForbidden();
        $this->apiPost('/api/notifications/read-all', [], $token)->assertForbidden();

        // The security claim is data-shaped: a read-only token must not be able
        // to flip unread-state, so the row stays unread in the database.
        $notification->refresh();
        $this->assertFalse($notification->is_read);
        $this->assertDatabaseHas('notifications', ['id' => $notification->id, 'is_read' => false]);
    }

    public function test_notifications_write_ability_grants_full_access(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $notification = Notification::create([
            'user_id' => $user->id,
            'type' => 'test',
            'title' => 'Test',
            'body' => 'Body',
            'is_read' => false,
        ]);

        $token = $user->createToken('test-token', ['notifications:read', 'notifications:write'])->plainTextToken;

        $this->apiGet('/api/notifications', $token)->assertOk();
        $this->apiGet('/api/notifications/unread-count', $token)->assertOk();
        $this->apiPost("/api/notifications/{$notification->id}/read", [], $token)->assertOk();
        $this->apiPost('/api/notifications/read-all', [], $token)->assertOk();
    }

    /**
     * Issue #1002: the mint path must carry both notification abilities for
     * every user so the new POST gate cannot silently 403 standard clients.
     */
    public function test_login_token_mints_notifications_read_and_write(): void
    {
        ['user' => $user] = $this->createUserWithUnit();
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $this->assertContains('notifications:read', $abilities);
        $this->assertContains('notifications:write', $abilities);
    }

    // ──────────────────────────────────────────────
    // GIS
    // ──────────────────────────────────────────────

    public function test_gis_read_denied_without_ability(): void
    {
        $token = $this->createTokenWithAbilities(['units:read'], ['organization']);
        $this->apiGet('/api/gis/units', $token)->assertForbidden();
    }

    public function test_gis_read_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['gis:read'], ['organization']);
        $this->apiGet('/api/gis/units', $token)->assertOk();
    }

    public function test_gis_clusters_allowed_with_ability(): void
    {
        $token = $this->createTokenWithAbilities(['gis:read'], ['organization']);
        $this->apiGet('/api/gis/clusters', $token)->assertOk();
    }

    public function test_gis_read_denied_without_permission(): void
    {
        $token = $this->createTokenWithAbilities(['gis:read']);
        $this->apiGet('/api/gis/units', $token)->assertForbidden();
    }

    /**
     * `organization` is the permission that mints `gis:read`
     * (ApiAbilities::MAP), and the route group gates on the same permission —
     * a login-shaped token must pass both halves.
     */
    public function test_organization_permission_token_can_access_gis_read(): void
    {
        ['user' => $user] = $this->createUserWithUnit(permissions: ['organization']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->assertContains('gis:read', $this->getTokenAbilities($token));
        $this->apiGet('/api/gis/units', $token)->assertOk();
        $this->apiGet('/api/gis/clusters', $token)->assertOk();
    }

    /** Nested middleware is AND — `gis:read` without `organization` is not enough. */
    public function test_manage_personnel_alone_is_not_enough_without_the_gis_gate(): void
    {
        $token = $this->createTokenWithAbilities(['gis:read'], ['manage_personnel']);

        $this->apiGet('/api/gis/units', $token)->assertForbidden();
        $this->apiGet('/api/gis/clusters', $token)->assertForbidden();
    }

    // ──────────────────────────────────────────────
    // Legacy wildcard token
    // ──────────────────────────────────────────────

    public function test_legacy_wildcard_token_has_full_access(): void
    {
        ['user' => $user] = $this->createUserWithUnit(
            permissions: [
                'view_hr_dashboard', 'manage_org_chart',
                'organization', 'manage_personnel',
            ]
        );
        $token = $user->createToken('legacy', ['*'])->plainTextToken;

        $this->apiGet('/api/units', $token)->assertOk();
        $this->apiGet('/api/persons', $token)->assertOk();
        $this->apiGet('/api/hr/stats', $token)->assertOk();
        $this->apiGet('/api/hr/org-chart', $token)->assertOk();
        $this->apiGet('/api/reports/units', $token)->assertOk();
        $this->apiGet('/api/notifications', $token)->assertOk();
        $this->apiGet('/api/gis/units', $token)->assertOk();
        $this->apiGet('/api/gis/clusters', $token)->assertOk();
    }

    // ──────────────────────────────────────────────
    // Full Flutter token smoke pass
    // ──────────────────────────────────────────────

    public function test_flutter_token_full_smoke_pass(): void
    {
        ['user' => $user] = $this->createUserWithUnit(
            permissions: [
                'view_hr_dashboard', 'manage_org_chart',
                'organization', 'manage_personnel',
            ]
        );
        $token = $user->createToken('flutter', $this->flutterAbilities())->plainTextToken;

        $this->apiGet('/api/units', $token)->assertOk();
        $this->apiGet('/api/persons', $token)->assertOk();
        $this->apiGet('/api/hr/stats', $token)->assertOk();
        $this->apiGet('/api/hr/org-chart', $token)->assertOk();
        $this->apiGet('/api/reports/units', $token)->assertOk();
        $this->apiGet('/api/notifications', $token)->assertOk();
        $this->apiGet('/api/gis/units', $token)->assertOk();
        $this->apiGet('/api/gis/clusters', $token)->assertOk();
    }

    // ──────────────────────────────────────────────
    // Unauthenticated
    // ──────────────────────────────────────────────

    public function test_unauthenticated_request_returns_401(): void
    {
        $this->getJson('/api/units')->assertUnauthorized();
    }

    // ──────────────────────────────────────────────
    // Token abilities derived from user permissions (Plan 003)
    // ──────────────────────────────────────────────

    /**
     * Get the raw abilities array from a user's login token by hitting /api/login.
     * Returns the token string; decode it to inspect abilities if needed.
     */
    private function loginAndGetToken(string $nCode, string $password = 'password'): string
    {
        $response = $this->postJson('/api/login', [
            'n_code' => $nCode,
            'password' => $password,
        ]);
        $response->assertOk();

        return $response->json('token');
    }

    /**
     * Decode a Sanctum token's abilities by looking up the PersonalAccessToken.
     * This avoids JWT parsing and uses Laravel's token storage directly.
     */
    private function getTokenAbilities(string $token): array
    {
        $plain = PersonalAccessToken::findToken($token);

        return $plain?->abilities ?? [];
    }

    public function test_user_role_token_carries_only_its_own_abilities(): void
    {
        // user role holds no permissions
        ['user' => $user] = $this->createUserWithUnit();

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $this->assertContains('notifications:read', $abilities);
        $this->assertContains('notifications:write', $abilities);
        $this->assertNotContains('reports:read', $abilities);
        $this->assertNotContains('persons:read', $abilities);
        $this->assertNotContains('units:read', $abilities);
        $this->assertNotContains('hr:read', $abilities);
        $this->assertNotContains('gis:read', $abilities);
    }

    public function test_expert_role_token_carries_only_its_own_abilities(): void
    {
        // expert role holds no permissions, like user
        ['user' => $user] = $this->createUserWithUnit();

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $this->assertContains('notifications:read', $abilities);
        $this->assertContains('notifications:write', $abilities);
        $this->assertNotContains('units:read', $abilities);
        $this->assertNotContains('persons:read', $abilities);
        $this->assertNotContains('reports:read', $abilities);
        $this->assertNotContains('hr:read', $abilities);
        $this->assertNotContains('gis:read', $abilities);
    }

    public function test_unit_manager_role_token_includes_reports_and_units(): void
    {
        // unit_manager has: organization, manage_personnel
        ['user' => $user] = $this->createUserWithUnit(
            permissions: ['organization', 'manage_personnel']
        );

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $this->assertContains('units:read', $abilities);
        $this->assertContains('units:write', $abilities);
        $this->assertContains('gis:read', $abilities); // from organization
        $this->assertContains('persons:read', $abilities); // from manage_personnel
        $this->assertContains('persons:write', $abilities); // from manage_personnel
        $this->assertContains('reports:read', $abilities); // from manage_personnel
        $this->assertNotContains('hr:read', $abilities);
    }

    public function test_admin_role_token_includes_all_abilities(): void
    {
        // admin gets all permissions via RoleSeeder::syncPermissions(Permission::all())
        ['user' => $user] = $this->createUserWithUnit(permissions: [
            'kargozini', 'organization', 'op-cache',
            'manage_users', 'manage_roles', 'manage_maintenance',
            'view_hr_dashboard', 'manage_personnel', 'manage_org_chart',
        ]);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $expected = [
            'units:read', 'units:write',
            'persons:read', 'persons:write',
            'hr:read',
            'notifications:read', 'notifications:write',
            'gis:read',
            'reports:read',
        ];

        foreach ($expected as $ability) {
            $this->assertContains($ability, $abilities, "Missing ability: $ability");
        }
    }

    public function test_kargozini_permission_token_includes_persons_read(): void
    {
        // kargozini permission alone grants persons:read (not write, not reports)
        ['user' => $user] = $this->createUserWithUnit(permissions: ['kargozini']);

        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;
        $abilities = $this->getTokenAbilities($token);

        $this->assertContains('persons:read', $abilities);
        $this->assertNotContains('persons:write', $abilities);
        $this->assertNotContains('reports:read', $abilities);
    }

    // ──────────────────────────────────────────────
    // New Spatie gates on read groups (Plan 003)
    // ──────────────────────────────────────────────

    public function test_user_role_cannot_access_reports_read(): void
    {
        // user role holds no permissions → no manage_personnel → 403 on /api/reports/*
        ['user' => $user] = $this->createUserWithUnit();
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/reports/units', $token)->assertForbidden();
    }

    public function test_user_role_cannot_access_hr_read(): void
    {
        // user role holds no permissions → no view_hr_dashboard → 403 on /api/hr/*
        ['user' => $user] = $this->createUserWithUnit();
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/hr/stats', $token)->assertForbidden();
        $this->apiGet('/api/hr/org-chart', $token)->assertForbidden();
    }

    public function test_user_role_cannot_access_units_read(): void
    {
        // user role holds no permissions → no organization → 403 on /api/units
        ['user' => $user] = $this->createUserWithUnit();
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/units', $token)->assertForbidden();
    }

    public function test_user_role_cannot_access_gis_read(): void
    {
        // user role holds no permissions → no organization → 403 on /api/gis/*
        ['user' => $user] = $this->createUserWithUnit();
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/gis/units', $token)->assertForbidden();
        $this->apiGet('/api/gis/clusters', $token)->assertForbidden();
    }

    public function test_user_role_cannot_access_persons_read(): void
    {
        // user role holds no permissions → no kargozini|manage_personnel → 403 on /api/persons
        ['user' => $user] = $this->createUserWithUnit();
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/persons', $token)->assertForbidden();
    }

    public function test_kargozini_permission_can_access_persons_read(): void
    {
        // kargozini permission grants persons:read + the Spatie gate kargozini|manage_personnel
        ['user' => $user] = $this->createUserWithUnit(permissions: ['kargozini']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/persons', $token)->assertOk();
    }

    public function test_organization_permission_can_access_gis_read(): void
    {
        // organization permission grants gis:read + the Spatie gate on /api/gis/*
        ['user' => $user] = $this->createUserWithUnit(permissions: ['organization']);
        $token = $user->createToken('flutter-app', $user->getApiTokenAbilities())->plainTextToken;

        $this->apiGet('/api/gis/units', $token)->assertOk();
        $this->apiGet('/api/gis/clusters', $token)->assertOk();
    }
}
