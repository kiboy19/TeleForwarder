<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispatches', function (Blueprint $table) {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->foreignUuid('telegram_account_id')
                ->constrained('telegram_accounts')
                ->restrictOnDelete();
            $table->foreignId('parent_dispatch_id')
                ->nullable()
                ->constrained('dispatches')
                ->nullOnDelete();
            $table->bigInteger('source_chat_id');
            $table->bigInteger('source_message_id');
            $table->timestampTz('source_message_date');
            $table->text('source_caption_excerpt')->nullable();
            $table->string('source_preview_path', 255)->nullable();
            $table->timestampTz('source_preview_expires_at')->nullable();
            $table->string('mode', 20);
            $table->timestampTz('scheduled_for_utc')->nullable();
            $table->timestampTz('confirmed_at');
            $table->timestampsTz();

            $table->index(['telegram_account_id', 'confirmed_at']);
        });

        Schema::create('dispatch_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispatch_id')
                ->constrained('dispatches')
                ->cascadeOnDelete();
            $table->foreignId('saved_group_id')
                ->nullable()
                ->constrained('saved_groups')
                ->nullOnDelete();
            $table->bigInteger('chat_id');
            $table->bigInteger('topic_id')->nullable();
            $table->string('target_name_snapshot', 255);
            $table->string('topic_name_snapshot', 255)->nullable();
            $table->string('status', 24)->default('pending');
            $table->bigInteger('temp_telegram_message_id')->nullable();
            $table->bigInteger('scheduled_message_id')->nullable();
            $table->bigInteger('sent_message_id')->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestampTz('locked_at')->nullable();
            $table->timestampTz('next_retry_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestampTz('last_reconciled_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->index(['status', 'next_retry_at']);
            $table->index(['status', 'dispatch_id']);
            $table->index(['chat_id', 'scheduled_message_id']);
            $table->index(['chat_id', 'temp_telegram_message_id']);
        });

        DB::statement(
            'CREATE UNIQUE INDEX uq_dispatch_targets_dispatch_chat_topic ON dispatch_targets (dispatch_id, chat_id, COALESCE(topic_id, 0))'
        );

        Schema::create('dispatch_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispatch_target_id')
                ->constrained('dispatch_targets')
                ->cascadeOnDelete();
            $table->string('event_type', 48);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->string('external_ref', 120)->nullable();
            if (DB::getDriverName() === 'pgsql') {
                $table->jsonb('payload_sanitized')->nullable();
            } else {
                $table->json('payload_sanitized')->nullable();
            }
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['dispatch_target_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispatch_events');
        Schema::dropIfExists('dispatch_targets');
        Schema::dropIfExists('dispatches');
    }
};
