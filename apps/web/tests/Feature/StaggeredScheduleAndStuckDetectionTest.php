<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\DispatchCancellationService;
use App\Services\DispatchReconciler;
use App\Services\TdlibClient;
use App\Services\TelegramErrorPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class StaggeredScheduleAndStuckDetectionTest extends TestCase
{
    use RefreshDatabase;

    private function seedAccount(): array
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
            'rajahemat.tdlib_webhook_secret' => 'whsec',
            'rajahemat.scheduled_stuck_minutes' => 15,
        ]);

        $owner = User::factory()->create();
        $acc = TelegramAccount::create([
            'label' => 'Akun Uji',
            'auth_status' => 'ready',
            'telegram_user_id' => 99112233,
            'store_bot_chat_id' => 777000123456,
            'session_key_encrypted' => 'k',
        ]);

        $g1 = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1001111111111,
            'chat_title' => 'LPM 1',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $g2 = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1002222222222,
            'chat_title' => 'LPM 2',
            'is_forum' => false,
            'is_active' => true,
        ]);

        return [$owner, $acc, $g1, $g2];
    }

    public function test_worker_prioritizes_immediate_then_earliest_per_target_scheduled_time_and_forwards_target_timestamp(): void
    {
        Queue::fake();
        [$owner, $acc, $g1, $g2] = $this->seedAccount();

        $now = CarbonImmutable::now('UTC');
        $laterTargetTime = $now->addHours(3);
        $soonerTargetTime = $now->addHours(1);

        // Create a scheduled dispatch first with two targets: target A (later) and target B (sooner)
        $schedDispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 9001,
            'source_message_date' => $now,
            'source_caption_excerpt' => 'Promo Stagger',
            'mode' => 'scheduled',
            'scheduled_for_utc' => $soonerTargetTime,
            'confirmed_at' => $now,
        ]);

        $laterTarget = DispatchTarget::create([
            'dispatch_id' => $schedDispatch->id,
            'saved_group_id' => $g1->id,
            'chat_id' => $g1->chat_id,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'pending',
            'scheduled_for_utc' => $laterTargetTime,
        ]);

        $soonerTarget = DispatchTarget::create([
            'dispatch_id' => $schedDispatch->id,
            'saved_group_id' => $g2->id,
            'chat_id' => $g2->chat_id,
            'target_name_snapshot' => 'LPM 2',
            'status' => 'pending',
            'scheduled_for_utc' => $soonerTargetTime,
        ]);

        // Create an immediate dispatch AFTER the scheduled one; worker must claim immediate FIRST
        $immDispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 9002,
            'source_message_date' => $now,
            'source_caption_excerpt' => 'Promo Segera',
            'mode' => 'immediate',
            'scheduled_for_utc' => null,
            'confirmed_at' => $now,
        ]);

        $immTarget = DispatchTarget::create([
            'dispatch_id' => $immDispatch->id,
            'saved_group_id' => $g1->id,
            'chat_id' => $g1->chat_id,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'pending',
        ]);

        $forwardPayloads = [];
        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/777000123456/messages/*/verify' => Http::response([
                'exists' => true,
                'can_be_forwarded' => true,
                'has_photo' => true,
            ], 200),
            'http://tdlib-service:8000/accounts/*/forward' => function ($request) use (&$forwardPayloads) {
                $body = $request->data();
                $forwardPayloads[] = $body;

                return Http::response([
                    'accepted' => true,
                    'temp_message_id' => 1000 + count($forwardPayloads),
                    'scheduled_message_id' => isset($body['schedule_date_utc']) ? (5000 + count($forwardPayloads)) : null,
                ], 200);
            },
        ]);

        $job = new ProcessAccountQueueJob($acc->id);
        $job->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $job->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $job->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));

        $this->assertCount(3, $forwardPayloads);
        // 1st claimed: immediate dispatch
        $this->assertSame(9002, $forwardPayloads[0]['message_id']);
        $this->assertNull($forwardPayloads[0]['schedule_date_utc'] ?? null);
        // 2nd claimed: sooner per-target scheduled_for_utc (g2)
        $this->assertSame($g2->chat_id, $forwardPayloads[1]['to_chat_id']);
        $this->assertSame($soonerTargetTime->getTimestamp(), $forwardPayloads[1]['schedule_date_utc']);
        // 3rd claimed: later per-target scheduled_for_utc (g1)
        $this->assertSame($g1->chat_id, $forwardPayloads[2]['to_chat_id']);
        $this->assertSame($laterTargetTime->getTimestamp(), $forwardPayloads[2]['schedule_date_utc']);
        $this->assertSame('scheduled', $soonerTarget->fresh()->status);
        $this->assertSame('scheduled', $laterTarget->fresh()->status);
        $this->assertSame('processing', $immTarget->fresh()->status);
    }

    public function test_webhook_scheduled_published_matches_staggered_target_beyond_dispatch_base_window(): void
    {
        [, $acc, $g1] = $this->seedAccount();
        $now = CarbonImmutable::now('UTC');

        // Dispatch base is 20 minutes earlier, but this staggered target is scheduled for $now
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 9001,
            'source_message_date' => $now->subHour(),
            'source_caption_excerpt' => 'Promo Staggered Window Check',
            'mode' => 'scheduled',
            'scheduled_for_utc' => $now->subMinutes(20),
            'confirmed_at' => $now->subHour(),
        ]);

        $target = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'saved_group_id' => $g1->id,
            'chat_id' => $g1->chat_id,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'scheduled',
            'scheduled_message_id' => 88001,
            'scheduled_for_utc' => $now,
        ]);

        $body = json_encode([
            'event' => 'scheduled_message_published',
            'account_id' => $acc->id,
            'payload' => [
                'chat_id' => $g1->chat_id,
                'message_id' => 99001,
                'topic_id' => null,
                'date_utc' => $now->getTimestamp(),
                'caption' => 'Promo Staggered Window Check',
            ],
        ], JSON_THROW_ON_ERROR);
        $ts = (string) time();
        $sig = hash_hmac('sha256', "{$ts}.{$body}", 'whsec');

        $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_SIGNATURE_256' => $sig,
        ], $body)->assertOk();

        $target->refresh();
        $this->assertSame('sent', $target->status);
        $this->assertSame(99001, $target->sent_message_id);
    }

    public function test_reconcile_marks_still_scheduled_overdue_over_15_minutes_as_needs_check_and_supports_cancel_and_race(): void
    {
        [$owner, $acc, $g1, $g2] = $this->seedAccount();
        $now = CarbonImmutable::now('UTC');

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 9001,
            'source_message_date' => $now->subHours(2),
            'source_caption_excerpt' => 'Promo Tertahan',
            'mode' => 'scheduled',
            'scheduled_for_utc' => $now->subMinutes(25),
            'confirmed_at' => $now->subHours(2),
        ]);

        $stuckTarget1 = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'saved_group_id' => $g1->id,
            'chat_id' => $g1->chat_id,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'scheduled',
            'scheduled_message_id' => 77001,
            'scheduled_for_utc' => $now->subMinutes(20),
        ]);

        $stuckTarget2 = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'saved_group_id' => $g2->id,
            'chat_id' => $g2->chat_id,
            'target_name_snapshot' => 'LPM 2',
            'status' => 'scheduled',
            'scheduled_message_id' => 77002,
            'scheduled_for_utc' => $now->subMinutes(20),
        ]);

        Http::fake([
            'http://tdlib-service:8000/accounts/*/reconcile' => Http::sequence()
                ->push(['evidence' => 'still_scheduled', 'sent_message_id' => null], 200)
                ->push(['evidence' => 'still_scheduled', 'sent_message_id' => null], 200)
                ->push(['evidence' => 'confirmed_sent', 'sent_message_id' => 555002], 200),
            'http://tdlib-service:8000/accounts/*/scheduled/cancel' => Http::sequence()
                ->push(['cancelled' => true, 'already_missing' => false, 'error_code' => null], 200)
                ->push(['cancelled' => false, 'already_missing' => true, 'error_code' => null], 200),
        ]);

        $reconciler = app(DispatchReconciler::class);
        $reconciler->reconcile($stuckTarget1, 50);
        $reconciler->reconcile($stuckTarget2, 50);

        $stuckTarget1->refresh();
        $stuckTarget2->refresh();

        $this->assertSame('needs_check', $stuckTarget1->status);
        $this->assertSame('SCHEDULE_STUCK_IN_TELEGRAM', $stuckTarget1->error_code);
        $this->assertSame('needs_check', $stuckTarget2->status);
        $this->assertSame('SCHEDULE_STUCK_IN_TELEGRAM', $stuckTarget2->error_code);

        // /dispatches/{id} shows Cancel button for SCHEDULE_STUCK_IN_TELEGRAM targets
        $this->actingAs($owner)
            ->get(route('dispatches.show', $dispatch))
            ->assertOk()
            ->assertSee('Batalkan');

        // Cancelling stuckTarget1 succeeds -> cancelled
        $canceller = app(DispatchCancellationService::class);
        $after1 = $canceller->cancelTarget($stuckTarget1);
        $this->assertSame('cancelled', $after1->status);

        // Cancelling stuckTarget2 hits already_missing=true -> reconciles -> confirmed_sent -> sent!
        $after2 = $canceller->cancelTarget($stuckTarget2);
        $this->assertSame('sent', $after2->status);
        $this->assertSame(555002, $after2->sent_message_id);
    }

    public function test_reconcile_command_skips_staggered_targets_not_yet_due(): void
    {
        [, $acc, $g1, $g2] = $this->seedAccount();
        $now = CarbonImmutable::now('UTC');

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 9001,
            'source_message_date' => $now->subHour(),
            'source_caption_excerpt' => 'Promo Sebar',
            'mode' => 'scheduled',
            'scheduled_for_utc' => $now->subMinutes(5),
            'confirmed_at' => $now->subHour(),
        ]);

        $dueTarget = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'saved_group_id' => $g1->id,
            'chat_id' => $g1->chat_id,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'scheduled',
            'scheduled_message_id' => 77010,
            'scheduled_for_utc' => $now->subMinutes(2),
        ]);

        $futureStaggeredTarget = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'saved_group_id' => $g2->id,
            'chat_id' => $g2->chat_id,
            'target_name_snapshot' => 'LPM 2',
            'status' => 'scheduled',
            'scheduled_message_id' => 77011,
            'scheduled_for_utc' => $now->addMinutes(10),
        ]);

        $reconciledChats = [];
        Http::fake([
            'http://tdlib-service:8000/accounts/*/reconcile' => function ($request) use (&$reconciledChats) {
                $reconciledChats[] = $request->data()['chat_id'];

                return Http::response(['evidence' => 'confirmed_sent', 'sent_message_id' => 90123], 200);
            },
        ]);

        $this->artisan('rajahemat:reconcile-targets')->assertExitCode(0);

        $this->assertSame([$g1->chat_id], $reconciledChats);
        $this->assertSame('sent', $dueTarget->fresh()->status);
        $this->assertSame('scheduled', $futureStaggeredTarget->fresh()->status);
    }
}
