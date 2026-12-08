<?php

namespace Tests\Feature;

use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\SavedGroup;
use App\Models\Tag;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SavedGroupBulkAndMediaSupportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);
    }

    public function test_bulk_save_stores_multiple_groups_with_media_flag_tags_links_and_skips_duplicates(): void
    {
        $acc = TelegramAccount::create([
            'label' => 'BOT 1',
            'auth_status' => 'ready',
            'telegram_user_id' => 91001,
            'session_key_encrypted' => 'k1',
        ]);
        $otherAcc = TelegramAccount::create([
            'label' => 'BOT 2',
            'auth_status' => 'ready',
            'telegram_user_id' => 91002,
            'session_key_encrypted' => 'k2',
        ]);

        $ownedTag = Tag::create(['telegram_account_id' => $acc->id, 'name' => 'LPM Promo']);
        $foreignTag = Tag::create(['telegram_account_id' => $otherAcc->id, 'name' => 'Tag Orang Lain']);

        // Pre-existing saved group that must be skipped cleanly
        SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1001000000001,
            'chat_title' => 'LPM Sudah Ada',
            'is_forum' => false,
            'is_active' => true,
        ]);

        // Seed a join link fallback for chat -1001000000003
        $batch = GroupJoinBatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'total_links' => 1,
            'total_accounts' => 1,
        ]);
        GroupJoinItem::create([
            'group_join_batch_id' => $batch->id,
            'telegram_account_id' => $acc->id,
            'raw_link' => 'https://t.me/+PrivatBulk',
            'normalized_link' => 'https://t.me/+PrivatBulk',
            'link_kind' => 'invite_link',
            'status' => 'joined',
            'resolved_chat_id' => -1001000000003,
            'resolved_chat_title' => 'LPM Privat Bulk',
        ]);

        $payload = [
            [
                'chat_id' => -1001000000001,
                'chat_title' => 'LPM Sudah Ada',
                'is_forum' => false,
                'can_send_photos' => true,
            ],
            [
                'chat_id' => -1001000000002,
                'chat_title' => 'LPM Support Foto',
                'chat_link' => 'https://t.me/lpm_support_foto',
                'is_forum' => false,
                'can_send_photos' => true,
            ],
            [
                'chat_id' => -1001000000003,
                'chat_title' => 'LPM Text Only',
                'is_forum' => false,
                'can_send_photos' => false,
            ],
            // Duplicate within the same submission must also be skipped cleanly
            [
                'chat_id' => -1001000000002,
                'chat_title' => 'LPM Support Foto',
                'is_forum' => false,
                'can_send_photos' => true,
            ],
        ];

        $this->actingAs($this->owner)
            ->post("/accounts/{$acc->id}/groups/bulk", [
                'groups_json' => json_encode($payload, JSON_THROW_ON_ERROR),
                'posting_rules_note' => 'Batch LPM harian',
                'tag_ids' => [$ownedTag->id, $foreignTag->id],
            ])
            ->assertRedirect("/accounts/{$acc->id}/groups")
            ->assertSessionHas('status');

        $this->assertSame(3, SavedGroup::where('telegram_account_id', $acc->id)->count());

        $g2 = SavedGroup::where('telegram_account_id', $acc->id)
            ->where('chat_id', -1001000000002)
            ->firstOrFail();
        $g3 = SavedGroup::where('telegram_account_id', $acc->id)
            ->where('chat_id', -1001000000003)
            ->firstOrFail();

        $this->assertTrue($g2->can_send_photos);
        $this->assertNotNull($g2->media_checked_at);
        $this->assertSame('https://t.me/lpm_support_foto', $g2->chat_link);
        $this->assertSame('Batch LPM harian', $g2->posting_rules_note);
        $this->assertSame([$ownedTag->id], $g2->tags()->pluck('tags.id')->all());

        $this->assertFalse($g3->can_send_photos);
        $this->assertNotNull($g3->media_checked_at);
        $this->assertSame('https://t.me/+PrivatBulk', $g3->chat_link);
        $this->assertSame([$ownedTag->id], $g3->tags()->pluck('tags.id')->all());
    }

    public function test_check_media_support_updates_all_saved_groups_and_media_filter_works(): void
    {
        $acc = TelegramAccount::create([
            'label' => 'BOT Media',
            'auth_status' => 'ready',
            'telegram_user_id' => 92001,
            'session_key_encrypted' => 'kM',
        ]);

        $gOk = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1002000000001,
            'chat_title' => 'LPM Boleh Foto',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $gTopic = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1002000000001,
            'topic_id' => 42,
            'chat_title' => 'LPM Boleh Foto',
            'topic_title' => 'Lapak',
            'is_forum' => true,
            'is_active' => true,
        ]);
        $gBlocked = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1002000000002,
            'chat_title' => 'LPM Tanpa Foto',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $gUnknown = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1002000000003,
            'chat_title' => 'LPM Gagal Cek',
            'is_forum' => false,
            'is_active' => true,
        ]);

        Http::fake([
            "*/accounts/{$acc->id}/chats/check-permissions" => Http::response([
                'permissions' => [
                    '-1002000000001' => true,
                    '-1002000000002' => false,
                    '-1002000000003' => null,
                ],
            ], 200),
        ]);

        $this->actingAs($this->owner)
            ->post("/accounts/{$acc->id}/groups/check-media")
            ->assertRedirect("/accounts/{$acc->id}/groups")
            ->assertSessionHas('status');

        $this->assertTrue($gOk->fresh()->can_send_photos);
        $this->assertTrue($gTopic->fresh()->can_send_photos);
        $this->assertFalse($gBlocked->fresh()->can_send_photos);
        $this->assertNull($gUnknown->fresh()->can_send_photos);
        $this->assertNotNull($gOk->fresh()->media_checked_at);
        $this->assertNull($gUnknown->fresh()->media_checked_at);

        // Media filter queries on groups.index
        $this->actingAs($this->owner)
            ->get("/accounts/{$acc->id}/groups?media=supported")
            ->assertOk()
            ->assertSee('LPM Boleh Foto')
            ->assertDontSee('LPM Tanpa Foto')
            ->assertDontSee('LPM Gagal Cek');

        $this->actingAs($this->owner)
            ->get("/accounts/{$acc->id}/groups?media=restricted")
            ->assertOk()
            ->assertSee('LPM Tanpa Foto')
            ->assertDontSee('LPM Boleh Foto')
            ->assertDontSee('LPM Gagal Cek');

        $this->actingAs($this->owner)
            ->get("/accounts/{$acc->id}/groups?media=unknown")
            ->assertOk()
            ->assertSee('LPM Gagal Cek')
            ->assertDontSee('LPM Boleh Foto')
            ->assertDontSee('LPM Tanpa Foto');
    }

    public function test_dispatch_and_campaign_pages_expose_photo_support_metadata(): void
    {
        $acc = TelegramAccount::create([
            'label' => 'BOT Promo',
            'auth_status' => 'ready',
            'telegram_user_id' => 93001,
            'store_bot_chat_id' => 777000123,
            'session_key_encrypted' => 'kP',
        ]);

        SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1003000000001,
            'chat_title' => 'LPM Foto Aman',
            'is_forum' => false,
            'can_send_photos' => true,
            'is_active' => true,
        ]);
        SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1003000000002,
            'chat_title' => 'LPM Foto Dilarang',
            'is_forum' => false,
            'can_send_photos' => false,
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->get('/dispatches/create')
            ->assertOk()
            ->assertSee('Pilih Support Foto')
            ->assertSee('LPM Foto Aman')
            ->assertSee('LPM Foto Dilarang');

        $this->actingAs($this->owner)
            ->get('/campaigns/create')
            ->assertOk()
            ->assertSee('Support Foto')
            ->assertSee('LPM Foto Aman')
            ->assertSee('LPM Foto Dilarang');
    }
}
