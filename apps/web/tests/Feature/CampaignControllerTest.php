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

class CampaignControllerTest extends TestCase
{
    use RefreshDatabase;

    private function seedTwoReadyAccounts(): array
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
            'rajahemat.display_timezone' => 'Asia/Jakarta',
        ]);

        $owner = User::factory()->create();
        $a1 = TelegramAccount::create([
            'label' => 'Bima',
            'auth_status' => 'ready',
            'telegram_user_id' => 1001,
            'store_bot_chat_id' => 777001,
            'session_key_encrypted' => 'k1',
        ]);
        $a2 = TelegramAccount::create([
            'label' => 'Ivan',
            'auth_status' => 'ready',
            'telegram_user_id' => 1002,
            'store_bot_chat_id' => 777002,
            'session_key_encrypted' => 'k2',
        ]);

        $g1A1 = SavedGroup::create([
            'telegram_account_id' => $a1->id,
            'chat_id' => -1001111111111,
            'chat_title' => 'LPM Bersama 1',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $g1A2 = SavedGroup::create([
            'telegram_account_id' => $a2->id,
            'chat_id' => -1001111111111,
            'chat_title' => 'LPM Bersama 1',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $g2A1 = SavedGroup::create([
            'telegram_account_id' => $a1->id,
            'chat_id' => -1002222222222,
            'chat_title' => 'LPM Bersama 2',
            'is_forum' => false,
            'is_active' => true,
        ]);
        $g2A2 = SavedGroup::create([
            'telegram_account_id' => $a2->id,
            'chat_id' => -1002222222222,
            'chat_title' => 'LPM Bersama 2',
            'is_forum' => false,
            'is_active' => true,
        ]);

        return [$owner, $a1, $a2, $g1A1, $g1A2, $g2A1, $g2A2];
    }

    public function test_match_messages_auto_matches_by_caption_and_isolates_per_account_tdlib_errors(): void
    {
        [$owner, $a1, $a2] = $this->seedTwoReadyAccounts();

        Http::fake([
            "http://tdlib-service:8000/accounts/{$a1->id}/chats/777001/messages*" => Http::response([
                'messages' => [
                    [
                        'message_id' => 5001,
                        'date_utc' => 1_800_000_000,
                        'caption' => "PROMO CHATGPT+\nDiskon Besar Hari Ini",
                        'can_be_forwarded' => true,
                        'photo_file_id' => 111,
                    ],
                ],
            ], 200),
            "http://tdlib-service:8000/accounts/{$a2->id}/chats/777002/messages*" => Http::response([
                'detail' => 'Account temporarily disconnected',
            ], 502),
        ]);

        $res = $this->actingAs($owner)->postJson('/campaigns/match-messages', [
            'account_ids' => [$a1->id, $a2->id],
            'reference_caption' => '  promo chatgpt+   diskon besar hari ini  ',
        ])->assertOk();

        $results = collect($res->json('results'))->keyBy('account_id');
        $this->assertSame('exact', $results[$a1->id]['match_type']);
        $this->assertSame(5001, $results[$a1->id]['matched_message']['message_id']);
        $this->assertSame('error', $results[$a2->id]['match_type']);
        $this->assertNotEmpty($results[$a2->id]['error']);
    }

    public function test_preview_endpoint_returns_randomized_sessions_and_warnings(): void
    {
        [$owner, $a1, $a2] = $this->seedTwoReadyAccounts();
        $tomorrowWib = CarbonImmutable::now('Asia/Jakarta')->addDay()->format('Y-m-d');

        $res = $this->actingAs($owner)->postJson('/campaigns/preview', [
            'account_ids' => [$a1->id, $a2->id],
            'group_keys' => ['-1001111111111:0', '-1002222222222:0'],
            'start_date_wib' => $tomorrowWib,
            'days' => 1,
            'active_start_wib' => '09:00',
            'active_end_wib' => '21:00',
            'interval_min_hours' => 3,
            'interval_max_hours' => 4,
            'stagger_min_sec' => 20,
            'stagger_max_sec' => 45,
            'seed' => 4242,
        ])->assertOk();

        $data = $res->json();
        $this->assertSame(4242, $data['seed']);
        $this->assertGreaterThanOrEqual(3, count($data['sessions']));
        $this->assertSame(2, $data['summary']['unique_groups_selected']);
        $this->assertIsArray($data['warnings']);
    }

    public function test_store_creates_multi_account_staggered_dispatches_atomically_verifies_once_per_source_and_is_idempotent(): void
    {
        Queue::fake();
        Storage::fake('local');

        [$owner, $a1, $a2, $g1A1, $g1A2, $g2A1, $g2A2] = $this->seedTwoReadyAccounts();

        $verifyHits = [];
        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/*/messages/*/verify' => function ($request) use (&$verifyHits) {
                $verifyHits[] = $request->url();

                return Http::response([
                    'exists' => true,
                    'can_be_forwarded' => true,
                    'has_photo' => true,
                ], 200);
            },
            'http://tdlib-service:8000/accounts/*/files/*/download' => Http::response("\xff\xd8\xff", 200),
        ]);

        $t1 = CarbonImmutable::now('UTC')->addHours(2)->getTimestamp();
        $t2 = CarbonImmutable::now('UTC')->addHours(5)->getTimestamp();
        $idem = (string) Str::uuid();

        $payload = [
            'idempotency_key' => $idem,
            'dispatches' => [
                [
                    'telegram_account_id' => $a1->id,
                    'source_message_id' => 5001,
                    'source_message_date_utc' => 1_800_000_000,
                    'source_caption' => 'Promo Bima',
                    'photo_file_id' => 111,
                    'targets' => [
                        ['saved_group_id' => $g1A1->id, 'scheduled_for_utc' => $t1],
                    ],
                ],
                [
                    'telegram_account_id' => $a2->id,
                    'source_message_id' => 6001,
                    'source_message_date_utc' => 1_800_000_000,
                    'source_caption' => 'Promo Ivan',
                    'photo_file_id' => 222,
                    'targets' => [
                        ['saved_group_id' => $g2A2->id, 'scheduled_for_utc' => $t1 + 30],
                    ],
                ],
                [
                    'telegram_account_id' => $a1->id,
                    'source_message_id' => 5001,
                    'source_message_date_utc' => 1_800_000_000,
                    'source_caption' => 'Promo Bima',
                    'photo_file_id' => 111,
                    'targets' => [
                        ['saved_group_id' => $g2A1->id, 'scheduled_for_utc' => $t2],
                    ],
                ],
            ],
        ];

        $this->actingAs($owner)
            ->post('/campaigns', $payload)
            ->assertRedirect(route('schedules.index'))
            ->assertSessionHas('status');

        $dispatches = Dispatch::query()->with('targets')->orderBy('id')->get();
        $this->assertCount(3, $dispatches);
        // verifyMessage called ONCE per unique (account_id, source_message_id) -> 2 calls, not 3!
        $this->assertCount(2, $verifyHits);
        // ProcessAccountQueueJob dispatched ONCE per participating account -> 2 jobs!
        Queue::assertPushed(ProcessAccountQueueJob::class, 2);

        foreach ($dispatches as $d) {
            $this->assertTrue(Str::isUuid($d->idempotency_key));
            $this->assertSame('scheduled', $d->mode);
            $this->assertNotNull($d->targets->first()->scheduled_for_utc);
        }

        // Duplicate submit with same idempotency_key must be idempotent
        $this->actingAs($owner)
            ->post('/campaigns', $payload)
            ->assertRedirect(route('schedules.index'));

        $this->assertSame(3, Dispatch::count());
        Queue::assertPushed(ProcessAccountQueueJob::class, 2);
    }

    public function test_store_rejects_cross_account_group_tampering_and_over_365_day_timestamps_atomically(): void
    {
        Queue::fake();
        [$owner, $a1, $a2, $g1A1, $g1A2] = $this->seedTwoReadyAccounts();

        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/*/messages/*/verify' => Http::response([
                'exists' => true,
                'can_be_forwarded' => true,
                'has_photo' => true,
            ], 200),
        ]);

        $validTs = CarbonImmutable::now('UTC')->addHours(2)->getTimestamp();

        // Cross-account tampering: giving Ivan's saved_group_id ($g1A2) to Bima ($a1)
        $this->actingAs($owner)->post('/campaigns', [
            'idempotency_key' => (string) Str::uuid(),
            'dispatches' => [
                [
                    'telegram_account_id' => $a1->id,
                    'source_message_id' => 5001,
                    'targets' => [
                        ['saved_group_id' => $g1A2->id, 'scheduled_for_utc' => $validTs],
                    ],
                ],
            ],
        ])->assertSessionHasErrors('dispatches');

        $this->assertSame(0, Dispatch::count());

        // Over 365-day timestamp rejected atomically
        $tooFarTs = CarbonImmutable::now('UTC')->addDays(366)->getTimestamp();
        $this->actingAs($owner)->post('/campaigns', [
            'idempotency_key' => (string) Str::uuid(),
            'dispatches' => [
                [
                    'telegram_account_id' => $a1->id,
                    'source_message_id' => 5001,
                    'targets' => [
                        ['saved_group_id' => $g1A1->id, 'scheduled_for_utc' => $validTs],
                    ],
                ],
                [
                    'telegram_account_id' => $a2->id,
                    'source_message_id' => 6001,
                    'targets' => [
                        ['saved_group_id' => $g1A2->id, 'scheduled_for_utc' => $tooFarTs],
                    ],
                ],
            ],
        ])->assertSessionHasErrors('dispatches');

        $this->assertSame(0, Dispatch::count());
        Queue::assertNothingPushed();
    }

    public function test_campaigns_create_page_renders_shared_matrix_and_sidebar_navigation(): void
    {
        [$owner] = $this->seedTwoReadyAccounts();

        $this->actingAs($owner)
            ->get('/campaigns/create')
            ->assertOk()
            ->assertSee('Kampanye Multi-Akun')
            ->assertSee('Grup Bersama')
            ->assertSee('Acak Ulang')
            ->assertSee('LPM Bersama 1');

        $this->actingAs($owner)
            ->get('/accounts')
            ->assertOk()
            ->assertSee('Kampanye Multi-Akun');
    }
}
