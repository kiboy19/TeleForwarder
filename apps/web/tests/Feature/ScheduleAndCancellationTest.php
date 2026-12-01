<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScheduleAndCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedules_page_shows_inactive_group_warning_and_cancels_with_race_reconcile(): void
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);

        $owner = User::factory()->create();
        $acc = TelegramAccount::create(['label' => 'Akun A', 'auth_status' => 'ready', 'telegram_user_id' => 9001, 'session_key_encrypted' => 'k']);
        $inactiveGroup = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1001987654321,
            'chat_title' => 'LPM Dinonaktifkan',
            'is_forum' => false,
            'is_active' => false,
        ]);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 101,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Jadwal',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->addHours(2),
            'confirmed_at' => now()->utc(),
        ]);

        $tCancelOk = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'saved_group_id' => $inactiveGroup->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Dinonaktifkan',
            'status' => 'scheduled',
            'scheduled_message_id' => 6001,
        ]);
        $tAlreadySent = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1002222222222,
            'target_name_snapshot' => 'LPM Terlanjur Terkirim',
            'status' => 'scheduled',
            'scheduled_message_id' => 6002,
        ]);

        $this->actingAs($owner)->get('/schedules')
            ->assertOk()
            ->assertSee('LPM Dinonaktifkan')
            ->assertSee('Grup Nonaktif');

        Http::fake([
            '*/scheduled/cancel' => function ($req) {
                if ((int) $req['scheduled_message_id'] === 6001) {
                    return Http::response(['cancelled' => true, 'already_missing' => false, 'error_code' => null], 200);
                }

                return Http::response(['cancelled' => false, 'already_missing' => true, 'error_code' => null], 200);
            },
            '*/reconcile' => Http::response(['evidence' => 'confirmed_sent', 'sent_message_id' => 9123], 200),
        ]);

        $this->actingAs($owner)->post("/dispatches/{$dispatch->id}/cancel-remaining")->assertRedirect();

        $this->assertSame('cancelled', $tCancelOk->fresh()->status);
        $this->assertSame('sent', $tAlreadySent->fresh()->status);
        $this->assertSame(9123, (int) $tAlreadySent->fresh()->sent_message_id);
    }
}
