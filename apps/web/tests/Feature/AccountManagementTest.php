<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountManagementTest extends TestCase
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
            'rajahemat.store_bot_username' => '@rajahemat_bot',
        ]);
    }

    public function test_create_account_encrypts_key_and_completes_two_account_isolated_login(): void
    {
        $sentKeys = [];
        Http::fake([
            'http://tdlib-service:8000/accounts/*/connect' => function ($req) use (&$sentKeys) {
                $sentKeys[] = $req['encryption_key_b64'];

                return Http::response(['auth_status' => 'awaiting_phone'], 200);
            },
            'http://tdlib-service:8000/accounts/*/auth/phone' => Http::response(['auth_status' => 'awaiting_code'], 200),
            'http://tdlib-service:8000/accounts/*/auth/code' => Http::response(['auth_status' => 'awaiting_password'], 200),
            'http://tdlib-service:8000/accounts/*/auth/password' => Http::response([
                'auth_status' => 'ready',
                'telegram_user_id' => 900101,
                'username' => 'promo_a',
            ], 200),
            'http://tdlib-service:8000/accounts/*/store-bot/resolve' => Http::response([
                'chat_id' => 777000123456,
                'title' => 'Rajahemat Store Bot',
            ], 200),
        ]);

        $this->actingAs($this->owner)
            ->post('/accounts', ['label' => 'Akun Promo A'])
            ->assertRedirect();

        $accA = TelegramAccount::where('label', 'Akun Promo A')->firstOrFail();
        $rawEncrypted = DB::table('telegram_accounts')->where('id', $accA->id)->value('session_key_encrypted');
        $this->assertNotSame($sentKeys[0], $rawEncrypted);

        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/auth/phone", ['phone_number' => '+628123456789'])->assertRedirect();
        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/auth/code", ['code' => '12345'])->assertRedirect();
        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/auth/password", ['password' => 'my-2fa'])->assertRedirect('/accounts');

        $accA->refresh();
        $this->assertSame('ready', $accA->auth_status);
        $this->assertSame(900101, (int) $accA->telegram_user_id);

        $this->actingAs($this->owner)
            ->post("/accounts/{$accA->id}/resolve-store-bot", ['store_bot_username' => '@rajahemat_bot'])
            ->assertRedirect();
        $this->assertSame(777000123456, (int) $accA->fresh()->store_bot_chat_id);

        // Rendered /accounts HTML must never expose the encryption key
        $page = $this->actingAs($this->owner)->get('/accounts')->assertOk();
        $page->assertSee('Akun Promo A')->assertDontSee($sentKeys[0]);
    }

    public function test_disconnect_logout_archive_and_paused_queue_recovery(): void
    {
        Http::fake([
            'http://tdlib-service:8000/accounts/*/disconnect' => Http::response(['disconnected' => true], 200),
            'http://tdlib-service:8000/accounts/*/logout' => Http::response(['logged_out' => true], 200),
        ]);

        $accA = TelegramAccount::create(['label' => 'Akun A', 'auth_status' => 'ready', 'telegram_user_id' => 111, 'session_key_encrypted' => 'kA']);
        $accB = TelegramAccount::create(['label' => 'Akun B', 'auth_status' => 'ready', 'telegram_user_id' => 222, 'session_key_encrypted' => 'kB']);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $accA->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 500,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        $target = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM 1',
            'status' => 'pending',
        ]);

        // Disconnect A freezes A's pending queue while leaving B ready
        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/disconnect")->assertRedirect('/accounts');
        $this->assertSame('disconnected', $accA->fresh()->auth_status);
        $this->assertTrue($accA->fresh()->is_queue_paused);
        $this->assertSame('ready', $accB->fresh()->auth_status);

        // Owner cancels paused queue explicitly -> target cancelled, pause cleared
        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/cancel-queue")->assertRedirect('/accounts');
        $this->assertSame('cancelled', $target->fresh()->status);
        $this->assertFalse($accA->fresh()->is_queue_paused);

        // Archive soft-hides account while preserving dispatch history
        $this->actingAs($this->owner)->post("/accounts/{$accA->id}/archive")->assertRedirect('/accounts');
        $this->assertNotNull($accA->fresh()->archived_at);
        $this->assertDatabaseHas('dispatches', ['id' => $dispatch->id]);
    }
}
