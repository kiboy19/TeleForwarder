<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\SavedGroup;
use App\Models\Tag;
use App\Models\TelegramAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SchemaConstraintsTest extends TestCase
{
    use RefreshDatabase;

    public function test_saved_groups_enforces_uniqueness_for_null_topic_and_64bit_ids(): void
    {
        $account = TelegramAccount::create([
            'label' => 'Akun Promo A',
            'auth_status' => 'ready',
            'session_key_encrypted' => 'base64-key-a',
        ]);

        $group = SavedGroup::create([
            'telegram_account_id' => $account->id,
            'chat_id' => -1001987654321,
            'topic_id' => null,
            'chat_title' => 'LPM Utama',
            'is_forum' => false,
            'is_active' => true,
        ]);

        $this->assertSame(-1001987654321, (int) $group->fresh()->chat_id);

        $this->expectException(QueryException::class);
        SavedGroup::create([
            'telegram_account_id' => $account->id,
            'chat_id' => -1001987654321,
            'topic_id' => null,
            'chat_title' => 'LPM Utama Duplikat',
            'is_forum' => false,
            'is_active' => true,
        ]);
    }

    public function test_tags_are_case_insensitive_unique_per_account_only(): void
    {
        $accA = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k1']);
        $accB = TelegramAccount::create(['label' => 'B', 'auth_status' => 'ready', 'session_key_encrypted' => 'k2']);

        Tag::create(['telegram_account_id' => $accA->id, 'name' => 'LPM Pagi']);
        $tagB = Tag::create(['telegram_account_id' => $accB->id, 'name' => 'lpm pagi']);
        $this->assertNotNull($tagB->id);

        $this->expectException(QueryException::class);
        Tag::create(['telegram_account_id' => $accA->id, 'name' => 'lpm pagi']);
    }

    public function test_dispatch_targets_enforces_unique_chat_topic_and_dispatch_idempotency(): void
    {
        $account = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k1']);
        $key = (string) Str::uuid();

        $dispatch = Dispatch::create([
            'idempotency_key' => $key,
            'telegram_account_id' => $account->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 900719925474099,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);

        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'topic_id' => null,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'pending',
        ]);

        $this->expectException(QueryException::class);
        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'topic_id' => null,
            'target_name_snapshot' => 'LPM 1 Duplikat',
            'status' => 'pending',
        ]);
    }
}
