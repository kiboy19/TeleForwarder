<?php

namespace App\Services;

use App\Exceptions\TdlibServiceException;
use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\DispatchEvent;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class DispatchCreator
{
    public const MAX_BULK_SCHEDULES = 50;

    public function __construct(
        private readonly TdlibClient $tdlib,
        private readonly TargetDeduplicator $deduplicator,
        private readonly ScheduleTimeValidator $scheduleValidator,
        private readonly PreviewStorageService $previews,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(TelegramAccount $account, array $data): Dispatch
    {
        return $this->createBatch($account, $data)->firstOrFail();
    }

    /**
     * Create one dispatch (immediate or single schedule) or multiple chronological dispatches (bulk scheduled).
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, Dispatch>
     */
    public function createBatch(TelegramAccount $account, array $data): Collection
    {
        $idempotencyKey = (string) $data['idempotency_key'];

        $existingBatch = $this->findExistingBatch($idempotencyKey);
        if ($existingBatch->isNotEmpty()) {
            return $existingBatch;
        }

        if ($account->archived_at !== null || $account->auth_status !== 'ready') {
            throw ValidationException::withMessages([
                'telegram_account_id' => 'Akun pengirim belum berstatus Siap atau sudah diarsipkan.',
            ]);
        }

        if ($account->is_queue_paused) {
            throw ValidationException::withMessages([
                'telegram_account_id' => 'Antrean akun ini sedang dijeda. Selesaikan pemulihan di menu Akun terlebih dahulu.',
            ]);
        }

        if (! $account->store_bot_chat_id) {
            throw ValidationException::withMessages([
                'telegram_account_id' => 'Bot toko belum di-resolve untuk akun ini. Atur terlebih dahulu di menu Akun.',
            ]);
        }

        $targets = $this->deduplicator->resolve(
            $account,
            (array) ($data['saved_group_ids'] ?? []),
            (array) ($data['tag_ids'] ?? []),
        );

        if ($targets->isEmpty()) {
            throw ValidationException::withMessages([
                'saved_group_ids' => 'Pilih minimal satu grup aktif atau tag yang memiliki grup aktif.',
            ]);
        }

        $mode = (string) $data['mode'];
        /** @var array<int, CarbonImmutable|null> $scheduleSlotsUtc */
        $scheduleSlotsUtc = [null];
        if ($mode === 'scheduled') {
            $scheduleSlotsUtc = $this->resolveScheduledSlotsUtc($data);
        }

        $staggerTargets = $mode === 'scheduled'
            && filter_var($data['stagger_targets'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && $targets->count() > 1;
        $staggerMinSec = max(0, (int) ($data['stagger_min_sec'] ?? config('rajahemat.stagger_default_min_sec', 20)));
        $staggerMaxSec = max($staggerMinSec, (int) ($data['stagger_max_sec'] ?? config('rajahemat.stagger_default_max_sec', 45)));

        /** @var array<int, array<int, array{group: mixed, scheduled_for_utc: CarbonImmutable|null}>> $slotTargetPlans */
        $slotTargetPlans = [];
        $maxAllowedUtc = CarbonImmutable::now('UTC')->addDays(365);
        $errorField = array_key_exists('scheduled_for_wibs', $data) ? 'scheduled_for_wibs' : 'scheduled_for_wib';

        foreach ($scheduleSlotsUtc as $idx => $scheduledForUtc) {
            if ($staggerTargets && $scheduledForUtc !== null) {
                $shuffled = $targets->shuffle()->values();
                $cursorUtc = $scheduledForUtc;
                $plan = [];
                foreach ($shuffled as $pos => $group) {
                    if ($pos > 0) {
                        $cursorUtc = $cursorUtc->addSeconds(random_int($staggerMinSec, $staggerMaxSec));
                    }
                    if ($cursorUtc->gt($maxAllowedUtc)) {
                        throw ValidationException::withMessages([
                            $errorField => 'Sebaran waktu antar-grup melewati batas maksimal 365 hari Telegram. Majukan waktu jadwal atau matikan sebar waktu.',
                        ]);
                    }
                    $plan[] = ['group' => $group, 'scheduled_for_utc' => $cursorUtc];
                }
                $slotTargetPlans[$idx] = $plan;
            } else {
                $slotTargetPlans[$idx] = $targets
                    ->map(fn ($group) => ['group' => $group, 'scheduled_for_utc' => null])
                    ->all();
            }
        }

        $sourceMessageId = (int) $data['source_message_id'];
        try {
            $verified = $this->tdlib->verifyMessage($account->id, (int) $account->store_bot_chat_id, $sourceMessageId);
        } catch (TdlibServiceException $e) {
            throw ValidationException::withMessages([
                'source_message_id' => $e->getMessage(),
            ]);
        }

        if (! ($verified['exists'] ?? false) || ! ($verified['has_photo'] ?? false)) {
            throw ValidationException::withMessages([
                'source_message_id' => 'Pesan broadcast foto tidak ditemukan pada chat bot toko akun ini.',
            ]);
        }

        if (! ($verified['can_be_forwarded'] ?? false)) {
            throw ValidationException::withMessages([
                'source_message_id' => 'Pesan sumber diproteksi dari penerusan (forward) oleh Telegram.',
            ]);
        }

        $slotKeys = [];
        $slotPreviews = [];
        foreach ($scheduleSlotsUtc as $idx => $_utc) {
            $slotKey = $this->deriveSlotKey($idempotencyKey, $idx);
            $slotKeys[$idx] = $slotKey;

            $previewPath = null;
            $previewExpiresAt = null;
            if (! empty($data['photo_file_id'])) {
                try {
                    $promoted = $this->previews->promoteForDispatch($account, (int) $data['photo_file_id'], $slotKey);
                    $previewPath = $promoted['path'];
                    $previewExpiresAt = $promoted['expires_at'];
                } catch (\Throwable) {
                    // Non-fatal: dispatch still proceeds without cached history thumbnail.
                }
            }
            $slotPreviews[$idx] = ['path' => $previewPath, 'expires_at' => $previewExpiresAt];
        }

        $sourceDate = ! empty($data['source_message_date_utc'])
            ? CarbonImmutable::createFromTimestampUTC((int) $data['source_message_date_utc'])
            : CarbonImmutable::now('UTC');

        $captionExcerpt = mb_substr(trim((string) ($data['source_caption'] ?? '')), 0, 500);

        try {
            $dispatches = DB::transaction(function () use (
                $slotKeys,
                $slotPreviews,
                $account,
                $sourceMessageId,
                $sourceDate,
                $captionExcerpt,
                $mode,
                $scheduleSlotsUtc,
                $slotTargetPlans,
                $data
            ): Collection {
                $now = now()->utc();
                $created = collect();

                foreach ($scheduleSlotsUtc as $idx => $scheduledForUtc) {
                    $dispatch = Dispatch::create([
                        'idempotency_key' => $slotKeys[$idx],
                        'telegram_account_id' => $account->id,
                        'parent_dispatch_id' => $data['parent_dispatch_id'] ?? null,
                        'source_chat_id' => (int) $account->store_bot_chat_id,
                        'source_message_id' => $sourceMessageId,
                        'source_message_date' => $sourceDate,
                        'source_caption_excerpt' => $captionExcerpt,
                        'source_preview_path' => $slotPreviews[$idx]['path'],
                        'source_preview_expires_at' => $slotPreviews[$idx]['expires_at'],
                        'mode' => $mode,
                        'scheduled_for_utc' => $scheduledForUtc,
                        'confirmed_at' => $now,
                    ]);

                    foreach ($slotTargetPlans[$idx] as $entry) {
                        $group = $entry['group'];
                        $target = DispatchTarget::create([
                            'dispatch_id' => $dispatch->id,
                            'saved_group_id' => $group->id,
                            'chat_id' => $group->chat_id,
                            'topic_id' => $group->topic_id,
                            'target_name_snapshot' => $group->chat_title,
                            'topic_name_snapshot' => $group->topic_title,
                            'status' => 'pending',
                            'scheduled_for_utc' => $entry['scheduled_for_utc'],
                        ]);

                        DispatchEvent::create([
                            'dispatch_target_id' => $target->id,
                            'event_type' => 'created',
                            'from_status' => null,
                            'to_status' => 'pending',
                            'payload_sanitized' => ['mode' => $mode],
                            'created_at' => $now,
                        ]);
                    }

                    $created->push($dispatch);
                }

                return $created;
            });
        } catch (UniqueConstraintViolationException|QueryException) {
            $concurrent = $this->findExistingBatch($idempotencyKey);
            if ($concurrent->isNotEmpty()) {
                return $concurrent;
            }
            throw ValidationException::withMessages([
                'idempotency_key' => 'Gagal menyimpan pengiriman karena konflik data.',
            ]);
        }

        ProcessAccountQueueJob::dispatch($account->id);

        return $dispatches;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, CarbonImmutable>
     */
    private function resolveScheduledSlotsUtc(array $data): array
    {
        $usesBulkField = array_key_exists('scheduled_for_wibs', $data);
        $errorField = $usesBulkField ? 'scheduled_for_wibs' : 'scheduled_for_wib';

        $rawList = [];
        if ($usesBulkField && is_array($data['scheduled_for_wibs'])) {
            foreach ($data['scheduled_for_wibs'] as $item) {
                $trimmed = trim((string) $item);
                if ($trimmed !== '') {
                    $rawList[] = $trimmed;
                }
            }
        } elseif (! empty($data['scheduled_for_wib'])) {
            $trimmed = trim((string) $data['scheduled_for_wib']);
            if ($trimmed !== '') {
                $rawList[] = $trimmed;
            }
        }

        if ($rawList === []) {
            throw ValidationException::withMessages([
                $errorField => 'Tambahkan minimal satu waktu jadwal (WIB).',
            ]);
        }

        if (count($rawList) > self::MAX_BULK_SCHEDULES) {
            throw ValidationException::withMessages([
                $errorField => 'Maksimal '.self::MAX_BULK_SCHEDULES.' jadwal dalam satu kali pengiriman massal.',
            ]);
        }

        $tz = (string) config('rajahemat.display_timezone', 'Asia/Jakarta');
        $parsedSlots = [];
        $seenTimestamps = [];

        foreach ($rawList as $idx => $raw) {
            try {
                $utc = $this->scheduleValidator->parseWibToUtc($raw);
            } catch (ValidationException $e) {
                $firstMsg = collect($e->errors())->flatten()->first() ?: 'Waktu jadwal tidak valid.';
                $message = count($rawList) > 1 ? 'Jadwal #'.($idx + 1).': '.$firstMsg : $firstMsg;
                throw ValidationException::withMessages([$errorField => $message]);
            }

            $ts = $utc->getTimestamp();
            if (isset($seenTimestamps[$ts])) {
                $label = $utc->setTimezone($tz)->format('d M Y H:i');
                throw ValidationException::withMessages([
                    $errorField => "Terdapat waktu jadwal yang sama/duplikat ({$label} WIB). Ubah atau hapus salah satunya.",
                ]);
            }

            $seenTimestamps[$ts] = true;
            $parsedSlots[] = $utc;
        }

        // Always sort ascending so ProcessAccountQueueJob registers the earliest schedule with Telegram first.
        usort($parsedSlots, fn (CarbonImmutable $a, CarbonImmutable $b) => $a->getTimestamp() <=> $b->getTimestamp());

        return $parsedSlots;
    }

    private function deriveSlotKey(string $baseKey, int $index): string
    {
        if ($index === 0) {
            return $baseKey;
        }

        return Uuid::uuid5($baseKey, (string) $index)->toString();
    }

    /**
     * @return Collection<int, Dispatch>
     */
    private function findExistingBatch(string $baseKey): Collection
    {
        if (! Dispatch::query()->where('idempotency_key', $baseKey)->exists()) {
            return collect();
        }

        $candidateKeys = [];
        for ($i = 0; $i < self::MAX_BULK_SCHEDULES; $i++) {
            $candidateKeys[] = $this->deriveSlotKey($baseKey, $i);
        }

        return Dispatch::query()
            ->whereIn('idempotency_key', $candidateKeys)
            ->orderBy('id')
            ->get();
    }
}
