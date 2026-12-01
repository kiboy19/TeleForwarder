<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class DispatchHistoryAndRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_resolution_unlocks_retry_and_retry_strictly_targets_failed_only(): void
    {
        Queue::fake();
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);

        $owner = User::factory()->create();
        $acc = TelegramAccount::create([
            'label' => 'Akun A',
            'auth_status' => 'ready',
            'telegram_user_id' => 9001,
            'store_bot_chat_id' => 777000123456,
            'session_key_encrypted' => 'k',
        ]);

        $dispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_chat_id' => 777000123456,
            'source_message_id' => 301,
            'source_message_date' => now()->utc(),
            'source_caption_excerpt' => 'Promo History',
            'mode' => 'immediate',
            'confirmed_at' => now()->utc(),
        ]);

        $tSent = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1001111111111,
            'target_name_snapshot' => 'LPM Sukses',
            'status' => 'sent',
            'sent_message_id' => 444,
        ]);
        $tNeedsCheck = DispatchTarget::create([
            'dispatch_id' => $dispatch->id,
            'chat_id' => -1002222222222,
            'target_name_snapshot' => 'LPM Perlu Dicek',
            'status' => 'needs_check',
        ]);

        $this->actingAs($owner)
            ->post("/dispatches/{$dispatch->id}/retry-failed")
            ->assertSessionHasErrors('retry');

        Http::fake([
            '*/reconcile' => Http::response(['evidence' => 'inconclusive', 'sent_message_id' => null], 200),
            '*/verify' => Http::response(['exists' => true, 'can_be_forwarded' => true, 'has_photo' => true], 200),
        ]);
        $this->actingAs($owner)->post("/targets/{$tNeedsCheck->id}/recheck")->assertRedirect();
        Http::assertSent(fn ($req) => str_contains($req->url(), '/reconcile') && (int) $req['history_limit'] === 100);

        $this->actingAs($owner)->post("/targets/{$tNeedsCheck->id}/resolve", [
            'resolution' => 'failed',
            'note' => 'Dicek di grup tidak muncul',
        ])->assertRedirect();

        $this->assertSame('failed', $tNeedsCheck->fresh()->status);
        $this->assertDatabaseHas('dispatch_events', [
            'dispatch_target_id' => $tNeedsCheck->id,
            'event_type' => 'owner_resolved',
            'to_status' => 'failed',
        ]);

        $this->actingAs($owner)
            ->post("/dispatches/{$dispatch->id}/retry-failed")
            ->assertRedirect();

        $retryDispatch = Dispatch::where('parent_dispatch_id', $dispatch->id)->firstOrFail();
        $this->assertCount(1, $retryDispatch->targets);
        $this->assertSame(-1002222222222, (int) $retryDispatch->targets->first()->chat_id);
        $this->assertSame('sent', $tSent->fresh()->status);
        Queue::assertPushed(ProcessAccountQueueJob::class, 1);

        $this->actingAs($owner)->get('/dispatches')->assertOk()->assertSee('Promo History');
        $this->actingAs($owner)->get("/dispatches/{$dispatch->id}")->assertOk()->assertSee('LPM Sukses')->assertSee('LPM Perlu Dicek');
    }
}
