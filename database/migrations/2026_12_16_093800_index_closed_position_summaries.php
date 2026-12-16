<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE INDEX positions_summary ON positions (account_id, closed_at)
            INCLUDE (symbol, volume, profit)
            WHERE closed_at IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX positions_summary');
    }
};
