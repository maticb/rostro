<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE INDEX pending_events_unsent ON pending_events (source_partition, source_offset)
            WHERE source_offset IS NOT NULL AND rejection_reason IS NOT NULL AND dead_lettered_at IS NULL
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX pending_events_unsent');
    }
};
