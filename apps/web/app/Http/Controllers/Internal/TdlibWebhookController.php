<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\TelegramAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TdlibWebhookController extends Controller
{
    private const ALLOWED_AUTH_STATUSES = [
        'disconnected',
        'awaiting_phone',
        'awaiting_code',
        'awaiting_password',
        'ready',
        'revoked',
        'error',
    ];

    public function handle(Request $request): JsonResponse
    {
        $event = (string) $request->input('event', '');
        $accountId = (string) $request->input('account_id', '');
        $payload = (array) $request->input('payload', []);

        if ($event === 'auth_state_changed' && $accountId !== '') {
            $this->handleAuthStateChanged($accountId, $payload);
        } else {
            Log::info('tdlib webhook received', [
                'event' => $event,
                'account_id' => $accountId,
            ]);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function handleAuthStateChanged(string $accountId, array $payload): void
    {
        $newStatus = (string) ($payload['auth_status'] ?? '');
        if (! in_array($newStatus, self::ALLOWED_AUTH_STATUSES, true)) {
            return;
        }

        DB::transaction(function () use ($accountId, $newStatus, $payload): void {
            $account = TelegramAccount::query()->whereKey($accountId)->lockForUpdate()->first();
            if (! $account) {
                return;
            }

            $updates = ['auth_status' => $newStatus];

            if (array_key_exists('telegram_user_id', $payload) && $payload['telegram_user_id'] !== null) {
                $updates['telegram_user_id'] = (int) $payload['telegram_user_id'];
            }
            if (array_key_exists('username', $payload) && $payload['username'] !== null) {
                $updates['username'] = (string) $payload['username'];
            }
            if ($newStatus === 'ready') {
                $updates['last_connected_at'] = now()->utc();
                $updates['last_error_code'] = null;
                $updates['last_error_message'] = null;
            }

            if ($newStatus === 'revoked') {
                $hasPending = $account->dispatchTargets()
                    ->where('dispatch_targets.status', 'pending')
                    ->exists();
                if ($hasPending) {
                    $updates['is_queue_paused'] = true;
                    $updates['pause_reason'] = 'session_revoked';
                }
            }

            $account->update($updates);
        });
    }
}
