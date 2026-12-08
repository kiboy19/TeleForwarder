<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('saved_groups', function (Blueprint $table): void {
            $table->boolean('can_send_photos')->nullable()->after('is_forum');
            $table->timestamp('media_checked_at')->nullable()->after('can_send_photos');
        });
    }

    public function down(): void
    {
        Schema::table('saved_groups', function (Blueprint $table): void {
            $table->dropColumn(['can_send_photos', 'media_checked_at']);
        });
    }
};
