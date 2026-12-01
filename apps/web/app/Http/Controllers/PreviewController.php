<?php

namespace App\Http\Controllers;

use App\Exceptions\TdlibServiceException;
use App\Models\Dispatch;
use App\Models\TelegramAccount;
use App\Services\PreviewStorageService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

class PreviewController extends Controller
{
    public function __construct(private readonly PreviewStorageService $previews) {}

    public function draft(TelegramAccount $account, int $fileId): Response
    {
        try {
            $stored = $this->previews->fetchOrGetDraftPreview($account, $fileId);
            $bytes = (string) Storage::disk('local')->get($stored['path']);

            return response($bytes, 200, [
                'Content-Type' => $stored['mime'],
                'Cache-Control' => 'private, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (TdlibServiceException) {
            abort(404);
        }
    }

    public function dispatchPreview(Dispatch $dispatch): Response
    {
        if (
            ! $dispatch->source_preview_path
            || ($dispatch->source_preview_expires_at && $dispatch->source_preview_expires_at->isPast())
            || ! Storage::disk('local')->exists($dispatch->source_preview_path)
        ) {
            abort(404);
        }

        $bytes = (string) Storage::disk('local')->get($dispatch->source_preview_path);

        return response($bytes, 200, [
            'Content-Type' => $this->previews->detectMimeFromBytes($bytes),
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
