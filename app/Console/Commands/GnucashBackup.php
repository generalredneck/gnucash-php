<?php

namespace App\Console\Commands;

use App\Gnucash\Write\BackupService;
use Illuminate\Console\Command;

class GnucashBackup extends Command
{
    protected $signature = 'gnucash:backup';

    protected $description = 'Take a consistent snapshot of the book now (SQLite VACUUM INTO).';

    public function handle(BackupService $backups): int
    {
        $path = $backups->ensureRecent(force: true);
        $this->info("Backup written: {$path}");

        return self::SUCCESS;
    }
}
