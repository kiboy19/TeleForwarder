<?php

namespace Tests\Feature;

use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\CampaignPlannerService;
use App\Services\CampaignScheduleGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private function seedAccountsForReviewTests(): array
    {
        config([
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

        for ($i = 1; $i <= 4; $i++) {
            $chatId = -1001000000000 - $i;
            SavedGroup::create([
                'telegram_account_id' => $a1->id,
                'chat_id' => $chatId,
                'chat_title' => "LPM Shared {$i}",
                'is_forum' => false,
                'is_active' => true,
            ]);
            SavedGroup::create([
                'telegram_account_id' => $a2->id,
                'chat_id' => $chatId,
                'chat_title' => "LPM Shared {$i}",
                'is_forum' => false,
                'is_active' => true,
            ]);
        }

        return [$owner, $a1, $a2];
    }

    public function test_important_1_mid_session_cap_preserves_built_dispatches_and_matches_summary_count(): void
    {
        config([
            'rajahemat.campaign_max_dispatches' => 3,
            'rajahemat.campaign_max_dispatches_per_account' => 50,
        ]);

        [, $a1, $a2] = $this->seedAccountsForReviewTests();
        $planner = app(CampaignPlannerService::class);
        $generator = app(CampaignScheduleGenerator::class);

        $accounts = $planner->eligibleAccounts();
        $matrix = $planner->buildSharedGroupsMatrix($accounts);
        $nowUtc = CarbonImmutable::create(2026, 12, 3, 1, 0, 0, 'UTC'); // 08:00 WIB

        $plan = $generator->generate($accounts, $matrix, [
            'account_ids' => [$a1->id, $a2->id],
            'group_keys' => array_column($matrix, 'group_key'),
            'start_date_wib' => '2026-12-03',
            'days' => 1,
            'active_start_wib' => '09:00',
            'active_end_wib' => '21:00',
            'interval_min_hours' => 3,
            'interval_max_hours' => 3,
            'stagger_min_sec' => 20,
            'stagger_max_sec' => 30,
            'seed' => 777,
        ], $nowUtc);

        $actualDispatchCount = array_sum(array_map(fn ($s) => count($s['dispatches']), $plan['sessions']));
        $this->assertSame(3, $actualDispatchCount);
        $this->assertSame($actualDispatchCount, $plan['summary']['total_dispatches']);
        $this->assertNotEmpty($plan['generator_warnings']);
    }

    public function test_important_2_cross_midnight_days_never_overlap_previous_day_staggered_targets(): void
    {
        config([
            'rajahemat.campaign_max_dispatches' => 150,
            'rajahemat.campaign_max_dispatches_per_account' => 50,
        ]);

        [, $a1] = $this->seedAccountsForReviewTests();
        $planner = app(CampaignPlannerService::class);
        $generator = app(CampaignScheduleGenerator::class);

        $accounts = $planner->eligibleAccounts();
        $matrix = $planner->buildSharedGroupsMatrix($accounts);

        // 2026-12-03 23:45 WIB (16:45 UTC): add extra groups so Day 0 spills to ~00:35 WIB (past Day 1's 00:05-00:25 start!)
        for ($i = 5; $i <= 10; $i++) {
            SavedGroup::create([
                'telegram_account_id' => $a1->id,
                'chat_id' => -1001000000000 - $i,
                'chat_title' => "LPM Late {$i}",
                'is_forum' => false,
                'is_active' => true,
            ]);
        }
        $accounts = $planner->eligibleAccounts();
        $matrix = $planner->buildSharedGroupsMatrix($accounts);
        $nowUtc = CarbonImmutable::create(2026, 12, 3, 16, 45, 0, 'UTC');

        $plan = $generator->generate($accounts, $matrix, [
            'account_ids' => [$a1->id],
            'group_keys' => array_column($matrix, 'group_key'),
            'start_date_wib' => '2026-12-03',
            'days' => 2,
            'active_start_wib' => '00:00',
            'active_end_wib' => '23:55',
            'interval_min_hours' => 6,
            'interval_max_hours' => 6,
            'stagger_min_sec' => 240,
            'stagger_max_sec' => 300,
            'seed' => 101,
        ], $nowUtc);

        $this->assertGreaterThanOrEqual(2, count($plan['sessions']));

        $prevMaxTs = 0;
        foreach ($plan['sessions'] as $session) {
            $minTs = PHP_INT_MAX;
            $maxTs = 0;
            foreach ($session['dispatches'] as $d) {
                foreach ($d['targets'] as $t) {
                    $minTs = min($minTs, $t['scheduled_for_utc']);
                    $maxTs = max($maxTs, $t['scheduled_for_utc']);
                }
            }
            if ($prevMaxTs > 0) {
                $this->assertGreaterThanOrEqual(
                    $prevMaxTs + 300,
                    $minTs,
                    'Day 1 Session 1 must start at least 5 minutes after Day 0 last staggered target'
                );
            }
            $prevMaxTs = $maxTs;
        }
    }

    public function test_important_3_and_4_campaign_view_resets_account_messages_and_binds_select_value_reactively(): void
    {
        [$owner] = $this->seedAccountsForReviewTests();

        $this->actingAs($owner)
            ->get('/campaigns/create')
            ->assertOk()
            ->assertSee('this.accountMessages = {};', false)
            ->assertSee('x-effect="$el.value =', false);
    }
}
