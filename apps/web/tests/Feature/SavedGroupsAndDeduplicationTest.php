<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\SavedGroup;
use App\Models\Tag;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\TargetDeduplicator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SavedGroupsAndDeduplicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_groups_and_tags_are_isolated_per_account_and_duplicate_save_is_handled_cleanly(): void
    {
        $owner = User::factory()->create();
        $accA = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'kA']);
        $accB = TelegramAccount::create(['label' => 'B', 'auth_status' => 'ready', 'session_key_encrypted' => 'kB']);

        // Save forum group with topic + non-forum group without topic on Account A
        $this->actingAs($owner)->post("/accounts/{$accA->id}/groups", [
            'chat_id' => -1001987654321,
            'topic_id' => 4294967296,
            'chat_title' => 'LPM Forum',
            'topic_title' => 'Lapak Promo',
            'is_forum' => true,
            'posting_rules_note' => 'Maks 1x/jam',
        ])->assertRedirect();

        $this->actingAs($owner)->post("/accounts/{$accA->id}/groups", [
            'chat_id' => -1001111111111,
            'topic_id' => null,
            'chat_title' => 'LPM Biasa',
            'is_forum' => false,
        ])->assertRedirect();

        // Duplicate non-forum group save on Account A must NOT 500 or create a duplicate row
        $this->actingAs($owner)->post("/accounts/{$accA->id}/groups", [
            'chat_id' => -1001111111111,
            'topic_id' => null,
            'chat_title' => 'LPM Biasa',
            'is_forum' => false,
        ])->assertSessionHasErrors('chat_id');

        $this->assertSame(2, SavedGroup::where('telegram_account_id', $accA->id)->count());

        // Cross-account IDOR: attempting to toggle Account A's group via Account B URL -> 404
        $groupA = SavedGroup::where('telegram_account_id', $accA->id)->firstOrFail();
        $this->actingAs($owner)
            ->post("/accounts/{$accB->id}/groups/{$groupA->id}/toggle")
            ->assertNotFound();

        // Cross-account tag creation & IDOR delete check
        $this->actingAs($owner)->post("/accounts/{$accA->id}/tags", ['name' => 'LPM Pagi'])->assertRedirect();
        $tagA = Tag::where('telegram_account_id', $accA->id)->firstOrFail();
        $this->actingAs($owner)->delete("/accounts/{$accB->id}/tags/{$tagA->id}")->assertNotFound();
    }

    public function test_deduplicator_counts_overlapping_tags_once_and_excludes_inactive_or_other_account(): void
    {
        $accA = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'kA']);
        $accB = TelegramAccount::create(['label' => 'B', 'auth_status' => 'ready', 'session_key_encrypted' => 'kB']);

        $g1 = SavedGroup::create([
            'telegram_account_id' => $accA->id,
            'chat_id' => -1001987654321,
            'topic_id' => 4294967296,
            'chat_title' => 'LPM Forum',
            'topic_title' => 'Lapak',
            'is_forum' => true,
            'is_active' => true,
        ]);
        $g2 = SavedGroup::create([
            'telegram_account_id' => $accA->id,
            'chat_id' => -1001111111111,
            'topic_id' => null,
            'chat_title' => 'LPM Biasa',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $gInactive = SavedGroup::create([
            'telegram_account_id' => $accA->id,
            'chat_id' => -1003333333333,
            'topic_id' => null,
            'chat_title' => 'LPM Nonaktif',
            'is_forum' => false,
            'is_active' => false,
        ]);
        $gOther = SavedGroup::create([
            'telegram_account_id' => $accB->id,
            'chat_id' => -1004444444444,
            'topic_id' => null,
            'chat_title' => 'LPM Akun B',
            'is_forum' => false,
            'is_active' => true,
        ]);

        $tagPagi = Tag::create(['telegram_account_id' => $accA->id, 'name' => 'LPM Pagi']);
        $tagUtama = Tag::create(['telegram_account_id' => $accA->id, 'name' => 'LPM Utama']);
        // g1 belongs to BOTH overlapping tags; gInactive belongs to tagPagi
        $g1->tags()->attach([$tagPagi->id, $tagUtama->id]);
        $g2->tags()->attach([$tagUtama->id]);
        $gInactive->tags()->attach([$tagPagi->id]);

        $resolved = app(TargetDeduplicator::class)->resolve(
            $accA,
            savedGroupIds: [$g1->id, $gOther->id, $gInactive->id],
            tagIds: [$tagPagi->id, $tagUtama->id],
        );

        $this->assertCount(2, $resolved);
        $this->assertEqualsCanonicalizing([$g1->id, $g2->id], $resolved->pluck('id')->all());
    }

    public function test_telegram_chats_hides_saved_non_forum_groups_and_telegram_topics_hides_saved_topics(): void
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);

        $owner = User::factory()->create();
        $accA = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'kA']);
        $accB = TelegramAccount::create(['label' => 'B', 'auth_status' => 'ready', 'session_key_encrypted' => 'kB']);

        // Saved on Account A: one non-forum group and one topic of a forum group
        SavedGroup::create([
            'telegram_account_id' => $accA->id,
            'chat_id' => -1001111111111,
            'topic_id' => null,
            'chat_title' => 'LPM Sudah Ada',
            'is_forum' => false,
            'is_active' => true,
        ]);
        SavedGroup::create([
            'telegram_account_id' => $accA->id,
            'chat_id' => -1001987654321,
            'topic_id' => 4294967296,
            'chat_title' => 'LPM Forum',
            'topic_title' => 'Lapak Promo',
            'is_forum' => true,
            'is_active' => true,
        ]);
        // Saved ONLY on Account B (must still appear for Account A!)
        SavedGroup::create([
            'telegram_account_id' => $accB->id,
            'chat_id' => -1002222222222,
            'topic_id' => null,
            'chat_title' => 'LPM Belum Di A',
            'is_forum' => false,
            'is_active' => true,
        ]);

        Http::fake([
            '*/chats?*' => Http::response([
                'chats' => [
                    ['chat_id' => -1001111111111, 'title' => 'LPM Sudah Ada', 'is_forum' => false],
                    ['chat_id' => -1002222222222, 'title' => 'LPM Belum Di A', 'is_forum' => false],
                    ['chat_id' => -1001987654321, 'title' => 'LPM Forum', 'is_forum' => true],
                ],
            ], 200),
            '*/topics?*' => Http::response([
                'topics' => [
                    ['topic_id' => 4294967296, 'title' => 'Lapak Promo', 'is_closed' => false],
                    ['topic_id' => 8589934592, 'title' => 'Jual Beli Baru', 'is_closed' => false],
                ],
            ], 200),
        ]);

        $chatsRes = $this->actingAs($owner)
            ->getJson("/accounts/{$accA->id}/groups/telegram-chats")
            ->assertOk();

        $returnedChatIds = collect($chatsRes->json('chats'))->pluck('chat_id')->all();
        $this->assertNotContains(-1001111111111, $returnedChatIds);
        $this->assertContains(-1002222222222, $returnedChatIds);
        $this->assertContains(-1001987654321, $returnedChatIds);

        $topicsRes = $this->actingAs($owner)
            ->getJson("/accounts/{$accA->id}/groups/telegram-chats/-1001987654321/topics")
            ->assertOk();

        $returnedTopicIds = collect($topicsRes->json('topics'))->pluck('topic_id')->all();
        $this->assertNotContains(4294967296, $returnedTopicIds);
        $this->assertContains(8589934592, $returnedTopicIds);
    }

    public function test_owner_can_delete_saved_group_preserving_history_and_enforcing_account_isolation(): void
    {
        $owner = User::factory()->create();
        $accA = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'kA']);
        $accB = TelegramAccount::create(['label' => 'B', 'auth_status' => 'ready', 'session_key_encrypted' => 'kB']);

        $groupA = SavedGroup::create([
            'telegram_account_id' => $accA->id,
            'chat_id' => -1001888999000,
            'topic_id' => null,
            'chat_title' => 'LPM Lama Mau Dihapus',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $tagA = Tag::create(['telegram_account_id' => $accA->id, 'name' => 'LPM Lama']);
        $groupA->tags()->attach($tagA->id);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $accA->id,
            'source_chat_id' => 777000123,
            'source_message_id' => 10,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo History Safe',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->addHours(2),
            'confirmed_at' => now()->utc(),
        ]);
        $target = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'saved_group_id' => $groupA->id,
            'chat_id' => $groupA->chat_id,
            'target_name_snapshot' => $groupA->chat_title,
            'status' => 'scheduled',
            'scheduled_message_id' => 55501,
        ]);

        // Cross-account IDOR delete attempt via Account B URL -> 404
        $this->actingAs($owner)
            ->delete("/accounts/{$accB->id}/groups/{$groupA->id}")
            ->assertNotFound();
        $this->assertDatabaseHas('saved_groups', ['id' => $groupA->id]);

        // Legitimate delete via Account A -> removed from saved_groups, history target stays intact with saved_group_id = null
        $this->actingAs($owner)
            ->delete("/accounts/{$accA->id}/groups/{$groupA->id}")
            ->assertRedirect("/accounts/{$accA->id}/groups");

        $this->assertDatabaseMissing('saved_groups', ['id' => $groupA->id]);
        $this->assertDatabaseMissing('saved_group_tag', ['saved_group_id' => $groupA->id]);
        $target->refresh();
        $this->assertNull($target->saved_group_id);
        $this->assertSame('LPM Lama Mau Dihapus', $target->target_name_snapshot);
        $this->assertSame('scheduled', $target->status);

        // Active schedule still renders cleanly on /schedules with "Grup Dihapus" badge
        $this->actingAs($owner)
            ->get('/schedules')
            ->assertOk()
            ->assertSee('LPM Lama Mau Dihapus')
            ->assertSee('Grup Dihapus');
    }
}
