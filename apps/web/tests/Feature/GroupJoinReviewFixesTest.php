<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountJoinQueueJob;
use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\TdlibClient;
use App\Services\TelegramErrorPolicy;
use App\Services\TelegramLinkParser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GroupJoinReviewFixesTest extends TestCase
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
        ]);
    }

    public function test_c2_account_level_pacing_gate_prevents_multiple_job_chains_bypassing_30s_delay(): void
    {
        Queue::fake();
        $base = CarbonImmutable::parse('2026-12-02 07:00:00', 'UTC');
        $this->travelTo($base);

        $acc = TelegramAccount::create(['label' => 'Akun Pacing', 'auth_status' => 'ready', 'telegram_user_id' => 9101, 'session_key_encrypted' => 'k']);
        $b1 = GroupJoinBatch::create(['idempotency_key' => (string) Str::uuid(), 'total_links' => 1, 'total_accounts' => 1]);
        $b2 = GroupJoinBatch::create(['idempotency_key' => (string) Str::uuid(), 'total_links' => 1, 'total_accounts' => 1]);

        $i1 = GroupJoinItem::create([
            'group_join_batch_id' => $b1->id,
            'telegram_account_id' => $acc->id,
            'raw_link' => 'https://t.me/+BatchOne123',
            'normalized_link' => 'https://t.me/+BatchOne123',
            'link_kind' => 'invite_link',
            'status' => 'pending',
        ]);
        $i2 = GroupJoinItem::create([
            'group_join_batch_id' => $b2->id,
            'telegram_account_id' => $acc->id,
            'raw_link' => 'https://t.me/+BatchTwo123',
            'normalized_link' => 'https://t.me/+BatchTwo123',
            'link_kind' => 'invite_link',
            'status' => 'pending',
        ]);

        Http::fake([
            '*/chats/join-link' => Http::sequence()
                ->push(['outcome' => 'joined', 'chat_id' => -1001, 'chat_title' => 'LPM 1'], 200)
                ->push(['outcome' => 'joined', 'chat_id' => -1002, 'chat_title' => 'LPM 2'], 200),
        ]);

        // Chain 1 runs at T+0 -> succeeds and sets account-level pacing gate (>= 30s)
        (new ProcessAccountJoinQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('joined', $i1->fresh()->status);

        // Second independent chain fires at T+5s -> MUST NOT join yet (still within 30s anti-ban window!)
        $this->travelTo($base->addSeconds(5));
        (new ProcessAccountJoinQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('pending', $i2->fresh()->status);
        $this->assertSame(0, $i2->fresh()->attempt_count);

        // At T+65s (past max 60s window) -> proceeds cleanly
        $this->travelTo($base->addSeconds(65));
        (new ProcessAccountJoinQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('joined', $i2->fresh()->status);
    }

    public function test_i1_parser_enforces_5_char_min_username_equals_in_hash_fragment_and_joinchat_dedupe(): void
    {
        $parser = new TelegramLinkParser();

        // 1. 4-char username must be rejected (Telegram minimum is 5 chars)
        $rejected4Char = false;
        try {
            $parser->parse('@abcd');
        } catch (ValidationException) {
            $rejected4Char = true;
        }
        $this->assertTrue($rejected4Char, '4-character username should be rejected');

        // 2. Invite hash with =, #fragment stripped, and +Hash + joinchat/Hash deduplicated as one!
        $parsed = $parser->parse(implode("\n", [
            'https://t.me/+AbCdEf1234==',
            'https://t.me/joinchat/AbCdEf1234==',
            'https://t.me/lpm_valid_group#section',
        ]));

        $this->assertSame(1, $parsed['duplicates_removed']);
        $this->assertCount(2, $parsed['items']);
        $this->assertSame('https://t.me/lpm_valid_group', $parsed['items'][1]['normalized_link']);
    }

    public function test_i3_accounts_page_shows_pending_joins_and_sync_command_pauses_revoked_join_queue(): void
    {
        $owner = User::factory()->create();
        $acc = TelegramAccount::create([
            'label' => 'Akun Join Paused',
            'auth_status' => 'ready',
            'is_queue_paused' => true,
            'pause_reason' => 'peer_flood',
            'telegram_user_id' => 9201,
            'session_key_encrypted' => 'k1',
        ]);
        $batch = GroupJoinBatch::create(['idempotency_key' => (string) Str::uuid(), 'total_links' => 2, 'total_accounts' => 1]);
        GroupJoinItem::create([
            'group_join_batch_id' => $batch->id,
            'telegram_account_id' => $acc->id,
            'raw_link' => 'https://t.me/+One123456',
            'normalized_link' => 'https://t.me/+One123456',
            'link_kind' => 'invite_link',
            'status' => 'pending',
        ]);
        GroupJoinItem::create([
            'group_join_batch_id' => $batch->id,
            'telegram_account_id' => $acc->id,
            'raw_link' => 'https://t.me/+Two123456',
            'normalized_link' => 'https://t.me/+Two123456',
            'link_kind' => 'invite_link',
            'status' => 'pending',
        ]);

        // Accounts page should show 2 pending join items (not misleading "0 target Menunggu")
        $this->actingAs($owner)
            ->get('/accounts')
            ->assertOk()
            ->assertSee('2 antrean join');

        // SyncTdlibClientsCommand pauses revoked account that has pending join items
        $acc2 = TelegramAccount::create([
            'label' => 'Akun Sync Revoked',
            'auth_status' => 'ready',
            'is_queue_paused' => false,
            'telegram_user_id' => 9202,
            'session_key_encrypted' => 'k2',
        ]);
        GroupJoinItem::create([
            'group_join_batch_id' => $batch->id,
            'telegram_account_id' => $acc2->id,
            'raw_link' => 'https://t.me/+Three12345',
            'normalized_link' => 'https://t.me/+Three12345',
            'link_kind' => 'invite_link',
            'status' => 'pending',
        ]);

        Http::fake([
            '*/health' => Http::response(['status' => 'ok', 'active_accounts' => []], 200),
            "*/accounts/{$acc->id}/connect" => Http::response(['auth_status' => 'ready'], 200),
            "*/accounts/{$acc2->id}/connect" => Http::response(['auth_status' => 'revoked'], 200),
        ]);

        $this->artisan('rajahemat:sync-tdlib-clients')->assertExitCode(0);
        $this->assertTrue($acc2->fresh()->is_queue_paused);
        $this->assertSame('session_revoked', $acc2->fresh()->pause_reason);
    }

    public function test_i4_and_i5_transient_tdlib_restart_requeues_pending_and_channels_too_much_fails_all_batches(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'Akun Transient', 'auth_status' => 'ready', 'telegram_user_id' => 9301, 'session_key_encrypted' => 'k1']);
        $b1 = GroupJoinBatch::create(['idempotency_key' => (string) Str::uuid(), 'total_links' => 1, 'total_accounts' => 1]);
        $b2 = GroupJoinBatch::create(['idempotency_key' => (string) Str::uuid(), 'total_links' => 1, 'total_accounts' => 1]);

        $item1 = GroupJoinItem::create([
            'group_join_batch_id' => $b1->id,
            'telegram_account_id' => $acc->id,
            'raw_link' => 'https://t.me/+Restart123',
            'normalized_link' => 'https://t.me/+Restart123',
            'link_kind' => 'invite_link',
            'status' => 'pending',
        ]);
        $item2 = GroupJoinItem::create([
            'group_join_batch_id' => $b2->id,
            'telegram_account_id' => $acc->id,
            'raw_link' => 'https://t.me/+OtherBatch12',
            'normalized_link' => 'https://t.me/+OtherBatch12',
            'link_kind' => 'invite_link',
            'status' => 'pending',
        ]);

        // 1. Transient 404 (tdlib-service restarting before sync reconnects) -> stays pending with delay, NOT permanently failed
        Http::fake([
            '*/chats/join-link' => Http::sequence()
                ->push(['detail' => 'Account is not connected'], 404)
                ->push(['outcome' => 'failed', 'error_code' => 'CHANNELS_TOO_MUCH'], 200),
        ]);

        (new ProcessAccountJoinQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('pending', $item1->fresh()->status);
        $this->assertNotNull($item1->fresh()->next_retry_at);
        Queue::assertPushed(ProcessAccountJoinQueueJob::class);

        // 2. Once retry time passes and CHANNELS_TOO_MUCH returns -> fails pending items across BOTH b1 and b2!
        $item1->update(['next_retry_at' => now()->utc()->subSecond()]);
        (new ProcessAccountJoinQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('failed', $item1->fresh()->status);
        $this->assertSame('CHANNELS_TOO_MUCH', $item1->fresh()->error_code);
        $this->assertSame('failed', $item2->fresh()->status);
        $this->assertSame('CHANNELS_TOO_MUCH', $item2->fresh()->error_code);
    }
}
