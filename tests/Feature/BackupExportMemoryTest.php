<?php

use App\Models\User;
use App\Services\Backup\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Concerns\InteractsWithBackupFiles;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, InteractsWithTestSetup::class, InteractsWithBackupFiles::class);

beforeEach(function () {
    $this->seedLookupTables();
});

/**
 * The table with enough rows to show the difference between "load the table"
 * and "stream the table": at 20k rows the row-at-once read needs ~85 MB,
 * the chunked read ~2 MB.
 */
function seedActivityLogs(int $rows): void
{
    $userId = User::factory()->create()->id;
    $batch = 1000;

    for ($offset = 0; $offset < $rows; $offset += $batch) {
        $chunk = [];

        for ($index = 0; $index < $batch; $index++) {
            $number = $offset + $index;

            $chunk[] = [
                'user_id' => $userId,
                'type' => 'test',
                'description' => 'streaming fixture row '.$number,
            ];
        }

        DB::table('activity_logs')->insert($chunk);
    }
}

test('a table export streams its rows instead of loading the whole table', function () {
    $rows = 20_000;
    $chunkSize = 500;

    seedActivityLogs($rows);

    $selects = [];
    DB::listen(function ($query) use (&$selects): void {
        $selects[] = $query->sql;
    });

    // Delta-based: a bare peak would include PHPUnit's own peak usage.
    memory_reset_peak_usage();
    $base = memory_get_usage(true);

    $archive = app(BackupService::class)->exportTable('activity_logs');

    $peak = memory_get_peak_usage(true);

    expect($peak - $base)->toBeLessThan(48 * 1024 * 1024);

    // The memory bound alone is environment-sensitive, so the chunk count is
    // asserted structurally as well: the table is read in `limit 500` pages.
    $logSelects = array_values(array_filter(
        $selects,
        fn (string $sql): bool => str_starts_with(strtolower(ltrim($sql)), 'select')
            && str_contains($sql, 'from "activity_logs"')
    ));

    expect(count($logSelects))->toBeGreaterThanOrEqual((int) ceil($rows / $chunkSize));

    foreach ($logSelects as $sql) {
        expect(strtolower($sql))->toContain('limit '.$chunkSize);
    }

    expect($this->backupZipJson($archive->path, 'activity_logs.json'))->toHaveCount($rows);

    @unlink($archive->path);
});
