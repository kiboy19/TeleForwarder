<?php

namespace App\Services;

use App\Jobs\ProcessAccountJoinQueueJob;
use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\TelegramAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GroupJoinCreator
{
    public function __construct(private readonly TelegramLinkParser $parser) {}

    /**
     * @param  array<int, string>  $accountIds
     * @return array{batch: GroupJoinBatch, duplicates_removed: int, created: bool}
     */
    public function create(array $accountIds, string $rawLinks, string $idempotencyKey): array
    {
        $existing = GroupJoinBatch::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return [
                'batch' => $existing,
                'duplicates_removed' => 0,
                'created' => false,
            ];
        }

        $uniqueAccountIds = array_values(array_unique(array_map('strval', $accountIds)));
        $accounts = TelegramAccount::active()
            ->whereIn('id', $uniqueAccountIds)
            ->where('auth_status', 'ready')
            ->where('is_queue_paused', false)
            ->orderBy('created_at')
            ->get();

        if ($accounts->isEmpty() || $accounts->count() !== count($uniqueAccountIds)) {
            throw ValidationException::withMessages([
                'account_ids' => 'Pilih hanya akun Telegram aktif yang berstatus Siap dan tidak sedang dijeda.',
            ]);
        }

        $parsed = $this->parser->parse($rawLinks);
        $links = $parsed['items'];

        try {
            $batch = DB::transaction(function () use ($idempotencyKey, $accounts, $links): GroupJoinBatch {
                $batch = GroupJoinBatch::create([
                    'idempotency_key' => $idempotencyKey,
                    'total_links' => count($links),
                    'total_accounts' => $accounts->count(),
                ]);

                foreach ($accounts as $account) {
                    foreach ($links as $link) {
                        GroupJoinItem::create([
                            'group_join_batch_id' => $batch->id,
                            'telegram_account_id' => $account->id,
                            'raw_link' => $link['raw_link'],
                            'normalized_link' => $link['normalized_link'],
                            'link_kind' => $link['link_kind'],
                            'status' => 'pending',
                        ]);
                    }
                }

                return $batch;
            });
        } catch (UniqueConstraintViolationException) {
            $concurrent = GroupJoinBatch::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($concurrent) {
                return [
                    'batch' => $concurrent,
                    'duplicates_removed' => 0,
                    'created' => false,
                ];
            }

            throw ValidationException::withMessages([
                'idempotency_key' => 'Gagal membuat batch join karena konflik permintaan ganda.',
            ]);
        }

        foreach ($accounts as $account) {
            ProcessAccountJoinQueueJob::dispatch($account->id);
        }

        return [
            'batch' => $batch,
            'duplicates_removed' => $parsed['duplicates_removed'],
            'created' => true,
        ];
    }
}
