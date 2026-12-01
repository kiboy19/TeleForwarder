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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DispatchCreator
{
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
        $idempotencyKey = (string) $data['idempotency_key'];

        $existing = Dispatch::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return $existing;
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
        $scheduledForUtc = null;
        if ($mode === 'scheduled') {
            $scheduledForUtc = $this->scheduleValidator->parseWibToUtc((string) ($data['scheduled_for_wib'] ?? ''));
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

        $previewPath = null;
        $previewExpiresAt = null;
        if (! empty($data['photo_file_id'])) {
            try {
                $promoted = $this->previews->promoteForDispatch($account, (int) $data['photo_file_id'], $idempotencyKey);
                $previewPath = $promoted['path'];
                $previewExpiresAt = $promoted['expires_at'];
            } catch (\Throwable) {
                // Non-fatal: dispatch still proceeds without cached history thumbnail.
            }
        }

        $sourceDate = ! empty($data['source_message_date_utc'])
            ? CarbonImmutable::createFromTimestampUTC((int) $data['source_message_date_utc'])
            : CarbonImmutable::now('UTC');

        $captionExcerpt = mb_substr(trim((string) ($data['source_caption'] ?? '')), 0, 500);

        try {
            $dispatch = DB::transaction(function () use (
                $idempotencyKey,
                $account,
                $sourceMessageId,
                $sourceDate,
                $captionExcerpt,
                $previewPath,
                $previewExpiresAt,
                $mode,
                $scheduledForUtc,
                $targets,
                $data
            ): Dispatch {
                $now = now()->utc();
                $dispatch = Dispatch::create([
                    'idempotency_key' => $idempotencyKey,
                    'telegram_account_id' => $account->id,
                    'parent_dispatch_id' => $data['parent_dispatch_id'] ?? null,
                    'source_chat_id' => (int) $account->store_bot_chat_id,
                    'source_message_id' => $sourceMessageId,
                    'source_message_date' => $sourceDate,
                    'source_caption_excerpt' => $captionExcerpt,
                    'source_preview_path' => $previewPath,
                    'source_preview_expires_at' => $previewExpiresAt,
                    'mode' => $mode,
                    'scheduled_for_utc' => $scheduledForUtc,
                    'confirmed_at' => $now,
                ]);

                foreach ($targets as $group) {
                    $target = DispatchTarget::create([
                        'dispatch_id' => $dispatch->id,
                        'saved_group_id' => $group->id,
                        'chat_id' => $group->chat_id,
                        'topic_id' => $group->topic_id,
                        'target_name_snapshot' => $group->chat_title,
                        'topic_name_snapshot' => $group->topic_title,
                        'status' => 'pending',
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

                return $dispatch;
            });
        } catch (UniqueConstraintViolationException|QueryException) {
            $concurrent = Dispatch::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($concurrent) {
                return $concurrent;
            }
            throw ValidationException::withMessages([
                'idempotency_key' => 'Gagal menyimpan pengiriman karena konflik data.',
            ]);
        }

        ProcessAccountQueueJob::dispatch($account->id);

        return $dispatch;
    }
}
