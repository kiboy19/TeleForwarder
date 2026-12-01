<?php

namespace Tests\Feature;

use App\Exceptions\TdlibServiceException;
use App\Logging\RedactSensitiveProcessor;
use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\TdlibClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

class Stage2ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok-test',
            'rajahemat.tdlib_webhook_secret' => 'whsec_test',
        ]);
    }

    public function test_c1_mask_phone_handles_7_and_8_char_numbers_safely(): void
    {
        Http::fake([
            'http://tdlib-service:8000/accounts/*/auth/phone' => Http::response(['auth_status' => 'awaiting_code'], 200),
        ]);

        $acc7 = TelegramAccount::create(['label' => 'A7', 'auth_status' => 'awaiting_phone', 'session_key_encrypted' => 'k1']);
        $acc8 = TelegramAccount::create(['label' => 'A8', 'auth_status' => 'awaiting_phone', 'session_key_encrypted' => 'k2']);

        $this->actingAs($this->owner)
            ->post("/accounts/{$acc7->id}/auth/phone", ['phone_number' => '+628123'])
            ->assertRedirect();
        $this->assertSame('awaiting_code', $acc7->fresh()->auth_status);
        $this->assertStringContainsString('*', (string) $acc7->fresh()->phone_number_masked);

        $this->actingAs($this->owner)
            ->post("/accounts/{$acc8->id}/auth/phone", ['phone_number' => '+6281234'])
            ->assertRedirect();
        $this->assertNotSame('+6281234', $acc8->fresh()->phone_number_masked);
        $this->assertStringContainsString('*', (string) $acc8->fresh()->phone_number_masked);
    }

    public function test_c3_tdlib_connection_exception_is_wrapped_and_log_processor_redacts_secrets(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Connection refused');
        });

        try {
            app(TdlibClient::class)->submitCode((string) Str::uuid(), '98765');
            $this->fail('Expected TdlibServiceException');
        } catch (TdlibServiceException $e) {
            $this->assertSame('TDLIB_UNREACHABLE', $e->errorCode);
            $this->assertSame(503, $e->statusCode);
        }

        $processor = new RedactSensitiveProcessor();
        $record = new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel: 'test',
            level: Level::Error,
            message: 'auth failed',
            context: [
                'code' => '98765',
                'password' => 'my-secret-2fa',
                'nested' => [
                    'encryption_key_b64' => 'c2VjcmV0',
                    'X-Internal-Token' => 'tok-123',
                    'safe' => 'ok',
                ],
            ],
        );
        $processed = $processor($record);
        $this->assertSame('[REDACTED]', $processed->context['code']);
        $this->assertSame('[REDACTED]', $processed->context['password']);
        $this->assertSame('[REDACTED]', $processed->context['nested']['encryption_key_b64']);
        $this->assertSame('[REDACTED]', $processed->context['nested']['X-Internal-Token']);
        $this->assertSame('ok', $processed->context['nested']['safe']);
    }

    public function test_i1_archived_telegram_user_can_be_re_added_and_active_duplicate_is_rejected_cleanly(): void
    {
        // Archived account keeps telegram_user_id=999001 in history
        TelegramAccount::create([
            'label' => 'Old Archived',
            'telegram_user_id' => 999001,
            'auth_status' => 'disconnected',
            'session_key_encrypted' => 'k-old',
            'archived_at' => now()->utc(),
        ]);

        Http::fake([
            'http://tdlib-service:8000/accounts/*/auth/password' => Http::response([
                'auth_status' => 'ready',
                'telegram_user_id' => 999001,
                'username' => 'readded_user',
            ], 200),
            'http://tdlib-service:8000/accounts/*/logout' => Http::response(['logged_out' => true], 200),
        ]);

        // Re-adding the archived Telegram user into a new active card must succeed!
        $readded = TelegramAccount::create([
            'label' => 'Re-added Active',
            'auth_status' => 'awaiting_password',
            'session_key_encrypted' => 'k-new',
        ]);
        $this->actingAs($this->owner)
            ->post("/accounts/{$readded->id}/auth/password", ['password' => 'pw'])
            ->assertRedirect('/accounts');
        $this->assertSame(999001, (int) $readded->fresh()->telegram_user_id);

        // Logging the SAME active telegram_user_id into a second active card must NOT 500!
        $dup = TelegramAccount::create([
            'label' => 'Duplicate Active',
            'auth_status' => 'awaiting_password',
            'session_key_encrypted' => 'k-dup',
        ]);
        $this->actingAs($this->owner)
            ->post("/accounts/{$dup->id}/auth/password", ['password' => 'pw'])
            ->assertSessionHasErrors('password');
        $this->assertNull($dup->fresh()->telegram_user_id);
    }

    public function test_i3_webhook_rejects_non_uuid_and_freezes_queue_on_unexpected_disconnect(): void
    {
        // Non-UUID account_id must not throw 500
        $badRaw = json_encode(['event' => 'auth_state_changed', 'account_id' => 'not-a-uuid', 'payload' => ['auth_status' => 'revoked']]);
        $ts = (string) time();
        $badSig = hash_hmac('sha256', "{$ts}.{$badRaw}", 'whsec_test');
        $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_SIGNATURE_256' => $badSig,
        ], $badRaw)->assertStatus(400);

        // Unexpected disconnected from ready must pause pending queue
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 10,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM',
            'status' => 'pending',
        ]);

        $raw = json_encode(['event' => 'auth_state_changed', 'account_id' => $acc->id, 'payload' => ['auth_status' => 'disconnected']]);
        $sig = hash_hmac('sha256', "{$ts}.{$raw}", 'whsec_test');
        $this->call('POST', '/internal/tdlib/events', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TIMESTAMP' => $ts,
            'HTTP_X_SIGNATURE_256' => $sig,
        ], $raw)->assertOk();

        $acc->refresh();
        $this->assertSame('disconnected', $acc->auth_status);
        $this->assertTrue($acc->is_queue_paused);
    }

    public function test_i4_sync_command_does_not_downgrade_ready_on_connecting_and_retries_error_health(): void
    {
        $accSlow = TelegramAccount::create(['label' => 'Slow', 'auth_status' => 'ready', 'session_key_encrypted' => 'k1']);
        $accErrored = TelegramAccount::create(['label' => 'Err', 'auth_status' => 'ready', 'session_key_encrypted' => 'k2']);

        $called = [];
        Http::fake([
            'http://tdlib-service:8000/health' => Http::response([
                'status' => 'ok',
                'active_accounts' => [
                    ['account_id' => $accErrored->id, 'auth_status' => 'error'],
                ],
            ], 200),
            'http://tdlib-service:8000/accounts/*/connect' => function ($req) use (&$called) {
                preg_match('#/accounts/([^/]+)/connect#', $req->url(), $m);
                $called[] = $m[1];

                return Http::response(['auth_status' => 'connecting'], 200);
            },
        ]);

        $this->artisan('rajahemat:sync-tdlib-clients')->assertExitCode(0);

        $this->assertEqualsCanonicalizing([$accSlow->id, $accErrored->id], $called);
        $this->assertSame('ready', $accSlow->fresh()->auth_status);
        $this->assertSame('ready', $accErrored->fresh()->auth_status);
    }

    public function test_i5_failed_create_leaves_no_orphan_and_resume_requires_ready_status(): void
    {
        Http::fake([
            'http://tdlib-service:8000/accounts/*/connect' => Http::response(['detail' => 'TDLib unreachable'], 503),
        ]);

        $this->actingAs($this->owner)
            ->post('/accounts', ['label' => 'Orphan Test'])
            ->assertSessionHasErrors('label');
        $this->assertDatabaseMissing('telegram_accounts', ['label' => 'Orphan Test']);

        // Cannot resume queue while account is revoked
        $revoked = TelegramAccount::create([
            'label' => 'Revoked',
            'auth_status' => 'revoked',
            'is_queue_paused' => true,
            'pause_reason' => 'session_revoked',
            'session_key_encrypted' => 'k',
        ]);
        $this->actingAs($this->owner)
            ->post("/accounts/{$revoked->id}/resume-queue")
            ->assertSessionHasErrors('account');
        $this->assertTrue($revoked->fresh()->is_queue_paused);
    }

    public function test_i6_topic_id_zero_normalizes_to_null_and_clears_topic_title(): void
    {
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);

        $this->actingAs($this->owner)->post("/accounts/{$acc->id}/groups", [
            'chat_id' => -1001987654321,
            'topic_id' => 0,
            'chat_title' => 'LPM Biasa',
            'topic_title' => 'Stale Topic Title',
            'is_forum' => false,
        ])->assertRedirect();

        $saved = SavedGroup::where('telegram_account_id', $acc->id)->firstOrFail();
        $this->assertNull($saved->topic_id);
        $this->assertNull($saved->topic_title);
    }
}
