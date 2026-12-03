<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class DispatchStaggerAndSafetyWarningTest extends TestCase
{
    use RefreshDatabase;

    private function seedAccountWithGroups(int $count = 3): array
    {
        config([
            'rajahemat.tdlib_base_url' => 'http://tdlib-service:8000',
            'rajahemat.tdlib_internal_token' => 'tok',
            'rajahemat.display_timezone' => 'Asia/Jakarta',
            'rajahemat.stagger_default_min_sec' => 20,
            'rajahemat.stagger_default_max_sec' => 45,
        ]);

        $owner = User::factory()->create();
        $acc = TelegramAccount::create([
            'label' => 'Akun Promo',
            'auth_status' => 'ready',
            'telegram_user_id' => 11223344,
            'store_bot_chat_id' => 777000123456,
            'session_key_encrypted' => 'k',
        ]);

        $groups = [];
        for ($i = 1; $i <= $count; $i++) {
            $groups[] = SavedGroup::create([
                'telegram_account_id' => $acc->id,
                'chat_id' => -1001000000000 - $i,
                'chat_title' => "LPM Grup {$i}",
                'is_forum' => false,
                'is_active' => true,
            ]);
        }

        return [$owner, $acc, $groups];
    }

    public function test_dispatch_creator_staggers_targets_with_20_to_45_sec_gaps_when_enabled(): void
    {
        Queue::fake();
        [$owner, $acc, $groups] = $this->seedAccountWithGroups(4);

        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/777000123456/messages/9001/verify' => Http::response([
                'exists' => true,
                'can_be_forwarded' => true,
                'has_photo' => true,
            ], 200),
        ]);

        $slot = CarbonImmutable::now('Asia/Jakarta')->startOfMinute()->addHours(2);
        $idem = (string) Str::uuid();

        $this->actingAs($owner)->post('/dispatches', [
            'idempotency_key' => $idem,
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9001,
            'saved_group_ids' => array_map(fn ($g) => $g->id, $groups),
            'mode' => 'scheduled',
            'scheduled_for_wibs' => [$slot->format('Y-m-d\TH:i')],
            'stagger_targets' => '1',
        ])->assertRedirect();

        $dispatch = Dispatch::where('idempotency_key', $idem)->with(['targets' => fn ($q) => $q->orderBy('id')])->firstOrFail();
        $targets = $dispatch->targets;
        $this->assertCount(4, $targets);

        $baseUtc = $slot->setTimezone('UTC')->getTimestamp();
        $this->assertSame($baseUtc, $targets[0]->scheduled_for_utc->getTimestamp());

        for ($i = 1; $i < 4; $i++) {
            $diff = $targets[$i]->scheduled_for_utc->getTimestamp() - $targets[$i - 1]->scheduled_for_utc->getTimestamp();
            $this->assertGreaterThanOrEqual(20, $diff);
            $this->assertLessThanOrEqual(45, $diff);
        }
    }

    public function test_dispatch_creator_rejects_staggered_targets_exceeding_365_day_telegram_limit(): void
    {
        Queue::fake();
        [$owner, $acc, $groups] = $this->seedAccountWithGroups(5);

        Http::fake([
            'http://tdlib-service:8000/accounts/*/chats/777000123456/messages/9001/verify' => Http::response([
                'exists' => true,
                'can_be_forwarded' => true,
                'has_photo' => true,
            ], 200),
        ]);

        // 365 days minus 1 minute: base slot is valid, but 5 staggered targets (+80..180s) exceed 365 days!
        $nearLimit = CarbonImmutable::now('UTC')->addDays(365)->subSeconds(30)->setTimezone('Asia/Jakarta');

        $this->actingAs($owner)->post('/dispatches', [
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $acc->id,
            'source_message_id' => 9001,
            'saved_group_ids' => array_map(fn ($g) => $g->id, $groups),
            'mode' => 'scheduled',
            'scheduled_for_wibs' => [$nearLimit->format('Y-m-d\TH:i')],
            'stagger_targets' => '1',
        ])->assertSessionHasErrors('scheduled_for_wibs');

        $this->assertSame(0, Dispatch::count());
        Queue::assertNothingPushed();
    }

    public function test_create_dispatch_page_renders_stagger_checkbox_and_safe_limit_warning_helpers(): void
    {
        [$owner] = $this->seedAccountWithGroups(2);

        $this->actingAs($owner)
            ->get('/dispatches/create')
            ->assertOk()
            ->assertSee('stagger_targets', false)
            ->assertSee('Sebar waktu kirim antar-grup')
            ->assertSee('safetyWarnings', false);
    }
}
