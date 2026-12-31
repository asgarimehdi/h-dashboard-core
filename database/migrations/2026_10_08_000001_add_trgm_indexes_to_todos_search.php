<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Todo search runs LIKE '%term%' (leading wildcard) against todos.title,
     * which no B-tree index can serve. pg_trgm GIN indexes already exist for
     * persons and units — this migration closes the same gap for todos.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        // Searched with leading-wildcard LIKE in search/index.
        DB::statement(
            'CREATE INDEX IF NOT EXISTS todos_title_trgm_idx ON todos USING GIN (title gin_trgm_ops)'
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS todos_title_trgm_idx');
    }
};
