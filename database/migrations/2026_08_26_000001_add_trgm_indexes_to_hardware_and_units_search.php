<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Unit search runs LIKE '%term%' (leading-wildcard) against units.name,
     * which cannot use a B-tree index, forcing a sequential scan that grows
     * with the table. A pg_trgm GIN index keeps that search fast.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        // units.name searched with leading-wildcard LIKE in OrgChart::search.
        DB::statement(
            'CREATE INDEX IF NOT EXISTS units_name_trgm_idx ON units USING GIN (name gin_trgm_ops)'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS units_name_trgm_idx');
    }
};
