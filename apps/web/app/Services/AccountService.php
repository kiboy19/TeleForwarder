<?php

namespace App\Services;

use App\Exceptions\TdlibServiceException;
use App\Jobs\ProcessAccountJoinQueueJob;
use App\Jobs\ProcessAccountQueueJob;
use App\Models\DispatchEvent;
use App\Models\TelegramAccount;
use Illuminate\Support\Facades\DB;

class AccountService
{
    public function __construct(private readonly TdlibClient $tdlib) {}

    public function createAccount(string $label, ?string $storeBotUsername = null): TelegramAccount
    {
        $encryptionKeyB64 = base64_encode(random_bytes(32));

        $account = TelegramAccount::create([
            'label' => trim($label),
            'store_bot_username' => $storeBotUsername ? trim($storeBotUsername) : null,
            'auth_status' => 'disconnected',
            'session_key_encrypted' => $encryptionKeyB64,
        ]);

        try {
            return $this->syncAuthState(
                $account,
                $this->tdlib->connect($account->id, $encryptionKeyB64)
            );
        } catch (\Throwable $e) {
            $account->delete();
            throw $e;
        }
    }

    public function reconnect(TelegramAccount $account): TelegramAccount
    {
        $res = $this->tdlib->connect($account->id, (string) $account->session_key_encrypted);

        return $this->syncAuthState($account, $res);
    }

    public function submitPhone(TelegramAccount $account, string $phoneNumber): TelegramAccount
    {
        $res = $this->tdlib->submitPhone($account->id, trim($phoneNumber));
        $account->phone_number_masked = $this->maskPhone($phoneNumber);

        return $this->syncAuthState($account, $res);
    }

    public function submitCode(TelegramAccount $account, string $code): TelegramAccount
    {
        $res = $this->tdlib->submitCode($account->id, trim($code));

        return $this->syncAuthState($account, $res);
    }

    public function submitPassword(TelegramAccount $account, string $password): TelegramAccount
    {
        $res = $this->tdlib->submitPassword($account->id, $password);

        return $this->syncAuthState($account, $res);
    }

    public function disconnect(TelegramAccount $account): TelegramAccount
    {
        $this->tdlib->disconnect($account->id);

        return DB::transaction(function () use ($account): TelegramAccount {
            $locked = TelegramAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $hasPending = $locked->dispatchTargets()->where('dispatch_targets.status', 'pending')->exists()
                || $locked->groupJoinItems()->where('status', 'pending')->exists();

            $locked->auth_status = 'disconnected';
            if ($hasPending) {
                $locked->is_queue_paused = true;
                $locked->pause_reason = 'manual_disconnect';
            }
            $locked->save();

            return $locked;
        });
    }

    public function logout(TelegramAccount $account): TelegramAccount
    {
        $this->tdlib->logout($account->id);

        return DB::transaction(function () use ($account): TelegramAccount {
            $locked = TelegramAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $hasPending = $locked->dispatchTargets()->where('dispatch_targets.status', 'pending')->exists()
                || $locked->groupJoinItems()->where('status', 'pending')->exists();

            $locked->auth_status = 'disconnected';
            $locked->telegram_user_id = null;
            $locked->username = null;
            $locked->store_bot_chat_id = null;
            if ($hasPending) {
                $locked->is_queue_paused = true;
                $locked->pause_reason = 'manual_logout';
            }
            $locked->save();

            return $locked;
        });
    }

    public function archive(TelegramAccount $account): TelegramAccount
    {
        if ($account->auth_status === 'ready') {
            try {
                $this->tdlib->disconnect($account->id);
            } catch (\Throwable) {
                // Keep archival resilient even if tdlib-service is temporarily unreachable.
            }
        }

        $account->update([
            'auth_status' => 'disconnected',
            'archived_at' => now()->utc(),
        ]);

        return $account->refresh();
    }

    public function resolveStoreBot(TelegramAccount $account, ?string $botUsername = null): TelegramAccount
    {
        $username = trim((string) ($botUsername ?: $account->effectiveStoreBotUsername()));
        $res = $this->tdlib->resolveStoreBot($account->id, $username);

        $account->update([
            'store_bot_username' => str_starts_with($username, '@') ? $username : "@{$username}",
            'store_bot_chat_id' => (int) $res['chat_id'],
        ]);

        return $account->refresh();
    }

    public function resumePausedQueue(TelegramAccount $account): TelegramAccount
    {
        if ($account->auth_status !== 'ready') {
            throw new TdlibServiceException(
                'ACCOUNT_NOT_READY',
                'Hubungkan atau login ulang akun terlebih dahulu sebelum melanjutkan antrean tertunda.',
                422
            );
        }

        $account->update([
            'is_queue_paused' => false,
            'pause_reason' => null,
        ]);

        if ($account->archived_at === null) {
            if ($account->dispatchTargets()->where('dispatch_targets.status', 'pending')->exists()) {
                ProcessAccountQueueJob::dispatch($account->id);
            }
            if ($account->groupJoinItems()->where('status', 'pending')->exists()) {
                ProcessAccountJoinQueueJob::dispatch($account->id);
            }
        }

        return $account->refresh();
    }

    public function cancelPausedQueue(TelegramAccount $account): int
    {
        return DB::transaction(function () use ($account): int {
            $locked = TelegramAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $pendingTargets = $locked->dispatchTargets()
                ->where('dispatch_targets.status', 'pending')
                ->lockForUpdate()
                ->get();

            $now = now()->utc();
            foreach ($pendingTargets as $target) {
                $target->update([
                    'status' => 'cancelled',
                    'completed_at' => $now,
                ]);
                DispatchEvent::create([
                    'dispatch_target_id' => $target->id,
                    'event_type' => 'cancelled_confirmed',
                    'from_status' => 'pending',
                    'to_status' => 'cancelled',
                    'payload_sanitized' => ['reason' => 'owner_cancelled_paused_queue'],
                    'created_at' => $now,
                ]);
            }

            $pendingJoins = $locked->groupJoinItems()
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();

            foreach ($pendingJoins as $joinItem) {
                $joinItem->update([
                    'status' => 'cancelled',
                    'completed_at' => $now,
                ]);
            }

            $locked->update([
                'is_queue_paused' => false,
                'pause_reason' => null,
            ]);

            return $pendingTargets->count() + $pendingJoins->count();
        });
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function syncAuthState(TelegramAccount $account, array $state): TelegramAccount
    {
        $status = (string) ($state['auth_status'] ?? $account->auth_status);

        if (! empty($state['telegram_user_id'])) {
            $tgUserId = (int) $state['telegram_user_id'];
            $conflict = TelegramAccount::active()
                ->where('telegram_user_id', $tgUserId)
                ->where('id', '!=', $account->id)
                ->exists();

            if ($conflict) {
                try {
                    $this->tdlib->logout($account->id);
                } catch (\Throwable) {
                }
                $account->update([
                    'auth_status' => 'disconnected',
                    'telegram_user_id' => null,
                    'username' => null,
                ]);

                throw new TdlibServiceException(
                    'DUPLICATE_TELEGRAM_ACCOUNT',
                    'Akun Telegram ini sudah terhubung pada kartu akun aktif lain.',
                    409
                );
            }

            $account->telegram_user_id = $tgUserId;
        }

        $account->auth_status = $status;

        if (! empty($state['username'])) {
            $account->username = (string) $state['username'];
        }
        if ($status === 'ready') {
            $account->last_connected_at = now()->utc();
            $account->last_error_code = null;
            $account->last_error_message = null;
        }
        $account->save();

        return $account->refresh();
    }

    private function maskPhone(string $rawPhone): string
    {
        $clean = preg_replace('/\s+/', '', trim($rawPhone)) ?? '';
        $len = strlen($clean);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        if ($len <= 8) {
            return substr($clean, 0, 2).str_repeat('*', max(1, $len - 4)).substr($clean, -2);
        }

        return substr($clean, 0, 4).str_repeat('*', max(1, $len - 8)).substr($clean, -4);
    }
}
