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
            if (is_file($full) && (time() - filemtime($full)) < $ttlSeconds) {
                return ['path' => $relativePath, 'mime' => $this->detectMime($full)];
            }
        }

        $response = $this->tdlib->downloadFile($account->id, $fileId);
        $bytes = $response->body();
        $mime = (string) ($response->header('Content-Type') ?: 'image/jpeg');
        $disk->put($relativePath, $bytes);

        return ['path' => $relativePath, 'mime' => $mime];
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

    private function detectMime(string $fullPath): string
    {
        if (function_exists('mime_content_type')) {
            $detected = @mime_content_type($fullPath);
            if (is_string($detected) && str_starts_with($detected, 'image/')) {
                return $detected;
            }
        }

        return 'image/jpeg';
    }
}
