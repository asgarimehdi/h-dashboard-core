<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Person name columns (used in JOIN search)
        $personColumns = ['f_name', 'l_name'];
        foreach ($personColumns as $column) {
            DB::statement("CREATE INDEX IF NOT EXISTS idx_persons_{$column}_trgm ON persons USING gin ({$column} gin_trgm_ops)");
        }
    }

    public function down(): void
    {
        $personColumns = ['f_name', 'l_name'];
        foreach ($personColumns as $column) {
            DB::statement("DROP INDEX IF EXISTS idx_persons_{$column}_trgm");
        }
    }
};
