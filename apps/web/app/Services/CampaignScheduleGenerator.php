<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Random\Engine\Mt19937;
use Random\Randomizer;

class CampaignScheduleGenerator
{
    /**
     * Generate randomized human-hours sessions with fair cross-account group assignment and per-target staggering.
     *
     * @param  Collection<int, \App\Models\TelegramAccount>  $accounts
     * @param  array<int, array<string, mixed>>  $sharedGroups
     * @param  array<string, mixed>  $params
     * @return array{
     *     seed: int,
     *     sessions: array<int, array<string, mixed>>,
     *     summary: array<string, mixed>,
     *     generator_warnings: array<int, string>
     * }
     */
    public function generate(
        Collection $accounts,
        array $sharedGroups,
        array $params,
        ?CarbonImmutable $nowUtc = null,
    ): array {
        $tz = (string) config('rajahemat.display_timezone', 'Asia/Jakarta');
        $now = ($nowUtc ?? CarbonImmutable::now('UTC'))->setTimezone('UTC');
        $nowWib = $now->setTimezone($tz);

        $selectedAccountIds = array_values(array_unique(array_map('strval', (array) ($params['account_ids'] ?? []))));
        $accountsById = $accounts->keyBy('id');
        $activeAccounts = [];
        foreach ($selectedAccountIds as $accId) {
            if ($accountsById->has($accId)) {
                $activeAccounts[$accId] = $accountsById->get($accId);
            }
        }

        if ($activeAccounts === []) {
            throw ValidationException::withMessages([
                'account_ids' => 'Pilih minimal satu akun Telegram berstatus Siap.',
            ]);
        }

        $selectedGroupKeys = array_values(array_unique(array_map('strval', (array) ($params['group_keys'] ?? []))));
        $sharedByKey = [];
        foreach ($sharedGroups as $g) {
            $sharedByKey[$g['group_key']] = $g;
        }

        // Keep only selected groups that have >= 1 member among selected accounts.
        $eligibleGroups = [];
        foreach ($selectedGroupKeys as $key) {
            if (! isset($sharedByKey[$key])) {
                continue;
            }
            $group = $sharedByKey[$key];
            $members = array_values(array_filter(
                $group['members'],
                fn (array $m) => isset($activeAccounts[$m['account_id']])
            ));
            if ($members === []) {
                continue;
            }
            $group['members'] = $members;
            $eligibleGroups[$key] = $group;
        }

        if ($eligibleGroups === []) {
            throw ValidationException::withMessages([
                'group_keys' => 'Pilih minimal satu grup aktif yang tergabung pada akun peserta.',
            ]);
        }

        $startDateStr = trim((string) ($params['start_date_wib'] ?? $nowWib->format('Y-m-d')));
        try {
            $startDateWib = CarbonImmutable::createFromFormat('Y-m-d', $startDateStr, $tz)->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'start_date_wib' => 'Format tanggal mulai WIB tidak valid.',
            ]);
        }

        if ($startDateWib->lt($nowWib->startOfDay())) {
            throw ValidationException::withMessages([
                'start_date_wib' => 'Tanggal mulai tidak boleh sebelum hari ini (WIB).',
            ]);
        }

        $days = max(1, min(7, (int) ($params['days'] ?? 1)));
        $activeStartStr = trim((string) ($params['active_start_wib'] ?? '09:00'));
        $activeEndStr = trim((string) ($params['active_end_wib'] ?? '21:00'));

        [$startH, $startM] = $this->parseHourMinute($activeStartStr, 'active_start_wib');
        [$endH, $endM] = $this->parseHourMinute($activeEndStr, 'active_end_wib');

        if (($endH * 60 + $endM) - ($startH * 60 + $startM) < 60) {
            throw ValidationException::withMessages([
                'active_end_wib' => 'Jam selesai aktif harus minimal 1 jam setelah jam mulai aktif.',
            ]);
        }

        $intervalMinHours = max(1, min(12, (int) ($params['interval_min_hours'] ?? 3)));
        $intervalMaxHours = max($intervalMinHours, min(12, (int) ($params['interval_max_hours'] ?? 4)));
        $staggerMinSec = max(0, min(300, (int) ($params['stagger_min_sec'] ?? config('rajahemat.stagger_default_min_sec', 20))));
        $staggerMaxSec = max($staggerMinSec, min(300, (int) ($params['stagger_max_sec'] ?? config('rajahemat.stagger_default_max_sec', 45))));
        $maxGroupsPerAcc = isset($params['max_groups_per_account_per_session']) && $params['max_groups_per_account_per_session'] !== '' && $params['max_groups_per_account_per_session'] !== null
            ? max(1, min(100, (int) $params['max_groups_per_account_per_session']))
            : null;

        $seed = isset($params['seed']) && is_numeric($params['seed'])
            ? (int) $params['seed']
            : random_int(1, 2_147_483_000);
        $rng = new Randomizer(new Mt19937($seed));

        $maxDispatchesTotal = max(1, (int) config('rajahemat.campaign_max_dispatches', 150));
        $maxDispatchesPerAccount = max(1, (int) config('rajahemat.campaign_max_dispatches_per_account', 50));
        $maxAllowedUtc = $now->addDays(365);

        $accountCount = count($activeAccounts);
        $estGroupsPerAccount = $maxGroupsPerAcc !== null
            ? min($maxGroupsPerAcc, (int) ceil(count($eligibleGroups) / $accountCount))
            : (int) ceil(count($eligibleGroups) / $accountCount);
        $estimatedSpanSec = max(0, $estGroupsPerAccount - 1) * $staggerMaxSec + 90;

        $groupUsageCount = array_fill_keys(array_keys($eligibleGroups), 0);
        $lastAccountForGroup = array_fill_keys(array_keys($eligibleGroups), null);
        $dispatchesPerAccount = array_fill_keys(array_keys($activeAccounts), 0);
        $totalDispatches = 0;

        $sessions = [];
        $generatorWarnings = [];
        $sessionNumber = 0;
        $minAllowedTodayWib = $nowWib->addMinutes(5);
        $lastTargetEndUtc = null;

        for ($dayIdx = 0; $dayIdx < $days; $dayIdx++) {
            $dayWib = $startDateWib->addDays($dayIdx);
            $dayStartBase = $dayWib->setTime($startH, $startM, 0);
            $dayEndWib = $dayWib->setTime($endH, $endM, 0);
            $cursor = $dayStartBase->addMinutes($rng->getInt(5, 25));

            if ($dayWib->isSameDay($nowWib)) {
                if ($dayEndWib->lt($minAllowedTodayWib)) {
                    continue;
                }
                if ($cursor->lt($minAllowedTodayWib)) {
                    $jitterMax = max(0, min(10, (int) floor($minAllowedTodayWib->diffInMinutes($dayEndWib))));
                    $cursor = $minAllowedTodayWib->addMinutes($jitterMax > 0 ? $rng->getInt(0, $jitterMax) : 0);
                }
            }

            if ($lastTargetEndUtc !== null) {
                $minNextDayCursorWib = $lastTargetEndUtc->setTimezone($tz)->addMinutes(5);
                if ($cursor->lt($minNextDayCursorWib)) {
                    $cursor = $minNextDayCursorWib;
                }
            }

            $daySessionIndex = 0;
            while ($cursor->lte($dayEndWib)) {
                if ($daySessionIndex > 0 && $cursor->addSeconds($estimatedSpanSec)->gt($dayEndWib)) {
                    break;
                }

                // Assign groups fairly across accounts that still have per-account dispatch capacity.
                $remainingAccounts = array_filter(
                    $activeAccounts,
                    fn ($acc, string $accId) => $dispatchesPerAccount[$accId] < $maxDispatchesPerAccount,
                    ARRAY_FILTER_USE_BOTH
                );
                if ($remainingAccounts === []) {
                    $generatorWarnings[] = "Kampanye dibatasi maksimal {$maxDispatchesTotal} pengiriman total ({$maxDispatchesPerAccount} per akun). Sebagian sesi akhir dipotong.";
                    break 2;
                }

                $assignments = $this->assignGroupsForSession(
                    $eligibleGroups,
                    $remainingAccounts,
                    $groupUsageCount,
                    $lastAccountForGroup,
                    $maxGroupsPerAcc,
                    $rng
                );

                // Build dispatches up to global & per-account caps without discarding already-built dispatches.
                $sessionDispatches = [];
                $sessionBaseUtc = $cursor->setTimezone('UTC');
                $sessionMaxTargetUtc = $sessionBaseUtc;
                $totalCapHit = false;
                $perAccountCapHit = false;

                $accountOrder = $rng->shuffleArray(array_keys($remainingAccounts));
                foreach ($accountOrder as $accId) {
                    $assignedGroups = $assignments[$accId] ?? [];
                    if ($assignedGroups === []) {
                        continue;
                    }

                    if ($totalDispatches >= $maxDispatchesTotal) {
                        $totalCapHit = true;
                        break;
                    }

                    if ($dispatchesPerAccount[$accId] >= $maxDispatchesPerAccount) {
                        $perAccountCapHit = true;

                        continue;
                    }

                    $shuffled = $rng->shuffleArray($assignedGroups);
                    $availableBufferSec = max(0, (int) $cursor->diffInSeconds($dayEndWib, false) - max(0, count($shuffled) - 1) * $staggerMaxSec);
                    $startOffsetMax = min(90, $availableBufferSec);
                    $targetCursorUtc = $sessionBaseUtc->addSeconds($startOffsetMax > 0 ? $rng->getInt(0, $startOffsetMax) : 0);

                    $targetsPayload = [];
                    foreach ($shuffled as $pos => $entry) {
                        if ($pos > 0) {
                            $targetCursorUtc = $targetCursorUtc->addSeconds($rng->getInt($staggerMinSec, $staggerMaxSec));
                        }

                        if ($targetCursorUtc->gt($maxAllowedUtc)) {
                            throw ValidationException::withMessages([
                                'start_date_wib' => 'Jadwal melewati batas maksimal 365 hari Telegram.',
                            ]);
                        }

                        if ($targetCursorUtc->gt($sessionMaxTargetUtc)) {
                            $sessionMaxTargetUtc = $targetCursorUtc;
                        }

                        $targetsPayload[] = [
                            'group_key' => $entry['group_key'],
                            'saved_group_id' => $entry['saved_group_id'],
                            'chat_id' => $entry['chat_id'],
                            'topic_id' => $entry['topic_id'],
                            'chat_title' => $entry['chat_title'],
                            'topic_title' => $entry['topic_title'],
                            'scheduled_for_utc' => $targetCursorUtc->getTimestamp(),
                            'scheduled_for_wib_label' => $targetCursorUtc->setTimezone($tz)->format('H:i:s'),
                        ];
                    }

                    $firstTargetUtc = $targetsPayload[0]['scheduled_for_utc'];
                    $lastTargetUtc = $targetsPayload[count($targetsPayload) - 1]['scheduled_for_utc'];

                    $sessionDispatches[] = [
                        'telegram_account_id' => $accId,
                        'account_label' => $activeAccounts[$accId]->label,
                        'scheduled_for_utc' => $firstTargetUtc,
                        'start_wib_label' => CarbonImmutable::createFromTimestampUTC($firstTargetUtc)->setTimezone($tz)->format('H:i:s'),
                        'end_wib_label' => CarbonImmutable::createFromTimestampUTC($lastTargetUtc)->setTimezone($tz)->format('H:i:s'),
                        'targets' => $targetsPayload,
                    ];

                    $dispatchesPerAccount[$accId]++;
                    $totalDispatches++;
                }

                if ($perAccountCapHit || $totalCapHit) {
                    $generatorWarnings[] = "Kampanye dibatasi maksimal {$maxDispatchesTotal} pengiriman total ({$maxDispatchesPerAccount} per akun). Sebagian sesi akhir dipotong.";
                }

                if ($sessionDispatches === []) {
                    break 2;
                }

                // Sort dispatches inside session chronologically by start time
                usort($sessionDispatches, fn (array $a, array $b) => $a['scheduled_for_utc'] <=> $b['scheduled_for_utc']);

                if ($sessionMaxTargetUtc->setTimezone($tz)->gt($dayEndWib)) {
                    $generatorWarnings[] = 'Sebaran target pada salah satu sesi melewati jam selesai aktif ('.$activeEndStr.' WIB). Pertimbangkan mengurangi jeda sebar atau membatasi maks. grup/akun/sesi.';
                }

                $sessionNumber++;
                $sessions[] = [
                    'session_number' => $sessionNumber,
                    'date_wib' => $dayWib->format('Y-m-d'),
                    'date_wib_label' => $dayWib->format('d M Y'),
                    'base_wib_label' => $cursor->format('H:i'),
                    'total_targets' => array_sum(array_map(fn (array $d) => count($d['targets']), $sessionDispatches)),
                    'dispatches' => $sessionDispatches,
                ];

                $lastTargetEndUtc = $sessionMaxTargetUtc;

                if ($totalCapHit || $totalDispatches >= $maxDispatchesTotal) {
                    break 2;
                }

                $daySessionIndex++;
                $nextByInterval = $cursor->addMinutes($rng->getInt($intervalMinHours * 60, $intervalMaxHours * 60));
                $nextAfterLastTarget = $sessionMaxTargetUtc->setTimezone($tz)->addMinutes(5);
                $cursor = $nextByInterval->gt($nextAfterLastTarget) ? $nextByInterval : $nextAfterLastTarget;
            }
        }

        if ($sessions === []) {
            throw ValidationException::withMessages([
                'active_end_wib' => 'Tidak ada slot jadwal valid yang tersisa pada rentang tanggal dan jam aktif WIB tersebut. Perpanjang jumlah hari atau ubah tanggal mulai ke besok.',
            ]);
        }

        $totalTargets = array_sum(array_column($sessions, 'total_targets'));
        $actualTotalDispatches = array_sum(array_map(fn (array $s) => count($s['dispatches']), $sessions));
        $perAccountSummary = [];
        foreach ($activeAccounts as $accId => $acc) {
            $accTargets = 0;
            $accSessions = 0;
            foreach ($sessions as $s) {
                foreach ($s['dispatches'] as $d) {
                    if ($d['telegram_account_id'] === $accId) {
                        $accSessions++;
                        $accTargets += count($d['targets']);
                    }
                }
            }
            $perAccountSummary[] = [
                'account_id' => $accId,
                'account_label' => $acc->label,
                'sessions_count' => $accSessions,
                'targets_count' => $accTargets,
            ];
        }

        return [
            'seed' => $seed,
            'sessions' => $sessions,
            'summary' => [
                'total_sessions' => count($sessions),
                'total_dispatches' => $actualTotalDispatches,
                'total_targets' => $totalTargets,
                'unique_groups_selected' => count($eligibleGroups),
                'per_account' => $perAccountSummary,
            ],
            'generator_warnings' => array_values(array_unique($generatorWarnings)),
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $eligibleGroups
     * @param  array<string, \App\Models\TelegramAccount>  $activeAccounts
     * @param  array<string, int>  $groupUsageCount
     * @param  array<string, string|null>  $lastAccountForGroup
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function assignGroupsForSession(
        array $eligibleGroups,
        array $activeAccounts,
        array &$groupUsageCount,
        array &$lastAccountForGroup,
        ?int $maxGroupsPerAcc,
        Randomizer $rng,
    ): array {
        $assigned = [];
        foreach (array_keys($activeAccounts) as $accId) {
            $assigned[$accId] = [];
        }

        $exclusiveKeys = [];
        $sharedKeys = [];
        foreach ($eligibleGroups as $key => $group) {
            if (count($group['members']) === 1) {
                $exclusiveKeys[] = $key;
            } else {
                $sharedKeys[] = $key;
            }
        }

        $sortByUsageWithRandomTieBreak = function (array $keys) use ($groupUsageCount, $rng): array {
            $shuffled = $rng->shuffleArray($keys);
            usort($shuffled, fn (string $a, string $b) => $groupUsageCount[$a] <=> $groupUsageCount[$b]);

            return $shuffled;
        };

        // Stage 1: exclusive groups (only 1 selected account is a member)
        foreach ($sortByUsageWithRandomTieBreak($exclusiveKeys) as $key) {
            $group = $eligibleGroups[$key];
            $member = $group['members'][0];
            $accId = $member['account_id'];
            if (! isset($assigned[$accId])) {
                continue;
            }
            if ($maxGroupsPerAcc !== null && count($assigned[$accId]) >= $maxGroupsPerAcc) {
                continue;
            }

            $assigned[$accId][] = [
                'group_key' => $key,
                'saved_group_id' => $member['saved_group_id'],
                'chat_id' => $group['chat_id'],
                'topic_id' => $group['topic_id'],
                'chat_title' => $group['chat_title'],
                'topic_title' => $group['topic_title'],
            ];
            $groupUsageCount[$key]++;
            $lastAccountForGroup[$key] = $accId;
        }

        // Stage 2: shared groups (>=2 selected accounts) -> assign to least-loaded eligible account,
        // preferring accounts other than lastAccountForGroup for natural rotation across sessions.
        foreach ($sortByUsageWithRandomTieBreak($sharedKeys) as $key) {
            $group = $eligibleGroups[$key];
            $candidates = [];
            foreach ($group['members'] as $member) {
                $accId = $member['account_id'];
                if (! isset($assigned[$accId])) {
                    continue;
                }
                if ($maxGroupsPerAcc !== null && count($assigned[$accId]) >= $maxGroupsPerAcc) {
                    continue;
                }
                $candidates[] = $member;
            }

            if ($candidates === []) {
                continue;
            }

            $minLoad = min(array_map(fn (array $m) => count($assigned[$m['account_id']]), $candidates));
            $leastLoaded = array_values(array_filter(
                $candidates,
                fn (array $m) => count($assigned[$m['account_id']]) === $minLoad
            ));

            $prevAcc = $lastAccountForGroup[$key] ?? null;
            $rotated = array_values(array_filter(
                $leastLoaded,
                fn (array $m) => $m['account_id'] !== $prevAcc
            ));
            $pool = $rotated !== [] ? $rotated : $leastLoaded;
            $chosen = $pool[$rng->getInt(0, count($pool) - 1)];
            $accId = $chosen['account_id'];

            $assigned[$accId][] = [
                'group_key' => $key,
                'saved_group_id' => $chosen['saved_group_id'],
                'chat_id' => $group['chat_id'],
                'topic_id' => $group['topic_id'],
                'chat_title' => $group['chat_title'],
                'topic_title' => $group['topic_title'],
            ];
            $groupUsageCount[$key]++;
            $lastAccountForGroup[$key] = $accId;
        }

        return $assigned;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseHourMinute(string $value, string $field): array
    {
        if (! preg_match('/^(\d{2}):(\d{2})$/', $value, $m)) {
            throw ValidationException::withMessages([
                $field => 'Format jam WIB harus HH:MM (contoh: 09:00).',
            ]);
        }

        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h < 0 || $h > 23 || $min < 0 || $min > 59) {
            throw ValidationException::withMessages([
                $field => 'Nilai jam WIB tidak valid.',
            ]);
        }

        return [$h, $min];
    }
}
