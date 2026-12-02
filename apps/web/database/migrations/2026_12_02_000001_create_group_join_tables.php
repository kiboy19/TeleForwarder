<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_join_batches', function (Blueprint $table): void {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->unsignedInteger('total_links');
            $table->unsignedInteger('total_accounts');
            $table->timestampsTz();
        });

        Schema::create('group_join_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('group_join_batch_id')
                ->constrained('group_join_batches')
                ->cascadeOnDelete();
            $table->uuid('telegram_account_id');
            $table->foreign('telegram_account_id')
                ->references('id')
                ->on('telegram_accounts')
                ->cascadeOnDelete();
            $table->text('raw_link');
            $table->text('normalized_link');
            $table->string('link_kind', 24);
            $table->string('status', 24)->default('pending');
            $table->bigInteger('resolved_chat_id')->nullable();
            $table->string('resolved_chat_title')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestampTz('locked_at')->nullable();
            $table->timestampTz('next_retry_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->unique(
                ['group_join_batch_id', 'telegram_account_id', 'normalized_link'],
                'gji_batch_acc_link_unique'
            );
            $table->index(
                ['telegram_account_id', 'status', 'next_retry_at', 'id'],
                'gji_worker_claim_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_join_items');
        Schema::dropIfExists('group_join_batches');
    }
};
