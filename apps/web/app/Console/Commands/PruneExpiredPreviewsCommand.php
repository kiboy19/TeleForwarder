<?php

namespace App\Console\Commands;

use App\Services\PreviewStorageService;
use Illuminate\Console\Command;

class PruneExpiredPreviewsCommand extends Command
{
    protected $signature = 'rajahemat:prune-previews';

    protected $description = 'Hapus file cache preview foto privat yang telah melewati masa simpan (TTL)';

    public function handle(PreviewStorageService $previews): int
    {
        $deleted = $previews->pruneExpired();
        $this->info("Pembersihan preview selesai: {$deleted} berkas dihapus.");

        return self::SUCCESS;
    }
}
