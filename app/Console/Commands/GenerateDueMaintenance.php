<?php

namespace App\Console\Commands;

use App\Models\MaintenanceSchedule;
use App\Models\Todo;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class GenerateDueMaintenance extends Command
{
    protected $signature = 'maintenance:generate-due {--dry-run : فقط نمایش موارد سررسید شده، بدون ایجاد وظیفه}';

    protected $description = 'Generate due maintenance todos from preventive maintenance schedules';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $dueWhere = function ($q) {
            $q->whereNull('next_due_at')
                ->orWhere('next_due_at', '<=', now());
        };

        $totalDue = MaintenanceSchedule::query()->where($dueWhere)->count();

        // Issue #876 (guard): a schedule without a unit can never produce a
        // todo — a unit-less todo belongs to its creator and this writer has
        // none, so it would be invisible — and letting one reach
        // Todo::create() used to abort the whole nightly run with a 23502
        // and starve every schedule after it. Unit-less rows come from
        // org-wide schedules and from the unit-delete FK (set null); until
        // the product rule for them is decided they are skipped, and the
        // skip is counted out loud instead of dropped silently.
        $skippedNoUnit = MaintenanceSchedule::query()->where($dueWhere)->whereNull('unit_id')->count();
        $schedules = MaintenanceSchedule::query()->where($dueWhere)->whereNotNull('unit_id')->get();

        $this->info('Generating due maintenance tasks...');
        $this->line("  Found {$totalDue} maintenance schedule(s) due.");

        if ($skippedNoUnit > 0) {
            $this->warn("  Skipping {$skippedNoUnit} schedule(s) without a unit — a maintenance todo requires a unit.");
        }

        if ($dryRun) {
            $this->warn('  Dry run — no todos were created.');
            $this->info('Maintenance task generation complete.');

            return 0;
        }

        $created = 0;
        $failed = 0;
        /** @var MaintenanceSchedule $schedule */
        foreach ($schedules as $schedule) {
            // Issue #876 (isolation): one bad schedule must not abort the
            // batch. Each schedule runs in its own transaction; a failure
            // rolls that schedule back, is reported, and the run continues —
            // and the exit code says so, so cron can alert on it.
            try {
                $made = DB::transaction(fn () => $this->processSchedule($schedule));
                if ($made) {
                    $created++;
                }
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                $this->error("  Failed schedule #{$schedule->id} ({$schedule->title}): {$e->getMessage()}");
            }
        }

        $this->line("  Created {$created} maintenance todo(s).");

        if ($failed > 0) {
            $this->error("  {$failed} schedule(s) failed — see the log.");
            $this->info('Maintenance task generation complete.');

            return 1;
        }

        $this->info('Maintenance task generation complete.');

        return 0;
    }

    /**
     * Create the todo for one due schedule (or advance it past an
     * already-open todo). Returns true when a todo was created.
     */
    private function processSchedule(MaintenanceSchedule $schedule): bool
    {
        // Issue #1610: the guard below and the insert are two statements, so
        // two overlapping runs — a manual run racing the scheduled one, or a
        // run that outlived the scheduler's `withoutOverlapping` window — both
        // read "no open todo" and both write one. The row lock is what makes
        // the pair atomic: the second run waits here, then its guard sees the
        // todo the first run committed. This is inside the per-schedule
        // transaction that handle() opens, so the lock lives until commit.
        /** @var MaintenanceSchedule|null $locked */
        $locked = MaintenanceSchedule::query()->whereKey($schedule->id)->lockForUpdate()->first();

        if ($locked === null) {
            // Deleted between reading the due set and its turn.
            return false;
        }

        // Issue #876 (race): the unit can be nulled between the due read and
        // acquiring the row lock (e.g. the unit is deleted by an overlapping
        // run). Skip instead of reaching Todo::create() with a null unit.
        if ($locked->unit_id === null) {
            return false;
        }

        // Issue #2328: re-check due-ness under the lock. The due set was read
        // without a lock, so an overlapping run may have already created the
        // todo and advanced `next_due_at` before this run acquired the row.
        // Returning early keeps this run from advancing the schedule a second
        // time and silently skipping an occurrence.
        if (! $locked->isDue()) {
            return false;
        }

        // Issue #533: idempotency guard — skip if an open todo already exists
        // for this schedule (prevents duplicates on scheduler overlap or crash).
        // The guard key is now *(schedule id, open, current cycle)*: each
        // generated todo records the `schedule_id` that produced it, so two
        // same-title schedules in one unit no longer starve each other.
        // `is_completed = false` and the window stay shared outer predicates:
        // they bound the guard to "this cycle already produced a todo" — a
        // completed todo is still this cycle's todo (re-creating it in the
        // window would be a duplicate), while a long-open todo from an older
        // cycle must not block the next legitimate generation.
        //
        // Issue #2147: the window is `min(24h, period / 2)` — strictly smaller
        // than the cadence period. It used to be a flat 24h, which for a daily
        // schedule equals the whole period: yesterday's 03:00 todo was still
        // inside the window at today's 03:00 run, so every other day was
        // skipped and the programme silently ran at half cadence. A window
        // smaller than the period keeps the guard scoped to the occurrence that
        // just generated, which is what the "older cycle must not block" rule
        // above already promised.
        // Issue #876: `unit_id` is guaranteed non-null here — unit-less
        // schedules are filtered out in handle() — so this guard can actually
        // match. (With a null unit it compiled to `IS NULL`, which can never
        // match a unit-less row and was vacuous.)
        // Rows with `schedule_id IS NULL` — todos written before the identity
        // column existed, or todos whose schedule was later deleted (the FK is
        // `set null`) — keep the old unit/subject match. That fallback is
        // permanent, not temporary: it is hard-bound to NULL-identity rows, so it
        // can never hide a post-fix todo, and it only causes a narrow skip,
        // never a duplicate.
        $existingTodo = Todo::query()
            ->where('is_completed', false)
            ->where('created_at', '>=', now()->subSeconds($this->guardWindowSeconds($locked)))
            ->where(function ($q) use ($locked) {
                $q->where('schedule_id', $locked->id)
                    ->orWhere(function ($legacy) use ($locked) {
                        $legacy->whereNull('schedule_id')
                            ->where('unit_id', $locked->unit_id)
                            ->where('title', $locked->title);
                    });
            })
            ->exists();

        if ($existingTodo) {
            $this->warn("  Skipping schedule #{$locked->id} — open todo already exists.");
            // Still advance the schedule to avoid getting stuck — safe because
            // the due-ness re-check above guarantees it is still due here and
            // an already-advanced schedule has already returned early.
            $this->advance($locked);

            return false;
        }

        Todo::create([
            'title' => $locked->title,
            'start_at' => now(),
            'is_completed' => false,
            'unit_id' => $locked->unit_id,
            'schedule_id' => $locked->id,
        ]);

        $this->advance($locked);

        return true;
    }

    private function advance(MaintenanceSchedule $schedule): void
    {
        $interval = max(1, (int) $schedule->recurrence_interval);
        $next = match ($schedule->frequency) {
            // Issue #2147: daily/weekly anchor on the schedule's own previous
            // `next_due_at`, not on `now()`, so a run that starts a second (or
            // an hour) late cannot push the whole cadence forward.
            'daily', 'weekly' => $this->nextFixedIntervalDue($schedule, $interval),
            // 'monthly' — and the legacy default, which has always stepped by
            // months — use the anchored, non-overflowing step below.
            default => $this->nextMonthlyDue($schedule, $interval),
        };

        $schedule->update([
            'last_generated_at' => now(),
            'next_due_at' => $next,
        ]);
    }

    /**
     * Whether the guard should treat a todo as belonging to the current
     * occurrence. Issue #2147: half the cadence period, capped at one day, so
     * the window is always strictly smaller than the period — a todo from
     * the previous occurrence can never block the next one, while a rerun (or
     * scheduler overlap) of this occurrence is still suppressed.
     */
    private function guardWindowSeconds(MaintenanceSchedule $schedule): int
    {
        $interval = max(1, (int) $schedule->recurrence_interval);

        $periodSeconds = match ($schedule->frequency) {
            'daily' => 86400 * $interval,
            'weekly' => 604800 * $interval,
            // Monthly (and the legacy default) is never shorter than 28 days;
            // the one-day cap makes the exact length moot.
            default => 2419200 * $interval,
        };

        return (int) min(86400, intdiv($periodSeconds, 2));
    }

    /**
     * Step a daily/weekly schedule from its previous due date, then catch up
     * through any missed periods so `next_due_at` lands on the first future
     * occurrence instead of staying due forever (issue #2147, mirroring
     * nextMonthlyDue()).
     */
    private function nextFixedIntervalDue(MaintenanceSchedule $schedule, int $interval): Carbon
    {
        $weekly = $schedule->frequency === 'weekly';

        $step = static function (Carbon $date) use ($interval, $weekly): Carbon {
            return $weekly
                ? $date->copy()->addWeeks($interval)
                : $date->copy()->addDays($interval);
        };

        $next = $step($schedule->next_due_at ?? now());

        $guard = 0;
        while ($next->lessThanOrEqualTo(now()) && $guard++ < 240) {
            $next = $step($next);
        }

        return $next;
    }

    /**
     * گام ماهانهٔ بدون سرریز، لنگرشده روی روزِ ساختِ زمان‌بندی (ایشو #1623).
     *
     * `MaintenanceSchedule` ستون `start_at` ندارد؛ تنها روزِ پایدارِ ساخت
     * `created_at->day` است (تصمیم مالک). مبنا سررسیدِ فعلی است نه `now()`،
     * تا اجرای دیرهنگام روزِ اجرا را روی سررسید بعدی تحمیل نکند. حلقهٔ
     * catch-up چند ماهِ ازدست‌رفته را جبران می‌کند تا `next_due_at` در گذشته
     * نماند و زمان‌بندی برای همیشه سررسید نماند.
     */
    private function nextMonthlyDue(MaintenanceSchedule $schedule, int $interval): Carbon
    {
        $anchorDay = $schedule->created_at === null ? now()->day : $schedule->created_at->day;

        $next = ($schedule->next_due_at ?? now())->copy()->addMonthsNoOverflow($interval);
        $next->setDate($next->year, $next->month, min($anchorDay, $next->daysInMonth));

        $guard = 0;
        while ($next->lessThanOrEqualTo(now()) && $guard++ < 120) {
            $next = $next->copy()->addMonthsNoOverflow($interval);
            $next->setDate($next->year, $next->month, min($anchorDay, $next->daysInMonth));
        }

        return $next;
    }
}
