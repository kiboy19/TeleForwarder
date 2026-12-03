<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispatch_targets', function (Blueprint $table) {
            $table->timestampTz('scheduled_for_utc')->nullable()->after('status');
            $table->index(['status', 'scheduled_for_utc'], 'idx_dispatch_targets_status_scheduled_for');
        });
    }

    public function down(): void
    {
        Schema::table('dispatch_targets', function (Blueprint $table) {
            $table->dropIndex('idx_dispatch_targets_status_scheduled_for');
            $table->dropColumn('scheduled_for_utc');
        });
    }
};
