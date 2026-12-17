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

    public function test_bulk_cancel_defers_reconcile_to_queue_instead_of_blocking_http_request(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);

        $owner = User::factory()->create();
        $acc = TelegramAccount::create([
            'label' => 'Akun Bulk',
            'auth_status' => 'ready',
            'telegram_user_id' => 9002,
            'session_key_encrypted' => 'k',
        ]);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 102,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Bulk Cancel',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->subHours(2),
            'confirmed_at' => now()->utc()->subHours(3),
        ]);

        $tMissing = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1003333333333,
            'target_name_snapshot' => 'LPM Sudah Terbit',
            'status' => 'scheduled',
            'scheduled_message_id' => 7001,
        ]);

        $reconcileCalled = false;
        Http::fake([
            '*/scheduled/cancel' => Http::response([
                'cancelled' => false,
                'already_missing' => true,
                'error_code' => null,
            ], 200),
            '*/reconcile' => function () use (&$reconcileCalled) {
                $reconcileCalled = true;

                return Http::response(['evidence' => 'confirmed_sent', 'sent_message_id' => 9999], 200);
            },
        ]);

        $this->actingAs($owner)
            ->post("/dispatches/{$dispatch->id}/cancel-remaining")
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertFalse($reconcileCalled, 'Bulk cancel must not block HTTP request with synchronous /reconcile');
        \Illuminate\Support\Facades\Queue::assertPushed(
            \App\Jobs\ReconcileDispatchTargetJob::class,
            fn ($job) => $job->dispatchTargetId === $tMissing->id
        );
    }

    public function test_reconcile_command_prioritizes_fresh_targets_and_rotates_failing_targets(): void
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);

        $acc = TelegramAccount::create([
            'label' => 'Akun Rotasi',
            'auth_status' => 'ready',
            'telegram_user_id' => 9003,
            'session_key_encrypted' => 'k',
        ]);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 103,
            'source_message_date' => now()->utc()->subHours(4),
            'source_caption_excerpt' => 'Promo Rotasi',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->subHours(3),
            'confirmed_at' => now()->utc()->subHours(4),
        ]);

        $oldPreviouslyChecked = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1004444444444,
            'target_name_snapshot' => 'LPM Lama Gagal',
            'status' => 'scheduled',
            'scheduled_message_id' => 8001,
            'scheduled_for_utc' => now()->utc()->subHours(3),
            'last_reconciled_at' => now()->utc()->subMinutes(2),
        ]);

        $freshDue = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1005555555555,
            'target_name_snapshot' => 'LPM Baru Saja Terbit',
            'status' => 'scheduled',
            'scheduled_message_id' => 8002,
            'scheduled_for_utc' => now()->utc()->subMinutes(1),
            'last_reconciled_at' => null,
        ]);

        $order = [];
        Http::fake([
            '*/reconcile' => function ($req) use (&$order) {
                $cid = (int) $req['chat_id'];
                $order[] = $cid;
                if ($cid === -1004444444444) {
                    return Http::response(['detail' => 'Simulated TDLib error'], 500);
                }

                return Http::response(['evidence' => 'confirmed_sent', 'sent_message_id' => 12345], 200);
            },
        ]);

        $before = $oldPreviouslyChecked->last_reconciled_at;
        $this->artisan('rajahemat:reconcile-targets')->assertExitCode(0);

        // Fresh never-reconciled target MUST be checked BEFORE previously reconciled older target
        $this->assertSame([-1005555555555, -1004444444444], $order);
        $this->assertSame('sent', $freshDue->fresh()->status);
        // Failing target gets last_reconciled_at bumped so it rotates to back of queue
        $this->assertTrue($oldPreviouslyChecked->fresh()->last_reconciled_at->gt($before));
    }
}
