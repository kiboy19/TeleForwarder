<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Services\TdlibClient;
use App\Services\TelegramErrorPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProcessAccountQueueJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
            'rajahemat.pacing_immediate_min_sec' => 3,
            'rajahemat.pacing_immediate_max_sec' => 5,
            'rajahemat.pacing_scheduled_min_sec' => 1,
            'rajahemat.pacing_scheduled_max_sec' => 2,
        ]);
    }

    private function seedDispatchWithTargets(TelegramAccount $acc, string $mode, ?\Carbon\CarbonInterface $schedUtc, int $count = 2): array
    {
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 9001,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo',
            'mode' => $mode,
            'scheduled_for_utc' => $schedUtc,
            'confirmed_at' => now()->utc(),
        ]);
        $targets = [];
        for ($i = 1; $i <= $count; $i++) {
            $targets[] = DispatchTarget::create([
                'dispatch_id' => $dispatch->id,
                'chat_id' => -1001000000000 - $i,
                'target_name_snapshot' => "LPM {$i}",
                'status' => 'pending',
            ]);
        }

        return [$dispatch, $targets];
    }

    public function test_flood_wait_sets_cooldown_and_returns_target_to_pending(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);
        [, $targets] = $this->seedDispatchWithTargets($acc, 'immediate', null, 1);

        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => Http::response([
                'accepted' => false,
                'error_code' => 'FLOOD_WAIT',
                'retry_after_seconds' => 45,
                'error_detail' => 'FLOOD_WAIT_45',
            ], 200),
        ]);

        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));

        $acc->refresh();
        $t = $targets[0]->fresh();
        $this->assertSame('pending', $t->status);
        $this->assertNotNull($acc->cooldown_until);
        $this->assertNotNull($t->next_retry_at);
        Queue::assertPushed(ProcessAccountQueueJob::class);
    }

    public function test_per_group_error_continues_to_next_target_and_peer_flood_pauses_account(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);
        [, $targets] = $this->seedDispatchWithTargets($acc, 'immediate', null, 2);

        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => Http::sequence()
                ->push(['accepted' => false, 'error_code' => 'CHAT_WRITE_FORBIDDEN', 'error_detail' => 'No permission'], 200)
                ->push(['accepted' => false, 'error_code' => 'PEER_FLOOD'], 200),
        ]);

        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));

        $this->assertSame('failed', $targets[0]->fresh()->status);
        $this->assertSame('CHAT_WRITE_FORBIDDEN', $targets[0]->fresh()->error_code);
        $this->assertSame('pending', $targets[1]->fresh()->status);
        $this->assertFalse($acc->fresh()->is_queue_paused);
        Queue::assertPushed(ProcessAccountQueueJob::class);

        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('failed', $targets[1]->fresh()->status);
        $this->assertTrue($acc->fresh()->is_queue_paused);
        $this->assertSame('peer_flood', $acc->fresh()->pause_reason);
    }

    public function test_expired_schedule_fails_without_calling_forward(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);
        [, $schedTargets] = $this->seedDispatchWithTargets($acc, 'scheduled', now()->utc()->subSeconds(5), 1);

        Http::fake();
        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('failed', $schedTargets[0]->fresh()->status);
        $this->assertSame('SCHEDULE_TIME_PASSED', $schedTargets[0]->fresh()->error_code);
        Http::assertNothingSent();
    }

    public function test_connection_timeout_during_forward_marks_needs_check_without_auto_retry(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);
        [, $nowTargets] = $this->seedDispatchWithTargets($acc, 'immediate', null, 1);

        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => fn () => throw new ConnectionException('Timeout after send'),
        ]);

        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('needs_check', $nowTargets[0]->fresh()->status);
    }
}
