<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('label', 120);
            $table->string('phone_number_masked', 32)->nullable();
            $table->bigInteger('telegram_user_id')->nullable();
            $table->string('username', 120)->nullable();
            $table->bigInteger('store_bot_chat_id')->nullable();
            $table->string('store_bot_username', 120)->nullable();
            $table->string('auth_status', 32)->default('disconnected')->index();
            $table->text('session_key_encrypted');
            $table->timestampTz('cooldown_until')->nullable();
            $table->boolean('is_queue_paused')->default(false);
            $table->string('pause_reason', 64)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->text('last_error_message')->nullable();
            $table->timestampTz('last_connected_at')->nullable();
            $table->timestampTz('archived_at')->nullable()->index();
            $table->timestampsTz();
        });

        DB::statement(
            'CREATE UNIQUE INDEX uq_telegram_accounts_user_id_active ON telegram_accounts (telegram_user_id) WHERE telegram_user_id IS NOT NULL AND archived_at IS NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_accounts');
    }
};
