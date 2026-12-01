<?php

namespace App\Services;

use App\Models\Dispatch;
use App\Models\TelegramAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

class PreviewStorageService
{
    public function __construct(private readonly TdlibClient $tdlib) {}

    /**
     * Fetch photo bytes from TDLib (or private cache) and return stored relative path & MIME type.
     *
     * @return array{path: string, mime: string}
     */
    public function fetchOrGetDraftPreview(TelegramAccount $account, int $fileId): array
    {
        $disk = Storage::disk('local');
        $relativePath = "previews/draft/{$account->id}_{$fileId}.jpg";
        $ttlSeconds = max(1, (int) config('rajahemat.preview_draft_ttl_hours', 24)) * 3600;

        if ($disk->exists($relativePath)) {
            $full = $disk->path($relativePath);
            clearstatcache(true, $full);
            if (is_file($full) && (time() - filemtime($full)) < $ttlSeconds) {
                return ['path' => $relativePath, 'mime' => $this->detectMimeFromBytes((string) $disk->get($relativePath))];
            }
        }

        $response = $this->tdlib->downloadFile($account->id, $fileId);
        $bytes = $response->body();
        $disk->put($relativePath, $bytes);

        return ['path' => $relativePath, 'mime' => $this->detectMimeFromBytes($bytes)];
    }

    /**
     * Copy/download a preview photo into history TTL storage for a confirmed dispatch.
     *
     * @return array{path: string, expires_at: CarbonImmutable}
     */
    public function promoteForDispatch(TelegramAccount $account, int $fileId, string $dispatchKey): array
    {
        $draft = $this->fetchOrGetDraftPreview($account, $fileId);
        $disk = Storage::disk('local');
        $historyPath = "previews/history/{$dispatchKey}.jpg";

        if ($disk->exists($draft['path'])) {
            $disk->put($historyPath, (string) $disk->get($draft['path']));
        }

        $ttlDays = max(1, (int) config('rajahemat.preview_history_ttl_days', 7));

        return [
            'path' => $historyPath,
            'expires_at' => CarbonImmutable::now('UTC')->addDays($ttlDays),
        ];
    }

    public function pruneExpired(): int
    {
        $disk = Storage::disk('local');
        $deleted = 0;
        $draftCutoff = time() - (max(1, (int) config('rajahemat.preview_draft_ttl_hours', 24)) * 3600);

        foreach ($disk->files('previews/draft') as $file) {
            $full = $disk->path($file);
            clearstatcache(true, $full);
            if (is_file($full) && filemtime($full) < $draftCutoff) {
                $disk->delete($file);
                $deleted++;
            }
        }

        $expiredDispatches = Dispatch::query()
            ->whereNotNull('source_preview_path')
            ->whereNotNull('source_preview_expires_at')
            ->where('source_preview_expires_at', '<', now()->utc())
            ->get();

        foreach ($expiredDispatches as $dispatch) {
            if ($dispatch->source_preview_path && $disk->exists($dispatch->source_preview_path)) {
                $disk->delete($dispatch->source_preview_path);
                $deleted++;
            }
            $dispatch->update([
                'source_preview_path' => null,
                'source_preview_expires_at' => null,
            ]);
        }

        return $deleted;
    }

    public function detectMimeFromBytes(string $bytes): string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return 'image/gif';
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }

        return 'image/jpeg';
    }
}
