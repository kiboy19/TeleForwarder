<?php

namespace App\Console\Commands;

use App\Exceptions\TdlibServiceException;
use App\Models\TelegramAccount;
use App\Services\TdlibClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncTdlibClientsCommand extends Command
{
    protected $signature = 'rajahemat:sync-tdlib-clients';

    protected $description = 'Membangunkan kembali klien TDLib untuk akun berstatus ready yang belum aktif di memori tdlib-service';

    public function handle(TdlibClient $tdlib): int
    {
        try {
            $health = $tdlib->health();
        } catch (\Throwable $e) {
            Log::warning('tdlib health check failed during bootstrap sync', [
                'error' => $e::class,
            ]);

            return self::FAILURE;
        }

        // Only treat clients that are healthy/ready or currently connecting as already active.
        $healthyActiveIds = collect((array) ($health['active_accounts'] ?? []))
            ->filter(fn ($row) => is_array($row)
                && ! empty($row['account_id'])
                && in_array((string) ($row['auth_status'] ?? ''), ['ready', 'connecting'], true))
            ->pluck('account_id')
            ->flip();

        $accounts = TelegramAccount::readyForBootstrap()->get();
        $reconnected = 0;

        foreach ($accounts as $account) {
            if ($healthyActiveIds->has($account->id)) {
                continue;
            }

            try {
                $state = $tdlib->connect($account->id, (string) $account->session_key_encrypted);
                $status = (string) ($state['auth_status'] ?? '');

                // Do not downgrade DB 'ready' to transient 'connecting' on a slow cold boot.
                if (in_array($status, ['revoked', 'awaiting_phone', 'error'], true)) {
                    $updates = ['auth_status' => $status === 'awaiting_phone' ? 'revoked' : $status];
                    $hasPending = $account->dispatchTargets()->where('dispatch_targets.status', 'pending')->exists()
                        || $account->groupJoinItems()->where('status', 'pending')->exists();
                    if ($hasPending) {
                        $updates['is_queue_paused'] = true;
                        $updates['pause_reason'] = 'session_revoked';
                    }
                    $account->update($updates);
                }

                $reconnected++;
            } catch (TdlibServiceException|\Throwable $e) {
                Log::error('failed to bootstrap tdlib client', [
                    'account_id' => $account->id,
                    'error' => $e::class,
                ]);
            }
        }

        $this->info("Bootstrap selesai: {$reconnected} akun disambungkan kembali.");

        return self::SUCCESS;
    }
}
