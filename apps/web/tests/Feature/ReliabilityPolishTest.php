<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\ScheduleTimeValidator;
use App\Services\TdlibClient;
use App\Services\TelegramErrorPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReliabilityPolishTest extends TestCase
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
        ]);
    }

    public function test_schedule_time_validator_rejects_overflowing_calendar_date(): void
    {
        $validator = new ScheduleTimeValidator();
        $nowUtc = CarbonImmutable::parse('2026-02-01 00:00:00', 'UTC');

        $this->expectException(ValidationException::class);
        $validator->parseWibToUtc('2026-02-31T10:00', $nowUtc);
    }

    public function test_10s_future_schedule_within_cutoff_fails_before_forward(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);

        $dCutoff = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 100,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Cutoff',
            'mode' => 'scheduled',
            'scheduled_for_utc' => now()->utc()->addSeconds(10),
            'confirmed_at' => now()->utc()->subMinutes(5),
        ]);
        $tCutoff = DispatchTarget::create([
            'dispatch_id' => $dCutoff->id,
            'chat_id' => -1001111111111,
            'target_name_snapshot' => 'LPM Cutoff',
            'status' => 'pending',
        ]);

        Http::fake();
        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));
        $this->assertSame('failed', $tCutoff->fresh()->status);
        $this->assertSame('SCHEDULE_TIME_PASSED', $tCutoff->fresh()->error_code);
        Http::assertNothingSent();
    }

    public function test_session_revoked_logs_accurate_session_revoked_paused_event_type(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);

        $dRevoked = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 101,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo Revoked',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        $tRevoked = DispatchTarget::create([
            'dispatch_id' => $dRevoked->id,
            'chat_id' => -1001111111112,
            'target_name_snapshot' => 'LPM Revoked',
            'status' => 'pending',
        ]);

        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
            '*/forward' => Http::response(['accepted' => false, 'error_code' => 'SESSION_REVOKED'], 200),
        ]);
        (new ProcessAccountQueueJob($acc->id))->handle(app(TdlibClient::class), app(TelegramErrorPolicy::class));

        $this->assertDatabaseHas('dispatch_events', [
            'dispatch_target_id' => $tRevoked->id,
            'event_type' => 'session_revoked_paused',
        ]);
    }

    public function test_dispatch_preview_detects_real_png_mime_and_sets_nosniff(): void
    {
        Storage::fake('local');
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);
        $pngBytes = "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 32);
        Storage::disk('local')->put('previews/history/test_png.jpg', $pngBytes);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 200,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo PNG',
            'source_preview_path' => 'previews/history/test_png.jpg',
            'source_preview_expires_at' => now()->utc()->addDays(5),
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);

        $this->actingAs($this->owner)
            ->get("/dispatches/{$dispatch->id}/preview")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_retry_failed_rejects_source_message_without_photo(): void
    {
        Queue::fake();
        $acc = TelegramAccount::create([
            'label' => 'A',
            'auth_status' => 'ready',
            'telegram_user_id' => 9001,
            'store_bot_chat_id' => 777000123456,
            'session_key_encrypted' => 'k',
        ]);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 300,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo No Photo',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Failed',
            'status' => 'failed',
            'error_code' => 'CHAT_WRITE_FORBIDDEN',
        ]);

        Http::fake([
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => false], 200),
        ]);

        $this->actingAs($this->owner)
            ->post("/dispatches/{$dispatch->id}/retry-failed", ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('retry');
        $this->assertSame(0, Dispatch::where('parent_dispatch_id', $dispatch->id)->count());
    }

    public function test_history_views_render_processing_badge_and_neutral_manual_note(): void
    {
        $acc = TelegramAccount::create(['label' => 'A', 'auth_status' => 'ready', 'session_key_encrypted' => 'k']);
        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 400,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo UI',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);
        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654321,
            'target_name_snapshot' => 'LPM Active',
            'status' => 'processing',
        ]);
        DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001987654322,
            'target_name_snapshot' => 'LPM Manual Sent',
            'status' => 'sent',
            'error_code' => null,
            'error_message' => 'Sudah dicek di HP owner, aman terkirim',
        ]);

        $this->actingAs($this->owner)
            ->get('/dispatches')
            ->assertOk()
            ->assertSee('1 Diproses');

        $showHtml = $this->actingAs($this->owner)
            ->get("/dispatches/{$dispatch->id}")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Sudah dicek di HP owner, aman terkirim', $showHtml);
        $this->assertStringNotContainsString('<strong>:</strong> Sudah dicek di HP owner', $showHtml);
    }
}
