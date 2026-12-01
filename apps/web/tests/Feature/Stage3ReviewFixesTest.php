<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountQueueJob;
use App\Jobs\ReconcileDispatchTargetJob;
use App\Models\Dispatch;
use App\Models\DispatchEvent;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\AccountService;
use App\Services\DispatchCancellationService;
use App\Services\DispatchReconciler;
use App\Services\TdlibClient;
use App\Services\TelegramErrorPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class Stage3ReviewFixesTest extends TestCase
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
            'rajahemat.tdlib_webhook_secret' => 'whsec_test',
            'rajahemat.pacing_immediate_min_sec' => 3,
            'rajahemat.pacing_immediate_max_sec' => 5,
            'rajahemat.pacing_scheduled_min_sec' => 1,
            'rajahemat.pacing_scheduled_max_sec' => 2,
        ]);
    }

    private function postSignedWebhook(array $body): \Illuminate\Testing\TestResponse
    {
        $raw = json_encode($body);
        $ts = (string) time();
        $sig = hash_hmac('sha256', "{$ts}.{$raw}", 'whsec_test');

        return $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_SIGNATURE_256' => $sig,
        ], $raw);
    }

    public function test_c1_resume_paused_queue_and_stale_reconcile_redispatch_worker(): void
    {
        Queue::fake();

        $acc = TelegramAccount::create([
            'label' => 'Akun Pause',
            'auth_status' => 'ready',
            'telegram_user_id' => 9101,
            'is_queue_paused' => true,
            'pause_reason' => 'peer_flood',
            'session_key_encrypted' => 'k1',
        ]);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 10,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Resume',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001111111111,
            'target_name_snapshot' => 'LPM Pending',
            'status' => 'pending',
        ]);

        app(AccountService::class)->resumePausedQueue($acc);
        Queue::assertPushed(ProcessAccountQueueJob::class, fn ($job) => $job->accountId === $acc->id);

        // Also test crash-recovery re-dispatch after reconciling stuck processing target
        Queue::fake();
        $acc2 = TelegramAccount::create([
            'label' => 'Akun Crash',
            'auth_status' => 'ready',
            'telegram_user_id' => 9102,
            'session_key_encrypted' => 'k2',
        ]);
        $d2 = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc2->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 11,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Crash',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc()->subMinutes(5),
        ]);
        DispatchTarget::create([
            'dispatch_id' => $d2->id,
            'chat_id' => -1001111111112,
            'target_name_snapshot' => 'LPM Stuck',
            'status' => 'processing',
            'locked_at' => now()->utc()->subMinutes(4),
        ]);
        DispatchTarget::create([
            'dispatch_id' => $d2->id,
            'chat_id' => -1001111111113,
            'target_name_snapshot' => 'LPM Waiting Behind Stuck',
            'status' => 'pending',
        ]);

        Http::fake([
            '*/reconcile' => Http::response(['evidence' => 'confirmed_sent', 'sent_message_id' => 999], 200),
        ]);

        $this->artisan('rajahemat:reconcile-targets')->assertExitCode(0);
        Queue::assertPushed(ProcessAccountQueueJob::class, fn ($job) => $job->accountId === $acc2->id);
    }

    public function test_c2_early_webhook_and_reused_temp_message_id_update_newest_active_target(): void
    {
        Queue::fake();

        $acc = TelegramAccount::create([
            'label' => 'Akun Race',
            'auth_status' => 'ready',
            'telegram_user_id' => 9201,
            'session_key_encrypted' => 'k1',
        ]);

        // 1. Old terminal target with temp_telegram_message_id = 1048576 (before re-login)
        $oldDispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 20,
            'source_message_date' => now()->utc()->subDays(2),
            'source_caption_excerpt' => 'Promo Lama',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc()->subDays(2),
        ]);
        $oldTarget = DispatchTarget::create([
            'dispatch_id' => $oldDispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Sama',
            'status' => 'sent',
            'temp_telegram_message_id' => 1048576,
            'sent_message_id' => 555001,
            'completed_at' => now()->utc()->subDays(2),
        ]);

        // 2. New target with SAME reused temp_telegram_message_id = 1048576
        $newDispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 21,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Baru',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        $newTarget = DispatchTarget::create([
            'dispatch_id' => $newDispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Sama',
            'status' => 'processing',
            'temp_telegram_message_id' => 1048576,
        ]);

        $this->postSignedWebhook([
            'event' => 'message_send_succeeded',
            'account_id' => $acc->id,
            'payload' => [
                'chat_id' => -1001987654321,
                'old_message_id' => 1048576,
                'new_message_id' => 777002,
                'is_scheduled' => false,
            ],
        ])->assertOk();

        $this->assertSame('sent', $oldTarget->fresh()->status);
        $this->assertSame(555001, (int) $oldTarget->fresh()->sent_message_id);
        $this->assertSame('sent', $newTarget->fresh()->status);
        $this->assertSame(777002, (int) $newTarget->fresh()->sent_message_id);

        // 3. Early webhook arrives BEFORE worker persists temp_telegram_message_id
        $earlyDispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 22,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Early Webhook',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->addHour(),
            'confirmed_at' => now()->utc(),
        ]);
        $earlyTarget = DispatchTarget::create([
            'dispatch_id' => $earlyDispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Early',
            'status' => 'pending',
        ]);

        // Webhook arrives while forward() is in flight (before worker writes temp_message_id=2097152)
        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => function () use ($acc) {
                $this->postSignedWebhook([
                    'event' => 'message_send_succeeded',
                    'account_id' => $acc->id,
                    'payload' => [
                        'chat_id' => -1001987654321,
                        'old_message_id' => 2097152,
                        'new_message_id' => 888999,
                        'is_scheduled' => true,
                    ],
                ])->assertOk();

                return Http::response([
                    'accepted' => true,
                    'temp_message_id' => 2097152,
                    'scheduled_message_id' => null,
                ], 200);
            },
        ]);

        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));

        $earlyTarget->refresh();
        $this->assertSame('scheduled', $earlyTarget->status);
        $this->assertSame(888999, (int) $earlyTarget->scheduled_message_id);
    }

    public function test_c3_retry_failed_is_idempotent_on_double_submit(): void
    {
        Queue::fake();

        $acc = TelegramAccount::create([
            'label' => 'Akun Retry',
            'auth_status' => 'ready',
            'telegram_user_id' => 9301,
            'store_bot_chat_id' => 777000123456,
            'session_key_encrypted' => 'k1',
        ]);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 301,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Retry',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Gagal',
            'status' => 'failed',
            'error_code' => 'CHAT_WRITE_FORBIDDEN',
        ]);

        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
        ]);

        $key = (string) Str::uuid();
        $r1 = $this->actingAs($this->owner)->post("/dispatches/{$dispatch->id}/retry-failed", [
            'idempotency_key' => $key,
        ]);
        $r2 = $this->actingAs($this->owner)->post("/dispatches/{$dispatch->id}/retry-failed", [
            'idempotency_key' => $key,
        ]);

        $r1->assertRedirect();
        $r2->assertRedirect();
        $this->assertSame(1, Dispatch::where('parent_dispatch_id', $dispatch->id)->count());
        Queue::assertPushed(ProcessAccountQueueJob::class, 1);
    }

    public function test_i1_preflight_verify_and_4xx_forward_failures_do_not_poison_needs_check(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 40,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Verify Fail',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        $t1 = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001000000001,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'pending',
        ]);
        $t2 = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001000000002,
            'target_name_snapshot' => 'LPM 2',
            'status' => 'pending',
        ]);

        Http::fake([
            '*/verify' => Http::sequence()
                ->push(['detail' => 'Service restarting'], 503)
                ->push(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => Http::response(['detail' => 'Account not connected'], 404),
        ]);

        // 1st run: verifyMessage fails with 503 -> forward never called -> must be failed, NOT needs_check
        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('failed', $t1->fresh()->status);

        // 2nd run: forward fails with HTTP 404 (account not connected) -> definite pre-send failure -> failed, NOT needs_check
        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('failed', $t2->fresh()->status);
    }

    public function test_i2_cancellation_tdlib_rejection_surfaces_error_and_separate_errors_counter(): void
    {
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 9401, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 50,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Cancel Err',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->addHours(2),
            'confirmed_at' => now()->utc(),
        ]);
        $target = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Reject',
            'status' => 'scheduled',
            'scheduled_message_id' => 7001,
        ]);

        Http::fake([
            '*/scheduled/cancel' => Http::response([
                'cancelled' => false,
                'already_missing' => false,
                'error_code' => 'TDLIB_ERROR',
            ], 200),
        ]);

        // Single cancel endpoint must flash validation error, NOT green success status
        $this->actingAs($this->owner)
            ->post("/targets/{$target->id}/cancel")
            ->assertSessionHasErrors('cancel');
        $this->assertSame('scheduled', $target->fresh()->status);

        // Batch cancelRemaining must report errors separately from needs_check
        $summary = app(DispatchCancellationService::class)->cancelRemaining($dispatch);
        $this->assertSame(0, $summary['needs_check']);
        $this->assertSame(1, $summary['errors']);
    }

    public function test_i3_immutable_carbon_reconciles_45s_overdue_and_does_not_write_future_flood_event(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 9501, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 60,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo 45s',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->subSeconds(45),
            'confirmed_at' => now()->utc()->subMinutes(5),
        ]);
        $tOverdue = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM 45s',
            'status' => 'scheduled',
            'scheduled_message_id' => 8101,
        ]);

        Http::fake([
            '*/reconcile' => Http::response(['evidence' => 'confirmed_sent', 'sent_message_id' => 9101], 200),
        ]);

        $this->artisan('rajahemat:reconcile-targets')->assertExitCode(0);
        $this->assertSame('sent', $tOverdue->fresh()->status);

        // Also check message_send_failed FLOOD_WAIT event created_at is NOT in the future
        $tFlood = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654322,
            'target_name_snapshot' => 'LPM Flood',
            'status' => 'processing',
            'temp_telegram_message_id' => 777001,
        ]);

        $this->postSignedWebhook([
            'event' => 'message_send_failed',
            'account_id' => $acc->id,
            'payload' => [
                'chat_id' => -1001987654322,
                'old_message_id' => 777001,
                'error_code' => 'FLOOD_WAIT',
                'retry_after_seconds' => 120,
            ],
        ])->assertOk();

        $event = DispatchEvent::where('dispatch_target_id', $tFlood->id)
            ->where('event_type', 'flood_wait_delayed')
            ->firstOrFail();
        $this->assertTrue($event->created_at->lte(now()->utc()->addSeconds(5)));
    }

    public function test_i4_reconcile_command_is_not_starved_by_unready_accounts(): void
    {
        $deadAcc = TelegramAccount::create(['label' => 'Dead', 'auth_status' => 'disconnected', 'telegram_user_id' => 9601, 'session_key_encrypted' => 'k1']);
        $readyAcc = TelegramAccount::create(['label' => 'Ready', 'auth_status' => 'ready', 'telegram_user_id' => 9602, 'session_key_encrypted' => 'k2']);

        $deadDispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $deadAcc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 70,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Dead Promo',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->subHours(2),
            'confirmed_at' => now()->utc()->subHours(3),
        ]);
        for ($i = 1; $i <= 55; $i++) {
            DispatchTarget::create([
                'dispatch_id' => $deadDispatch->id,
                'chat_id' => -1002000000000 - $i,
                'target_name_snapshot' => "Dead {$i}",
                'status' => 'scheduled',
                'scheduled_message_id' => 10000 + $i,
            ]);
        }

        $readyDispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $readyAcc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 71,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Ready Promo',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->subMinutes(5),
            'confirmed_at' => now()->utc()->subMinutes(10),
        ]);
        $readyTarget = DispatchTarget::create([
            'dispatch_id' => $readyDispatch->id,
            'chat_id' => -1003000000001,
            'target_name_snapshot' => 'Healthy Group',
            'status' => 'scheduled',
            'scheduled_message_id' => 20001,
        ]);

        Http::fake([
            '*/reconcile' => Http::response(['evidence' => 'confirmed_sent', 'sent_message_id' => 99901], 200),
        ]);

        $this->artisan('rajahemat:reconcile-targets')->assertExitCode(0);
        $this->assertSame('sent', $readyTarget->fresh()->status);
    }

    public function test_i5_interactive_recheck_reports_errors_and_still_scheduled_clears_stale_error(): void
    {
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'disconnected', 'telegram_user_id' => 9701, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 80,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Recheck',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->addHours(1),
            'confirmed_at' => now()->utc(),
        ]);
        $target = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Recheck',
            'status' => 'needs_check',
            'scheduled_message_id' => 30001,
            'error_code' => 'EVIDENCE_INCONCLUSIVE',
            'error_message' => 'Stale warning',
        ]);

        // 1. Account disconnected -> interactive recheck must flash error, not "Belum ditemukan bukti kuat"
        $this->actingAs($this->owner)
            ->post("/targets/{$target->id}/recheck")
            ->assertSessionHasErrors('recheck');

        // 2. Account ready, reconcile returns still_scheduled -> clears stale error_code/error_message
        $acc->update(['auth_status' => 'ready']);
        Http::fake([
            '*/reconcile' => Http::response(['evidence' => 'still_scheduled', 'sent_message_id' => null], 200),
        ]);

        app(DispatchReconciler::class)->reconcile($target, 100);
        $target->refresh();
        $this->assertSame('scheduled', $target->status);
        $this->assertNull($target->error_code);
        $this->assertNull($target->error_message);
    }

    public function test_i6_scheduled_message_published_ignores_unrelated_outgoing_photo_caption(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 9801, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 90,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'PROMO DISKON RAJAHEMAT 50%',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->addMinutes(1),
            'confirmed_at' => now()->utc()->subMinutes(10),
        ]);
        $target = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Caption Check',
            'status' => 'scheduled',
            'scheduled_message_id' => 40001,
        ]);

        // Unrelated manual photo sent to same group within 5 min window -> must NOT mark scheduled target as sent!
        $this->postSignedWebhook([
            'event' => 'scheduled_message_published',
            'account_id' => $acc->id,
            'payload' => [
                'chat_id' => -1001987654321,
                'message_id' => 999001,
                'topic_id' => null,
                'date_utc' => time(),
                'caption' => 'Foto random dari HP owner bukan promo',
            ],
        ])->assertOk();
        $this->assertSame('scheduled', $target->fresh()->status);

        // Matching promo caption -> marks target sent!
        $this->postSignedWebhook([
            'event' => 'scheduled_message_published',
            'account_id' => $acc->id,
            'payload' => [
                'chat_id' => -1001987654321,
                'message_id' => 999002,
                'topic_id' => null,
                'date_utc' => time(),
                'caption' => 'PROMO DISKON RAJAHEMAT 50% berlaku hari ini!',
            ],
        ])->assertOk();
        $this->assertSame('sent', $target->fresh()->status);
        $this->assertSame(999002, (int) $target->fresh()->sent_message_id);
    }

    public function test_i7_queue_retry_after_exceeds_timeout_and_lock_contention_redispatches(): void
    {
        Queue::fake();

        $this->assertGreaterThan(90, (int) config('queue.connections.database.retry_after'));

        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 9901, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 95,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Lock',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Lock',
            'status' => 'pending',
        ]);

        // Hold account lock so job hits lock contention
        $lock = Cache::lock("tg_account:{$acc->id}", 30);
        $this->assertTrue($lock->get());
        try {
            (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        } finally {
            $lock->release();
        }

        Queue::assertPushed(ProcessAccountQueueJob::class, fn ($job) => $job->accountId === $acc->id);
    }
}
