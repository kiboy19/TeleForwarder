<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountJoinQueueJob;
use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\TelegramAccount;
use App\Services\AccountService;
use App\Services\TdlibClient;
use App\Services\TelegramErrorPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProcessAccountJoinQueueJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
            'rajahemat.join_pacing_min_sec' => 30,
            'rajahemat.join_pacing_max_sec' => 60,
            'rajahemat.join_error_pacing_min_sec' => 5,
            'rajahemat.join_error_pacing_max_sec' => 10,
        ]);
    }

    private function seedBatchWithLinks(TelegramAccount $acc, array $links): array
    {
        $batch = GroupJoinBatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'total_links' => count($links),
            'total_accounts' => 1,
        ]);

        $items = [];
        foreach ($links as $link) {
            $kind = str_contains($link, '/+') || str_contains($link, '/joinchat/')
                ? 'invite_link'
                : 'public_username';
            $items[] = GroupJoinItem::create([
                'group_join_batch_id' => $batch->id,
                'telegram_account_id' => $acc->id,
                'raw_link' => $link,
                'normalized_link' => $link,
                'link_kind' => $kind,
                'status' => 'pending',
            ]);
        }

        return [$batch, $items];
    }

    public function test_serial_join_handles_joined_already_member_join_request_and_per_link_error(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'Akun A', 'auth_status' => 'ready', 'telegram_user_id' => 8001, 'session_key_encrypted' => 'k']);
        [, $items] = $this->seedBatchWithLinks($acc, [
            'https://t.me/+Link1',
            'https://t.me/+Link2',
            'https://t.me/+Link3',
            'https://t.me/+Expired4',
        ]);

        Http::fake([
            '*/chats/join-link' => Http::sequence()
                ->push(['outcome' => 'joined', 'chat_id' => -1001, 'chat_title' => 'LPM 1', 'is_forum' => false], 200)
                ->push(['outcome' => 'already_member', 'chat_id' => -1002, 'chat_title' => 'LPM 2', 'is_forum' => false], 200)
                ->push(['outcome' => 'join_request_sent', 'chat_id' => null, 'chat_title' => 'LPM 3 Privat', 'is_forum' => false], 200)
                ->push(['outcome' => 'failed', 'error_code' => 'INVITE_HASH_EXPIRED'], 200),
        ]);

        for ($i = 0; $i < 4; $i++) {
            (new ProcessAccountJoinQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
            $this->travel(65)->seconds();
        }

        $this->assertSame('joined', $items[0]->fresh()->status);
        $this->assertSame('LPM 1', $items[0]->fresh()->resolved_chat_title);
        $this->assertSame('already_member', $items[1]->fresh()->status);
        $this->assertSame('join_request_sent', $items[2]->fresh()->status);
        $this->assertSame('failed', $items[3]->fresh()->status);
        $this->assertSame('INVITE_HASH_EXPIRED', $items[3]->fresh()->error_code);
        $this->assertFalse($acc->fresh()->is_queue_paused);
        Queue::assertPushed(ProcessAccountJoinQueueJob::class, 3);
    }

    public function test_flood_wait_uses_immutable_cooldown_and_resumes_after_expiry(): void
    {
        Queue::fake();
        $base = CarbonImmutable::parse('2026-12-02 06:00:00', 'UTC');
        $this->travelTo($base);

        $acc = TelegramAccount::create(['label' => 'Akun Flood', 'auth_status' => 'ready', 'telegram_user_id' => 8002, 'session_key_encrypted' => 'k']);
        [, $items] = $this->seedBatchWithLinks($acc, ['https://t.me/lpm_flood']);

        Http::fake([
            '*/chats/join-link' => Http::sequence()
                ->push(['outcome' => 'failed', 'error_code' => 'FLOOD_WAIT', 'retry_after_seconds' => 60], 200)
                ->push(['outcome' => 'joined', 'chat_id' => -1009, 'chat_title' => 'LPM Ok'], 200),
        ]);

        (new ProcessAccountJoinQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('pending', $items[0]->fresh()->status);
        $this->assertTrue($acc->fresh()->cooldown_until->equalTo($base->addSeconds(65)));
        $this->assertTrue($items[0]->fresh()->next_retry_at->equalTo($base->addSeconds(65)));

        // Still inside cooldown at +30s -> must NOT call tdlib again
        $this->travelTo($base->addSeconds(30));
        (new ProcessAccountJoinQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame(1, $items[0]->fresh()->attempt_count);

        // Past cooldown at +70s -> succeeds!
        $this->travelTo($base->addSeconds(70));
        (new ProcessAccountJoinQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('joined', $items[0]->fresh()->status);
    }

    public function test_channels_too_much_fails_remaining_items_and_peer_flood_pauses_account_with_resume_cancel(): void
    {
        Queue::fake();
        $accFull = TelegramAccount::create(['label' => 'Akun Full', 'auth_status' => 'ready', 'telegram_user_id' => 8003, 'session_key_encrypted' => 'k1']);
        [, $fullItems] = $this->seedBatchWithLinks($accFull, ['https://t.me/+A1', 'https://t.me/+A2']);

        $accFlood = TelegramAccount::create(['label' => 'Akun PeerFlood', 'auth_status' => 'ready', 'telegram_user_id' => 8004, 'session_key_encrypted' => 'k2']);
        [, $pfItems] = $this->seedBatchWithLinks($accFlood, ['https://t.me/+B1', 'https://t.me/+B2']);

        Http::fake([
            "*/accounts/{$accFull->id}/chats/join-link" => Http::response(['outcome' => 'failed', 'error_code' => 'CHANNELS_TOO_MUCH'], 200),
            "*/accounts/{$accFlood->id}/chats/join-link" => Http::response(['outcome' => 'failed', 'error_code' => 'PEER_FLOOD'], 200),
        ]);

        (new ProcessAccountJoinQueueJob($accFull->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('failed', $fullItems[0]->fresh()->status);
        $this->assertSame('failed', $fullItems[1]->fresh()->status);
        $this->assertSame('CHANNELS_TOO_MUCH', $fullItems[1]->fresh()->error_code);

        (new ProcessAccountJoinQueueJob($accFlood->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('failed', $pfItems[0]->fresh()->status);
        $this->assertSame('pending', $pfItems[1]->fresh()->status);
        $this->assertTrue($accFlood->fresh()->is_queue_paused);

        // Resume paused queue dispatches ProcessAccountJoinQueueJob for pending join items
        app(AccountService::class)->resumePausedQueue($accFlood->fresh());
        Queue::assertPushed(ProcessAccountJoinQueueJob::class, fn ($j) => $j->accountId === $accFlood->id);

        // Cancel paused queue also cancels pending join items
        $accFlood->update(['is_queue_paused' => true]);
        $cancelled = app(AccountService::class)->cancelPausedQueue($accFlood->fresh());
        $this->assertSame(1, $cancelled);
        $this->assertSame('cancelled', $pfItems[1]->fresh()->status);
    }

    public function test_shared_account_lock_contention_redispatches_and_stale_processing_recovers(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'Akun Lock', 'auth_status' => 'ready', 'telegram_user_id' => 8005, 'session_key_encrypted' => 'k']);
        [, $items] = $this->seedBatchWithLinks($acc, ['https://t.me/+Stuck1', 'https://t.me/+Next2']);

        // Hold shared tg_account lock (simulating active forward job) -> join job re-dispatches with delay
        $lock = Cache::lock("tg_account:{$acc->id}", 30);
        $this->assertTrue($lock->get());
        try {
            (new ProcessAccountJoinQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        } finally {
            $lock->release();
        }
        Queue::assertPushed(ProcessAccountJoinQueueJob::class, fn ($j) => $j->accountId === $acc->id);

        // Stuck processing join item (>2m) recovered by reconcile command and remaining pending re-dispatched
        Queue::fake();
        $items[0]->update(['status' => 'processing', 'locked_at' => now()->utc()->subMinutes(4)]);
        $this->artisan('rajahemat:reconcile-targets')->assertExitCode(0);

        $this->assertSame('failed', $items[0]->fresh()->status);
        $this->assertSame('JOIN_INTERRUPTED', $items[0]->fresh()->error_code);
        $this->assertSame('pending', $items[1]->fresh()->status);
        Queue::assertPushed(ProcessAccountJoinQueueJob::class, fn ($j) => $j->accountId === $acc->id);
    }
}
