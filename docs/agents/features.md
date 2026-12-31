# Feature Contracts (Exports, Jobs, Scheduler, Tree, Charts)

| Canonical repo: https://github.com/asgarimehdi/h-dashboard (base branch `beta`).
| Every clone of it is a fork — never hardcode a fork URL or branch, read
| `git remote -v` / `git branch --show-current` first.
| Split out of `AGENTS.md` on 2026-10-16; that file keeps the one-line rules and
| the map of where each topic lives.

## Activity log payload contract (issue #1400)

`ActivityLogService::write()` is the single insert path (`log()`/`logAs()` call it; `created()`/`deleted()`/`login()`/`logout()`/`updated()` call `log()`). Callers pass **explicit allowlisted deltas**, never a raw model array (`getAttributes()`, `getChanges()`, `toArray()`) and never a national code/phone/email inside `description` — it is stored and rendered verbatim. `write()` strips `DENIED_KEYS` (passwords and tokens, `n_code`/`kod_melli`/`phone`/`email`, `birth_date`/`hire_date`) from both value sets, recursively, lowercased. A payload with only denied keys is stored as `[]`. The strip is forward-only: rows already in `activity_logs` / `activity_log_archives` are untouched, and a direct `ActivityLog::create()` bypasses it — which is why the service is the only allowed write path.

## Dead Routes & Components Removed (Phase 4)

These components and routes were removed — do not recreate:
- `/` — changed from Livewire `index` component to `Route::redirect('/', '/dashboard')`
- `auth.register` — registration form removed (unused)
- `glowingcard` — demo component removed (unused)
- Tests for these: `AuthRegisterLivewireTest`, `GlowingCardLivewireTest`, `IndexRedirectLivewireTest` — all deleted

**Removed as dead code (issue #685, 2026-09-24) — do not recreate:**
- Blade views: `welcome.blade.php`, `tools/index.blade.php`, `livewire/reports/index.blade.php`, `components/stitch-parrot.blade.php`
- Test: `ReportsIndexLivewireTest.php` (covered a component that no longer exists)

**Removed as dead code (issue #1714, 2026-11-24) — do not recreate:**

---

### Units Export (issue #701)

`GET /units/export` → `units-Ymd-His.xlsx`, gated by `role_or_permission:organization` (same group as `/units`).

- **Access-scoped** — rows = `UnitScopedRequest::accessibleIds()`; empty scope → header-only file.
- **One row per unit** (flat, sortable), **8 columns**: `شناسه`, `نام واحد`, `نوع واحد`, **`شهرستان`**, `والد مستقیم`, `مسیر کامل`, `سطح`, `وضعیت`. The breadcrumb carries hierarchy instead of one column per level; **`شهرستان` was added later so the sheet filters by county as a plain Excel filter** instead of matching a path substring.
- **`شهرستان` semantics (deliberate):** a county unit writes **its own county name**; a unit attached directly to a **province writes `-`**, and a region-less unit writes `-`. It is **not** the province name — repeating the province would make one filter value swallow every unit beneath it.
- Depth-first order (parents first, siblings alphabetical). Ancestors above the caller's scope still name the path. Inactive units included as `غیرفعال`.
- RTL via `WithEvents` → `AfterSheet` → `setRightToLeft(true)`.
- Button is a plain `<a href="{{ route('units.export') }}">` in `resources/views/livewire/units/index.blade.php` — **Livewire cannot return file downloads**, so never `wire:click` it.
- Files: `app/Exports/UnitsExport.php`, `app/Http/Controllers/Api/UnitsExportController.php`, tests in `tests/Feature/UnitsExportTest.php`.

> ✅ **`descendantIds` uses `UNION`, not `UNION ALL`** — deliberate. The set operator dedupes, so a `parent_id` cycle terminates (2ms) instead of hanging the connection (proven: `UNION ALL` on a cycle runs until `statement_timeout`). Do not "optimize" it back to `UNION ALL`. The export's upward walk is guarded separately by `UnitAncestry` (below).

### Personnel Export (issue #729, columns #755)

`GET /kargozini/persons/export` → `persons-Ymd-His.xlsx`, named `kargozini.persons.export`, in the **same permission group as the personnel list** (`role_or_permission:kargozini|manage_personnel`, issue #775), controller `App\Http\Controllers\Api\PersonsExportController`.

- **Exports the filtered result**, not the whole table — search and every active filter are reapplied server-side, so what you download is what you were looking at.
- **12 columns:** `کد ملی`, `نام`, `نام خانوادگی`, `نام کامل`, `سمت`, `تحصیلات`, `نوع استخدام`, `ردیف سازمانی`, `واحد سازمانی`, `وضعیت`, **`تاریخ تولد`**, `تاریخ استخدام`. «تاریخ تولد» was added in #755 — `birth_date`/`hire_date` had **no cast** and were returning raw strings, so the export would have printed unformatted values.
- The unit column carries the **full breadcrumb** via `UnitAncestry::chain()` over a memoised `id => [name, parent_id]` index (`unitsById()`, one units query per export, none per row or chunk) — the same contract as the units export's «مسیر کامل».
- **Relations are eager-loaded in the controller** (`semat`, `tahsil`, `estekhdam`, `radif`, `unit`) so mapping a row never queries. An empty scope uses `whereRaw('1 = 0')`, not a raw empty `IN ()`.
- Same plain-`<a>` rule: Livewire cannot return file downloads.
- Files: `app/Exports/PersonsExport.php`, `app/Http/Controllers/Api/PersonsExportController.php`, `tests/Feature/PersonsExportTest.php`, e2e `tests/e2e/personnel/list.spec.ts`.

### `persons.phone` (issue #738)

Free-text, `string(20)`, **nullable**, migration `2026_09_30_000001_add_phone_to_persons_table.php`; fillable, form field, and an Excel **import** mapping column.

> Deliberately **no format validation** — the form rule is `'phone' => 'nullable|string|max:20'`. Real Iranian numbers arrive as `0912…`, `+98…`, or `0912 345 6789`; a strict pattern would silently reject valid rows. Do not "tighten" it into a regex.

## Event listeners (issue #2136)

**Laravel event discovery (`app/Listeners`) is the only listener-registration path.** Do not add an `EventServiceProvider::$listen` map or register that provider in `bootstrap/providers.php` — `Dispatcher::listen()` appends without dedupe, so a second registration runs the handler twice. The empty `App\Providers\EventServiceProvider` was deleted in #2136; `StoreSessionEpoch` (#2112) is discovered, as pinned by `SessionEpochRevocationTest`'s raw-listener assertion.

## Reusable unit tree (issue #704)

The tree UI is generic and shared: `resources/views/livewire/unit/tree.blade.php` + `tree-node.blade.php` (single-file Livewire component `unit.tree`), backed by `app/Services/UnitTreeService.php` (scope-rooted `roots()`, `childrenOf()`, `search()`, `ancestorChain()` — all take `$accessibleIds` as an argument, never read `auth()`).

Reuse contract (documented at the top of `tree.blade.php`):

- **IN** — `badge-view` (Blade view per node, receives `$unit` + `badge-data`), `badge-data` (opaque unit-id => payload map, forwarded verbatim — the tree never interprets it), `search-placeholder`.
- **OUT** — `unit-selected` event (int id) on node click; the embedding page listens via `#[On('unit-selected')]` and fills its own detail panel. The listener **must re-check the id** against its own `accessibleUnitIds()` — `selectNode` is a public Livewire method that forwards any id.

`hr/org-chart` is the reference consumer: it contributes only `livewire/hr/personnel-badge` (count + «خالی») and the personnel detail panel. `hr/org-node.blade.php` is **deleted** — do not recreate it; node markup lives in `unit/tree-node.blade.php`. The search box and expand/collapse buttons live INSIDE `unit.tree` because they drive the child's own state — a parent cannot call a child's methods without a ref. A second consumer (e.g. covered population per unit) needs zero tree code: a badge view + an event listener.

`UnitTreeService::ancestorChain()` is the tree UI's breadcrumb walker, and every upward walk runs through the same helper — see below. Do not re-implement an upward walk anywhere else.

### One ancestor walk (issue #1302)

`App\Support\UnitAncestry` is the only walk over `parent_id`. DB-free, one operation:
`chain(int $unitId, array $index, ?array $accessibleIds, int $maxDepth = MAX_DEPTH): list<array{id, name}>`
— root-first, excluding the unit itself. `$index` is `id => [name, parent_id]`. Scope has exactly
one meaning: **`null` = explicitly unlimited, `[]` = in scope of nothing, an array = the parent
must be a member and is then named.** A cycle, self-parent, parent missing from the index,
out-of-scope parent or `MAX_DEPTH = 100` cuts the chain **silently** — no throw, no marker in the
payload. `$visited` is seeded with the unit itself; the cap is a safety net for a corrupt linear
chain (the real dev depth is 6). `inScope()` is public so an adapter decides "is this parent worth
loading?" from the same predicate instead of a second copy.

Adapters, all keeping their public shape:

- `UnitTreeService::ancestorChain()` — scope-checked; it tests `parent_id` **before** touching
  `->parent`, so an out-of-scope parent is never loaded. An eager chain costs 0 queries and only
  the documented seventh hop costs one (`UnitTreeServiceTest` pins the 7/0/1 counts).
- `UnitsExportController::buildHierarchy()` — presenter only: unlimited scope over the full
  `hierarchyMap()` (which includes inactive units), then shapes `path/depth/parent_name`.
  Ancestors above the caller's scope are named on purpose.
- `PersonsExport::resolveUnitPath()` — calls the helper directly with `null` scope.

On corrupt `parent_id` (self-parent, A↔B cycle) the units export now names each unit once:
`"A"`/depth 0 and `"B > A"`/1, where the old walk repeated the unit (`"A > A"`, `"A > B > A"`).
Acyclic paths are unchanged; do not "restore" the repeat.

**Downward (descendant) walks — current contract:**

- `OrgChartController::orgChart()` — #1350 guard: per-path visited set seeded with each root, the
  `UnitAncestry::MAX_DEPTH` (100) cap, and a silent cut. A repeated edge is dropped from `children`;
  nothing is thrown and no marker is emitted, so acyclic payloads and child order are unchanged.
- `OrgChartController::loadSubtree()` — same #1350 guard: the requested unit is seeded as visited and
  `format()` drops repeats and depth-cap hits. The flat `Unit::subtree()` CTE is independently safe
  (`UNION` dedupes). Acyclic payload/order unchanged.
- `Unit::buildTree()` — #1350 guard on `$attachChildren` (per-path visited, `MAX_DEPTH`, silent cut),
  pinned by `tests/Feature/UnitModelTest.php`.
- `UnitsExportController::orderDepthFirst()`/`walk()` — the one remaining downward hole. Root-less
  cycles are saved by the orphan-append at `orderDepthFirst():136-143` (`reject` the walk's `seen`
  set, then ascending id), which is unchanged; cycles reachable from a root are guarded by this fix
  (#1367): each stack branch carries its own visited path and depth, so the walk terminates, a
  repeated node is dropped, and acyclic ordering is identical. `walk` is not dead code (the ordering
  uses it).
- `unit.tree`'s `collectAllIds()` — the protected Livewire method at
  `resources/views/livewire/unit/tree.blade.php:330-355` (not a `UnitTreeService` method; no
  `UnitTreeService::collectAllIds()` exists), with a global visited set; descendant direction, safe.

### Batched child loading (issue #722)

`UnitTreeService::childrenOfMany(array $unitIds, array $accessibleIds)` loads the children of **N nodes in one query**; `childrenOf()` is the single-node case. `unit.tree` preloads through the batch method.

- The old per-node implementation cost **~44 queries**; the batch form holds `assertNoNPlusOne(..., 12)` in `UnitTreeLivewireTest` — verified to **fail** against the per-node code and pass with the batch. Do not revert to a per-node loop.
- `hasChildren()` answers the same question **without loading rows**; keep using it for expand/collapse affordances.
- An **empty scope short-circuits** to no query at all.

---

## One Daily Window (issue #736)

report pages — covers **one defined window** and returns **one entry per day in it, including days
with no rows**. Before this, the same chart meant different things per surface (UI = 30 days, API =

| Surface | Window source | Default |
|---|---|---|
| `/reports/todos` | the page's own date-from/date-to picker | 30 days back + 30 forward |

- `App\Services\DailySeries` owns the shape. It materialises the window with `generate_series`
  and **left-joins the caller's own aggregate query** — it fills gaps in an already-filtered query
  instead of re-deriving its filters, so unit/status/date filters keep working untouched.
  `between()` **keeps the picked range** (clamped to `MAX_DAYS`) rather than only its length —
  discarding it charted the wrong axis and dropped the picked rows (#866); `lastDays()` fills the
  same two fields from `now()`.
- `?days=abc` falls back to 30 (a sloppy value still renders a chart); `?days=0`, `?days=-5` and
  `?days=5000` return **422** (`App\Rules\ReportDays`).
- Output days are Jalali `Y/m/d`, ascending, oldest first. The dashboard chart labels are `m/d`.
- Jalali **formatting** has one home: `App\Support\JalaliDateFormatter::format($date, $format, $empty)`; `App\Support\JalaliDateRange` stays the parse home. Do not spell `Jalalian::…->format()` inline (#1840).
- The window is part of the **cache key** (`remember(..., extra: ['days' => $days])`) — a chart
  cached for 30 days must not be served to a client that asked for 7.
- **Not** read from `daily_reports`: it is written by `reports:generate-daily` at 06:00, so it is
  always a day behind, and a failed schedule becomes an invisible hole in the chart.

---

## Settings Features

Settings page (`/settings`), component `settings.index` — **5 persisted, user-configurable settings**, stored in `user.settings` as a JSON column:

- **Browser notifications** — `browser_notifications` (bool) toggle
- **Auto-refresh** — `dashboard_refresh` (int, `0` = off) dashboard auto-refresh interval
- **Compact mode** — `compact_mode` (bool) denser UI layout toggle
- **Theme poles** (#1224, #1227) — `light_theme` / `dark_theme`, one daisyUI theme each, from
  `App\Support\ThemeFamilies`. All **35** built-in themes are enabled: light **21**, dark **14**
  (defaults `fantasy`/`dark`). The header `<x-theme-toggle>` cycles between exactly those two.
  `save()` validates both against the family **before** writing and rewrites the whole array —
  a persisted key missing from that array is deleted on the next save.

> **`EmailNotificationService` does not exist.** There is no email-notification setting and no such class — do not list one as a feature or wire a toggle to it. `showHelpModal` is a **transient component property** (help modal open/closed) and is deliberately **not** persisted by `save()`.

**Enabling a daisyUI theme** touches five places that must agree (`ThemeFamilies` is the source of
truth for the first three):

1. `ThemeFamilies::LIGHT`/`DARK` + `LABELS` — validation, the two selects, the toggle. Keep
   `themeOrder` order; the split is measured, not aesthetic (dark: `color-scheme: dark` and
   `--color-base-100` lightness ≤ 0.370; light ≥ 0.916 — the two bands are disjoint);
2. `resources/css/app.css` — the `themes:` list (**count every theme explicitly**; `themes: all`
   drops `fantasy --default`/`luxury --prefersdark` and the hybrid form silently drops 32 themes),
   the `@custom-variant dark` selector list for every dark theme, the `[data-theme=…]
   .stitch-bg-fixed` group, and the `:not([data-theme=…])` blob chain. `coffee` was enabled but
   missing from the last two, so its glass surfaces sat on the light cream backdrop (2.60:1) — the
   #1224 sweep caught it. The blob chain's specificity beats `.dark`, so **every** dark theme must
   be listed there or it paints light blobs on a dark page (#1227);
3. `THEMES` / `LIGHT_THEMES` / `DARK_THEMES` in `tests/e2e/theme/theme-helpers.ts`;
4. `SettingsThemeTest::test_enabled_themes_in_app_css_match_theme_families` — parses the `themes:`
   line and asserts set equality with `LIGHT+DARK` **and** the two flags. It is the only guard
   between the CSS and `ThemeFamilies`; before #1227 nothing connected them;
5. `tests/e2e/theme/sweep.spec.ts` fails on any sub-threshold surface, so the table stays honest.

**Sweep policy is two-layer.** The blocking job (`sweep.spec.ts`, seven themes plus
`WATCH_THEMES`, 34 cells each) runs on every PR and must stay under the 30-minute E2E cap. The
full **35 × 36 = 1260** matrix runs in `sweep-35.spec.ts` from `.github/workflows/theme-sweep-35.yml`
(dispatch, weekly schedule, or a PR labelled `theme-sweep`, 45-minute cap) — a hard lock
since #1231 (any ❌ fails the job), table in the job summary + artifact. A theme the full run
flags earns a place in `WATCH_THEMES` (and the per-PR lock) only when its non-badge cells all
pass **and** the measured E2E budget fits — with CI at ≈39 s per theme the watch list is
currently empty (the first 9-theme run hit the 30-min cap); wider findings fail the full run until their own issues land.
Both layers measure through the one shared `sweepTheme()` in `sweep-runner.ts`, which since the
#1226 merge (a4276fc8) also injects the per-variant badge probe strip: the opaque/glass matrix in
`app.css` is pinned cell by cell, and since the #1231 merge
(e43e1f60) the shared STRUCTURAL map is empty — the winter/abyss `badge solid` cells now
have real per-theme pairs.

The split is measured, not aesthetic: daisyUI declares `color-scheme` per theme, and the e2e suite
asserts each select's options agree with their theme's own `color-scheme`. The sweep applies
`mary-class` (`light`/`dark`) with the theme, exactly like `<x-theme-toggle>`, so `.dark`-keyed
rules (Leaflet invert, stitch backdrop) are measured in the state a user actually sees.


## Maintenance Schedule

`/maintenance` route — Livewire component `maintenance.index` for CRUD on `MaintenanceSchedule` records. Sits in the **`role_or_permission:manage_maintenance` group**, and each mutating method also calls `$this->authorize('manage_maintenance')` itself.

- Frequencies: `daily`, `weekly`, `monthly` with configurable interval
- `calculateNextDue()` uses `CarbonInterface` return type
- `maintenance:generate-due` command creates todos from overdue schedules
- Authorization: `manage_maintenance` permission required

## Queued Jobs

Heavy operations are dispatched as queued jobs. All implement `ShouldQueue` with retry/logging:

| Job | Timeout | Tries | Purpose |
|---|---|---|---|
| `ArchiveActivityLogsJob` | 300s | 3 | Deletes activity logs older than N days |
| `CleanNotificationsJob` | 300s | 3 | Deletes notifications older than N days |
| `GenerateDailyReportsJob` | 600s | 2 | Runs `GenerateDailyReports` artisan command — **not dispatched by anything** (see the gotcha below); the 06:00 schedule runs the command inline (#1021) |
| `ImportPersonsJob` | 600s | 1 | Personnel XLSX import on `redis-reports`. Atomic-sheet, one-attempt, one-per-user, durable-run-row contract |
| `ImportUnitsJob` | 600s | 1 | Units XLSX import on `redis-reports`. Atomic-sheet, one-attempt, one-per-user, durable-run-row contract; a root row still needs the admin ROLE (#1864) |


**Import sheet lifecycle (#1759):** a successful import deletes its stored sheet; a **failed** import keeps it on the default disk under `imports/` (the only artifact that shows which rows were in the run), and `imports:prune-sheets` (daily 05:15, default `--days=7`) sweeps it. The permission/scope refusal in `RevalidatesImportActor::abortUnauthorizedImport()` still deletes immediately — it runs before the sheet is read and the UI asks for a re-upload.

**Import run durability (#2108):** each confirmed run writes one `import_runs` row (token, entity, path, counts, error messages) from `AbstractImportPipeline::collection()`, inside the same sheet transaction — so a row means the rows committed. `FinishesImportRun` stamps `published_at` after `ImportStatus::publish()`; if the worker dies in between (SIGKILL/OOM/host restart), the queue retries the one-attempt job and calls `failed()`, which republishes the stored result instead of the false "attempted too many times" failure. `imports:prune-sheets --runs-days=30` (default 30 days) deletes old rows. A job lost before pickup (Redis flush/evict) stays deliberately out of scope: no sweeper is scheduled.

**Person import `n_code` conflict contract (#2024):** a create that loses the `persons_n_code_unique` race between `loadExistingRecords()` and the bulk insert is written with `ON CONFLICT (n_code) DO NOTHING` + `RETURNING n_code`, so only that row is skipped (`skipped++`, one per-row `errors[]` entry with the sheet row number) and the rest of the sheet still commits — never a whole-sheet rollback. The conflict target is explicit: every other unique violation stays loud.


> Gotcha: `GenerateDailyReportsJob` has **no dispatch site on purpose** — the 06:00 schedule runs `reports:generate-daily` inline (#1021). The queue pin is **already in place** (#1010, closed by PR #1130): the job carries `#[Connection('redis-reports')]` (`app/Jobs/GenerateDailyReportsJob.php:18`), whose `retry_after` is 660s against its 600s `$timeout`; `install-guid.md` §11 documents the `h-dashboard-queue-reports` worker that consumes the `redis-reports` connection (`queues:reports` list); and `tests/Feature/Jobs/JobsTest.php:285-295` pins the connection invariant (`test_long_running_jobs_pin_the_connection_scoped_to_them`), with the dispatch side at `:246`. What is still unsafe is dispatching it into a deployment running only the default `redis` worker — `queues:reports` would have no consumer. Confirm the reports worker is enabled before wiring `->job(new GenerateDailyReportsJob)` into `bootstrap/app.php`.

> Gotcha: `NotificationService::send()` is the **static** primitive — it creates the in-app notification row and invalidates the recipient's bell cache. `SendNotificationJob` is only the queued per-recipient wrapper around it and has **no static `send()` of its own** (its surface is `__construct` / `handle` / `failed`). Read both before adding a second notification path. Cache invalidation is deferred with `DB::afterCommit` (#2305), so callers may write domain rows and notifications in one transaction and a rollback never bumps the bell version.

> Gotcha: the optional `$dedupeKey` on `NotificationService::send()` is the **event identity, not a content hash** — retries/duplicates of one event pass the same key, different events pass different keys; a second send with the same `(user_id, dedupe_key)` returns the existing row (backed by the `notifications_user_dedupe_key_unique` index). `SendNotificationJob` falls back to `job:{queue uuid}`; comment notifications pass `mention:{comment}`, `reply:{reply}` and `reaction:{comment}:{reactor}:{reaction}` (#2305).

---

## Scheduler & Console Commands

**Eleven commands plus one queued job** are scheduled in `bootstrap/app.php` via `->withSchedule(...)` — the Laravel 11+ skeleton style (#864, landed by PR #896). The previous home, `app/Console/Kernel.php`, was never bound (`withKernels()` binds the framework's base console kernel), so the schedule silently never ran; that file is deleted — do not recreate it. All app-owned commands take `--dry-run` (plus `--unit` for reports), except `cache:prune-stale` — since #981 it is an audit-only report and takes no options — and `ops:check` (#2333); `sanctum:prune-expired` is Sanctum's command and takes `--hours` (default 24), and `queue:prune-failed` is Laravel's command scheduled with `--hours=168` (7-day retention, #2348):

| Scheduled item | Schedule |
|---|---|
| `cache:prune-stale` | hourly |
| `maintenance:generate-due` | daily 03:00, `->withoutOverlapping(60)` |
| `data:archive` | weekly (Mon 04:00), `->withoutOverlapping(120)` + in-command lock |
| `activity:prune-null-actor` | weekly (Tue 04:00), `->withoutOverlapping(120)` |
| `backup:prune-archives` | daily 05:00, `->withoutOverlapping(60)` |
| `backup:create` | daily 02:00, `->withoutOverlapping(120)` + in-command lock |
| `imports:prune-sheets` | daily 05:15, `->withoutOverlapping(60)` |
| `sanctum:prune-expired` | daily 05:30, `->withoutOverlapping(60)` |
| `queue:prune-failed --hours=168` | daily 05:45, `->withoutOverlapping(60)` (#2348) |
| `reports:generate-daily` | daily 06:00, `->withoutOverlapping()` |
| `ops:check` | every 5 min, `->withoutOverlapping(5)` (#2333) |

**`activity:prune-null-actor` (#1809) deletes only `user_id IS NULL` rows older than 90 days** — the rows queue/scheduler paths, `logAs(null, …)` on restore and `ON DELETE SET NULL` write. `whereIn('user_id', …)` can never match NULL, so the archive job's window skipped them; scheduling that job org-wide instead would also delete user-owned logs older than 90 days and bypass the policy below. User-owned rows and `data:archive` are untouched, and null-actor rows past 90 days therefore no longer reach `activity_log_archives`. The delete is chunked and idempotent, so the command holds no in-command lock of its own; `withoutOverlapping(120)` is the execution guard.

**Lock expiry is explicit on the mutating commands (#1305)** — the `withoutOverlapping()` default of 1440 minutes is the entire interval of a daily run, so a crashed run would hold the lock right up to the next start. `data:archive` also takes `Cache::lock('command:data:archive', 6h)` inside `ArchiveOldRecords`, because the schedule lock is only read on the `Schedule::run()` path and a manual `php artisan data:archive` would otherwise race it. There is no `--force` flag: an emergency manual run releases the lock with `Cache::lock('command:data:archive', 1)->forceRelease()`.

**Scheduled backups (#2056)** — `backup:create` writes a full archive into `storage/app/private/backup/scheduled/` and keeps the newest **14** (`BackupService::SCHEDULED_RETENTION`). Manual downloads keep the old directory and `backup:prune-archives`' `--days=1` leftover sweep; the sweep globs non-recursively, so the two sets can never delete each other. Only a **complete, readable** archive counts toward the fourteen — the exact `backup-{prefix}-{Ymd-His}-{8 random}.zip` name shape plus a `ZipArchive::CHECKCONS` open — because a killed run leaves staged `*.json.part` / `*.zip.part` files with the same `backup-` prefix and a newer mtime, which would otherwise evict a healthy archive. Those leftovers are swept by **age** after a six-hour grace window (`BackupService::LEFTOVER_GRACE_HOURS`, equal to the in-command lock TTL) instead of competing for a retention slot (#2071 review). Every attempt is recorded in `backup_runs` (deliberately **not** in `TableRegistry`); the backup page shows the newest row, and the second consecutive failure notifies admins through `NotificationService::send` with a dedupe key carrying the streak's first failure id, so a success resets the streak and a new streak may notify again. The archives are local only by default; the off-host copy contract below is opt-in through `config/backup.php` (#2270).

**Backup completeness & off-host copy (#2270)** — a full archive covers all **24** registered tables (see `app/Support/Backup/TableRegistry.php`)

**Backup bookkeeping visibility (#2110)** — since #2082 a failed success-row insert and a failed prune only **log** and exit 0, and the scheduled run's output goes to `/dev/null`, so the log is invisible in practice. The backup page therefore derives the failure from the **disk** (`BackupService::latestScheduledArchive()` / `scheduledArchiveCount()`, read-only, complete archives only): a settled archive older than the **15-minute** grace (`BOOKKEEPING_GRACE_MINUTES`, which covers the window where a run has written its archive but not yet its row) and newer than the newest `backup_runs` row shows «آرشیو ثبت‌نشده», and more than `SCHEDULED_RETENTION` complete archives shows that the prune fell behind. No DB row, no admin notification and no `/up` change — `/up` stays a boot check, and a notification would need the very DB write that just failed. `CreateBackup::recordSuccess()` also calls `report($e)` (a no-op without `SENTRY_LARAVEL_DSN`).


> Full command details, parameters, and gotchas: `references/api-endpoints.md` (Scheduler & Console Commands).

## Cache Version Namespaces

`CacheInvalidationService` uses driver-agnostic version-counter invalidation: cache keys are `{namespace}:v{version}:{scopeHash}:{extra}`, and a write bumps the counter. Hot paths use `Cache::remember(...)` with the versioned key.


**The version key comes from the service and nowhere else.** A cache key is built with `remember()`/`cacheKey()` and a version read with `getVersion()`; a hand-written `Cache::get('…_version')` (or a literal `…:v{$v}`) bypasses invalidation and reads a counter nobody bumps (#1290). `tests/Feature/CacheVersionKeyGuardTest.php` enforces this over `app/` and `resources/views/`, and also pins that every namespace literal at a call site — plus the `*Namespaces` lists in `AppServiceProvider` — is registered here.


`PruneStaleCache::NAMESPACES` is the **single source of truth** — that exact `const` array lists every versioned namespace, and a new namespace must be added there so the audit and the tests see it. Since #981, `cache:prune-stale` is an honest **version audit**: it reports versions and deletes nothing — stale versioned keys become unreachable after a bump and expire by TTL, and `CacheInvalidationService::increment()` does not depend on this `const`.

> Performance patterns, caching strategies, and optimization details: `references/api-endpoints.md` (Performance section).

## maryUI component mirrors (#1480)

`AppServiceProvider::boot()` re-registers seven maryUI aliases to app-owned components in `app/View/Components/` — accessibility (#957), CSP-safe Alpine (#1352), or both. Each mirror copies the vendor `render()` heredoc plus a **declared transform**: the ordered ops in `MaryUiMirrorTest::MIRRORS` are applied to the vendored heredoc and the result must be line-identical to the mirror's heredoc. `AppBrand` is the only app heredoc with no vendor counterpart, declared in `NON_MIRRORS`. A structural difference (an inline `x-data` literal replaced by a named factory plus `data-*`) is legal only for a removing op backed by `js_requires` literals in `resources/js/mary-components.js` — the test checks the attributes and the factory's `dataset` reads in both directions.

| Blade alias | App component | Vendor class (locked mary 2.9.10) | Alpine factory | Contract delta | Introduced by |
|---|---|---|---|---|---|
| `table` | `CspTable` | `Table.php` | `maryTable` | `<th>` gains `aria-sort`/`tabindex`/two `@keydown`; `@entangle` literal → factory + 3 `data-*`; two `\|\|` → ternaries | #957, #1352 |
| `menu-item` | `AccessibleMenuItem` | `MenuItem.php` | — | 3-line `aria-current` guard before the href block | #957 |
| `main` | `CspMain` | `Main.php` | `marySidebar` | `x-data` literal → factory + 3 `data-*`; `@menu-sub-clicked` handler | #1352 |
| `menu-sub` | `CspMenuSub` | `MenuSub.php` | `maryMenuSub` | `x-data` literal → factory + `data-show` | #1352 |
| `modal` | `CspModal` | `Modal.php` | `maryModal` | `@entangle`/`x-init`/`:class`/Escape block → factory + 2 `data-*`; close buttons drop their `$wire` writes | #1352, #1469 |
| `choices-offline` | `CspChoicesOffline` | `ChoicesOffline.php` | `maryChoices` | outer `{focused, selection}` literal removed; inner literal → factory + 10 `data-*`; options JSON `<script>`; `x-html` slot → plain-JS copy; four expressions → methods | #1352 |
| `file` | `CspFile` | `File.php` | `maryFile` | `@entangle` literal → factory + 4 `data-*`; `x-on:livewire-upload-progress` listener dropped; three `&&` → ternaries; `:style` template literal → `progressStyle()` | #1352 |


**Re-sync checklist after any `robsontenorio/mary` upgrade:**

1. Run `composer test -- --filter='MaryUiMirrorTest'` — never upgrade mary and trust a suite you did not re-run.
2. Each failure names the mirror and the first divergent line; a vendor line with no op is markup maryUI changed.
3. Edit the mirror to match — or add the op to `MIRRORS` when the change is deliberate — and update `js_requires` if a factory literal moved.
4. Confirm `git diff phpstan-baseline.neon` adds **0** entries and `composer verify -- tests/Feature/MaryUiMirrorTest.php` is green.
5. Update the locked version in this table, then `view:clear` → `view:cache` on deploy.

## Gotchas (transplanted from the former `## Gotchas Quick Reference`)

| Gotcha | Details |
|---|---|
| Todo calendar | Must use `@script` block (not inline JS) for wire:navigate compatibility |
| Person search | 500ms debounce applied — do not remove, causes Livewire update floods |
| Toast auto-dismiss | Default 5s timeout; `timeout: 0` means never dismiss |
| `hr/org-node.blade.php` removed | Replaced by `unit/tree-node.blade.php` (issue #704). Tests split: `UnitTreeLivewireTest` (generic tree contract) + `HrOrgChartPageTest` (the HR page embedding it) |
| Every `$x->user` in a view is nullable, regardless of the foreign key (#906) | `User` uses `SoftDeletes`, so a soft-deleted user keeps its row, leaves `user_id` non-null, and still resolves the relation to `null`. The nullable-FK migration is a second, independent path — **not** the root cause, and it does not bound the class. This holds even on `NOT NULL` columns such as `task_activities.user_id`. To tell a genuinely ownerless row from a soft-deleted actor, eager-load the relation with soft-deleted users included **and** select `deleted_at`, or `trashed()` silently answers "not deleted". `App\Support\ActorLabel` owns the label contract («سیستم» for a null `user_id`, «کاربر غیرفعال» for a soft-deleted creator) |
| Never write children onto a model in a tree build (#933) | `Unit` has no `children` column, so `$unit->children` resolves to the real `hasMany` relation (`Unit.php:106-108`). `$byId[$id]->children ??= []; …[] = $unit` lazy-loads every real child of that parent and then **appends on top**, duplicating each subtree multiplicatively (4,844 nodes for 834 units on beta). Accumulate children in a separate `$childrenByParent` map keyed by parent id and read the relation **never** — see `OrgChartController::orgChart()` and the same shape in `UnitsExportController::buildHierarchy()`. Pinned by `test_org_chart_emits_each_unit_once_with_exact_children` |
