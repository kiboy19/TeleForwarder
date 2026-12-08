<?php

namespace App\Services;

use App\Exceptions\TdlibServiceException;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class CampaignPlannerService
{
    public function __construct(private readonly TdlibClient $tdlib) {}

    /**
     * @return Collection<int, TelegramAccount>
     */
    public function eligibleAccounts(): Collection
    {
        return TelegramAccount::active()
            ->where('auth_status', 'ready')
            ->where('is_queue_paused', false)
            ->whereNotNull('store_bot_chat_id')
            ->with([
                'savedGroups' => fn ($q) => $q->where('is_active', true)->orderBy('chat_title')->orderBy('topic_title'),
            ])
            ->orderBy('label')
            ->get();
    }

    /**
     * Group all active saved groups across eligible accounts by canonical (chat_id, topic_id).
     *
     * @param  Collection<int, TelegramAccount>  $accounts
     * @return array<int, array{
     *     group_key: string,
     *     chat_id: int,
     *     topic_id: int|null,
     *     chat_title: string,
     *     topic_title: string|null,
     *     shared_count: int,
     *     members: array<int, array{
     *         account_id: string,
     *         account_label: string,
     *         saved_group_id: int,
     *         posting_rules_note: string|null
     *     }>
     * }>
     */
    public function buildSharedGroupsMatrix(Collection $accounts): array
    {
        $buckets = [];

        foreach ($accounts as $account) {
            foreach ($account->savedGroups as $group) {
                if (! $group->is_active) {
                    continue;
                }

                $topicId = $group->topic_id !== null ? (int) $group->topic_id : null;
                $key = "{$group->chat_id}:".($topicId ?? 0);

                if (! isset($buckets[$key])) {
                    $buckets[$key] = [
                        'group_key' => $key,
                        'chat_id' => (int) $group->chat_id,
                        'topic_id' => $topicId,
                        'chat_title' => (string) $group->chat_title,
                        'topic_title' => $group->topic_title !== null ? (string) $group->topic_title : null,
                        'shared_count' => 0,
                        'members' => [],
                    ];
                }

                $buckets[$key]['members'][] = [
                    'account_id' => $account->id,
                    'account_label' => $account->label,
                    'saved_group_id' => (int) $group->id,
                    'posting_rules_note' => $group->posting_rules_note,
                    'can_send_photos' => $group->can_send_photos,
                ];
                $buckets[$key]['shared_count'] = count($buckets[$key]['members']);
            }
        }

        $matrix = array_values($buckets);
        usort($matrix, function (array $a, array $b): int {
            $cmp = strcasecmp($a['chat_title'], $b['chat_title']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcasecmp((string) ($a['topic_title'] ?? ''), (string) ($b['topic_title'] ?? ''));
        });

        return $matrix;
    }

    /**
     * Fetch store bot messages for each account and auto-match against the reference caption.
     *
     * @param  Collection<int, TelegramAccount>  $accounts
     * @return array<int, array{
     *     account_id: string,
     *     account_label: string,
     *     match_type: string,
     *     matched_message: array<string, mixed>|null,
     *     messages: array<int, array<string, mixed>>,
     *     error: string|null
     * }>
     */
    public function matchMessagesForAccounts(Collection $accounts, string $referenceCaption): array
    {
        $refNorm = $this->normalizeCaption($referenceCaption);
        $refPrefix = mb_strlen($refNorm) >= 20 ? mb_substr($refNorm, 0, 80) : '';
        $results = [];

        foreach ($accounts as $account) {
            if (! $account->store_bot_chat_id) {
                $results[] = [
                    'account_id' => $account->id,
                    'account_label' => $account->label,
                    'match_type' => 'error',
                    'matched_message' => null,
                    'messages' => [],
                    'error' => 'Bot toko belum di-resolve pada akun ini.',
                ];

                continue;
            }

            try {
                $messages = $this->tdlib->listMessages($account->id, (int) $account->store_bot_chat_id, 30);
            } catch (TdlibServiceException|\Throwable $e) {
                $results[] = [
                    'account_id' => $account->id,
                    'account_label' => $account->label,
                    'match_type' => 'error',
                    'matched_message' => null,
                    'messages' => [],
                    'error' => $e->getMessage() ?: 'Gagal memuat pesan bot toko.',
                ];

                continue;
            }

            $matched = null;
            $matchType = 'unmatched';

            if ($refNorm !== '') {
                foreach ($messages as $msg) {
                    if (! ($msg['can_be_forwarded'] ?? false)) {
                        continue;
                    }
                    $candNorm = $this->normalizeCaption((string) ($msg['caption'] ?? ''));
                    if ($candNorm === $refNorm) {
                        $matched = $msg;
                        $matchType = 'exact';
                        break;
                    }
                }

                if ($matched === null && $refPrefix !== '') {
                    foreach ($messages as $msg) {
                        if (! ($msg['can_be_forwarded'] ?? false)) {
                            continue;
                        }
                        $candNorm = $this->normalizeCaption((string) ($msg['caption'] ?? ''));
                        if ($candNorm !== '' && str_starts_with($candNorm, $refPrefix)) {
                            $matched = $msg;
                            $matchType = 'prefix';
                            break;
                        }
                    }
                }
            }

            $results[] = [
                'account_id' => $account->id,
                'account_label' => $account->label,
                'match_type' => $matchType,
                'matched_message' => $matched,
                'messages' => $messages,
                'error' => null,
            ];
        }

        return $results;
    }

    /**
     * Evaluate non-blocking anti-spam warnings per WIB calendar day per account,
     * including already-active (pending/scheduled) targets in the database.
     *
     * @param  array<int, array<string, mixed>>  $planDispatches
     * @return array<int, string>
     */
    public function evaluateSafetyWarnings(array $planDispatches, ?CarbonImmutable $nowUtc = null): array
    {
        if ($planDispatches === []) {
            return [];
        }

        $tz = (string) config('rajahemat.display_timezone', 'Asia/Jakarta');
        $accountLabels = [];
        $plannedPerAccountDay = [];
        $dispatchTimesPerAccount = [];
        $hasDawnSlot = false;

        foreach ($planDispatches as $dispatch) {
            $accId = (string) ($dispatch['telegram_account_id'] ?? '');
            if ($accId === '') {
                continue;
            }
            $accountLabels[$accId] = (string) ($dispatch['account_label'] ?? $accId);
            if (isset($dispatch['scheduled_for_utc'])) {
                $dispatchTimesPerAccount[$accId][] = (int) $dispatch['scheduled_for_utc'];
            }

            foreach ((array) ($dispatch['targets'] ?? []) as $target) {
                $ts = (int) ($target['scheduled_for_utc'] ?? $dispatch['scheduled_for_utc'] ?? 0);
                if ($ts <= 0) {
                    continue;
                }
                $wib = CarbonImmutable::createFromTimestampUTC($ts)->setTimezone($tz);
                $dayKey = $wib->format('Y-m-d');
                $plannedPerAccountDay[$accId][$dayKey] = ($plannedPerAccountDay[$accId][$dayKey] ?? 0) + 1;
                if ($wib->hour < 7) {
                    $hasDawnSlot = true;
                }
            }
        }

        $accountIds = array_keys($plannedPerAccountDay);
        $existingPerAccountDay = [];

        if ($accountIds !== []) {
            $existingTargets = DispatchTarget::query()
                ->select(['dispatches.telegram_account_id', 'dispatch_targets.scheduled_for_utc as target_sched', 'dispatches.scheduled_for_utc as dispatch_sched'])
                ->join('dispatches', 'dispatches.id', '=', 'dispatch_targets.dispatch_id')
                ->whereIn('dispatches.telegram_account_id', $accountIds)
                ->where('dispatches.mode', 'scheduled')
                ->whereIn('dispatch_targets.status', ['pending', 'scheduled'])
                ->get();

            foreach ($existingTargets as $row) {
                $rawSched = $row->target_sched ?? $row->dispatch_sched;
                if (! $rawSched) {
                    continue;
                }
                $wib = CarbonImmutable::parse($rawSched, 'UTC')->setTimezone($tz);
                $accId = (string) $row->telegram_account_id;
                $dayKey = $wib->format('Y-m-d');
                $existingPerAccountDay[$accId][$dayKey] = ($existingPerAccountDay[$accId][$dayKey] ?? 0) + 1;
            }
        }

        $warnings = [];

        foreach ($plannedPerAccountDay as $accId => $days) {
            $label = $accountLabels[$accId] ?? $accId;
            foreach ($days as $dayKey => $plannedCount) {
                $existingCount = $existingPerAccountDay[$accId][$dayKey] ?? 0;
                $total = $plannedCount + $existingCount;
                if ($total > 100) {
                    $dateLabel = CarbonImmutable::createFromFormat('Y-m-d', $dayKey, $tz)->format('d M Y');
                    $suffix = $existingCount > 0 ? " (termasuk {$existingCount} jadwal aktif sebelumnya)" : '';
                    $warnings[] = "Akun {$label} terjadwal {$total} pengiriman pada {$dateLabel} WIB{$suffix}. Disarankan maks. 100/hari/akun.";
                }
            }
        }

        foreach ($dispatchTimesPerAccount as $accId => $times) {
            sort($times);
            for ($i = 1; $i < count($times); $i++) {
                if (($times[$i] - $times[$i - 1]) < 7200) {
                    $label = $accountLabels[$accId] ?? $accId;
                    $warnings[] = "Akun {$label} memiliki jarak antar-sesi kurang dari 2 jam (disarankan 3–4 jam agar aman dari anti-spam).";
                    break;
                }
            }
        }

        if ($hasDawnSlot) {
            $warnings[] = 'Terdapat jadwal pada jam subuh (00:00–06:59 WIB). Disarankan kirim pada jam aktif manusia (09:00–21:00 WIB).';
        }

        return array_values(array_unique($warnings));
    }

    public function normalizeCaption(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $text)));
    }
}
