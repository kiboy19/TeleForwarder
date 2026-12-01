<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('telegram_account_id')
                ->constrained('telegram_accounts')
                ->cascadeOnDelete();
            $table->bigInteger('chat_id');
            $table->bigInteger('topic_id')->nullable();
            $table->string('chat_title', 255);
            $table->string('topic_title', 255)->nullable();
            $table->boolean('is_forum')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('posting_rules_note')->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            $table->timestampsTz();

            $table->index(['telegram_account_id', 'is_active']);
        });

        DB::statement(
            'CREATE UNIQUE INDEX uq_saved_groups_account_chat_topic ON saved_groups (telegram_account_id, chat_id, COALESCE(topic_id, 0))'
        );

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('telegram_account_id')
                ->constrained('telegram_accounts')
                ->cascadeOnDelete();
            $table->string('name', 80);
            $table->timestampsTz();
        });

        DB::statement(
            'CREATE UNIQUE INDEX uq_tags_account_name ON tags (telegram_account_id, LOWER(name))'
        );

        Schema::create('saved_group_tag', function (Blueprint $table) {
            $table->foreignId('saved_group_id')
                ->constrained('saved_groups')
                ->cascadeOnDelete();
            $table->foreignId('tag_id')
                ->constrained('tags')
                ->cascadeOnDelete();

            $table->primary(['saved_group_id', 'tag_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_group_tag');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('saved_groups');
    }
};
