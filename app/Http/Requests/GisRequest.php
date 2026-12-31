<?php

namespace App\Http\Requests;

use App\Models\Ticket;
use App\Support\Bbox;
use Closure;
use Illuminate\Validation\Rule;

/**
 * The GIS map endpoints' parameters on top of the shared unit scope.
 *
 * A malformed `bbox` is a 422, never a silently ignored filter (#1721). The
 * validation uses the same normaliser as the cache key (#1245), so the two
 * can never disagree about what a viewport means.
 */
class GisRequest extends UnitScopedRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            // #1805 — same 0..22 contract as DiseaseMapRequest; out-of-range
            // must be a 422, not a 500 from pow()/raw SQL.
            'zoom' => ['nullable', 'integer', 'min:0', 'max:22'],
            // #1811: `priority`/`status` (tickets) are passed to a typed
            // `where()`. An array value must be a 422 instead of a
            // TypeError/coerced 200.
            //
            // #2109: `priority`/`status` share the ticket vocabulary with
            // `/api/tickets` so an unknown value is a 422 instead of a cached
            // empty collection.
            'priority' => ['sometimes', 'nullable', 'string', Rule::in(Ticket::PRIORITIES)],
            'status' => ['sometimes', 'nullable', 'string', Rule::in(Ticket::STATUSES)],
            'bbox' => [
                'nullable',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (Bbox::normalize(is_string($value) ? $value : null) === null) {
                        $fail('محدوده جغرافیایی معتبر نیست.');
                    }
                },
            ],
        ];
    }

    /**
     * The ticket filters exactly as `tickets()` applies them (#2109). Both are
     * validated against `Ticket`'s vocabulary, so the raw value is canonical.
     *
     * @return array{priority?: string, status?: string}
     */
    public function ticketsKeySegment(): array
    {
        $priority = $this->input('priority');
        $status = $this->input('status');

        return array_filter([
            'priority' => $this->filled('priority') && is_string($priority) ? $priority : null,
            'status' => $this->filled('status') && is_string($status) ? $status : null,
        ], fn ($value) => $value !== null);
    }
}
