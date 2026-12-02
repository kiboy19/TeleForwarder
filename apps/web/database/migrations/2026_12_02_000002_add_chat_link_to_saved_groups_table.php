<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('saved_groups', function (Blueprint $table): void {
            $table->string('chat_link', 255)->nullable()->after('topic_title');
        });
    }

    public function down(): void
    {
        Schema::table('saved_groups', function (Blueprint $table): void {
            $table->dropColumn('chat_link');
        });
    }
};
