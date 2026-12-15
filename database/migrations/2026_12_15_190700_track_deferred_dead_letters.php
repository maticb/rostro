<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pending_events', function (Blueprint $table) {
            $table->integer('source_partition')->nullable();
            $table->bigInteger('source_offset')->nullable();
            $table->timestampTz('dead_lettered_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pending_events', function (Blueprint $table) {
            $table->dropColumn(['source_partition', 'source_offset', 'dead_lettered_at']);
        });
    }
};
