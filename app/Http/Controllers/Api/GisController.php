<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\GisRequest;
use App\Http\Requests\UnitScopedRequest;
use App\Models\Unit;
use App\Services\CacheInvalidationServiceInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class GisController extends Controller
{
    public function __construct(
        protected CacheInvalidationServiceInterface $cache
    ) {}

    /**
     * Apply bbox spatial filter using lat/lng columns (works without geom column).
     *
     * The viewport has already been validated into an array by GisRequest, so
     * there is no "malformed means unfiltered" branch left (#1721).
     */
    protected function applyBbox($query, UnitScopedRequest $request)
    {
        $box = $request->bboxOrNull();

        if ($box === null) {
            return $query;
        }

        $query->whereBetween('lat', [$box['minLat'], $box['maxLat']])
            ->whereBetween('lng', [$box['minLon'], $box['maxLon']]);

        return $query;
    }

    /**
     * Build a normalized bbox string for cache keys (4 decimal places ≈ 11m precision).
     * Fixes Issue #456: GIS bbox rounding caused incorrect map data display.
     */
    protected function normalizedBbox(UnitScopedRequest $request): string
    {
        $box = $request->bboxOrNull();

        if ($box === null) {
            return 'all';
        }

        return implode(',', [
            round($box['minLon'], 4),
            round($box['minLat'], 4),
            round($box['maxLon'], 4),
            round($box['maxLat'], 4),
        ]);
    }

    /**
     * Build a cache key for GIS endpoints via the unified service.
     * Uses the shared 'gis' namespace (incremented on hardware/person changes)
     * and includes the endpoint in extra data for per-endpoint separation.
     * Sorts accessibleIds to ensure consistent cache keys regardless of DB result order.
     */
    protected function gisCacheKey(string $endpoint, array $accessibleIds, string $bbox, array $extra = []): string
    {
        $idStrings = array_map('strval', $accessibleIds);
        sort($idStrings, SORT_STRING);
        $scopeHash = md5(implode(',', $idStrings));
        $extra = array_merge(['endpoint' => $endpoint], $extra);
        $extraHash = md5(serialize($extra));

        return $this->cache->cacheKey('gis', $scopeHash, "{$bbox}:{$extraHash}");
    }

    /**
     * Get units as GeoJSON FeatureCollection within spatial bounds.
     * Query params: bbox (minLon,minLat,maxLon,maxLat)
     */
    public function units(GisRequest $request): JsonResponse
    {
        $accessibleIds = $request->accessibleIds();
        $bbox = $this->normalizedBbox($request);
        $cacheKey = $this->gisCacheKey('units', $accessibleIds, $bbox);

        $features = Cache::remember($cacheKey, now()->addMinutes(60), function () use ($accessibleIds, $request) {
            $query = Unit::whereIn('id', $accessibleIds)
                ->whereNotNull('lat')
                ->whereNotNull('lng')
                ->select('id', 'name', 'unit_type_id', 'parent_id', 'region_id', 'lat', 'lng');

            $this->applyBbox($query, $request);

            $units = $query->orderBy('units.id')->limit(1000)->get();

            return $units->map(function ($unit) {
                return [
                    'type' => 'Feature',
                    'id' => $unit->id,
                    'geometry' => [
                        'type' => 'Point',
                        'coordinates' => [(float) $unit->lng, (float) $unit->lat],
                    ],
                    'properties' => [
                        'id' => $unit->id,
                        'name' => $unit->name,
                        'unit_type_id' => $unit->unit_type_id,
                        'parent_id' => $unit->parent_id,
                        'region_id' => $unit->region_id,
                        'lat' => (float) $unit->lat,
                        'lng' => (float) $unit->lng,
                    ],
                ];
            })->values()->all();
        });

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $features,
        ]);
    }

    /**
     * Get clustered units for low zoom levels.
     * Query params: zoom, bbox
     */
    public function clusters(GisRequest $request): JsonResponse
    {
        $accessibleIds = $request->accessibleIds();
        $bbox = $this->normalizedBbox($request);
        $zoom = (int) $request->get('zoom', 10);
        $cacheKey = $this->gisCacheKey('clusters', $accessibleIds, $bbox, ['zoom' => $zoom]);

        $features = Cache::remember($cacheKey, now()->addMinutes(60), function () use ($accessibleIds, $request, $zoom) {
            // Grid size in degrees, adjusted by zoom
            $gridSize = max(0.005, 0.5 / pow(2, $zoom - 2));

            // Build query with raw SQL for grouping (#400)
            // Portable grid bucketing: snap to the nearest grid line via ROUND(l/g)*g —
            // equivalent to PostGIS ST_SnapToGrid but works on sqlite/MySQL/PG.
            $selectRaw = sprintf(
                'COUNT(*) as count,
                ROUND(lng / %f) * %f as lng_key,
                ROUND(lat / %f) * %f as lat_key,
                AVG(lat) as lat,
                AVG(lng) as lng',
                $gridSize, $gridSize, $gridSize, $gridSize
            );

            $query = Unit::whereIn('id', $accessibleIds)
                ->whereNotNull('lat')->whereNotNull('lng')
                ->selectRaw($selectRaw);

            $this->applyBbox($query, $request);

            $clusters = $query
                ->groupBy('lat_key', 'lng_key')
                ->get();

            return $clusters->map(function ($cluster) {
                return [
                    'type' => 'Feature',
                    'geometry' => [
                        'type' => 'Point',
                        'coordinates' => [(float) $cluster->lng, (float) $cluster->lat],
                    ],
                    'properties' => [
                        'count' => (int) $cluster->count,
                    ],
                ];
            })->values()->all();
        });

        return response()->json([
            'type' => 'FeatureCollection',
            'features' => $features,
        ]);
    }
}
