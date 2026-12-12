<?php

namespace App\Console\Commands;

use App\Gnucash\Write\BackupService;
use App\Gnucash\Write\LockManager;
use Illuminate\Console\Command;

class GnucashUnlock extends Command
{
    protected $signature = 'gnucash:unlock {--host= : hostname of the lock row to remove} {--pid= : pid of the lock row to remove}';

    protected $description = 'Remove ONE stale GnuCash lock row. You must name its exact host and pid (see gnucash:info).';

    public function handle(LockManager $locks, BackupService $backups): int
    {
        $holders = $locks->holders();
        if ($holders === []) {
            $this->info('No lock is held. Nothing to do.');

            return self::SUCCESS;
        }

        foreach ($holders as $h) {
            $this->line("Lock row: host={$h['hostname']} pid={$h['pid']}");
        }

        $host = $this->option('host');
        $pid = $this->option('pid');
        if ($host === null || $pid === null) {
            $this->error('Refusing to guess. Re-run with --host=<host> --pid=<pid> naming the stale lock.');

            return self::FAILURE;
        }

        $match = array_filter($holders, fn ($h) => $h['hostname'] === $host && (string) $h['pid'] === (string) $pid);
        if ($match === []) {
            $this->error('No lock row matches that host and pid. Nothing removed.');

            return self::FAILURE;
        }

        $this->line('Taking a backup first…');
        $this->line('  '.$backups->ensureRecent(force: true));

        $removed = $locks->clear($host, (int) $pid);
        $this->info("Removed {$removed} lock row(s). Only do this if GnuCash is not actually running on {$host}.");

        return self::SUCCESS;
    }
}
