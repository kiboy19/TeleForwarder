<?php

namespace Tests\Feature;

use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use App\Services\CampaignPlannerService;
use App\Services\CampaignScheduleGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CampaignScheduleGeneratorTest extends TestCase
{
    use RefreshDatabase;

    private function seedTwoAccountsWithSharedAndExclusiveGroups(): array
    {
        config([
            'rajahemat.display_timezone' => 'Asia/Jakarta',
            'rajahemat.campaign_max_dispatches' => 150,
            'rajahemat.campaign_max_dispatches_per_account' => 50,
        ]);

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

        // 4 shared groups (both Bima and Ivan) + 1 exclusive group (only Bima)
        for ($i = 1; $i <= 4; $i++) {
            $chatId = -1001000000000 - $i;
            SavedGroup::create([
                'telegram_account_id' => $a1->id,
                'chat_id' => $chatId,
                'chat_title' => "LPM Bersama {$i}",
                'is_forum' => false,
                'is_active' => true,
            ]);
            SavedGroup::create([
                'telegram_account_id' => $a2->id,
                'chat_id' => $chatId,
                'chat_title' => "LPM Bersama {$i}",
                'is_forum' => false,
                'is_active' => true,
            ]);
        }

        // Forum topic shared
        SavedGroup::create([
            'telegram_account_id' => $a1->id,
            'chat_id' => -1005000000001,
            'topic_id' => 99,
            'chat_title' => 'Forum Bersama',
            'topic_title' => 'Lapak',
            'is_forum' => true,
            'is_active' => true,
        ]);
        SavedGroup::create([
            'telegram_account_id' => $a2->id,
            'chat_id' => -1005000000001,
            'topic_id' => 99,
            'chat_title' => 'Forum Bersama',
            'topic_title' => 'Lapak',
            'is_forum' => true,
            'is_active' => true,
        ]);

        // Exclusive to Bima
        SavedGroup::create([
            'telegram_account_id' => $a1->id,
            'chat_id' => -1009999999999,
            'chat_title' => 'LPM Khusus Bima',
            'is_forum' => false,
            'is_active' => true,
        ]);

        return [$a1, $a2];
    }

    public function test_shared_groups_matrix_groups_by_chat_and_topic_across_ready_accounts(): void
    {
        [$a1, $a2] = $this->seedTwoAccountsWithSharedAndExclusiveGroups();
        $planner = app(CampaignPlannerService::class);
        $accounts = $planner->eligibleAccounts();
        $matrix = $planner->buildSharedGroupsMatrix($accounts);

        $this->assertCount(6, $matrix);
        $byKey = collect($matrix)->keyBy('group_key');

        $this->assertSame(2, $byKey['-1001000000001:0']['shared_count']);
        $this->assertSame(2, $byKey['-1005000000001:99']['shared_count']);
        $this->assertSame(1, $byKey['-1009999999999:0']['shared_count']);
        $this->assertSame($a1->id, $byKey['-1009999999999:0']['members'][0]['account_id']);
    }

    public function test_generator_splits_shared_groups_randomly_without_duplicates_per_session_and_rotates_across_sessions(): void
    {
        [$a1, $a2] = $this->seedTwoAccountsWithSharedAndExclusiveGroups();
        $planner = app(CampaignPlannerService::class);
        $generator = app(CampaignScheduleGenerator::class);

        $accounts = $planner->eligibleAccounts();
        $matrix = $planner->buildSharedGroupsMatrix($accounts);
        $allKeys = array_column($matrix, 'group_key');

        // Fixed reference time: 2026-12-03 08:00 WIB (01:00 UTC)
        $nowUtc = CarbonImmutable::create(2026, 12, 3, 1, 0, 0, 'UTC');

        $plan = $generator->generate($accounts, $matrix, [
            'account_ids' => [$a1->id, $a2->id],
            'group_keys' => $allKeys,
            'start_date_wib' => '2026-12-03',
            'days' => 1,
            'active_start_wib' => '09:00',
            'active_end_wib' => '21:00',
            'interval_min_hours' => 3,
            'interval_max_hours' => 4,
            'max_groups_per_account_per_session' => null,
            'stagger_min_sec' => 20,
            'stagger_max_sec' => 45,
            'seed' => 12345,
        ], $nowUtc);

        $this->assertGreaterThanOrEqual(3, count($plan['sessions']));

        foreach ($plan['sessions'] as $session) {
            $seenKeysInSession = [];
            $counts = [];
            foreach ($session['dispatches'] as $d) {
                $counts[$d['telegram_account_id']] = count($d['targets']);
                $prevTs = null;
                foreach ($d['targets'] as $t) {
                    $this->assertNotContains($t['group_key'], $seenKeysInSession, 'No duplicate group within the same session');
                    $seenKeysInSession[] = $t['group_key'];
                    if ($prevTs !== null) {
                        $gap = $t['scheduled_for_utc'] - $prevTs;
                        $this->assertGreaterThanOrEqual(20, $gap);
                        $this->assertLessThanOrEqual(45, $gap);
                    }
                    $prevTs = $t['scheduled_for_utc'];
                }
            }
            // All 6 groups covered in every session (3 for Bima, 3 for Ivan -> perfectly balanced!)
            $this->assertCount(6, $seenKeysInSession);
            $this->assertSame(3, $counts[$a1->id]);
            $this->assertSame(3, $counts[$a2->id]);
        }

        // Verify deterministic seed reproduces the exact same plan
        $plan2 = $generator->generate($accounts, $matrix, [
            'account_ids' => [$a1->id, $a2->id],
            'group_keys' => $allKeys,
            'start_date_wib' => '2026-12-03',
            'days' => 1,
            'active_start_wib' => '09:00',
            'active_end_wib' => '21:00',
            'interval_min_hours' => 3,
            'interval_max_hours' => 4,
            'max_groups_per_account_per_session' => null,
            'stagger_min_sec' => 20,
            'stagger_max_sec' => 45,
            'seed' => 12345,
        ], $nowUtc);

        $this->assertSame($plan['sessions'], $plan2['sessions']);
    }

    public function test_generator_respects_human_active_hours_and_prevents_session_overlap(): void
    {
        [$a1, $a2] = $this->seedTwoAccountsWithSharedAndExclusiveGroups();
        $planner = app(CampaignPlannerService::class);
        $generator = app(CampaignScheduleGenerator::class);

        $accounts = $planner->eligibleAccounts();
        $matrix = $planner->buildSharedGroupsMatrix($accounts);
        $nowUtc = CarbonImmutable::create(2026, 12, 3, 1, 0, 0, 'UTC'); // 08:00 WIB

        $plan = $generator->generate($accounts, $matrix, [
            'account_ids' => [$a1->id, $a2->id],
            'group_keys' => array_column($matrix, 'group_key'),
            'start_date_wib' => '2026-12-03',
            'days' => 2,
            'active_start_wib' => '09:00',
            'active_end_wib' => '21:00',
            'interval_min_hours' => 1,
            'interval_max_hours' => 1,
            'max_groups_per_account_per_session' => null,
            'stagger_min_sec' => 180,
            'stagger_max_sec' => 240,
            'seed' => 999,
        ], $nowUtc);

        $prevSessionMaxTs = 0;
        foreach ($plan['sessions'] as $session) {
            $sessionMinTs = PHP_INT_MAX;
            $sessionMaxTs = 0;
            foreach ($session['dispatches'] as $d) {
                foreach ($d['targets'] as $t) {
                    $sessionMinTs = min($sessionMinTs, $t['scheduled_for_utc']);
                    $sessionMaxTs = max($sessionMaxTs, $t['scheduled_for_utc']);
                    $wib = CarbonImmutable::createFromTimestampUTC($t['scheduled_for_utc'])->setTimezone('Asia/Jakarta');
                    $this->assertGreaterThanOrEqual(9, $wib->hour);
                    $this->assertLessThanOrEqual(21, $wib->hour);
                }
            }
            if ($prevSessionMaxTs > 0) {
                $this->assertGreaterThanOrEqual($prevSessionMaxTs + 300, $sessionMinTs, 'Adjacent sessions must never overlap');
            }
            $prevSessionMaxTs = $sessionMaxTs;
        }
    }

    public function test_generator_throws_validation_error_when_today_has_passed_active_end_and_days_is_1(): void
    {
        [$a1] = $this->seedTwoAccountsWithSharedAndExclusiveGroups();
        $planner = app(CampaignPlannerService::class);
        $generator = app(CampaignScheduleGenerator::class);

        $accounts = $planner->eligibleAccounts();
        $matrix = $planner->buildSharedGroupsMatrix($accounts);
        // 2026-12-03 22:00 WIB (15:00 UTC) -> already past 21:00 WIB!
        $nowUtc = CarbonImmutable::create(2026, 12, 3, 15, 0, 0, 'UTC');

        $this->expectException(ValidationException::class);

        $generator->generate($accounts, $matrix, [
            'account_ids' => [$a1->id],
            'group_keys' => array_column($matrix, 'group_key'),
            'start_date_wib' => '2026-12-03',
            'days' => 1,
            'active_start_wib' => '09:00',
            'active_end_wib' => '21:00',
            'interval_min_hours' => 3,
            'interval_max_hours' => 4,
            'stagger_min_sec' => 20,
            'stagger_max_sec' => 45,
        ], $nowUtc);
    }

    public function test_safety_warnings_include_existing_db_scheduled_targets_per_wib_day(): void
    {
        [$a1] = $this->seedTwoAccountsWithSharedAndExclusiveGroups();
        $planner = app(CampaignPlannerService::class);

        $dayTargetUtc = CarbonImmutable::create(2026, 12, 4, 3, 0, 0, 'UTC'); // 2026-12-04 10:00 WIB
        $existingDispatch = Dispatch::create([
            'idempotency_key' => (string) Str::uuid(),
            'telegram_account_id' => $a1->id,
            'source_chat_id' => 777001,
            'source_message_id' => 100,
            'source_message_date' => $dayTargetUtc->subHour(),
            'mode' => 'scheduled',
            'scheduled_for_utc' => $dayTargetUtc,
            'confirmed_at' => $dayTargetUtc->subHour(),
        ]);

        // Seed 95 already-active scheduled targets on 2026-12-04 WIB for Bima
        for ($i = 1; $i <= 95; $i++) {
            DispatchTarget::create([
                'dispatch_id' => $existingDispatch->id,
                'chat_id' => -1007000000000 - $i,
                'target_name_snapshot' => "Existing {$i}",
                'status' => 'scheduled',
                'scheduled_for_utc' => $dayTargetUtc->addSeconds($i * 10),
            ]);
        }

        // Add 10 new targets on the same WIB day -> 95 + 10 = 105 (> 100!) -> must trigger daily warning!
        $planDispatches = [[
            'telegram_account_id' => $a1->id,
            'account_label' => 'Bima',
            'scheduled_for_utc' => $dayTargetUtc->addHours(4)->getTimestamp(),
            'targets' => array_map(fn ($k) => [
                'scheduled_for_utc' => $dayTargetUtc->addHours(4)->addSeconds($k * 25)->getTimestamp(),
            ], range(1, 10)),
        ]];

        $warnings = $planner->evaluateSafetyWarnings($planDispatches);
        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('105', implode(' ', $warnings));
    }
}
