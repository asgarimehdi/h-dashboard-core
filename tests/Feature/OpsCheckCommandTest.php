<?php

use App\Models\BackupRun;
use App\Models\SchedulerHeartbeat;
use App\Services\Monitoring\MonitoringChecker;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #2333 — config/monitoring.php thresholds must be evaluated by an
 * in-repo scheduled command, alerts must reach the existing log
 * channel, and every run must leave scheduler-heartbeat evidence behind.
 */
uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class);

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seedLookupTables();

    // Baseline: every check off so a test only exercises what it enables.
    config()->set('monitoring.failed_jobs.enabled', false);
    config()->set('monitoring.disk.enabled', false);
    config()->set('monitoring.certificate.enabled', false);
    config()->set('monitoring.backup.enabled', false);
    config()->set('monitoring.scheduler.enabled', false);
});

function seedFailedJob(DateTimeInterface $failedAt): void
{
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'sync',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'RuntimeException: seeded',
        'failed_at' => $failedAt,
    ]);
}

test('a healthy run exits 0 and writes the scheduler heartbeat row', function () {
    Log::spy();

    $this->artisan('ops:check')->assertExitCode(0);

    $heartbeat = SchedulerHeartbeat::query()->where('task', 'ops:check')->first();

    expect($heartbeat)->not->toBeNull()
        ->and($heartbeat->last_run_at)->not->toBeNull()
        ->and($heartbeat->last_status)->toBe('ok')
        ->and($heartbeat->alerts_count)->toBe(0);
});

test('failed jobs inside the configured window emit a critical log alert', function () {
    config()->set('monitoring.failed_jobs.enabled', true);
    config()->set('monitoring.failed_jobs.threshold', 2);
    config()->set('monitoring.failed_jobs.window_minutes', 15);

    seedFailedJob(now()->subMinutes(5));
    seedFailedJob(now()->subMinutes(10));
    seedFailedJob(now()->subMinutes(40));

    Log::spy();

    $exitCode = Artisan::call('ops:check');

    expect($exitCode)->toBe(1);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => ($context['check'] ?? null) === 'failed_jobs'
            && ($context['severity'] ?? null) === 'critical')
        ->atLeast()->once();

    $heartbeat = SchedulerHeartbeat::query()->where('task', 'ops:check')->first();

    expect($heartbeat->last_status)->toBe('alert')
        ->and($heartbeat->alerts_count)->toBe(1);
});

test('a stale successful backup triggers a backup alert', function () {
    config()->set('monitoring.backup.enabled', true);
    config()->set('monitoring.backup.max_age_hours', 26);

    $run = BackupRun::create([
        'status' => BackupRun::STATUS_SUCCESS,
        'archive' => 'backup-full-old.zip',
    ]);
    $run->forceFill(['created_at' => now()->subHours(48)])->saveQuietly();

    Log::spy();

    $exitCode = Artisan::call('ops:check');

    expect($exitCode)->toBe(1);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'backup')
            && ($context['check'] ?? null) === 'backup'
            && ($context['severity'] ?? null) === 'critical')
        ->atLeast()->once();

});

test('a recent successful backup keeps the backup check quiet', function () {
    config()->set('monitoring.backup.enabled', true);
    config()->set('monitoring.backup.max_age_hours', 26);

    BackupRun::create([
        'status' => BackupRun::STATUS_SUCCESS,
        'archive' => 'backup-full-recent.zip',
    ]);

    Log::spy();

    $this->artisan('ops:check')->assertExitCode(0);

    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
});

test('no successful backup recorded triggers a backup alert', function () {
    config()->set('monitoring.backup.enabled', true);

    Log::spy();

    $exitCode = Artisan::call('ops:check');

    expect($exitCode)->toBe(1);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => ($context['check'] ?? null) === 'backup'
            && ($context['severity'] ?? null) === 'critical')
        ->atLeast()->once();
});

test('disk warning uses the configured warn threshold without failing the command', function () {
    config()->set('monitoring.disk.enabled', true);
    config()->set('monitoring.disk.warn_percent', 85);
    config()->set('monitoring.disk.critical_percent', 95);

    app()->instance(MonitoringChecker::class, new class extends MonitoringChecker
    {
        protected function diskUsagePercent(string $path): ?int
        {
            return 88;
        }
    });

    Log::spy();

    $exitCode = Artisan::call('ops:check');

    expect($exitCode)->toBe(0);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => ($context['check'] ?? null) === 'disk'
            && ($context['severity'] ?? null) === 'warning')
        ->atLeast()->once();

});

test('disk usage at the critical threshold exits 1', function () {
    config()->set('monitoring.disk.enabled', true);
    config()->set('monitoring.disk.warn_percent', 85);
    config()->set('monitoring.disk.critical_percent', 95);

    app()->instance(MonitoringChecker::class, new class extends MonitoringChecker
    {
        protected function diskUsagePercent(string $path): ?int
        {
            return 96;
        }
    });

    Log::spy();

    expect(Artisan::call('ops:check'))->toBe(1);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => ($context['check'] ?? null) === 'disk'
            && ($context['severity'] ?? null) === 'critical')
        ->atLeast()->once();
});

test('certificate expiry uses warn and critical thresholds', function () {
    config()->set('monitoring.certificate.enabled', true);
    config()->set('monitoring.certificate.host', 'example.test');
    config()->set('monitoring.certificate.warn_days', 21);
    config()->set('monitoring.certificate.critical_days', 7);

    app()->instance(MonitoringChecker::class, new class extends MonitoringChecker
    {
        protected function certificateDaysRemaining(string $host, int $port): ?int
        {
            return 5;
        }
    });

    Log::spy();

    expect(Artisan::call('ops:check'))->toBe(1);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => ($context['check'] ?? null) === 'certificate'
            && ($context['severity'] ?? null) === 'critical')
        ->atLeast()->once();
});

test('a stale scheduler heartbeat triggers an alert and is refreshed', function () {
    config()->set('monitoring.scheduler.enabled', true);
    config()->set('monitoring.scheduler.stale_minutes', 15);

    $old = now()->subMinutes(30);

    SchedulerHeartbeat::create([
        'task' => 'ops:check',
        'last_run_at' => $old,
        'last_status' => 'ok',
        'alerts_count' => 0,
    ]);

    Log::spy();

    $exitCode = Artisan::call('ops:check');

    expect($exitCode)->toBe(1);

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => ($context['check'] ?? null) === 'scheduler_heartbeat')
        ->atLeast()->once();

    $heartbeat = SchedulerHeartbeat::query()->where('task', 'ops:check')->first();

    expect($heartbeat->last_run_at->greaterThan($old))->toBeTrue()
        ->and($heartbeat->last_status)->toBe('alert')
        ->and($heartbeat->alerts_count)->toBe(1);
});
