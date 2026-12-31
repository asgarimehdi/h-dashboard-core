<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Issue #871 — todo and unit search run `LIKE '%term%'` (leading wildcard) on
 * `todos.title` and `units.name`.
 *
 * No pg_trgm GIN index was ever built on those columns, so every keystroke
 * (these inputs are `wire:model.live`) fell back to a sequential scan whose
 * cost grows with the table.
 *
 * The governing assertion is the **query plan**, not the response: Postgres
 * returns the same rows with or without the index, so a test that only proves
 * the search answers something proves nothing. `EXPLAIN` is the only thing
 * that can catch a dropped index.
 *
 * The folded Persian search columns (`persons.f_name_folded` etc., #1482) are
 * stored generated columns with their own trigram indexes; the OR over the
 * folded name columns must stay fully indexable (BitmapOr).
 */
class TodosTrgmIndexTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Force the planner past a sequential scan: on a small table Postgres
     * prefers a seq scan no matter what indexes exist, so
     * `enable_seqscan = off` is what makes the presence of the trigram
     * indexes observable in a test.
     *
     * @return array<int, string> the plan lines
     */
    private function planFor(string $sql, array $bindings = []): array
    {
        DB::statement('SET LOCAL enable_seqscan = off');

        return array_map(
            'strval',
            array_column(
                DB::select('EXPLAIN '.$sql, $bindings),
                'QUERY PLAN'
            )
        );
    }

    /**
     * @return array<int, string>
     */
    private function indexesOn(string $table): array
    {
        return array_column(
            DB::select(
                'SELECT indexname FROM pg_indexes
                 WHERE schemaname = current_schema() AND tablename = ?',
                [$table]
            ),
            'indexname'
        );
    }

    public static function trgmColumnProvider(): array
    {
        return [
            'todos.title' => ['todos', 'title', 'todos_title_trgm_idx'],
            'units.name' => ['units', 'name', 'units_name_trgm_idx'],
        ];
    }

    #[DataProvider('trgmColumnProvider')]
    public function test_leading_wildcard_search_uses_a_trigram_index(string $table, string $column, string $index): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('pg_trgm GIN indexes are PostgreSQL-only.');
        }

        $plan = implode("\n", $this->planFor(
            "SELECT id FROM {$table} WHERE {$column} LIKE ?",
            ['%'.'حرفه'.'%']
        ));

        $this->assertStringContainsString(
            'Bitmap Index Scan',
            $plan,
            "a leading-wildcard LIKE on {$table}.{$column} must not fall back to a sequential scan\n{$plan}",
        );
        $this->assertStringContainsString($index, $plan, "the plan should use {$index}");
    }

    #[DataProvider('trgmColumnProvider')]
    public function test_the_index_is_a_gin_trigram_index_on_that_column(string $table, string $column, string $index): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('pg_trgm GIN indexes are PostgreSQL-only.');
        }

        $this->assertContains($index, $this->indexesOn($table), "{$index} exists on {$table}");

        $definition = DB::selectOne(
            'SELECT indexdef FROM pg_indexes
             WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?',
            [$table, $index]
        );

        $this->assertNotNull($definition);
        $this->assertStringContainsString('USING gin', $definition->indexdef);
        $this->assertStringContainsString("({$column} gin_trgm_ops)", $definition->indexdef);
    }

    public static function foldedIndexProvider(): array
    {
        return [
            'persons.f_name_folded' => ['persons', 'f_name_folded', 'persons_f_name_folded_trgm'],
            'persons.l_name_folded' => ['persons', 'l_name_folded', 'persons_l_name_folded_trgm'],
            'units.name_folded' => ['units', 'name_folded', 'units_name_folded_trgm'],
        ];
    }

    #[DataProvider('foldedIndexProvider')]
    public function test_the_folded_column_index_is_a_gin_trigram_index(string $table, string $column, string $index): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('pg_trgm GIN indexes are PostgreSQL-only.');
        }

        $this->assertContains($index, $this->indexesOn($table), "{$index} exists on {$table}");

        $definition = DB::selectOne(
            'SELECT indexdef FROM pg_indexes
             WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?',
            [$table, $index]
        );

        $this->assertNotNull($definition);
        $this->assertStringContainsString('USING gin', $definition->indexdef);
        $this->assertStringContainsString("({$column} gin_trgm_ops)", $definition->indexdef);
    }

    /**
     * Person search ORs the folded first/last name columns inside a single
     * predicate. PostgreSQL only builds a BitmapOr when every branch is
     * indexable, so this plan proves both folded indexes earn their write
     * cost — drop one and the whole OR falls back to a sequential scan.
     */
    public function test_the_folded_name_or_query_uses_both_folded_indexes(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('pg_trgm GIN indexes are PostgreSQL-only.');
        }

        $plan = implode("\n", $this->planFor(
            'SELECT id FROM persons WHERE f_name_folded LIKE ? OR l_name_folded LIKE ?',
            ['%شبکه%', '%شبکه%']
        ));

        $this->assertStringContainsString('BitmapOr', $plan, "the two-branch folded-name OR must be indexable as a whole\n{$plan}");
        $this->assertStringContainsString('persons_f_name_folded_trgm', $plan);
        $this->assertStringContainsString('persons_l_name_folded_trgm', $plan);
    }

    public function test_migrating_back_removes_the_todos_index(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('pg_trgm GIN indexes are PostgreSQL-only.');
        }

        $this->artisan('migrate:rollback', [
            '--path' => 'database/migrations/2026_10_08_000001_add_trgm_indexes_to_todos_search.php',
        ])->assertSuccessful();

        $this->assertNotContains('todos_title_trgm_idx', $this->indexesOn('todos'));

        $this->artisan('migrate')->assertSuccessful();

        $this->assertContains('todos_title_trgm_idx', $this->indexesOn('todos'));
    }

    /**
     * The folded-columns migration's round trip: `down()` drops the folded
     * indexes/columns and leaves the bare-column family untouched, and a
     * fresh `migrate` recreates them. `migrate:rollback --path` names the
     * file explicitly so this never rolls back an unrelated later migration.
     */
    public function test_migrating_back_removes_only_the_folded_indexes(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('pg_trgm GIN indexes are PostgreSQL-only.');
        }

        $folded = [
            'persons_f_name_folded_trgm',
            'persons_l_name_folded_trgm',
            'units_name_folded_trgm',
        ];

        $this->artisan('migrate:rollback', [
            '--path' => 'database/migrations/2026_11_14_000001_add_folded_columns_for_persian_search.php',
        ])->assertSuccessful();

        foreach ($folded as $index) {
            $table = str_starts_with($index, 'persons_') ? 'persons' : 'units';
            $this->assertNotContains($index, $this->indexesOn($table));
        }

        $this->assertContains('persons_fullname_trgm_idx', $this->indexesOn('persons'));
        $this->assertContains('units_name_trgm_idx', $this->indexesOn('units'));

        $this->artisan('migrate')->assertSuccessful();

        foreach ($folded as $index) {
            $table = str_starts_with($index, 'persons_') ? 'persons' : 'units';
            $this->assertContains($index, $this->indexesOn($table));
        }
    }
}
