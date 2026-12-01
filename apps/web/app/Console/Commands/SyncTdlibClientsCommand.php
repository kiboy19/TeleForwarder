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

        $activeIds = collect((array) ($health['active_accounts'] ?? []))
            ->pluck('account_id')
            ->filter()
            ->flip();

        $accounts = TelegramAccount::readyForBootstrap()->get();
        $reconnected = 0;

        foreach ($accounts as $account) {
            if ($activeIds->has($account->id)) {
                continue;
            }

            try {
                $state = $tdlib->connect($account->id, (string) $account->session_key_encrypted);
                $status = (string) ($state['auth_status'] ?? '');
                if ($status !== '' && $status !== 'ready') {
                    $account->update(['auth_status' => $status]);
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
