<?php

namespace App\Services;

use App\Exceptions\TdlibServiceException;
use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\DispatchEvent;
use App\Models\DispatchTarget;
use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class CampaignCreator
{
    public function __construct(
        private readonly TdlibClient $tdlib,
        private readonly PreviewStorageService $previews,
    ) {}

    /**
     * Atomically validate and create all multi-account scheduled dispatches for a previewed campaign.
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, Dispatch>
     */
    public function create(array $data): Collection
    {
        $baseKey = (string) $data['idempotency_key'];
        $maxTotal = max(1, (int) config('rajahemat.campaign_max_dispatches', 150));
        $maxPerAccount = max(1, (int) config('rajahemat.campaign_max_dispatches_per_account', 50));

        $existing = $this->findExistingBatch($baseKey, $maxTotal);
        if ($existing->isNotEmpty()) {
            return $existing;
        }

        $rawDispatches = (array) ($data['dispatches'] ?? []);
        if ($rawDispatches === []) {
            throw ValidationException::withMessages([
                'dispatches' => 'Rencana kampanye kosong. Buat preview jadwal terlebih dahulu.',
            ]);
        }

        if (count($rawDispatches) > $maxTotal) {
            throw ValidationException::withMessages([
                'dispatches' => "Maksimal {$maxTotal} pengiriman per kampanye.",
            ]);
        }

        $accountIds = array_values(array_unique(array_map(
            fn (array $d) => (string) ($d['telegram_account_id'] ?? ''),
            $rawDispatches
        )));

        $accountsById = TelegramAccount::query()
            ->whereIn('id', $accountIds)
            ->get()
            ->keyBy('id');

        $nowUtc = CarbonImmutable::now('UTC');
        $minAllowedUtc = $nowUtc->addMinutes(2);
        $maxAllowedUtc = $nowUtc->addDays(365);

        $perAccountDispatchCount = [];
        $allGroupIds = [];
        foreach ($rawDispatches as $d) {
            foreach ((array) ($d['targets'] ?? []) as $t) {
                $allGroupIds[] = (int) ($t['saved_group_id'] ?? 0);
            }
        }
        $groupsById = SavedGroup::query()
            ->whereIn('id', array_values(array_unique(array_filter($allGroupIds))))
            ->get()
            ->keyBy('id');

        /** @var array<int, array<string, mixed>> $validatedItems */
        $validatedItems = [];
        /** @var array<string, array{account: TelegramAccount, message_id: int}> $uniqueSources */
        $uniqueSources = [];

        foreach ($rawDispatches as $idx => $raw) {
            $accId = (string) ($raw['telegram_account_id'] ?? '');
            /** @var TelegramAccount|null $account */
            $account = $accountsById->get($accId);

            if (! $account || $account->archived_at !== null || $account->auth_status !== 'ready') {
                throw ValidationException::withMessages([
                    'dispatches' => 'Salah satu akun peserta tidak berstatus Siap atau sudah diarsipkan.',
                ]);
            }

            if ($account->is_queue_paused) {
                throw ValidationException::withMessages([
                    'dispatches' => "Antrean akun {$account->label} sedang dijeda. Selesaikan pemulihan di menu Akun terlebih dahulu.",
                ]);
            }

            if (! $account->store_bot_chat_id) {
                throw ValidationException::withMessages([
                    'dispatches' => "Bot toko belum di-resolve untuk akun {$account->label}.",
                ]);
            }

            $perAccountDispatchCount[$accId] = ($perAccountDispatchCount[$accId] ?? 0) + 1;
            if ($perAccountDispatchCount[$accId] > $maxPerAccount) {
                throw ValidationException::withMessages([
                    'dispatches' => "Akun {$account->label} melebihi batas maksimal {$maxPerAccount} jadwal dalam satu kampanye.",
                ]);
            }

            $sourceMessageId = (int) ($raw['source_message_id'] ?? 0);
            if ($sourceMessageId <= 0) {
                throw ValidationException::withMessages([
                    'dispatches' => "Pesan promo sumber belum dipilih untuk akun {$account->label}.",
                ]);
            }

            $rawTargets = (array) ($raw['targets'] ?? []);
            if ($rawTargets === []) {
                throw ValidationException::withMessages([
                    'dispatches' => "Daftar tujuan kosong pada pengiriman #".($idx + 1).'.',
                ]);
            }

            $validatedTargets = [];
            $seenCanonicalInDispatch = [];

            foreach ($rawTargets as $t) {
                $groupId = (int) ($t['saved_group_id'] ?? 0);
                /** @var SavedGroup|null $group */
                $group = $groupsById->get($groupId);

                if (! $group || ! $group->is_active || $group->telegram_account_id !== $account->id) {
                    throw ValidationException::withMessages([
                        'dispatches' => "Salah satu grup tujuan tidak aktif atau bukan milik akun {$account->label}.",
                    ]);
                }

                $canonicalKey = "{$group->chat_id}:".($group->topic_id ?? 0);
                if (isset($seenCanonicalInDispatch[$canonicalKey])) {
                    throw ValidationException::withMessages([
                        'dispatches' => "Terdapat grup tujuan duplikat ({$group->chat_title}) dalam satu sesi pengiriman.",
                    ]);
                }
                $seenCanonicalInDispatch[$canonicalKey] = true;

                $ts = (int) ($t['scheduled_for_utc'] ?? 0);
                if ($ts <= 0) {
                    throw ValidationException::withMessages([
                        'dispatches' => 'Timestamp jadwal target tidak valid.',
                    ]);
                }

                $targetUtc = CarbonImmutable::createFromTimestampUTC($ts);
                if ($targetUtc->lt($minAllowedUtc)) {
                    throw ValidationException::withMessages([
                        'dispatches' => 'Ada waktu jadwal yang sudah terlalu dekat (< 2 menit dari sekarang). Klik Acak Ulang untuk memperbarui jadwal.',
                    ]);
                }
                if ($targetUtc->gt($maxAllowedUtc)) {
                    throw ValidationException::withMessages([
                        'dispatches' => 'Waktu jadwal melewati batas maksimal 365 hari sesuai ketentuan Telegram.',
                    ]);
                }

                $validatedTargets[] = [
                    'group' => $group,
                    'scheduled_for_utc' => $targetUtc,
                ];
            }

            usort(
                $validatedTargets,
                fn (array $a, array $b) => $a['scheduled_for_utc']->getTimestamp() <=> $b['scheduled_for_utc']->getTimestamp()
            );

            $sourceKey = "{$account->id}:{$sourceMessageId}";
            $uniqueSources[$sourceKey] = ['account' => $account, 'message_id' => $sourceMessageId];

            $validatedItems[] = [
                'account' => $account,
                'source_message_id' => $sourceMessageId,
                'source_message_date' => ! empty($raw['source_message_date_utc'])
                    ? CarbonImmutable::createFromTimestampUTC((int) $raw['source_message_date_utc'])
                    : $nowUtc,
                'source_caption_excerpt' => mb_substr(trim((string) ($raw['source_caption'] ?? '')), 0, 500),
                'photo_file_id' => ! empty($raw['photo_file_id']) ? (int) $raw['photo_file_id'] : null,
                'scheduled_for_utc' => $validatedTargets[0]['scheduled_for_utc'],
                'targets' => $validatedTargets,
            ];
        }

        // Verify each unique (account_id, source_message_id) ONCE against TDLib.
        foreach ($uniqueSources as $src) {
            /** @var TelegramAccount $acc */
            $acc = $src['account'];
            $msgId = $src['message_id'];

            try {
                $verified = $this->tdlib->verifyMessage($acc->id, (int) $acc->store_bot_chat_id, $msgId);
            } catch (TdlibServiceException $e) {
                throw ValidationException::withMessages([
                    'dispatches' => "Gagal memverifikasi pesan #{$msgId} pada akun {$acc->label}: {$e->getMessage()}",
                ]);
            }

            if (! ($verified['exists'] ?? false) || ! ($verified['has_photo'] ?? false)) {
                throw ValidationException::withMessages([
                    'dispatches' => "Pesan foto #{$msgId} tidak ditemukan pada chat bot toko akun {$acc->label}.",
                ]);
            }

            if (! ($verified['can_be_forwarded'] ?? false)) {
                throw ValidationException::withMessages([
                    'dispatches' => "Pesan #{$msgId} pada akun {$acc->label} diproteksi dari penerusan (forward) oleh Telegram.",
                ]);
            }
        }

        // Sort dispatches chronologically by earliest scheduled_for_utc before persistence.
        usort(
            $validatedItems,
            fn (array $a, array $b) => $a['scheduled_for_utc']->getTimestamp() <=> $b['scheduled_for_utc']->getTimestamp()
        );

        $slotKeys = [];
        $slotPreviews = [];
        foreach ($validatedItems as $idx => $item) {
            $slotKey = $this->deriveSlotKey($baseKey, $idx);
            $slotKeys[$idx] = $slotKey;

            $previewPath = null;
            $previewExpiresAt = null;
            if ($item['photo_file_id'] !== null) {
                try {
                    $promoted = $this->previews->promoteForDispatch($item['account'], $item['photo_file_id'], $slotKey);
                    $previewPath = $promoted['path'];
                    $previewExpiresAt = $promoted['expires_at'];
                } catch (\Throwable) {
                    // Non-fatal: proceed without cached history preview.
                }
            }
            $slotPreviews[$idx] = ['path' => $previewPath, 'expires_at' => $previewExpiresAt];
        }

        try {
            $created = DB::transaction(function () use ($validatedItems, $slotKeys, $slotPreviews): Collection {
                $now = now()->utc();
                $dispatches = collect();

                foreach ($validatedItems as $idx => $item) {
                    /** @var TelegramAccount $account */
                    $account = $item['account'];
                    $dispatch = Dispatch::create([
                        'idempotency_key' => $slotKeys[$idx],
                        'telegram_account_id' => $account->id,
                        'parent_dispatch_id' => null,
                        'source_chat_id' => (int) $account->store_bot_chat_id,
                        'source_message_id' => $item['source_message_id'],
                        'source_message_date' => $item['source_message_date'],
                        'source_caption_excerpt' => $item['source_caption_excerpt'],
                        'source_preview_path' => $slotPreviews[$idx]['path'],
                        'source_preview_expires_at' => $slotPreviews[$idx]['expires_at'],
                        'mode' => 'scheduled',
                        'scheduled_for_utc' => $item['scheduled_for_utc'],
                        'confirmed_at' => $now,
                    ]);

                    foreach ($item['targets'] as $t) {
                        /** @var SavedGroup $group */
                        $group = $t['group'];
                        $target = DispatchTarget::create([
                            'dispatch_id' => $dispatch->id,
                            'saved_group_id' => $group->id,
                            'chat_id' => $group->chat_id,
                            'topic_id' => $group->topic_id,
                            'target_name_snapshot' => $group->chat_title,
                            'topic_name_snapshot' => $group->topic_title,
                            'status' => 'pending',
                            'scheduled_for_utc' => $t['scheduled_for_utc'],
                        ]);

                        DispatchEvent::create([
                            'dispatch_target_id' => $target->id,
                            'event_type' => 'created',
                            'from_status' => null,
                            'to_status' => 'pending',
                            'payload_sanitized' => ['mode' => 'scheduled', 'campaign' => true],
                            'created_at' => $now,
                        ]);
                    }

                    $dispatches->push($dispatch);
                }

                return $dispatches;
            });
        } catch (UniqueConstraintViolationException|QueryException) {
            $concurrent = $this->findExistingBatch($baseKey, $maxTotal);
            if ($concurrent->isNotEmpty()) {
                return $concurrent;
            }

            throw ValidationException::withMessages([
                'idempotency_key' => 'Gagal menyimpan kampanye karena konflik data.',
            ]);
        }

        // Dispatch ProcessAccountQueueJob ONCE per participating account.
        $participatingAccountIds = $created->pluck('telegram_account_id')->unique()->values();
        foreach ($participatingAccountIds as $accId) {
            ProcessAccountQueueJob::dispatch((string) $accId);
        }

        return $created;
    }

    private function deriveSlotKey(string $baseKey, int $index): string
    {
        if ($index === 0) {
            return $baseKey;
        }

        return Uuid::uuid5($baseKey, "campaign:{$index}")->toString();
    }

    /**
     * @return Collection<int, Dispatch>
     */
    private function findExistingBatch(string $baseKey, int $maxTotal): Collection
    {
        if (! Dispatch::query()->where('idempotency_key', $baseKey)->exists()) {
            return collect();
        }

        $candidateKeys = [];
        for ($i = 0; $i < $maxTotal; $i++) {
            $candidateKeys[] = $this->deriveSlotKey($baseKey, $i);
        }

        return Dispatch::query()
            ->whereIn('idempotency_key', $candidateKeys)
            ->orderBy('id')
            ->get();
    }
}
