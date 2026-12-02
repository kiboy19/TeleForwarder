<?php

namespace Tests\Feature;

use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SavedGroupCopyLinksTest extends TestCase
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

    public function test_saving_group_stores_chat_link_or_falls_back_to_group_join_item_link(): void
    {
        $acc = TelegramAccount::create([
            'label' => 'Akun A',
            'auth_status' => 'ready',
            'telegram_user_id' => 9101,
            'session_key_encrypted' => 'kA',
        ]);

        // Seed a prior joined invite link for chat_id -1002222222222
        $batch = GroupJoinBatch::create(['idempotency_key' => (string) Str::uuid(), 'total_links' => 1, 'total_accounts' => 1]);
        GroupJoinItem::create([
            'group_join_batch_id' => $batch->id,
            'telegram_account_id' => $acc->id,
            'raw_link' => 'https://t.me/+PrivatDariJoin',
            'normalized_link' => 'https://t.me/+PrivatDariJoin',
            'link_kind' => 'invite_link',
            'status' => 'joined',
            'resolved_chat_id' => -1002222222222,
            'resolved_chat_title' => 'LPM Privat Join',
        ]);

        // 1. Public group saved with chat_link from Telegram picker
        $this->actingAs($this->owner)->post("/accounts/{$acc->id}/groups", [
            'chat_id' => -1001111111111,
            'chat_title' => 'LPM Publik',
            'chat_link' => 'https://t.me/lpm_publik',
            'is_forum' => false,
        ])->assertRedirect();

        // 2. Private group saved without chat_link -> auto-filled from GroupJoinItem
        $this->actingAs($this->owner)->post("/accounts/{$acc->id}/groups", [
            'chat_id' => -1002222222222,
            'chat_title' => 'LPM Privat Join',
            'is_forum' => false,
        ])->assertRedirect();

        $g1 = SavedGroup::where('chat_id', -1001111111111)->firstOrFail();
        $g2 = SavedGroup::where('chat_id', -1002222222222)->firstOrFail();

        $this->assertSame('https://t.me/lpm_publik', $g1->chat_link);
        $this->assertSame('https://t.me/+PrivatDariJoin', $g2->chat_link);

        // Groups page displays per-group copy button and copy-all button with both links
        $this->actingAs($this->owner)
            ->get("/accounts/{$acc->id}/groups")
            ->assertOk()
            ->assertSee('Salin Semua Link')
            ->assertSee('Salin Link')
            ->assertSee('https://t.me/lpm_publik')
            ->assertSee('https://t.me/+PrivatDariJoin');
    }

    public function test_sync_links_resolves_missing_links_from_tdlib_and_allows_manual_update(): void
    {
        $acc = TelegramAccount::create([
            'label' => 'Akun Sync',
            'auth_status' => 'ready',
            'telegram_user_id' => 9201,
            'session_key_encrypted' => 'kA',
        ]);

        $gPublic = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1003333333333,
            'chat_title' => 'LPM Lama Tanpa Link',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $gPrivate = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1004444444444,
            'chat_title' => 'LPM Privat Tanpa Link',
            'is_forum' => false,
            'is_active' => true,
        ]);

        Http::fake([
            "*/accounts/{$acc->id}/chats/resolve-links" => Http::response([
                'links' => [
                    '-1003333333333' => 'https://t.me/lpm_lama_publik',
                    '-1004444444444' => null,
                ],
            ], 200),
        ]);

        $this->actingAs($this->owner)
            ->post("/accounts/{$acc->id}/groups/sync-links")
            ->assertRedirect("/accounts/{$acc->id}/groups")
            ->assertSessionHas('status');

        $this->assertSame('https://t.me/lpm_lama_publik', $gPublic->fresh()->chat_link);
        $this->assertNull($gPrivate->fresh()->chat_link);

        // Owner can manually save/update chat_link for a private group
        $this->actingAs($this->owner)
            ->patch("/accounts/{$acc->id}/groups/{$gPrivate->id}", [
                'posting_rules_note' => 'Manual invite link',
                'chat_link' => 'https://t.me/+ManualInvite777',
            ])
            ->assertRedirect("/accounts/{$acc->id}/groups");

        $this->assertSame('https://t.me/+ManualInvite777', $gPrivate->fresh()->chat_link);
    }
}
