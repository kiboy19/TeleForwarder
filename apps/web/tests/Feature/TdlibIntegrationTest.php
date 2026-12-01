<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Services\TdlibClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TdlibIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tdlib_client_sends_internal_token_header_and_parses_response(): void
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'secret-internal-tok',
        ]);

        Http::fake([
            'http://tdlib-service:8000/accounts/*/connect' => Http::response([
                'auth_status' => 'awaiting_phone',
                'telegram_user_id' => null,
                'username' => null,
            ], 200),
        ]);

        $client = app(TdlibClient::class);
        $res = $client->connect((string) Str::uuid(), 'a2V5');

        $this->assertSame('awaiting_phone', $res['auth_status']);
        Http::assertSent(fn ($req) => $req->hasHeader('X-Internal-Token', 'secret-internal-tok'));
    }

    public function test_webhook_rejects_invalid_signature_and_stale_timestamp(): void
    {
        config(['rajahemat.tdlib_webhook_secret' => 'whsec_123']);
        $account = TelegramAccount::create([
            'label' => 'Akun A',
            'auth_status' => 'ready',
            'session_key_encrypted' => 'k1',
        ]);

        $raw = json_encode([
            'event' => 'auth_state_changed',
            'account_id' => $account->id,
            'payload' => ['auth_status' => 'revoked'],
        ]);

        // Bad signature -> 401
        $now = (string) time();
        $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $now,
            'HTTP_X_SIGNATURE_256' => 'deadbeef',
        ], $raw)->assertStatus(401);

        // Stale timestamp (61s old) with valid signature -> 401
        $staleTs = (string) (time() - 61);
        $staleSig = hash_hmac('sha256', "{$staleTs}.{$raw}", 'whsec_123');
        $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $staleTs,
            'HTTP_X_SIGNATURE_256' => $staleSig,
        ], $raw)->assertStatus(401);

        // Tampered body with original signature -> 401
        $goodSig = hash_hmac('sha256', "{$now}.{$raw}", 'whsec_123');
        $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $now,
            'HTTP_X_SIGNATURE_256' => $goodSig,
        ], $raw.' ')->assertStatus(401);

        $this->assertSame('ready', $account->fresh()->auth_status);
    }

    public function test_valid_revoked_webhook_updates_only_affected_account_and_pauses_pending_queue(): void
    {
        config(['rajahemat.tdlib_webhook_secret' => 'whsec_123']);
        $accA = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k1']);
        $accB = TelegramAccount::create(['label' => 'B', 'auth_status' => 'ready', 'session_key_encrypted' => 'k2']);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $accA->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 1001,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'pending',
        ]);

        $raw = json_encode([
            'event' => 'auth_state_changed',
            'account_id' => $accA->id,
            'payload' => ['auth_status' => 'revoked', 'telegram_user_id' => null, 'username' => null],
        ]);
        $ts = (string) time();
        $sig = hash_hmac('sha256', "{$ts}.{$raw}", 'whsec_123');

        $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_SIGNATURE_256' => $sig,
        ], $raw)->assertOk();

        $accA->refresh();
        $accB->refresh();
        $this->assertSame('revoked', $accA->auth_status);
        $this->assertTrue($accA->is_queue_paused);
        $this->assertSame('session_revoked', $accA->pause_reason);
        $this->assertSame('ready', $accB->auth_status);
        $this->assertFalse($accB->is_queue_paused);
    }
}
