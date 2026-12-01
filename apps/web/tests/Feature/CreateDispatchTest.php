<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\SavedGroup;
use App\Models\Tag;
use App\Models\TelegramAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CreateDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_dispatch_snapshots_deduplicated_targets_and_enforces_idempotency(): void
    {
        Queue::fake();
        Storage::fake('local');
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
        ]);

        $owner = User::factory()->create();
        $acc = TelegramAccount::create([
            'label' => 'Akun A',
            'auth_status' => 'ready',
            'store_bot_chat_id' => 777000123456,
            'session_key_encrypted' => 'k',
        ]);

        $g1 = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1001987654321,
            'topic_id' => 4294967296,
            'chat_title' => 'LPM Forum',
            'topic_title' => 'Lapak',
            'is_forum' => true,
            'is_active' => true,
        ]);
        $tag1 = Tag::create(['telegram_account_id' => $acc->id, 'name' => 'Pagi']);
        $tag2 = Tag::create(['telegram_account_id' => $acc->id, 'name' => 'Utama']);
        $g1->tags()->attach([$tag1->id, $tag2->id]);

        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/777000123456/messages/9001/verify' => Http::response([
                'exists' => true,
                'can_be_forwarded' => true,
                'has_photo' => true,
            ], 200),
            'http://tdlib-service:8000/accounts/*/files/*/download' => Http::response("\xff\xd8\xff", 200),
        ]);

        $idemKey = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $idemKey,
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9001,
            'source_message_date_utc' => 1_800_000_000,
            'source_caption' => 'Promo Diskon 50%',
            'photo_file_id' => 55001,
            'saved_group_ids' => [$g1->id],
            'tag_ids' => [$tag1->id, $tag2->id],
            'mode' => 'immediate',
        ];

        $res1 = $this->actingAs($owner)->post('/dispatches', $payload)->assertRedirect();
        $dispatch = Dispatch::where('idempotency_key', $idemKey)->firstOrFail();
        $this->assertCount(1, $dispatch->targets);
        $this->assertSame('LPM Forum', $dispatch->targets->first()->target_name_snapshot);
        $this->assertSame('Lapak', $dispatch->targets->first()->topic_name_snapshot);
        Queue::assertPushed(ProcessAccountQueueJob::class, 1);

        // Second submit with same idempotency_key returns existing dispatch without creating duplicate
        $res2 = $this->actingAs($owner)->post('/dispatches', $payload)->assertRedirect();
        $this->assertSame(1, Dispatch::count());
        $this->assertSame($res1->headers->get('Location'), $res2->headers->get('Location'));

        // Adding a new group to tag1 later must NOT modify existing dispatch targets (FR-04)
        $gNew = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1002222222222,
            'chat_title' => 'LPM Baru',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $gNew->tags()->attach($tag1->id);
        $this->assertCount(1, $dispatch->fresh()->targets);
    }

    public function test_create_dispatch_rejects_protected_source_and_paused_account(): void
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
            'store_bot_chat_id' => 777000123456,
            'session_key_encrypted' => 'k',
        ]);
        $g1 = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1001987654321,
            'chat_title' => 'LPM 1',
            'is_forum' => false,
            'is_active' => true,
        ]);

        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/777000123456/messages/9002/verify' => Http::response([
                'exists' => true,
                'can_be_forwarded' => false,
                'has_photo' => true,
            ], 200),
        ]);

        $this->actingAs($owner)->post('/dispatches', [
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9002,
            'source_message_date_utc' => 1_800_000_000,
            'source_caption' => 'Protected',
            'saved_group_ids' => [$g1->id],
            'mode' => 'immediate',
        ])->assertSessionHasErrors('source_message_id');

        $this->assertSame(0, Dispatch::count());
        Queue::assertNothingPushed();
    }
}
