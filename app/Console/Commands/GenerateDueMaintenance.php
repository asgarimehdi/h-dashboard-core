<?php

namespace App\Console\Commands;

use App\Models\MaintenanceSchedule;
use Illuminate\Console\Command;

/**
 * Stage 6 (core cleanup): the task/calendar module — this command's only
 * output — was removed, and periodic maintenance itself is removed in the
 * next stage. Until then the command stays registered (the scheduler entry
 * in bootstrap/app.php still points at it) but generates nothing: it only
 * reports how many schedules are due, so the nightly run stays observable
 * and exits cleanly instead of referencing the deleted task model.
 */
class GenerateDueMaintenance extends Command
{
    protected $signature = 'maintenance:generate-due {--dry-run : فقط نمایش موارد سررسید شده}';

    protected $description = 'Report due preventive maintenance schedules (generation removed with the task module)';

    public function handle(): int
    {
        $totalDue = MaintenanceSchedule::query()
            ->where(function ($q) {
                $q->whereNull('next_due_at')
                    ->orWhere('next_due_at', '<=', now());
            })
            ->count();

        $this->info('Checking due maintenance schedules...');
        $this->line("  Found {$totalDue} maintenance schedule(s) due.");
        $this->info('Maintenance check complete.');

        return 0;
    }
}
