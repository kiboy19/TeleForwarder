<?php

namespace Tests\Feature;

use App\Jobs\ReconcileDispatchTargetJob;
use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebhookAndReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function postSignedWebhook(array $body): \Illuminate\Testing\TestResponse
    {
        config(['rajahemat.tdlib_webhook_secret' => 'whsec_test']);
        $raw = json_encode($body);
        $ts = (string) time();
        $sig = hash_hmac('sha256', "{$ts}.{$raw}", 'whsec_test');

        return $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_SIGNATURE_256' => $sig,
        ], $raw);
    }

    public function test_webhooks_update_send_succeeded_and_protect_terminal_states(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 9001, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 50,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->addMinutes(10),
            'confirmed_at' => now()->utc(),
        ]);
        $target = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'processing',
            'temp_telegram_message_id' => 500001,
        ]);

        $this->postSignedWebhook([
            'event' => 'message_send_succeeded',
            'account_id' => $acc->id,
            'payload' => [
                'chat_id' => -1001987654321,
                'old_message_id' => 500001,
                'new_message_id' => 880001,
                'is_scheduled' => true,
            ],
        ])->assertOk();

        $target->refresh();
        $this->assertSame('scheduled', $target->status);
        $this->assertSame(880001, (int) $target->scheduled_message_id);

        $this->postSignedWebhook([
            'event' => 'scheduled_message_deleted',
            'account_id' => $acc->id,
            'payload' => ['chat_id' => -1001987654321, 'message_ids' => [880001]],
        ])->assertOk();
        $this->assertSame('scheduled', $target->fresh()->status);
        Queue::assertPushed(ReconcileDispatchTargetJob::class);

        $target->update(['status' => 'cancelled', 'completed_at' => now()->utc()]);
        $this->postSignedWebhook([
            'event' => 'message_send_succeeded',
            'account_id' => $acc->id,
            'payload' => [
                'chat_id' => -1001987654321,
                'old_message_id' => 500001,
                'new_message_id' => 880099,
                'is_scheduled' => false,
            ],
        ])->assertOk();
        $this->assertSame('cancelled', $target->fresh()->status);
    }

    public function test_reconcile_command_marks_confirmed_sent_vs_inconclusive_needs_check(): void
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'telegram_user_id' => 9001, 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 50,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'PROMO RAJAHEMAT',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->subMinutes(3),
            'confirmed_at' => now()->utc()->subMinutes(10),
        ]);
        $tSent = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Sent',
            'status' => 'scheduled',
            'scheduled_message_id' => 7701,
        ]);
        $tMissing = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1002222222222,
            'target_name_snapshot' => 'LPM Busy',
            'status' => 'scheduled',
            'scheduled_message_id' => 7702,
        ]);

        Http::fake([
            '*/reconcile' => function ($req) {
                if ((int) $req['chat_id'] === -1001987654321) {
                    return Http::response(['evidence' => 'confirmed_sent', 'sent_message_id' => 9991], 200);
                }

                return Http::response(['evidence' => 'inconclusive', 'sent_message_id' => null], 200);
            },
        ]);

        $this->artisan('rajahemat:reconcile-targets')->assertExitCode(0);

        $this->assertSame('sent', $tSent->fresh()->status);
        $this->assertSame(9991, (int) $tSent->fresh()->sent_message_id);
        $this->assertSame('needs_check', $tMissing->fresh()->status);
    }
}
