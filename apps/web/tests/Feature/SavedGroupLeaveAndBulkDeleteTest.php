<?php

namespace Tests\Feature;

use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SavedGroupLeaveAndBulkDeleteTest extends TestCase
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

    public function test_leave_chats_single_account_removes_left_saved_groups_and_keeps_owner_groups(): void
    {
        $acc1 = TelegramAccount::create([
            'label' => 'BOT 1',
            'auth_status' => 'ready',
            'telegram_user_id' => 95001,
            'session_key_encrypted' => 'k1',
        ]);
        $acc2 = TelegramAccount::create([
            'label' => 'BOT 2',
            'auth_status' => 'ready',
            'telegram_user_id' => 95002,
            'session_key_encrypted' => 'k2',
        ]);

        $gNoFotoAcc1 = SavedGroup::create([
            'telegram_account_id' => $acc1->id,
            'chat_id' => -1007111111111,
            'chat_title' => 'LPM No Foto',
            'is_forum' => false,
            'can_send_photos' => false,
            'is_active' => true,
        ]);
        $gOwnerAcc1 = SavedGroup::create([
            'telegram_account_id' => $acc1->id,
            'chat_id' => -1007222222222,
            'chat_title' => 'Official Rajahemat',
            'is_forum' => true,
            'can_send_photos' => false,
            'is_active' => true,
        ]);
        $gSameOnAcc2 = SavedGroup::create([
            'telegram_account_id' => $acc2->id,
            'chat_id' => -1007111111111,
            'chat_title' => 'LPM No Foto',
            'is_forum' => false,
            'can_send_photos' => false,
            'is_active' => true,
        ]);

        Http::fake([
            "*/accounts/{$acc1->id}/chats/leave" => Http::response([
                'results' => [
                    ['chat_id' => -1007111111111, 'outcome' => 'left', 'error_code' => null, 'error_detail' => null],
                    ['chat_id' => -1007222222222, 'outcome' => 'skipped_owner', 'error_code' => 'CHAT_OWNER', 'error_detail' => 'Creator'],
                ],
            ], 200),
        ]);

        $this->actingAs($this->owner)
            ->post("/accounts/{$acc1->id}/groups/leave", [
                'chat_ids_json' => json_encode([-1007111111111, -1007222222222], JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect("/accounts/{$acc1->id}/groups")
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('saved_groups', ['id' => $gNoFotoAcc1->id]);
        // Owner-protected group must remain saved on acc1
        $this->assertDatabaseHas('saved_groups', ['id' => $gOwnerAcc1->id]);
        // Without all_accounts=1, acc2's saved group is untouched
        $this->assertDatabaseHas('saved_groups', ['id' => $gSameOnAcc2->id]);
    }

    public function test_leave_chats_across_all_ready_accounts_cleans_saved_groups_on_all_bots(): void
    {
        $acc1 = TelegramAccount::create([
            'label' => 'BOT 1',
            'auth_status' => 'ready',
            'telegram_user_id' => 96001,
            'session_key_encrypted' => 'k1',
        ]);
        $acc2 = TelegramAccount::create([
            'label' => 'BOT 3',
            'auth_status' => 'ready',
            'telegram_user_id' => 96002,
            'session_key_encrypted' => 'k2',
        ]);

        $g1 = SavedGroup::create([
            'telegram_account_id' => $acc1->id,
            'chat_id' => -1007333333333,
            'chat_title' => 'LPM Bebas OOT',
            'is_forum' => false,
            'can_send_photos' => false,
            'is_active' => true,
        ]);
        $g2 = SavedGroup::create([
            'telegram_account_id' => $acc2->id,
            'chat_id' => -1007333333333,
            'chat_title' => 'LPM Bebas OOT',
            'is_forum' => false,
            'can_send_photos' => false,
            'is_active' => true,
        ]);

        Http::fake([
            '*/accounts/*/chats/leave' => Http::response([
                'results' => [
                    ['chat_id' => -1007333333333, 'outcome' => 'left', 'error_code' => null, 'error_detail' => null],
                ],
            ], 200),
        ]);

        $this->actingAs($this->owner)
            ->post("/accounts/{$acc1->id}/groups/leave", [
                'chat_ids' => [-1007333333333],
                'all_accounts' => 1,
            ])
            ->assertRedirect("/accounts/{$acc1->id}/groups")
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('saved_groups', ['id' => $g1->id]);
        $this->assertDatabaseMissing('saved_groups', ['id' => $g2->id]);
    }

    public function test_bulk_destroy_only_deletes_owned_saved_groups_without_leaving_telegram(): void
    {
        $acc1 = TelegramAccount::create([
            'label' => 'BOT 1',
            'auth_status' => 'ready',
            'telegram_user_id' => 97001,
            'session_key_encrypted' => 'k1',
        ]);
        $acc2 = TelegramAccount::create([
            'label' => 'BOT 2',
            'auth_status' => 'ready',
            'telegram_user_id' => 97002,
            'session_key_encrypted' => 'k2',
        ]);

        $owned1 = SavedGroup::create([
            'telegram_account_id' => $acc1->id,
            'chat_id' => -1007444444441,
            'chat_title' => 'Grup 1',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $owned2 = SavedGroup::create([
            'telegram_account_id' => $acc1->id,
            'chat_id' => -1007444444442,
            'chat_title' => 'Grup 2',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $foreign = SavedGroup::create([
            'telegram_account_id' => $acc2->id,
            'chat_id' => -1007444444443,
            'chat_title' => 'Grup Akun Lain',
            'is_forum' => false,
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->post("/accounts/{$acc1->id}/groups/bulk-destroy", [
                'saved_group_ids_json' => json_encode([$owned1->id, $owned2->id, $foreign->id], JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect("/accounts/{$acc1->id}/groups")
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('saved_groups', ['id' => $owned1->id]);
        $this->assertDatabaseMissing('saved_groups', ['id' => $owned2->id]);
        // Cross-account IDOR protection: foreign saved group MUST remain untouched
        $this->assertDatabaseHas('saved_groups', ['id' => $foreign->id]);
    }
}
