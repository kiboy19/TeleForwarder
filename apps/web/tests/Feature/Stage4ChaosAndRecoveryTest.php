<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\AccountService;
use App\Services\DispatchCreator;
use App\Services\TdlibClient;
use App\Services\TelegramErrorPolicy;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class Stage4ChaosAndRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok-chaos',
            'rajahemat.tdlib_webhook_secret' => 'whsec_chaos',
            'rajahemat.pacing_immediate_min_sec' => 3,
            'rajahemat.pacing_immediate_max_sec' => 5,
            'rajahemat.pacing_scheduled_min_sec' => 1,
            'rajahemat.pacing_scheduled_max_sec' => 2,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function postSignedWebhook(array $body): \Illuminate\Testing\TestResponse
    {
        $raw = json_encode($body);
        $ts = (string) time();
        $sig = hash_hmac('sha256', "{$ts}.{$raw}", 'whsec_chaos');

        return $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_SIGNATURE_256' => $sig,
        ], $raw);
    }

    public function test_chaos_1_revoked_session_pauses_account_a_without_affecting_account_b_and_supports_explicit_recovery(): void
    {
        Queue::fake();

        $accA = TelegramAccount::create([
            'label' => 'Akun A',
            'auth_status' => 'ready',
            'telegram_user_id' => 10001,
            'session_key_encrypted' => 'kA',
        ]);
        $accB = TelegramAccount::create([
            'label' => 'Akun B',
            'auth_status' => 'ready',
            'telegram_user_id' => 10002,
            'session_key_encrypted' => 'kB',
        ]);

        $dA = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $accA->id,
            'source_chat_id' => 7770001,
            'source_message_id' => 10,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo A',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        $a1 = DispatchTarget::create(['dispatch_id' => $dA->id, 'chat_id' => -10011, 'target_name_snapshot' => 'LPM A1', 'status' => 'pending']);
        $a2 = DispatchTarget::create(['dispatch_id' => $dA->id, 'chat_id' => -10012, 'target_name_snapshot' => 'LPM A2', 'status' => 'pending']);

        $dB = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $accB->id,
            'source_chat_id' => 7770002,
            'source_message_id' => 20,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo B',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        $b1 = DispatchTarget::create(['dispatch_id' => $dB->id, 'chat_id' => -10021, 'target_name_snapshot' => 'LPM B1', 'status' => 'pending']);

        Http::fake([
            "*/accounts/{$accA->id}/chats/*/messages/*/verify" => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            "*/accounts/{$accA->id}/forward" => Http::response(['accepted' => false, 'error_code' => 'SESSION_REVOKED'], 200),
            "*/accounts/{$accB->id}/chats/*/messages/*/verify" => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            "*/accounts/{$accB->id}/forward" => Http::response(['accepted' => true, 'temp_message_id' => 444001, 'scheduled_message_id' => null], 200),
        ]);

        // Account A hits SESSION_REVOKED on target 1 -> target 2 stays frozen in pending
        (new ProcessAccountQueueJob($accA->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $accA->refresh();
        $this->assertSame('revoked', $accA->auth_status);
        $this->assertTrue($accA->is_queue_paused);
        $this->assertSame('session_revoked', $accA->pause_reason);
        $this->assertSame('failed', $a1->fresh()->status);
        $this->assertSame('pending', $a2->fresh()->status);

        // Account B runs completely unaffected and reaches sent via webhook
        (new ProcessAccountQueueJob($accB->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->postSignedWebhook([
            'event' => 'message_send_succeeded',
            'account_id' => $accB->id,
            'payload' => ['chat_id' => -10021, 'old_message_id' => 444001, 'new_message_id' => 999001, 'is_scheduled' => false],
        ])->assertOk();
        $this->assertSame('sent', $b1->fresh()->status);
        $this->assertFalse($accB->fresh()->is_queue_paused);

        // After Account A re-authenticates, owner explicitly cancels paused queue -> remaining pending becomes cancelled
        $accA->update(['auth_status' => 'ready']);
        $cancelledCount = app(AccountService::class)->cancelPausedQueue($accA);
        $this->assertSame(1, $cancelledCount);
        $this->assertSame('cancelled', $a2->fresh()->status);
        $this->assertFalse($accA->fresh()->is_queue_paused);
    }

    public function test_chaos_2_partial_group_permission_failure_does_not_halt_remaining_targets(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 10003, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 7770001,
            'source_message_id' => 30,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Partial',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        $t1 = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10031, 'target_name_snapshot' => 'LPM Forbidden', 'status' => 'pending']);
        $t2 = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10032, 'topic_id' => 7, 'target_name_snapshot' => 'LPM Topic Closed', 'status' => 'pending']);
        $t3 = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10033, 'target_name_snapshot' => 'LPM Healthy', 'status' => 'pending']);

        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => Http::sequence()
                ->push(['accepted' => false, 'error_code' => 'CHAT_WRITE_FORBIDDEN'], 200)
                ->push(['accepted' => false, 'error_code' => 'TOPIC_CLOSED'], 200)
                ->push(['accepted' => true, 'temp_message_id' => 555003, 'scheduled_message_id' => null], 200),
        ]);

        for ($i = 0; $i < 3; $i++) {
            (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        }

        $this->postSignedWebhook([
            'event' => 'message_send_succeeded',
            'account_id' => $acc->id,
            'payload' => ['chat_id' => -10033, 'old_message_id' => 555003, 'new_message_id' => 888003, 'is_scheduled' => false],
        ])->assertOk();

        $this->assertSame('failed', $t1->fresh()->status);
        $this->assertSame('CHAT_WRITE_FORBIDDEN', $t1->fresh()->error_code);
        $this->assertSame('failed', $t2->fresh()->status);
        $this->assertSame('TOPIC_CLOSED', $t2->fresh()->error_code);
        $this->assertSame('sent', $t3->fresh()->status);
        $this->assertFalse($acc->fresh()->is_queue_paused);
    }

    public function test_chaos_3_protected_source_fails_pending_siblings_without_overwriting_cancelled(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 10004, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 7770001,
            'source_message_id' => 40,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Protected',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        $t1 = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10041, 'target_name_snapshot' => 'LPM 1', 'status' => 'pending']);
        $t2 = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10042, 'target_name_snapshot' => 'LPM 2', 'status' => 'pending']);
        $t3 = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10043, 'target_name_snapshot' => 'LPM Cancelled', 'status' => 'cancelled', 'completed_at' => now()->utc()]);

        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => false, 'has_photo' => true], 200),
        ]);

        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));

        $this->assertSame('failed', $t1->fresh()->status);
        $this->assertSame('PROTECTED_CONTENT', $t1->fresh()->error_code);
        $this->assertSame('failed', $t2->fresh()->status);
        $this->assertSame('PROTECTED_CONTENT', $t2->fresh()->error_code);
        $this->assertSame('cancelled', $t3->fresh()->status);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/forward'));
    }

    public function test_chaos_4_concurrent_double_submit_and_paused_account_create_are_safe(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create([
            'label' => 'A',
            'auth_status' => 'ready',
            'telegram_user_id' => 10005,
            'store_bot_chat_id' => 7770001,
            'is_queue_paused' => true,
            'pause_reason' => 'peer_flood',
            'session_key_encrypted' => 'k',
        ]);
        $group = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -10051,
            'chat_title' => 'LPM Idem',
            'is_forum' => false,
            'is_active' => true,
        ]);

        // Paused account cannot create a new dispatch
        $this->actingAs($this->owner)->post('/dispatches', [
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_message_id' => 50,
            'mode' => 'immediate',
            'group_ids' => [$group->id],
        ])->assertSessionHasErrors('telegram_account_id');

        // Unpause and simulate identical idempotency_key submitted twice
        $acc->update(['is_queue_paused' => false, 'pause_reason' => null]);
        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true, 'caption' => 'Promo Idem'], 200),
            '*/files/*' => Http::response("\xFF\xD8\xFFtest", 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $idem = (string) Str::uuid();
        $creator = app(DispatchCreator::class);
        $first = $creator->create($acc, [
            'idempotency_key' => $idem,
            'source_message_id' => 50,
            'mode' => 'immediate',
            'saved_group_ids' => [$group->id],
        ]);
        $second = $creator->create($acc, [
            'idempotency_key' => $idem,
            'source_message_id' => 50,
            'mode' => 'immediate',
            'saved_group_ids' => [$group->id],
        ]);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Dispatch::where('idempotency_key', $idem)->count());
        Queue::assertPushed(ProcessAccountQueueJob::class, 1);
    }

    public function test_chaos_5_flood_wait_respects_cooldown_then_resumes_automatically(): void
    {
        Queue::fake();
        $base = CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC');
        $this->travelTo($base);

        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 10006, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 7770001,
            'source_message_id' => 60,
            'source_message_date' => $base,
            'source_caption_excerpt' => 'Promo Flood',
            'mode' => 'immediate',
            'confirmed_at' => $base,
        ]);
        $target = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10061, 'target_name_snapshot' => 'LPM Flood', 'status' => 'pending']);

        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => Http::sequence()
                ->push(['accepted' => false, 'error_code' => 'FLOOD_WAIT', 'retry_after_seconds' => 30], 200)
                ->push(['accepted' => true, 'temp_message_id' => 666001, 'scheduled_message_id' => null], 200),
        ]);

        // 1st attempt: FLOOD_WAIT 30s -> cooldown 35s, returns to pending
        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('pending', $target->fresh()->status);
        $this->assertTrue($acc->fresh()->cooldown_until->equalTo($base->addSeconds(35)));

        // 2nd attempt at +10s (still in cooldown): MUST NOT hit /forward
        $this->travelTo($base->addSeconds(10));
        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('pending', $target->fresh()->status);
        $this->assertSame(1, $target->fresh()->attempt_count);

        // 3rd attempt at +40s (cooldown expired): proceeds and accepts forward
        $this->travelTo($base->addSeconds(40));
        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('processing', $target->fresh()->status);
        $this->assertSame(666001, (int) $target->fresh()->temp_telegram_message_id);
        $this->assertSame(2, $target->fresh()->attempt_count);
    }

    public function test_chaos_6_container_crash_while_processing_reconciles_honestly_and_resumes_remaining_queue(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 10007, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 7770001,
            'source_message_id' => 70,
            'source_message_date' => now()->utc()->subMinutes(10),
            'source_caption_excerpt' => 'Promo Crash Recovery',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc()->subMinutes(10),
        ]);
        $tCrashed = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -10071,
            'target_name_snapshot' => 'LPM Crashed Ambiguous',
            'status' => 'processing',
            'locked_at' => now()->utc()->subMinutes(5),
            'attempt_count' => 1,
        ]);
        $tNext = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -10072,
            'target_name_snapshot' => 'LPM Still Pending',
            'status' => 'pending',
        ]);

        Http::fake([
            '*/reconcile' => Http::response(['evidence' => 'inconclusive', 'sent_message_id' => null], 200),
        ]);

        $this->artisan('rajahemat:reconcile-targets')->assertExitCode(0);

        // Crashed target without proof -> needs_check (never false sent, never auto-retried!)
        $this->assertSame('needs_check', $tCrashed->fresh()->status);
        $this->assertSame(1, $tCrashed->fresh()->attempt_count);
        // Remaining pending target gets worker re-dispatched
        $this->assertSame('pending', $tNext->fresh()->status);
        Queue::assertPushed(ProcessAccountQueueJob::class, fn ($job) => $job->accountId === $acc->id);
    }

    public function test_chaos_7_vps_offline_past_schedule_reconciles_sent_still_scheduled_and_needs_check(): void
    {
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 10008, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 7770001,
            'source_message_id' => 80,
            'source_message_date' => now()->utc()->subHours(2),
            'source_caption_excerpt' => 'Promo Offline',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->subMinutes(10),
            'confirmed_at' => now()->utc()->subHours(2),
        ]);
        $tSent = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10081, 'target_name_snapshot' => 'LPM Published', 'status' => 'scheduled', 'scheduled_message_id' => 801]);
        $tStill = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10082, 'target_name_snapshot' => 'LPM Delayed', 'status' => 'scheduled', 'scheduled_message_id' => 802]);
        $tInconclusive = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10083, 'target_name_snapshot' => 'LPM Busy', 'status' => 'scheduled', 'scheduled_message_id' => 803]);

        Http::fake([
            '*/reconcile' => function ($req) {
                return match ((int) $req['chat_id']) {
                    -10081 => Http::response(['evidence' => 'confirmed_sent', 'sent_message_id' => 9801], 200),
                    -10082 => Http::response(['evidence' => 'still_scheduled', 'sent_message_id' => null], 200),
                    default => Http::response(['evidence' => 'inconclusive', 'sent_message_id' => null], 200),
                };
            },
        ]);

        $this->artisan('rajahemat:reconcile-targets')->assertExitCode(0);

        $this->assertSame('sent', $tSent->fresh()->status);
        $this->assertSame(9801, (int) $tSent->fresh()->sent_message_id);
        $this->assertSame('scheduled', $tStill->fresh()->status);
        $this->assertSame('needs_check', $tInconclusive->fresh()->status);
        $this->assertSame('EVIDENCE_INCONCLUSIVE', $tInconclusive->fresh()->error_code);
    }

    public function test_chaos_8_cancel_race_inconclusive_marks_needs_check_and_mixed_4_status_retry_copies_failed_only(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create([
            'label' => 'A',
            'auth_status' => 'ready',
            'telegram_user_id' => 10009,
            'store_bot_chat_id' => 7770001,
            'session_key_encrypted' => 'k',
        ]);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 7770001,
            'source_message_id' => 90,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Mixed',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->addMinutes(5),
            'confirmed_at' => now()->utc(),
        ]);

        $tSent = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10091, 'target_name_snapshot' => 'LPM Sent', 'status' => 'sent', 'sent_message_id' => 91]);
        $tCancelled = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10092, 'target_name_snapshot' => 'LPM Cancelled', 'status' => 'cancelled']);
        $tRace = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10093, 'target_name_snapshot' => 'LPM Race', 'status' => 'scheduled', 'scheduled_message_id' => 903]);
        $tFailed = DispatchTarget::create(['dispatch_id' => $dispatch->id, 'chat_id' => -10094, 'target_name_snapshot' => 'LPM Failed', 'status' => 'failed', 'error_code' => 'CHAT_WRITE_FORBIDDEN']);

        Http::fake([
            '*/scheduled/cancel' => Http::response(['cancelled' => false, 'already_missing' => true, 'error_code' => null], 200),
            '*/reconcile' => Http::response(['evidence' => 'inconclusive', 'sent_message_id' => null], 200),
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
        ]);

        // Cancel race with inconclusive proof -> needs_check
        $this->actingAs($this->owner)->post("/targets/{$tRace->id}/cancel")->assertRedirect();
        $this->assertSame('needs_check', $tRace->fresh()->status);

        // Retry mixed 4-status dispatch (sent, cancelled, needs_check, failed) -> strictly copies ONLY failed!
        $this->actingAs($this->owner)
            ->post("/dispatches/{$dispatch->id}/retry-failed", ['idempotency_key' => (string) Str::uuid()])
            ->assertRedirect();

        $child = Dispatch::where('parent_dispatch_id', $dispatch->id)->firstOrFail();
        $this->assertCount(1, $child->targets);
        $this->assertSame(-10094, (int) $child->targets->first()->chat_id);
        $this->assertSame('sent', $tSent->fresh()->status);
        $this->assertSame('cancelled', $tCancelled->fresh()->status);
        $this->assertSame('needs_check', $tRace->fresh()->status);
        $this->assertSame('failed', $tFailed->fresh()->status);
    }
}
