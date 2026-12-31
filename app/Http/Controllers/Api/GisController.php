<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\GisRequest;
use App\Http\Requests\UnitScopedRequest;
use App\Models\Ticket;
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
     * Uses the shared 'gis' namespace (incremented on person changes)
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
     * Get tickets as GeoJSON FeatureCollection with unit location.
     * Query params: bbox, priority, status
     */
    public function tickets(GisRequest $request): JsonResponse
    {
        $accessibleIds = $request->accessibleIds();
        $bbox = $this->normalizedBbox($request);
        $extra = $request->ticketsKeySegment();
        $cacheKey = $this->gisCacheKey('tickets', $accessibleIds, $bbox, $extra);

        $features = Cache::remember($cacheKey, now()->addMinutes(60), function () use ($accessibleIds, $request, $extra) {
            // Only the columns the GeoJSON feature serializes are hydrated — the
            // ticket body (`content`) is never selected. Any new `properties`
            // field must be added here AND in the map below.
            $query = Ticket::query()
                ->with('unit:id,name,lat,lng')
                ->select(
                    'tickets.id',
                    'tickets.ticket_code',
                    'tickets.subject',
                    'tickets.priority',
                    'tickets.status',
                    'tickets.unit_id',
                )
                ->whereIn('unit_id', $accessibleIds)
                ->whereHas('unit', function ($q) use ($request) {
                    $q->whereNotNull('lat')->whereNotNull('lng');
                    $this->applyBbox($q, $request);
                });

            if (isset($extra['priority'])) {
                $query->where('priority', $extra['priority']);
            }
            if (isset($extra['status'])) {
                $query->where('status', $extra['status']);
            }

            $tickets = $query->orderBy('tickets.id')->limit(1000)->get();

            return $tickets->map(function ($ticket) {
                $unit = $ticket->unit;

                return [
                    'type' => 'Feature',
                    'id' => $ticket->id,
                    'geometry' => $unit ? [
                        'type' => 'Point',
                        'coordinates' => [(float) $unit->lng, (float) $unit->lat],
                    ] : null,
                    'properties' => [
                        'id' => $ticket->id,
                        'ticket_code' => $ticket->ticket_code,
                        'title' => $ticket->subject,
                        'priority' => $ticket->priority,
                        'status' => $ticket->status,
                        'unit' => $unit ? [
                            'id' => $unit->id,
                            'name' => $unit->name,
                        ] : null,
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
     * Get summary stats for current viewport.
     * Query params: bbox
     *
     * Permission-gated (#2469): `open_tickets` requires
     * `view_assigned_tickets` or `view_all_tickets`. Callers without the
     * permission receive `null` for that field (not a 403), and `units`
     * stays available to every `map` holder.
     */
    public function stats(GisRequest $request): JsonResponse
    {
        $accessibleIds = $request->accessibleIds();
        $bbox = $this->normalizedBbox($request);
        $cacheKey = $this->gisCacheKey('stats', $accessibleIds, $bbox);

        $data = Cache::remember($cacheKey, now()->addMinutes(60), function () use ($accessibleIds, $request) {
            // Build bbox conditions once and reuse across both counts (#402)
            $bboxConditions = [];
            if (($box = $request->bboxOrNull()) !== null) {
                $bboxConditions = [
                    ['units.lat', '>=', $box['minLat']],
                    ['units.lat', '<=', $box['maxLat']],
                    ['units.lng', '>=', $box['minLon']],
                    ['units.lng', '<=', $box['maxLon']],
                ];
            }

            // Units count (in bbox)
            $unitsCount = Unit::whereIn('id', $accessibleIds)
                ->whereNotNull('lat')->whereNotNull('lng')
                ->when($bboxConditions, fn ($q) => $q->where($bboxConditions))
                ->count();

            // Open tickets count (in bbox via unit) — direct JOIN instead of whereHas (#402)
            // #1728: "open" is Ticket::openSql()'s predicate — rejected is closed.
            $ticketsCount = Ticket::join('units', 'tickets.unit_id', '=', 'units.id')
                ->whereIn('tickets.unit_id', $accessibleIds)
                ->open()
                ->whereNotNull('units.lat')->whereNotNull('units.lng')
                ->when($bboxConditions, fn ($q) => $q->where($bboxConditions))
                ->count();

            return [
                'units' => $unitsCount,
                'open_tickets' => $ticketsCount,
            ];
        });

        // #2469: filter after Cache::remember so permission flags never enter
        // the cache key and a shared scope+bbox entry cannot leak counts across
        // callers. Suppressed fields stay present as null for a stable shape.
        $user = $request->user();
        $canViewTickets = $user?->canAny(['view_assigned_tickets', 'view_all_tickets']) ?? false;

        $data['open_tickets'] = $canViewTickets ? $data['open_tickets'] : null;

        return response()->json($data);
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
