<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UnitScopedRequest;
use App\Models\Unit;
use App\Services\CacheInvalidationServiceInterface;
use App\Support\ScopeCacheKey;
use Illuminate\Http\JsonResponse;

class ReportController extends Controller
{
    public function __construct(
        protected CacheInvalidationServiceInterface $cache
    ) {}

    /**
     * @response array{total: int, with_boundary: int, without_boundary: int, by_type: array<string, int>}
     */
    public function units(UnitScopedRequest $request): JsonResponse
    {
        $accessibleIds = $request->accessibleIds();
        $scopeHash = ScopeCacheKey::hash($accessibleIds);

        $data = $this->cache->remember('report_units', $scopeHash, function () use ($accessibleIds) {
            // Single query: total + with_boundary via conditional aggregation (was 2 count queries)
            $stats = Unit::whereIn('id', $accessibleIds)
                ->selectRaw('COUNT(*) as total, SUM(CASE WHEN boundary_id IS NOT NULL THEN 1 ELSE 0 END) as with_boundary')
                ->first();

            $total = (int) $stats->total;
            $withBoundary = (int) $stats->with_boundary;
            $withoutBoundary = $total - $withBoundary;

            $byType = Unit::query()
                ->selectRaw('COALESCE(unit_types.name, ?) as type_name, COUNT(units.id) as count', ['نامشخص'])
                ->leftJoin('unit_types', 'units.unit_type_id', '=', 'unit_types.id')
                ->whereIn('units.id', $accessibleIds)
                ->groupBy('type_name')
                ->pluck('count', 'type_name')
                ->toArray();

            return [
                'total' => $total,
                'with_boundary' => $withBoundary,
                'without_boundary' => $withoutBoundary,
                'by_type' => $byType,
            ];
        }, 10);

        return response()->json($data);
    }
}
