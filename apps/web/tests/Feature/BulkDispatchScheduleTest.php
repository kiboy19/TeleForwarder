<?php

namespace Tests\Feature;

use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class BulkDispatchScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function seedReadyAccountWithGroups(): array
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
            'rajahemat.display_timezone' => 'Asia/Jakarta',
        ]);

        $owner = User::factory()->create();
        $acc = TelegramAccount::create([
            'label' => 'Akun Promo',
            'auth_status' => 'ready',
            'store_bot_chat_id' => 777000123456,
            'session_key_encrypted' => 'k',
        ]);

        $g1 = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1001111111111,
            'chat_title' => 'LPM Alpha',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $g2 = SavedGroup::create([
            'telegram_account_id' => $acc->id,
            'chat_id' => -1002222222222,
            'chat_title' => 'LPM Beta',
            'is_forum' => false,
            'is_active' => true,
        ]);

        return [$owner, $acc, $g1, $g2];
    }

    public function test_create_dispatch_with_multiple_schedules_creates_chronological_dispatches_and_is_idempotent(): void
    {
        Queue::fake();
        Storage::fake('local');

        [$owner, $acc, $g1, $g2] = $this->seedReadyAccountWithGroups();

        $verifyHits = 0;
        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/777000123456/messages/9001/verify' => function () use (&$verifyHits) {
                $verifyHits++;

                return Http::response([
                    'exists' => true,
                    'can_be_forwarded' => true,
                    'has_photo' => true,
                ], 200);
            },
            'http://tdlib-service:8000/accounts/*/files/*/download' => Http::response("\xff\xd8\xff", 200),
        ]);

        $nowWib = CarbonImmutable::now('Asia/Jakarta')->startOfMinute();
        $slot1 = $nowWib->addHours(1)->format('Y-m-d\TH:i');
        $slot2 = $nowWib->addHours(2)->format('Y-m-d\TH:i');
        $slot3 = $nowWib->addHours(3)->format('Y-m-d\TH:i');

        $idemKey = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $idemKey,
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9001,
            'source_message_date_utc' => 1_800_000_000,
            'source_caption' => 'Promo Massal',
            'photo_file_id' => 55001,
            'saved_group_ids' => [$g1->id, $g2->id],
            'mode' => 'scheduled',
            // Intentionally unsorted to verify chronological ordering by earliest schedule first
            'scheduled_for_wibs' => [$slot3, $slot1, $slot2],
        ];

        $this->actingAs($owner)
            ->post('/dispatches', $payload)
            ->assertRedirect(route('schedules.index'))
            ->assertSessionHas('status');

        $dispatches = Dispatch::query()->with('targets')->orderBy('id')->get();
        $this->assertCount(3, $dispatches);
        $this->assertSame(1, $verifyHits);
        Queue::assertPushed(ProcessAccountQueueJob::class, 1);

        // Verify ascending chronological order so worker always registers earliest schedule first
        $expectedUtc = [
            $nowWib->addHours(1)->setTimezone('UTC')->getTimestamp(),
            $nowWib->addHours(2)->setTimezone('UTC')->getTimestamp(),
            $nowWib->addHours(3)->setTimezone('UTC')->getTimestamp(),
        ];

        foreach ($dispatches as $idx => $dispatch) {
            $this->assertTrue(Str::isUuid($dispatch->idempotency_key), 'Each dispatch idempotency_key must be a valid PostgreSQL UUID.');
            $this->assertSame('scheduled', $dispatch->mode);
            $this->assertSame($expectedUtc[$idx], $dispatch->scheduled_for_utc->getTimestamp());
            $this->assertCount(2, $dispatch->targets);
        }

        // First slot keeps the exact form idempotency_key
        $this->assertSame($idemKey, $dispatches[0]->idempotency_key);

        // Re-submitting with the same idempotency_key must not create duplicate dispatches
        $this->actingAs($owner)
            ->post('/dispatches', $payload)
            ->assertRedirect(route('schedules.index'));

        $this->assertSame(3, Dispatch::count());
        Queue::assertPushed(ProcessAccountQueueJob::class, 1);
    }

    public function test_create_dispatch_rejects_duplicate_or_invalid_bulk_schedules_atomically(): void
    {
        Queue::fake();

        [$owner, $acc, $g1] = $this->seedReadyAccountWithGroups();

        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/777000123456/messages/9001/verify' => Http::response([
                'exists' => true,
                'can_be_forwarded' => true,
                'has_photo' => true,
            ], 200),
        ]);

        $nowWib = CarbonImmutable::now('Asia/Jakarta')->startOfMinute();
        $future = $nowWib->addHours(2)->format('Y-m-d\TH:i');
        $past = $nowWib->subMinutes(10)->format('Y-m-d\TH:i');

        // Duplicate timestamps rejected
        $this->actingAs($owner)->post('/dispatches', [
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9001,
            'saved_group_ids' => [$g1->id],
            'mode' => 'scheduled',
            'scheduled_for_wibs' => [$future, $future],
        ])->assertSessionHasErrors('scheduled_for_wibs');

        $this->assertSame(0, Dispatch::count());

        // One valid + one past timestamp rejected atomically (no partial creation)
        $this->actingAs($owner)->post('/dispatches', [
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9001,
            'saved_group_ids' => [$g1->id],
            'mode' => 'scheduled',
            'scheduled_for_wibs' => [$future, $past],
        ])->assertSessionHasErrors('scheduled_for_wibs');

        $this->assertSame(0, Dispatch::count());

        // Empty schedule list rejected
        $this->actingAs($owner)->post('/dispatches', [
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9001,
            'saved_group_ids' => [$g1->id],
            'mode' => 'scheduled',
            'scheduled_for_wibs' => [''],
        ])->assertSessionHasErrors('scheduled_for_wibs');

        $this->assertSame(0, Dispatch::count());
        Queue::assertNothingPushed();
    }

    public function test_single_schedule_via_array_or_legacy_field_redirects_to_dispatch_show(): void
    {
        Queue::fake();

        [$owner, $acc, $g1] = $this->seedReadyAccountWithGroups();

        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/777000123456/messages/9001/verify' => Http::response([
                'exists' => true,
                'can_be_forwarded' => true,
                'has_photo' => true,
            ], 200),
        ]);

        $future1 = CarbonImmutable::now('Asia/Jakarta')->addHours(1)->format('Y-m-d\TH:i');
        $idem1 = (string) Str::uuid();

        $res1 = $this->actingAs($owner)->post('/dispatches', [
            'idempotency_key' => $idem1,
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9001,
            'saved_group_ids' => [$g1->id],
            'mode' => 'scheduled',
            'scheduled_for_wibs' => [$future1],
        ]);
        $d1 = Dispatch::where('idempotency_key', $idem1)->firstOrFail();
        $res1->assertRedirect(route('dispatches.show', $d1));

        $future2 = CarbonImmutable::now('Asia/Jakarta')->addHours(2)->format('Y-m-d\TH:i');
        $idem2 = (string) Str::uuid();

        $res2 = $this->actingAs($owner)->post('/dispatches', [
            'idempotency_key' => $idem2,
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9001,
            'saved_group_ids' => [$g1->id],
            'mode' => 'scheduled',
            'scheduled_for_wib' => $future2,
        ]);
        $d2 = Dispatch::where('idempotency_key', $idem2)->firstOrFail();
        $res2->assertRedirect(route('dispatches.show', $d2));
    }

    public function test_create_dispatch_page_renders_select_all_and_bulk_schedule_controls(): void
    {
        [$owner] = $this->seedReadyAccountWithGroups();

        $this->actingAs($owner)
            ->get('/dispatches/create')
            ->assertOk()
            ->assertSee('Pilih Semua')
            ->assertSee('Tambah Jadwal')
            ->assertSee('scheduled_for_wibs[]', false);
    }
}
