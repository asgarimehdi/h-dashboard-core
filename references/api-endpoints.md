# h-dashboard-core — API, UI & Deployment Reference

> Detailed API endpoints, UI features, scheduler commands, deployment steps, and performance patterns for h-dashboard-core. See AGENTS.md for project rules.

> **API source of truth:** this document is a human-readable reference. The committed machine-readable contract **`docs/api/openapi.json`** (OpenAPI 3.1, generated with `composer openapi`) is authoritative — **if this prose and the spec disagree, the spec wins** (note: the committed spec still describes removed endpoints until regenerated with `composer openapi` on a PHP runner). Regenerate the spec when routes or responses change (see `docs/agents/api-contract.md`).

---

## Scheduler & Console Commands

Scheduled tasks are registered in `bootstrap/app.php` via `->withSchedule(...)` — the Laravel 11+ skeleton style (#864). Do **not** recreate `app/Console/Kernel.php`: nothing ever bound it, so a schedule put there silently never runs. Commands live in `app/Console/Commands/`:

| Command | Schedule | Class | Purpose |
|---|---|---|---|
| `cache:prune-stale` | hourly | `PruneStaleCache` | Resets all cache version counters (see **Cache Version Namespaces**) so stale versioned keys expire |
| `data:archive` | weekly (Mon 04:00), `->withoutOverlapping(120)` + in-command lock | `ArchiveOldRecords` | Moves old `activity_logs` (>12 months) into `activity_log_archives` |
| `activity:prune-null-actor` | weekly (Tue 04:00), `->withoutOverlapping(120)` | `PruneNullActorActivityLogs` | Deletes only `user_id IS NULL` `activity_logs` rows older than 90 days (#1809) |
| `backup:prune-archives` | daily 05:00, `->withoutOverlapping(60)` | `PruneBackupArchives` | Removes backup archives left behind by a killed worker (#1692) |
| `backup:create` | daily 02:00, `->withoutOverlapping(120)` + in-command lock | `CreateBackup` | Writes one full scheduled archive to `storage/app/private/backup/scheduled/` (24 registered tables), copies to the configured off-host disk, keeps the newest 14, records the attempt in `backup_runs`, and notifies admins after two consecutive failures (#2056, #2270) |
| `imports:prune-sheets` | daily 05:15, `->withoutOverlapping(60)` | `PruneImportSheets` | Removes failed import sheets older than `--days=7` (#1759) |
| `sanctum:prune-expired` | daily 05:30, `->withoutOverlapping(60)` | `Laravel\Sanctum\Console\Commands\PruneExpired` | Deletes tokens the guard already rejects: `expires_at` more than 24h past, or `created_at` more than `expiration + 24h` (48h with the default 1440-minute lifetime) (#1820) |
| `queue:prune-failed --hours=168` | daily 05:45, `->withoutOverlapping(60)` | `Illuminate\Queue\Console\PruneFailedJobsCommand` | Deletes `failed_jobs` rows older than 7 days (168h) so job payloads and exception text do not accumulate forever (#2348) |
| `reports:generate-daily` | daily 06:00 | `GenerateDailyReports` | Builds `daily_reports` rows per unit, org-wide (no actor at 06:00 — see #836) |
| `ops:check` | every 5 min, `->withoutOverlapping(5)` | `OpsCheck` | Evaluates `config/monitoring.php` thresholds, logs + notifies admins, writes `scheduler_heartbeats` (#2333) |


**Implemented-command details (was placeholder before 2026-08-29):**

- `data:archive` — chunks `activity_logs` older than `--months=12` (default), copies them to `activity_log_archives` (preserving `original_created_at`/`original_updated_at`) and deletes the originals. Supports `--dry-run`. Since #1305 it holds `Cache::lock('command:data:archive', 6h)` for the whole run: the schedule's `withoutOverlapping(120)` is only read on the `Schedule::run()` path, so a manual run would otherwise race a scheduled one and archive the same rows twice. A run that cannot take the lock warns, logs, and exits 0. Emergency manual runs release it with `Cache::lock('command:data:archive', 1)->forceRelease()` — there is deliberately no `--force` flag. Since #1696 `--months` must be an integer in `1..1200`; an invalid value (including a bare `--months`, which Symfony parses as `null`) exits 1 with a usage error **before** the lock is taken and before any query.
- `backup:create` — writes one full archive into `storage/app/private/backup/scheduled/` via `BackupService::exportAll($directory)`, then keeps the newest 14 (`BackupService::SCHEDULED_RETENTION`). Holds `Cache::lock('command:backup:create', 6h)` for the whole run so a manual run cannot race the scheduled one (a run that cannot take the lock warns, logs, and exits 0). Every attempt writes a `backup_runs` row; the second consecutive failure notifies admins once per streak via `NotificationService::send` with a dedupe key built from the streak's first failure id. Supports `--dry-run`. The 05:00 leftover sweep globs the manual directory non-recursively, so it cannot delete these archives and scheduled retention cannot delete manual ones. Retention counts only complete, readable archives (exact name shape + `ZipArchive::CHECKCONS`); staged `*.part` files are excluded from the count and swept separately once older than `LEFTOVER_GRACE_HOURS` (6h, the lock's TTL). Since #2110 the backup page derives a read-only bookkeeping warning from the same directory (`BackupService::latestScheduledArchive()` / `scheduledArchiveCount()`): a complete archive older than the 15-minute grace that is newer than the newest `backup_runs` row means the success row was lost, and more than 14 complete archives means the prune fell behind — both are log-only failures since #2082. `recordSuccess()` also calls `report($e)` (no-op without `SENTRY_LARAVEL_DSN`). Since #2270 a full archive carries all 24 registered tables, and every completed export is copied automatically to `backup.offhost.disk`/`backup.offhost.path` (`BACKUP_OFFHOST_DISK`/`BACKUP_OFFHOST_PATH`, empty disk = local only; credentials live in the disk's own env vars); a failed off-host copy throws so `backup:create` records a failure.

> All app-owned scheduled commands except `cache:prune-stale` and `ops:check` accept `--dry-run` (plus `--unit` for reports) so CI/ops can preview without side effects; `sanctum:prune-expired` is Sanctum's command and `queue:prune-failed` is Laravel's, both taking `--hours` (default 24; the schedule pins 168 for failed jobs).


Other commands: `NormalizePersianText` (one-off Persian normalization), plus the standard `migrate`, `db:seed`, `queue:listen` (see `composer.json` `dev` script).

---

## API Reference

The machine-readable contract for every route below is the committed OpenAPI 3.1 document at **`docs/api/openapi.json`** (generated by Scramble; see `docs/agents/api-contract.md`). It is the source of truth for clients — if this prose and the spec disagree, the spec wins.

All `/api/*` routes require `auth:sanctum` (Bearer token) **and a token ability** (issue #690) and filter by the user's organizational scope — **except five intentional exemptions**: `POST /api/login` is public (it mints the token; no `auth:sanctum`, no ability), and `GET /api/user`, `GET /api/me`, `POST /api/logout` plus `POST /api/token/refresh` require `auth:sanctum` but **no ability** because they are self-scoped (logout by #1071, following the pre-existing `/api/user` precedent; `/me` by #2137; refresh by #2138). Token route: `POST /api/login` (`n_code` + `password`, throttled 5/min per account **and** per IP — separate from the 60/min authenticated-API budget in `docs/agents/api-auth.md`) returns `token`, `abilities` (additive, for mobile module gating), `expires_at` (ISO-8601 UTC) and `expires_in` (seconds; both `null` when `SANCTUM_TOKEN_EXPIRATION=0`). Capabilities route: `GET /api/me` returns `{id, name, n_code, abilities, units[]}` — `abilities` mirrors the current token (rebuilt from `getApiTokenAbilities()` for a session-cookie `TransientToken`), `n_code` is masked by the same `User::maskedNCode()` helper on **both `/api/user` and `/api/me`** (first 3 + last 2 visible, middle replaced with `*`; codes of 5 characters or fewer fully masked), and `units` lists every `user_units` row with `id`/`name`/`role`/`is_primary`. Session route: `POST /api/logout` returns `204`, requires `auth:sanctum` but **no ability** (like `/api/user` — a self-scoped action, #1071), and closes **only the caller's current session**: a Bearer request soft-revokes the caller's current token family — other devices stay signed in, and reusing the revoked token is `401`; a web-session cookie request (`statefulApi()`) closes the web session (activity log, display-name cache, web guard logout, `invalidate()` + `regenerateToken()`, `Clear-Site-Data: "cache"`) so the same session cookie is `401` afterwards, while the user's Bearer tokens stay live (#2448). Refresh route: `POST /api/token/refresh` (#2138) rotates **only** the caller's current token — mint new (abilities rebuilt from `getApiTokenAbilities()`), inherit the old row's `family_id`, then soft-revoke the old row (`rotated_at` + `revoked_at`) in one transaction — and is allowed only in the last 60 minutes of the token's 24h life (earlier → `400`; expired/revoked → `401`; no expiry configured → `400`). Rotation locks the caller's row (`SELECT … FOR UPDATE`) and re-checks it before minting, so a concurrent refresh of the same token loses with a plain `401` and the live count never grows (#2168); it logs `api.token.rotated` (old token id + user id) after commit. Presenting a rotated row again is reuse (#2176): the guard revokes every active token in that one family, returns the generic `401 {"message":"Unauthenticated."}` and logs one family-scoped `api.token.reuse_detected` (token id, user id, family id, timestamp only) — there is no grace window, and other login families stay valid. It returns the same `token`/`expires_at`/`expires_in` shape as login.


### Unit CRUD (`/api/units`)

| Method | URL | Description |
|---|---|---|
| GET | `/api/units` | Paginated flat list of accessible units (each row carries `parent_id`; no nested tree); `?per_page=` 1–100, default 15 |
| POST | `/api/units` | Create unit |
| GET | `/api/units/{unit}` | Show one unit with its unit type, region and direct parent |
| PUT | `/api/units/{unit}` | Update |
| DELETE | `/api/units/{unit}` | Delete; **422** `{message, blockers}` when the unit has children or any dependent row (`UnitDeletionService` is shared with the web page) |

### Units Export (`/units/export`, issue #701)

| Method | URL | Description |
|---|---|---|
| GET | `/units/export` | xlsx download of the caller's accessible units |

- **Access-scoped** like the rest of the app: rows come from `UnitScopedRequest::accessibleIds()` (own unit + descendants). An empty scope yields a header-only file, not an error.
- **Format — one row per unit** (flat table, not one column per hierarchy level): `شناسه`, `نام واحد`, `نوع واحد`, `والد مستقیم`, `مسیر کامل`, `سطح`, `وضعیت`. The breadcrumb (`وزارت بهداشت > دانشگاه > … > واحد`) carries the hierarchy so the sheet stays sortable in Excel.
- **Ordering:** depth-first, parents before children; siblings alphabetically. Ancestors above the caller's scope still name the path (names only — the tree page renders them anyway).
- **Inactive units are included** with وضعیت = `غیرفعال` (visibility, not hidden filtering).
- **RTL:** sheet direction set via `WithEvents` → `AfterSheet` → `setRightToLeft(true)`.
- **Naming:** `units-Ymd-His.xlsx`. Button is a plain `<a href>` (Livewire cannot return file downloads) in the `/units` page header.
- **Columns (8):** `شناسه`, `نام واحد`, `نوع واحد`, **`شهرستان`**, `والد مستقیم`, `مسیر کامل`, `سطح`, `وضعیت`. `شهرستان` was added so the sheet filters by county as a plain Excel filter instead of matching a path substring. A county unit writes **its own county name**; a province-level or region-less unit writes `-` — never the province name, or one filter value would swallow every unit beneath it.
- `app/Exports/UnitsExport.php`, `app/Http/Controllers/Api/UnitsExportController.php`, gated by `role_or_permission:organization`.
- ⚠️ `buildHierarchy()` guards against a `parent_id` cycle, and so does `Unit::descendantIds()` — the recursive CTE uses **`UNION`, not `UNION ALL`** (`e5a756d`, 2026-09-26). The set operator dedupes, so a cycle terminates in ~2ms instead of running until `statement_timeout`. Do not "optimize" it back to `UNION ALL`.

### Person CRUD (`/api/persons`)

| Method | URL | Description |
|---|---|---|
| GET | `/api/persons` | List with filters: `search`, `unit_id`, `semat_id`. Supports `sort_by`, `sort_dir`, `per_page` |
| POST | `/api/persons` | Create (requires `n_code`, `f_name`, `l_name`) |
| GET | `/api/persons/{n_code}` | Show details with relationships (unit, semat, tahsil, estekhdam, radif) |
| PUT | `/api/persons/{n_code}` | Update |
| DELETE | `/api/persons/{n_code}` | Delete |

- **Abilities/permissions** (`routes/api.php`): reads need `persons:read` (ANY) **and** `role_or_permission:kargozini|manage_personnel`; writes need `abilities:persons:write` (ALL) **and** `role_or_permission:manage_personnel`. Organizational scope filters the rows.
- The Xlsx import counterpart for persons is the web page `/kargozini/persons/import` (permission `manage_personnel`) — see the UI Import section below and `app/Imports/PersonImport.php`.

### Personnel Export (`/kargozini/persons/export`, issue #729, columns #755)

| Method | URL | Description |
|---|---|---|
| GET | `/kargozini/persons/export` | xlsx download of the **filtered** personnel list |

- Route name `kargozini.persons.export`, controller `App\Http\Controllers\Api\PersonsExportController`, in the same permission group as the personnel list (`role_or_permission:kargozini|manage_personnel`, issue #775).
- **Exports what you are looking at**, not the whole table — search and every active filter are reapplied server-side via `applySearch()`/`applyFilters()`.
- **12 columns:** `کد ملی`, `نام`, `نام خانوادگی`, `نام کامل`, `سمت`, `تحصیالات`, `نوع استخدام`, `ردیف سازمانی`, `واحد سازمانی`, `وضعیت`, `تاریخ تولد`, `تاریخ استخدام`. «تاریخ تولد» arrived in #755 — `birth_date`/`hire_date` had **no cast**, so they returned raw strings.
- The unit column is the **full breadcrumb** from `UnitTreeService::ancestorChain()`, same contract as the units export's «مسیر کامل».
- Relations (`semat`, `tahsil`, `estekhdam`, `radif`, `unit`) are eager-loaded in the controller so mapping a row never queries; an empty scope uses `whereRaw('1 = 0')` rather than a raw empty `IN ()`.
- `app/Exports/PersonsExport.php`, `tests/Feature/PersonsExportTest.php`, e2e `tests/e2e/personnel/list.spec.ts`.

> `persons.phone` (#738) is free text, `string(20)` nullable, with **no format validation** (`nullable|string|max:20`) — `0912…`, `+98…` and `0912 345 6789` are all valid, so a regex would reject real rows.

### Todo CRUD (`/api/todos`)

| Method | URL | Description |
|---|---|---|
| GET | `/api/todos` | List with filters: `date`, `month`+`year`, `from`+`to`, `is_completed`, `per_page` (all date filters are Gregorian and match `start_at`) |
| POST | `/api/todos` | Create |
| GET | `/api/todos/{todo}` | Show |
| PUT | `/api/todos/{todo}` | Update |
| DELETE | `/api/todos/{todo}` | Delete |
| POST | `/api/todos/{todo}/toggle-complete` | Toggle completion |


Date filters (all Gregorian, all on `start_at`):
- `?date=Y-m-d` — one day.
- `?month=1..12&year=YYYY` — one Gregorian month; a lone `month` or `year` is a 200 no-op.
- `?from=Y-m-d&to=Y-m-d` (#2146) — inclusive range, for a Persian month that spans two Gregorian months. Both bounds are required together, the format is strictly `Y-m-d`, `to >= from`, at most 62 calendar days counting both ends, and it cannot be combined with `date`/`month`/`year` — each violation is a 422. A Jalali date such as `1405/08/02` is a 422 here (the legacy `date` filter still returns 200 with 0 rows for it).

### Reports (`/api/reports`)

| Method | URL | Description |
|---|---|---|
| GET | `/api/reports/units` | Unit statistics |
| GET | `/api/reports/todos` | Todo statistics |

#### The daily window (issue #736)

history. One definition is shared by the API and every UI chart:

| Param | Default | Range | Behaviour |
|---|---|---|---|
| `?days=` | `30` | 1–365 | Days back from today, inclusive of today (`days=1` is today alone) |
| `?days=abc` | — | — | Falls back to 30 — a sloppy value still renders a chart |
| `?days=0`, `?days=-5` | — | — | `422` — a zero/negative window is meaningless |
| `?days=5000` | — | — | `422` — the cap keeps the query from growing with the table |

`by_day` returns **one entry per day in the window, including days with no rows**, as
`{"day": "YYYY/MM/DD" (Jalali), "count": 0}`. A missing day previously read as "no data" rather
than "zero that day", so the line collapsed whenever the data was sparse.

Implementation: `App\Services\DailySeries` materialises the window with `generate_series` and
left-joins the caller's own aggregate, so it fills gaps in an existing (already filtered) query
instead of re-deriving its filters. The API takes the window from `?days=`; the UI report pages
pass their own date-from/date-to picker bounds — `DailySeries::between()` **keeps that range**
(capped at `MAX_DAYS = 365`) rather than only its day count, so a past window charts the days the
user picked instead of "N days ending today" (#866) — and the dashboard trend uses

> Deliberately **not** read from `daily_reports`: that table is written by
> `reports:generate-daily` at 06:00, so it is always a day behind, and a failed schedule
> silently becomes a hole in the chart.

filters on `completed_at IS NOT NULL`, and without it those queries full-scan.

### HR (`/api/hr`)

| Method | URL | Description |
|---|---|---|
| GET | `/api/hr/org-chart` | Full scoped tree with personnel counts per unit (nested `children`) |
| GET | `/api/hr/org-chart/expandable` | First page of the lazily expanding chart — `?initial_limit=` (1–100, default 20) scope-root units ordered by name, each `{id, name, parent_id, unit_type, personnel_count, has_children, level: 1}`; `meta.initial_limit` echoes the applied cap |
| GET | `/api/hr/org-chart/subtree/{unitId}` | Children of `unitId` (the requested unit itself is **not** in `data`), each with `unit_type`, `personnel_count`, `has_children` and nested `children`; **404** when `unitId` is outside the caller's scope |
| GET | `/api/hr/stats` | Aggregated HR stats (total, by unit/semat/tahsil/estekhdam/radif) |
| GET | `/api/hr/vacancies` | Units with zero personnel — at most 100 rows, ordered by name then id; `meta.total` is the full count and may exceed `count(data)` |
| GET | `/api/hr/personnel` | Paginated personnel list; `?per_page=` 1–100 (default 20); filters: `search`, `unit_id`, `semat_id`, `tahsil_id`, `estekhdam_id`, `radif_id`, `status` |
| GET | `/api/hr/personnel/{n_code}` | Personnel detail (403 if out of scope); `phone`/`birth_date`/`hire_date` only for `kargozini\|manage_personnel` callers |
| GET | `/api/hr/analytics/headcount-trend` | Cumulative headcount per month, oldest first — `?months=` 1–24 (default 12) |
| GET | `/api/hr/analytics/vacancy-trend` | Units with zero personnel per month, oldest first — same `?months=` window |
| GET | `/api/hr/analytics/staffing-ratio` | Personnel counts grouped by unit type and by semat; no parameters |

- **Org-chart modes:** `/org-chart` returns the complete scoped tree in one response. `/org-chart/expandable` + `/org-chart/subtree/{unitId}` are the lazy pair for large trees: the first call lists scope roots only, and each expansion fetches the next level by unit id. Both honour the same scope-root predicate (a root whose parent is outside scope still counts as a root). A `parent_id` cycle is silently cut at `UnitAncestry::MAX_DEPTH`; no marker is emitted.
- **Analytics windows (`months`):** validated by `ReportMonths` — missing/non-numeric falls back to 12, `0`/negatives/`>24` are **422**. Each month is a bucket, and empty months are present with `count: 0` (a `generate_series` window, same pattern as `DailySeries`). The series is oldest first; `months=12` yields exactly 12 buckets.
- **Analytics shape:** `headcount-trend` and `vacancy-trend` return `{"data": [{"month": "YYYY-MM", "count": n}, …]}` (Gregorian `YYYY-MM`). `staffing-ratio` returns `{"data": {"by_unit_type": {label: n}, "by_semat": {label: n}}}`; a null label is bucketed as `نامشخص`, and rows without `s_id` are omitted from `by_semat`.
- **Stock, not flow (#952):** headcount counts every in-scope person created on or before the end of the bucket; vacancy counts a unit as staffed from its first staffed month onward. Both use `persons.created_at` because `hire_date` is unpopulated.
- **Authorization:** reads need `hr:read`; the dashboard-only surfaces (stats, personnel, vacancies, analytics) also need `view_hr_dashboard`, while the three org-chart reads accept `manage_org_chart|view_hr_dashboard` (ANY).
- **Cache:** analytics 5 minutes, org chart 10 minutes, both in the `hr_stats` namespace and keyed by the caller's scope hash (plus `months`/`initial_limit`/`subtree`). All scoped via `AccessService::accessibleUnitIds()`.

Web pages: `/hr-dashboard` + `/hr/org-chart` (permission `view_hr_dashboard`).

### Notifications (`/api/notifications`, issue #690, read/write split #1002)

Four self-scoped endpoints: every query is filtered by the token holder's `user_id`, so another
user's notification id is a **404**, never a 403. The auth contract (Sanctum + token abilities) is
in `docs/agents/api-auth.md` → "API Token Abilities": reads ride `ability:notifications:read`, the
two mutations ride their own `abilities:notifications:write` group.

| Method | URL | Description |
|---|---|---|
| GET | `/api/notifications` | `?per_page=` accepts a strict positive integer, default **20**, maximum **100**; `0`, negatives, floats/decimals, exponent strings, booleans, arrays and malformed strings are **422** (`StrictInteger` + `PerPage(100)`, not a silent clamp). Without `since`/`cursor`: the caller's notifications, newest first (`created_at DESC`), paginated (`data` + `links` + `meta`), with `?page=N` / `?per_page=N`; `withQueryString()` keeps both in the links. With `?since=<ISO8601>`: only rows with `created_at >= since`, **ascending** (`created_at`, then `seq`), **at most `per_page` rows per poll** (default 20, max 100), response `data[]` + `meta.next_since` / `meta.next_cursor` / `meta.has_more` (no `links`). `?cursor=<positive int>` continues from `meta.next_cursor`; it wins over `since` and only returns rows with `seq > cursor` created at least 2 seconds ago. Laravel resource collection, so nothing calls `JsonResource::withoutWrapping()`. |
| GET | `/api/notifications/unread-count` | `{"count": n}` — the caller's `is_read = false` rows, no envelope. Carries a strong `ETag` derived from the caller id + unread `count` + `MAX(created_at)`; a matching `If-None-Match` returns **304** with `Vary: Authorization`. The controller sets `Cache-Control: private, must-revalidate`, but the API-wide `NoStoreApiResponses` middleware applies after it, so the final header is `Cache-Control: private, no-store, max-age=0` for both the 200 and the 304. |
| POST | `/api/notifications/{id}/read` | Marks one row read and stamps `read_at` → `{"success": true}`. Idempotent. An unknown id **or another user's id** → **404** (`where('user_id', …)->firstOrFail()`, not a 403). |
| POST | `/api/notifications/read-all` | Marks every unread row of the caller read (`Notification::markAllAsRead()`, itself bound to `Auth::user()`) → `{"success": true}`. |

List item shape (`NotificationResource`, 11 keys — `id` is a UUID string, `body`/`icon`/`color`/`url`/`data`/`read_at` are nullable):

```json
{
  "data": [
    {
      "id": "9b2f0c1e-6a4d-4c3f-9d1a-0e7b5c2f8a11",
      "title": "…",
      "body": "…",
      "icon": "o-bell",
      "color": "text-info",
      "is_read": false,
      "read_at": null,
      "created_at": "2026-12-02T08:00:00.000000Z"
    }
  ],
  "links": {"first": "…?page=1", "last": "…?page=3", "prev": null, "next": "…?page=2"},
  "meta": {"current_page": 1, "from": 1, "last_page": 3, "per_page": 20, "to": 20, "total": 47}
}
```

`since` / `cursor` pagination (issues #2141, #2232):

- **Format:** ISO8601 timestamp (any `strtotime`-parseable date), converted to the app timezone.
  Invalid or future values → **422**. `cursor` is a strict positive integer (booleans, floats,
  decimals, exponent strings, arrays and malformed strings → **422** on `cursor`).
- **Inclusive `>=`:** `created_at` is second-precise, so rows sharing the boundary second are
  returned again and the client dedupes by `id`. Same-second rows are ordered by `seq` (insertion
  order), which is what lets `next_cursor` reach the rest of a same-second page.
- **`meta.next_since`** is the newest `created_at` returned (or the request's `since` when nothing
  matched); **`meta.has_more`** is true when a `per_page + 1`th row exists (the 21st at the default
  page size). Advance the cursor only after the page is persisted.
- **`meta.next_cursor` is the progress guarantee.** It is the `seq` of the last returned row — the
  monotonic insertion order, not the random UUID and not a same-second timestamp. Send it back as
  `?cursor=<next_cursor>` (alone, or with `since`) until `meta.has_more` is false. With 21 rows in
  one second at the default page size this takes exactly two polls instead of looping on page 1.
  An empty cursor page echoes the input cursor; an empty legacy page without a cursor returns
  `null`.
- **`cursor` wins over `since`:** when present, the filter is `seq > cursor` (ascending by `seq`)
  and `since` no longer filters rows; it is kept only for the retention guard below. Cursor mode
  also hides rows whose `created_at` is younger than **2 seconds**, so a transaction that took a
  `seq` but has not committed yet cannot be overtaken by a later committed row. The residual
  assumption is that a write transaction stays open for less than 2 seconds — true for this
  codebase's single-statement notification inserts.
- **Retention resync:** a `since` older than the **7-day retention** (`CleanNotificationsJob`) may
  point at swept rows, and a `cursor` whose row no longer exists for the caller (swept, or never
  theirs) cannot be replayed incrementally. Either case answers with a full resync — the normal
  newest-first page 1 plus **`meta.resync: true`** — and the client resets its local copy. The
  resync links drop both `since` and `cursor`.
- **Backward compatible:** the parameters are optional, so a client that sends neither keeps the
  pre-#2141 contract unchanged; a client that sends only `since` keeps the inclusive timestamp
  path and ignores `next_cursor` if it wants.
- **ETag does not free the rate-limit budget.** `throttle:api-user` (60/min per user) runs before
  the controller, so a 304 spends a request exactly like a 200. Phase 1 is a payload optimisation
  only; push (phase 2) is a separate issue.

Errors: **401** without a token; **403** without the ability — including a **pre-split token**,
which holds only `notifications:read` and gets 403 on both POST routes until it re-logs-in /
re-mints (no migration code, by design); **404** from `{id}/read` for an unknown or foreign id;
**422** for an invalid/future `since`, an invalid `cursor` or an invalid `per_page` (see the list
row above). No request body is validated on any of the four.

### GIS Map Layers (`/api/gis/*`, issues #690, #895, #1743)

Five read-only GeoJSON/aggregate endpoints. All ride the `gis` group — `auth:sanctum` +
permission each (nested = **AND**, #1743): `role_or_permission:manage_maintenance` and
`docs/agents/api-auth.md` → "API Token Abilities". Results are cached 60 minutes in the `gis`
namespace, keyed by scope hash + normalized `bbox` (4-decimal rounding) + endpoint + canonical
filters, and the namespace is bumped on person changes.

| Method | URL | Description |
|---|---|---|
| GET | `/api/gis/units` | GeoJSON `FeatureCollection` (no `meta`), one `Point` per accessible unit that has `lat`/`lng`. Feature `id` = unit id; `properties`: `id`, `name`, `unit_type_id`, `parent_id`, `region_id`, `lat`, `lng`. Ordered by `id`, **silently `limit(1000)`** — the lowest ids are kept, with no flag in the payload. |
| GET | `/api/gis/clusters` | `FeatureCollection` of grid-bucketed units for low zoom levels. Features have **no `id`** (unlike the other four) and `properties` contains only `count`; `geometry` is the bucket's average point. Grid size `max(0.005, 0.5 / 2^(zoom-2))`. Not limited. |

Parameters (validated by `app/Http/Requests/GisRequest.php`; anything else is ignored):

| Param | Applies to | Notes |
|---|---|---|
| `bbox` | all five | `minLon,minLat,maxLon,maxLat`; malformed → **422** (#1721). Absent or empty = no viewport filter. |
| `zoom` | `clusters` | `0..22`; out of range → **422** (#1805). Default `10` when absent; ignored by the other four. |

Errors: **401** without a token; **403** for a missing ability, a missing `map|bw`, or a missing
only for the validation failures above. There is no 404 — every endpoint answers with an empty
`features` array / zero counts when the scope or viewport has no rows.

Example (units):

```json
{
  "type": "FeatureCollection",
  "features": [
    {
      "type": "Feature",
      "id": 12,
      "geometry": {"type": "Point", "coordinates": [48.51, 36.52]},
      "properties": {"id": 12, "name": "…", "unit_type_id": 8, "parent_id": 3, "region_id": 5, "lat": 36.52, "lng": 48.51}
    }
  ]
}
```

---


## UI Features

### Maps (`/maps`)

- Unit map, county map, point map, route maps — all with organizational scope applied (the old interactive map was removed as dead code, issue #775)
- GIS data via PostGIS (boundaries as MULTIPOLYGON, SRID 4326); unit lat/lng with bounding-box queries (`withinBounds`)
- **Map container:** shared `maps.map` component renders `#map` with `h-[80lvh]`; pages must NOT wrap it in a Bootstrap `container` class (restricts width) — use `relative` so overlays position correctly; `invalidateSize()` runs after init + on resize so Leaflet never locks a half-width
- **Gotchas:** county map query joins `boundaries` — always qualify `regions.id` (ambiguous column error on pgsql otherwise)

### Other Pages

- **HR Dashboard** (`/hr-dashboard`, permission `view_hr_dashboard`): personnel stats (by unit/semat/tahsil/estekhdam/radif) + vacancies; **Org Chart** (`/hr/org-chart`): recursive unit tree with expand/collapse, personnel counts, empty-unit badges. Since #704 the tree itself is the reusable `unit.tree` component (views under `resources/views/livewire/unit/`, queries in `App\Services\UnitTreeService`); the HR page contributes only the badge view (`resources/views/livewire/hr/personnel-badge.blade.php`) and the `unit-selected` detail panel. Page and badge views live under `resources/views/livewire/hr/`, the shared tree under `resources/views/livewire/unit/`. Aggregations cached 5 min per org scope (`hr:dashboard:*`, `hr:orgchart:*`).

### Help System (راهنما)

In-app help is a per-page modal (`?` button in page headers):

- **Components:** `resources/views/components/help/` — `button.blade.php` (dispatches the `help-open` DOM event with the section) + `modal.blade.php` (reads its `section` prop into `data-section`, switches content with Alpine `x-if` on `helpSection`, opens by setting the page's `showHelpModal` property); `app-components.js` listens for `help-open` on `document` and reads the section list from the modal's `data-sections` dataset (`noHelpContent()`)
- **Content:** one file per section under `resources/views/components/help/content/<section>.blade.php`, registered in `config/help.php` (single source of truth, #1535 Phase 0); the modal iterates the registry with `@include`, no `help-content:` alias, no `x-if` cases to add
- **Wiring a new page:** add `public bool $showHelpModal = false;`, `<x-help:button section="<section>" wireModel="showHelpModal" />` in the header actions, and `<x-help:modal wireModel="showHelpModal" section="<section>" />`; create the content file + add the section to `config/help.php`
- **Gotchas:** escape Blade directives in content with `@@` (e.g. `@@can(...)`); use only icons present in the heroicons set (`o-*` in `vendor/blade-ui-kit/blade-heroicons/resources/svg/`)
- **Tests:** `tests/Feature/HelpSystemTest.php` — page renders + all 27 content sections render; `tests/Feature/HelpSectionGuardTest.php` pins every call site's `section`

---

## Design System & Frontend Conventions

### Design tokens

- **CSS:** Tailwind CSS v4 · **Components:** DaisyUI v5 (Tailwind plugin) + maryUI v2.8 (Livewire components)
- **Palette:** Primary `emerald` (success/online), Secondary `orange` (warning/pending), Error `red` (danger/offline), Info `blue`
- **Themes:** dark `synthwave`, light `fantasy` — set via `data-theme` on `<html>`; sidebar uses `currentColor` SVG for theme adaptability
- **Typography:** **Vazirmatn** (Persian) via `@font-face`; fallback system stack
- **Icons:** Heroicons via maryUI (`o-` outline, `s-` solid); custom SVGs in `public/icons/` (unit-type icons)
- **Layouts:** `resources/views/components/layouts/app.blade.php` (sidebar) and `auth.blade.php` (minimal)

### maryUI component inventory (used across pages)

`<x-nav>`, `<x-main>`, `<x-menu>` / `<x-menu-item>` / `<x-menu-sub>`, `<x-app-brand>`, `<x-header>` (w/ `:middle` / `:actions` slots), `<x-card shadow>`, `<x-table>` (+ `@scope` cell / `expansion`), `<x-stat>`, `<x-badge>`, `<x-icon>`, `<x-form>`, `<x-input>`, `<x-select>`, `<x-textarea>`, `<x-checkbox>`, `<x-toggle>`, `<x-file>`, `<x-choices-offline>`, `<x-errors>`, `<x-modal>` (with `persistent`, `<x-slot:actions>`), `<x-button>` (with `wire:confirm`, `external`, `responsive`), `<x-toast>`, `<x-theme-toggle darkTheme="synthwave" lightTheme="fantasy" />` (wrapped as `<x-theme-selector>`).

- **Layout slot structure:** `<x-nav sticky>` with `<x-slot:brand>` + `<x-slot:actions>`; `<x-main>` with `<x-slot:sidebar>` + `<x-slot:content>`.
- **Toasts** (`Mary\Traits\Toast`): `$this->success/warning/error/info('msg', position: 'toast-bottom')`. SweetAlert2 via `$this->dispatch('swal', [...])`.

### Standard CRUD page pattern (Livewire)

```
PHP class:
  - use WithPagination, Toast
  - public bool $modal; string $search; array $sortBy; int $perPage
  - headers(): array; items(): LengthAwarePaginator (with withAggregate())
  - resetModal(): clears all form fields (MUST call on create button AND cancel)

Blade:
  <x-header title="" separator progress-indicator>
  <x-card shadow>
    <x-button class="btn-success" wire:click="resetModal" @click="$wire.modal=true" icon="o-plus"/>  // create
    <x-input wire:model.live.debounce="search"/>
    <x-table :headers :rows :sort-by with-pagination> @scope('actions') ... @endscope </x-table>
  </x-card>
  <x-modal wire:model="modal" persistent separator>
    <x-form wire:submit.prevent="save" class="grid grid-cols-2 gap-4"> ... <x-button type="submit" class="btn-primary"/> </x-form>
  </x-modal>
```

### Third-party JS libraries (loaded in app layout)

- **Leaflet** — `leaflet.js`, `leaflet.draw.js`, `leaflet-routing-machine.min.js`
- **Highcharts** — `highcharts.js`, `accessibility.js`
- **FullCalendar** — v7 via npm/Vite (`resources/js/todo-calendar-fullcalendar.js`, dynamic chunk), classic theme, RTL/Farsi locale
- **Jalali datepicker** — `jalalidatepicker.min.js` (`data-jdp` attribute)
- **SweetAlert2** — via `Livewire.on('swal', ...)`

### Responsive patterns

- Hide table columns on small screens: `class="hidden sm:table-cell"`, `hidden 2xl:table-cell`
- Grid layouts: `grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4`
- Keep icon, hide text: `<span class="hidden 2xl:inline">ویرایش</span>`
- Sidebar: `collapsible` + `drawer="main-drawer"` for mobile

---

### Performance (recent fixes pattern)

- Cache hot queries with `Cache::remember(...)` (stats, notification bell, search, tools) and invalidate on writes
- Per-scope cache keys MUST hash the accessible-unit list through `App\Support\ScopeCacheKey::hash()` (#1179) — it normalizes the members to `int` and sorts them, so the key depends on the SET of units and not on the order the recursive CTE happened to return them. Hashing the raw list (`md5(implode(',', $ids))` / `md5(json_encode($ids))`) is a bug: the same scope can mint two keys and the shared cache entry is lost. `GisController::gisCacheKey()` is the one documented exception (it hashes with `strval` + `SORT_STRING`, and its keys must stay stable)
- Eager-load relationships (`with('person.unit')`) in list queries
- Limit API pagination to max 100 per page
- Use recursive CTE via raw SQL for unit hierarchy queries; `Unit::ancestorIds()` for ancestor chains
- Apply `PersianNormalizer` on all text search inputs
- HR analytics endpoints (`stats`, `headcountTrend`, `vacancyTrend`, `staffingRatio`, `loadSubtree`) aggregate in a single pgsql pass and cache the result. `headcountTrend`/`vacancyTrend` are cumulative monthly stocks over a `generate_series` window (DailySeries pattern, #736/#952): `months=12` yields exactly 12 buckets oldest-first, empty months read as zero, the stock basis is `created_at` (`hire_date` is unpopulated), and `?months=` follows the `ReportDays` contract (0/negative/above-24 are 422). `loadSubtree` is cached under the `unit_hierarchy` version so it invalidates with `descendantIds`

---

## Deployment

### Docker (local development)

`docker-compose-pgsql-.yml` runs PostGIS and Redis (Redis uses AOF plus a
bounded `256mb` `volatile-lru` policy):

| Service | Image | Port |
|---|---|---|
| PostGIS | `postgis/postgis:16-3.4` | 5432 |
| Redis | `redis:8.12.0` (requirepass `REDIS_PASSWORD`) | 6379 |

`docker compose -f docker-compose-pgsql-.yml up -d`

Optional admin UIs (`pgAdmin` 8082, `phpRedisAdmin` 8083) live in
`docker-compose-pgsql-tools.yml` behind the `tools` profile and require
`PGADMIN_DEFAULT_PASSWORD` — see `install-guid.md` §5.

> **Note:** Postgres only reads `POSTGRES_PASSWORD` on first init of the `postgis_data` volume. To change a password on an existing volume: `docker exec -it h-dashboard-postgis psql -U <user> -d <db> -c "ALTER USER <user> WITH PASSWORD '<new>';\"`. Recreating without `-v` does NOT apply the change.

### Environment Variables

Required (see `.env.example.pgsql`):
```
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=h_dashboard
DB_USERNAME=...
DB_PASSWORD=...
DB_ROOT_PASSWORD=...       # docker postgres superuser

CACHE_STORE=redis
SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=123

# ── Map gateway (#2194) ──
# One host and scheme for tiles, routing and geocoding; each service adds its
# own gateway port and path prefix. Change MAP_SERVER_SCHEME to https once.
MAP_SERVER_IP=127.0.0.1
MAP_SERVER_SCHEME=http
MAP_TILES_PORT=8080
MAP_TILES_PATH=/tiles
MAP_ROUTING_PORT=8080
MAP_ROUTING_PATH=/routing
MAP_GEOCODING_PORT=8080
MAP_GEOCODING_PATH=/nominatim
# Optional tile override (public OSM or a same-origin proxy). Leave EMPTY to
# use the shared Gateway; only a non-empty value overrides it.
TILE_URL_TEMPLATE=
```

### Build Commands

```bash
composer install --no-dev --optimize-autoloader
npm install && npm run build
php artisan migrate --force
php artisan db:seed --force
```

### Running Tests (Pest)

Pest is the test runner (`vendor/bin/pest`). The suite uses **Livewire 4.4**, which hashes the update endpoint based on `APP_KEY` (`livewire-{hash}/update`), and `phpunit.xml` expects a **separate PostgreSQL test database** named `h_dashboard_test` (DB name is hard-coded; `DB_USERNAME`/`DB_PASSWORD` are NOT set in phpunit.xml, so they fall back to `.env` and the local run uses the `h_dashboard` role). The suite is **hermetic** — no Redis dependency (see step 3). Getting the environment right is the most common failure mode — follow these steps exactly.

> **✅ Full-suite figure:** the canonical stamp lives in [`docs/agents/testing.md`](../docs/agents/testing.md) → "Latest full-suite figure" — one source of truth, re-derived there with `composer test` (#983). The 2026-10-01 figure (1687 passed, 2 risky, 4268 assertions) is retired and must not be re-stamped here. **`composer test`** is the one-command way to run the full suite. It bakes in the three environment gotchas discovered 2026-08-26: config/route cache clear (Livewire endpoint-hash mismatch) and `XDEBUG_MODE=off` (see failure table — Xdebug develop mode breaks `after_or_equal:date` validation).

#### 1. Prerequisites (services must be up)
```bash
docker compose -f docker-compose-pgsql-.yml up -d      # PostGIS on :5432, Redis on :6379
```
- PostGIS must be healthy. Verify: `pg_isready -h 127.0.0.1 -p 5432`
- **Redis is NOT required for tests** — `phpunit.xml` forces `CACHE_STORE=array`, `SESSION_DRIVER=array`, `QUEUE_CONNECTION=sync` (with `force="true"`), so the suite never connects to Redis. Note Laravel 13's `config/cache.php` reads **`CACHE_STORE`** (the legacy `CACHE_DRIVER` env is ignored).

#### 2. Ensure the `h_dashboard_test` database exists (credentials come from `.env`)
The committed `phpunit.xml` expects:
```xml
<env name="DB_CONNECTION" value="pgsql"/>
<env name="DB_DATABASE"  value="h_dashboard_test"/>
<env name="DB_USERNAME"  value="postgres"/>
<env name="DB_PASSWORD"  value="secret"/>
<env name="CACHE_STORE"  value="array" force="true"/>
<env name="SESSION_DRIVER" value="array" force="true"/>
<env name="QUEUE_CONNECTION" value="sync" force="true"/>
```
Create them once (the `postgis` extension must be **available** on the server — the migrations enable it inside the database themselves, so a plain `CREATE DATABASE` is enough):
```bash
# Local run: phpunit.xml does NOT set DB_USERNAME/PASSWORD, so they come from .env
# (the `h_dashboard` role). Only the empty test DB is needed — plain, because the
# migrations run CREATE EXTENSION IF NOT EXISTS postgis themselves (see the boundaries
# migration); do NOT pass TEMPLATE=template_postgis, which fails on a plain postgis image:
psql -h 127.0.0.1 -U h_dashboard -d h_dashboard -c \
  "CREATE DATABASE h_dashboard_test WITH OWNER=h_dashboard;"
# CI only: the runner rewrites .env.testing to postgres/secret, so it ALSO creates that role:
# psql -h 127.0.0.1 -U h_dashboard -d h_dashboard -c \
#   "DO $$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname='postgres') \
#    THEN CREATE ROLE postgres LOGIN PASSWORD 'secret' SUPERUSER; END IF; END $$;"
```

#### 3. Redis is NOT needed (hermetic suite)
Since 2026-08-24 `phpunit.xml` forces `CACHE_STORE=array` + `SESSION_DRIVER=array` + `QUEUE_CONNECTION=sync` (`force="true"`), so the suite never connects to Redis — the docker Redis password is irrelevant. ⚠️ Laravel 13's `config/cache.php` reads **`CACHE_STORE`**, not the legacy `CACHE_DRIVER` — setting only `CACHE_DRIVER=array` leaves cache on redis and causes `NOAUTH`/`WRONGPASS` failures.

#### 4. Clear cached config/routes BEFORE running (critical!)
`.env.testing` ships `DB_CONNECTION=pgsql` and `phpunit.xml` pins the same (PostgreSQL on `127.0.0.1:5432`), plus an `APP_KEY` that is **blank in git** (#953) — a local `composer test` fills it in via `scripts/ensure-test-app-key.php` the first time, so it differs from `.env`'s. If `bootstrap/cache/config.php` or the route cache (`bootstrap/cache/routes-v7.php`) exists, they override `phpunit.xml` → the suite runs against whatever `DB_*` the cache was built from (a missing `h_dashboard_test`, or `pgsql` connection refused on `:5432`), or a **mismatched Livewire endpoint hash → 404 on every `->set()`/`->call()`** (symptom: every mutation test fails, "table is empty", nothing persists). Observed 2026-08-26: a stale `routes-v7.php` built from `.env`'s APP_KEY caused **exactly 75 failures** across every Livewire-mutation test — `config:clear` alone does NOT remove `routes-v7.php`, you must also run `route:clear`.
```bash
php artisan config:clear      # must be clear so phpunit.xml can override DB_* 
php artisan route:clear       # removes routes-v7.php — fixes the Livewire endpoint-hash mismatch
# Do NOT run `php artisan optimize` / `route:cache` with APP_ENV=local before tests,
# or the cached route hash (from .env's APP_KEY) won't match the test env's hash.
```

#### 5. Run the suite
```bash
composer test                 # RECOMMENDED: clears config+routes, then runs with XDEBUG_MODE=off
# equivalent manual form:
php artisan config:clear && php artisan route:clear && XDEBUG_MODE=off php artisan test
# For a single file: XDEBUG_MODE=off php artisan test tests/Feature/TodoApiTest.php
```
- **Why `XDEBUG_MODE=off`:** Xdebug loads in `develop` mode; when Laravel's date validation (`after_or_equal:start_at` etc.) throws its *expected* parse exception, Xdebug tries to attach a `$xdebug_message` dynamic property to `DateMalformedStringException`, PHP 8.3 turns that into an `Error`, and it escapes Laravel's `catch (Exception)` → HTTP 500. Symptom: `Failed to parse time string (start_at) … timezone could not be found in the database` plus `Cannot create dynamic property DateMalformedStringException::$xdebug_message`. Not a code bug — env only.
- **No pcov needed for normal runs** — `phpunit.xml` deliberately has **no `<coverage>` block** (see failure table below). Request coverage explicitly when you want it: `./vendor/bin/pest --parallel --coverage --min=80 --coverage-clover=coverage.xml` (what CI runs, with pcov installed).
- **`php artisan test` works with no path** — the old `vendor/bin/pest tests/` caveat is gone (phpunit.xml has `<testsuites>`).
- Expected: a green suite with **no `risky` rows** — `failOnRisky="true"` in `phpunit.xml` fails the run on any test that performs no assertions. Current counts live in the stamp in [`docs/agents/testing.md`](../docs/agents/testing.md) → "Latest full-suite figure".

#### Common failure → cause

| Symptom | Cause | Fix |
|---|---|---|
| `php artisan test` / `vendor/bin/pest` exits **silently**: only the "No code coverage driver available" WARN, zero tests executed, exit 1 | A `<coverage><report>` block in `phpunit.xml` makes PHPUnit 12 treat every serial run as a coverage request; with no pcov/xdebug installed it aborts before executing anything. Parallel (`--parallel`) survives because paratest handles reporting differently | Keep `<coverage>` out of `phpunit.xml`; pass coverage flags on the CLI instead (CI already does). Do NOT re-add the block "for CI's sake" — CI passes its own flags |
| `NOAUTH`/`WRONGPASS` on Redis | cache still on redis — only `CACHE_DRIVER` was set, or a shell-exported var overrode phpunit env (`force="true"` guards against this) | Step 3 + `php artisan config:clear` |
| Connection refused (pgsql … 5432) | config cache from `.env`/`.env.testing` wins over phpunit.xml, or the PostGIS container is down | `php artisan config:clear` (and `docker compose -f docker-compose-pgsql-.yml up -d`) |
| `404` on every `->set()`/`->call()`, mutations don't persist (~75 failures) | Livewire endpoint hash mismatch (stale `routes-v7.php` built from wrong `APP_KEY`) | `php artisan config:clear && php artisan route:clear`, or just use `composer test`; don't `optimize`/`route:cache` with local env |
| HTTP 500 on date-compare validation (`after_or_equal:…`): `Failed to parse time string (start_at) … timezone could not be found` + `Cannot create dynamic property DateMalformedStringException::$xdebug_message` | Xdebug `develop` mode decorates the *expected* parse exception with `$xdebug_message`; PHP 8.3 raises `Error` which escapes Laravel's `catch (Exception)` | Run tests as `XDEBUG_MODE=off php artisan test` (`composer test` does this) |
| postgres/secret/h_dashboard_test auth fail | test DB/role missing | Step 2 |
| bare `vendor/bin/pest` → usage text | no path argument | pass `tests/` |
| Parallel run: ~35 flaky failures (`PermissionDoesNotExist`, FK violations on `model_has_permissions`) | spatie permission cache shared across workers — only relevant if `CACHE_STORE=array` got dropped from phpunit.xml again | Keep `<env name="CACHE_STORE" value="array" force="true"/>` in phpunit.xml |

### E2E Testing (Playwright)

**76 spec files** in `tests/e2e/` (`find tests/e2e -name '*.spec.ts' | wc -l`) — a historical snapshot taken on **2026-12-27 at `beta @ e73dba73`**, not the current state. No absolute test count is recorded here: `npx playwright test --list` needs a live e2e env, and a static `test(` grep undercounts loop-generated suites — run the suite to get the figure. Full setup, credentials, and failure table: **AGENTS.md → "E2E Testing (Playwright)"**. Essentials:

- Always run through the lifecycle script: `bash scripts/e2e-test.sh [optional spec paths]` — swaps `.env` ← `.env.e2e`, `config:clear` + `route:clear`, `migrate:fresh --seed` on `h_dashboard_e2e`, creates the password-mutation user, serves on `:8001`, runs Playwright, restores `.env`.
- **`.env.e2e` is gitignored — generate it locally with `bash scripts/build-env-e2e.sh`** (issue #703), which copies `APP_KEY` / `DB_PASSWORD` / `REDIS_PASSWORD` out of `.env` into a copy of `.env.e2e.example` **without printing the values** (the terminal masks secrets, so a read-and-rewrite would write a literal `***` into the file). Fill `DB_USERNAME` yourself. It **must** carry `APP_LOCALE=fa` — `.env.e2e.example` **does** include it now (`7485043`), but a hand-written copy from an older example does not, and `config/app.php` falls back to `en`, failing **11 Persian-text specs** (`Showing 1 to 20 of 318 results`, English validation messages instead of `نمایش…` / `باید مطابقت داشته باشند`).
- `h_dashboard_e2e` is created once as a **plain** database (PostGIS comes from the migrations) and **wiped every run** — never point it at `h_dashboard` or `h_dashboard_test`.
- Required vars (no fallbacks — `tests/e2e/shared/fixtures.ts` throws): `TEST_PASSWORD`, `TEST_N_CODE`, `TEST_UNIT_MANAGER_N_CODE`, `TEST_EXPERT_N_CODE`, `TEST_REGULAR_USER_N_CODE`.
- On a failing run the script's `set -e` skips restore: `cp .env.dev.bak .env`, delete the backup, and kill only the `:8001` server (`pgrep -f 'artisan serve --port=800[1]'`).
- One-time per machine: `npx playwright install chromium`.

### Code Intelligence (CodeGraph)

[CodeGraph](https://github.com/colbymchenry/codegraph) is a local (100% on-machine, SQLite, no API keys) code knowledge graph that the team uses for surgical context — symbol/route resolution, call paths, and blast-radius analysis. It supports PHP/Laravel (routes → handlers) and cross-language (PHP ↔ JS) flows.

**Hermes Agent MUST use CodeGraph for code-understanding tasks.** Before crawling files with grep/glob/Read to answer a structural question ("how does X work", "what calls Y", "what breaks if I change Z", survey an area, trace a request/flow), run `codegraph explore` / `codegraph query` first and answer from the returned graph. Trust its verbatim source and call paths; only fall back to Read for files it flags as stale. This is the project's standard for context discovery — prefer it over hand-reconstructing structure.

**Each developer / Hermes Agent instance installs it once on their own machine — the `.codegraph/` index is local and must NOT be committed (it is already git-ignored).**

```bash
npm install -g @colbymchenry/codegraph
cd /home/runner/h-dashboard   # or your project root
codegraph init .              # builds .codegraph/codegraph.db (~30s, auto-syncs on file change)
```

Once installed, an agent (or a developer in a terminal) answers structural questions directly instead of crawling files:

```bash
codegraph explore "how does AccessService accessibleUnitIds resolve unit hierarchy"
codegraph status .
```

> **For other Hermes Agent instances:** after the operator installs CodeGraph on their own environment (above), they MUST use it the same way — the index is per-machine, so every agent that needs it must run `codegraph init` once on its host. No agent shares another's `.codegraph/` database.
>
> Note: the graph auto-syncs via a file watcher, so it stays current as code changes — no need to re-run `init`. If a session edited files while no MCP/index was running, `codegraph sync` catches up against the working tree.

### CI/CD

`.github/workflows/test.yml` runs on PRs to `main`/`beta`/`test` with a mix of
blocking jobs and informational ones (`continue-on-error: true`). The canonical
job table (keys, display names, gates), its per-job detail and both `yq`
derivations live in **`docs/agents/testing.md` → "CI jobs"**, which is the single
source of truth — do not restate the job list or its counts here. Blocking is not
PHP-only: read the gates before assuming a red CI check does not block a merge
(this section's former table under-reported four blocking jobs until #1479).

- **`lint`** — `vendor/bin/pint --test` plus the tracked-`APP_KEY` guard (`php scripts/check-app-key-leak.php`).
- **`test`** — PHP 8.5, PostGIS + Redis containers, rewrites `.env.testing` to match containers (`postgres/secret/h_dashboard_test`, **`CACHE_STORE=array`**), `key:generate --env=testing`, `migrate --env=testing`, clears config/routes/views, then `./vendor/bin/pest --parallel --coverage --min=80 --coverage-clover=coverage.xml` → Codecov, followed by two assertions that the suite really ran (a non-zero `Tests:` summary and no test file reporting zero tests).
- **Mutation Testing** — three `--ignore` shards of `app/` (HTTP, Domain, Support; job keys in the canonical table at `docs/agents/testing.md`), each `--covered-only`, `--min=41`, Composer-only (no Node/Vite build), running on every PR; the score threshold makes them blocking since #1502, while still running in parallel with each other and with E2E. `timeout-minutes: 45` per shard is a cap, not the expected duration.

### Storage Permissions (gotcha)

The web user (`www-data` under FPM, or root under the built-in server) must be able to write into `storage/framework/views|cache|sessions`. `Filesystem::replace()` → `tempnam()` fails with "file created in the system's temporary directory" when the dir isn't writable by the PHP process. Fix:

```bash
chown -R www-data:www-data storage/framework storage/logs   # FPM
# or, if using `php artisan serve` as your user:
chown -R boxd:www-data storage/framework && chmod -R 775 storage/framework
php artisan view:clear
```

---
