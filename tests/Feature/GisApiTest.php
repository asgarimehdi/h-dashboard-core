<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\GisController;
use App\Http\Requests\UnitScopedRequest;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Concerns\InteractsWithApiTokens;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

covers(GisController::class);

class GisApiTest extends TestCase
{
    use InteractsWithApiTokens;
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Session::flush();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    protected function createChildUnit(Unit $parent, string $name, float $lat, float $lng): Unit
    {
        return Unit::create([
            'name' => $name,
            'parent_id' => $parent->id,
            'lat' => $lat,
            'lng' => $lng,
        ]);
    }

    /**
     * Bulk-insert located child units under $parent.
     *
     * Raw inserts on purpose: 1,000+ factory rows would dominate the suite's
     * runtime, and the endpoints only need rows the scope CTE can find.
     *
     * @return array<int, int> child ids ascending
     */
    private function seedLocatedUnits(int $parentId, int $count): array
    {
        $now = now();
        $rows = [];

        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'name' => 'Located '.$i,
                'parent_id' => $parentId,
                'lat' => 36.5 + ($i / 100000),
                'lng' => 48.5 + ($i / 100000),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            Unit::insert($chunk);
        }

        return Unit::where('parent_id', $parentId)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * UnitFactory assigns random lat/lng that may fall outside the test bbox
     * (48-49E, 36-37N), hiding units from GIS responses.
     * Pin the user's unit inside the bbox after creation.
     *
     * @param  array<int, string>  $permissions
     */
    private function createBBoxUserWith(array $permissions = ['organization']): array
    {
        $result = $this->createUserWithUnit($permissions);
        $result['unit']->update(['lat' => 36.669343, 'lng' => 48.47163]);

        return $result;
    }

    private function createBBoxUser(): array
    {
        return $this->createBBoxUserWith(['organization']);
    }

    /** @test */
    public function test_unauthenticated_user_cannot_access_gis_apis(): void
    {
        $this->getJson('/api/gis/units')->assertStatus(401);
        $this->getJson('/api/gis/clusters')->assertStatus(401);
    }

    /** @test */
    public function test_gis_units_returns_geojson_feature_collection(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUser();
        $this->createChildUnit($unit, 'Child Unit', 36.7, 48.5);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/units?bbox=48,36,49,37', $token);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'type', 'features' => [
                    '*' => ['type', 'id', 'geometry', 'properties'],
                ],
            ]);

        $this->assertEquals('FeatureCollection', $response->json('type'));
        $this->assertCount(2, $response->json('features'));
    }

    /** @test */
    public function test_gis_units_filters_by_bbox(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUser();
        $unit->update(['lat' => 36.669343, 'lng' => 48.47163]);
        $this->createChildUnit($unit, 'Child In BBox', 36.67, 48.48);
        $this->createChildUnit($unit, 'Child Out BBox', 38.0, 50.0); // clearly outside

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/units?bbox=48,36,49,37', $token);

        // Parent unit + Child In BBox = 2; Child Out BBox filtered out
        $features = $response->json('features');
        $this->assertCount(2, $features);
        $names = array_column(array_column($features, 'properties'), 'name');
        $this->assertContains($unit->name, $names);
        $this->assertContains('Child In BBox', $names);
    }

    /**
     * #1964: when the layer is truncated at 1000 rows, the kept subset must be
     * the lowest ids — the same subset on every call, not an arbitrary slice.
     *
     * @test
     */
    public function test_gis_units_truncation_keeps_the_lowest_ids_deterministically(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUser();
        $childIds = $this->seedLocatedUnits($unit->id, 1004); // 1005 located units in scope
        $allIds = array_merge([(int) $unit->id], $childIds);
        sort($allIds);
        $expected = array_slice($allIds, 0, 1000);

        $token = $this->createApiToken($user, ['gis:read']);

        // No bbox: the spatial filter is a no-op and every located unit is in scope.
        $first = array_map('intval', collect(
            $this->apiGet('/api/gis/units', $token)->assertOk()->json('features')
        )->pluck('id')->all());

        Cache::flush(); // without this the second call is served from cache and proves nothing

        $second = array_map('intval', collect(
            $this->apiGet('/api/gis/units', $token)->assertOk()->json('features')
        )->pluck('id')->all());

        $this->assertCount(1000, $first);
        $this->assertSame($expected, $first);
        $this->assertSame($first, $second);
        $this->assertNotContains($allIds[1000], $first);
    }

    /**
     * Structural guard: the truncation must be ordered on the driving table's
     * unique id, so a future refactor cannot silently drop the tie-breaker.
     *
     * @test
     */
    public function test_gis_truncated_queries_carry_an_order_by_on_the_driving_table(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUserWith(['organization']);
        $token = $this->createApiToken($user, ['gis:read']);

        DB::enableQueryLog();
        foreach ([
            ['/api/gis/units', 'order by "units"."id" asc'],
        ] as [$uri, $needle]) {
            Cache::flush();
            DB::flushQueryLog();

            $this->apiGet($uri, $token)->assertOk();

            $sqls = array_column(DB::getQueryLog(), 'query');
            $this->assertTrue(
                collect($sqls)->contains(fn (string $sql) => str_contains($sql, $needle)),
                "{$uri} lacks `{$needle}`"
            );
        }
        DB::disableQueryLog();
    }

    /** @test */
    public function test_gis_clusters_returns_clustered_data(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUser();
        $this->createChildUnit($unit, 'Cluster Unit 1', 36.669, 48.471);
        $this->createChildUnit($unit, 'Cluster Unit 2', 36.670, 48.472);
        $this->createChildUnit($unit, 'Cluster Unit 3', 37.0, 49.0); // far away

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/clusters?zoom=10&bbox=48,36,49,37', $token);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'type', 'features' => [
                    '*' => ['type', 'geometry', 'properties' => ['count']],
                ],
            ]);

        $this->assertEquals('FeatureCollection', $response->json('type'));
        // At least one cluster in the bbox (all parent units cluster together at low zoom)
        $this->assertGreaterThan(0, count($response->json('features')));
    }

    /**
     * #1805: a zoom the grid maths cannot survive. `-2000` underflows pow() to
     * 0.0, so `0.5 / 0.0` throws DivisionByZeroError; `-1023` overflows the
     * quotient to INF, which `sprintf('%f')` writes into the raw SQL. `-5`
     * returns 200 today — this pins the 0..22 contract instead. `23` pins
     * `max:22` exactly, and `abc` proves validation runs before the
     * controller's `(int)` cast.
     *
     * @return array<string, array{string}>
     */
    public static function invalidZoomSamples(): array
    {
        return [
            'division-by-zero band' => ['-2000'],
            'INF-in-SQL band' => ['-1023'],
            'ordinary negative' => ['-5'],
            'above the Leaflet max' => ['23'],
            'not an integer' => ['abc'],
        ];
    }

    /** @test */
    #[DataProvider('invalidZoomSamples')]
    public function test_gis_clusters_rejects_invalid_zoom(string $zoom): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        $this->apiGet("/api/gis/clusters?zoom={$zoom}&bbox=48,36,49,37", $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('zoom');
    }

    /** @test */
    public function test_gis_clusters_accepts_the_zoom_boundaries(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        foreach ([0, 22] as $zoom) {
            $this->apiGet("/api/gis/clusters?zoom={$zoom}&bbox=48,36,49,37", $token)
                ->assertStatus(200)
                ->assertJsonPath('type', 'FeatureCollection');
        }
    }

    /** @test */
    public function test_gis_clusters_defaults_to_zoom_ten(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        $this->apiGet('/api/gis/clusters?bbox=48,36,49,37', $token)
            ->assertStatus(200)
            ->assertJsonPath('type', 'FeatureCollection');
    }

    /**
     * #1721 precedent: a rejected request must never reach the cache.
     *
     * @test
     */
    public function test_invalid_zoom_never_touches_the_cache(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        Cache::spy();
        Cache::shouldReceive('remember')->never();

        $this->apiGet('/api/gis/clusters?zoom=-2000&bbox=48,36,49,37', $token)
            ->assertStatus(422);
    }

    /** @test */
    public function test_gis_apis_respect_accessible_units(): void
    {
        ['user' => $user, 'unit' => $unit] = $this->createBBoxUser();
        $unit->update(['name' => 'Unit A', 'lat' => 36.669, 'lng' => 48.471]);
        $this->createChildUnit($unit, 'Unit A Child', 36.67, 48.48);

        // Create another unit not accessible to user
        $unitB = Unit::create(['name' => 'Unit B', 'lat' => 36.7, 'lng' => 48.5]);
        Person::factory()->create(['u_id' => $unitB->id]);

        $token = $this->createApiToken($user, ['gis:read']);
        $response = $this->apiGet('/api/gis/units?bbox=48,36,49,37', $token);

        // Should only see Unit A and its child, not Unit B
        $features = $response->json('features');
        $this->assertCount(2, $response->json('features'));
        $names = array_column($features, 'properties.name');
        $this->assertNotContains('Unit B', $names);
    }

    /** @test */
    public function test_gis_cache_key_is_independent_of_accessible_ids_order(): void
    {
        $controller = $this->app->make(GisController::class);

        $method = new \ReflectionMethod($controller, 'gisCacheKey');
        $method->setAccessible(true);

        $key1 = $method->invoke($controller, 'units', [3, 1, 2], 'bbox');
        $key2 = $method->invoke($controller, 'units', [1, 2, 3], 'bbox');
        $key3 = $method->invoke($controller, 'units', [2, 3, 1], 'bbox');

        $this->assertSame($key1, $key2);
        $this->assertSame($key1, $key3);
    }

    /**
     * Every shape a client can get wrong: part count, non-numeric parts,
     * reversed axes, a degenerate box, and out-of-range coordinates.
     *
     * @return array<string, array{string}>
     */
    public static function malformedBboxSamples(): array
    {
        return [
            'three parts' => ['48,36,49'],
            'five parts' => ['48,36,49,37,5'],
            'non numeric' => ['abc,def,ghi,jkl'],
            'partially non numeric' => ['48,36,abc,37'],
            'reversed lon' => ['49,36,48,37'],
            'reversed lat' => ['48,37,49,36'],
            'degenerate' => ['48,36,48,37'],
            'out of range lon' => ['-181,36,49,37'],
            'out of range lat' => ['48,-91,49,37'],
        ];
    }

    /**
     * #1721: a malformed viewport used to be a silent 200 — full data for a
     * 3/5-part box, empty data for a non-numeric 4-part box. It must be a 422
     * on every GIS endpoint, not an ignored filter.
     */
    #[DataProvider('malformedBboxSamples')]
    public function test_every_gis_endpoint_rejects_a_malformed_bbox(string $bbox): void
    {
        ['user' => $user] = $this->createBBoxUserWith(['organization']);
        $token = $this->createApiToken($user, ['gis:read']);

        foreach (['units', 'clusters'] as $endpoint) {
            $this->apiGet("/api/gis/{$endpoint}?bbox=".urlencode($bbox), $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors('bbox');
        }
    }

    /**
     * An array bbox used to reach `explode(',', array)` and 500 (#1721).
     *
     * @test
     */
    public function test_gis_rejects_an_array_bbox_instead_of_500(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        $this->apiGet('/api/gis/units?bbox[]=1', $token)
            ->assertStatus(422)
            ->assertJsonValidationErrors('bbox');
    }

    /**
     * An empty bbox means "no viewport", not "invalid viewport" (#1721).
     *
     * @test
     */
    public function test_gis_treats_an_empty_bbox_as_absent(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        $this->apiGet('/api/gis/units?bbox=', $token)->assertStatus(200);
    }

    /**
     * A rejected viewport never reaches the cache, so it cannot write an
     * unfiltered payload under any key (#1721).
     *
     * @test
     */
    public function test_malformed_bbox_never_touches_the_cache(): void
    {
        ['user' => $user] = $this->createBBoxUser();
        $token = $this->createApiToken($user, ['gis:read']);

        Cache::spy();
        Cache::shouldReceive('remember')->never();

        $this->apiGet('/api/gis/units?bbox=48,36,49', $token)->assertStatus(422);
    }

    /**
     * The cache key format for a valid viewport is unchanged by #1721
     * (4 decimals, `all` only when the parameter is absent).
     *
     * @test
     */
    public function test_normalized_bbox_key_format_is_unchanged(): void
    {
        $controller = $this->app->make(GisController::class);

        $method = new \ReflectionMethod($controller, 'normalizedBbox');
        $method->setAccessible(true);

        $withBbox = UnitScopedRequest::create('/api/gis/units', 'GET', ['bbox' => '48.47163,36.669343,49,37']);
        $withoutBbox = UnitScopedRequest::create('/api/gis/units', 'GET');

        $this->assertSame('48.4716,36.6693,49,37', $method->invoke($controller, $withBbox));
        $this->assertSame('all', $method->invoke($controller, $withoutBbox));
    }
}
