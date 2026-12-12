<?php

namespace App\Console\Commands;

use App\Gnucash\Models\Split;
use App\Gnucash\Models\Transaction;
use App\Gnucash\Services\AccountTree;
use App\Gnucash\Services\LockInspector;
use App\Gnucash\Services\SchemaGuard;
use App\Gnucash\Services\SchemaMismatch;
use Illuminate\Console\Command;

class GnucashInfo extends Command
{
    protected $signature = 'gnucash:info';

    protected $description = 'Verify the configured GnuCash SQLite book and print a summary (read-only).';

    public function handle(SchemaGuard $guard, LockInspector $locks, AccountTree $tree): int
    {
        $path = config('database.connections.gnucash.database');
        $this->line("Book: {$path}");

        if (! is_file($path)) {
            $this->error('File not found. Set GNUCASH_DB_PATH (see compose.yaml).');

            return self::FAILURE;
        }

        try {
            $schema = $guard->assertCompatible();
        } catch (SchemaMismatch $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Schema: compatible (GnuCash version stamp '.($schema['versions']['Gnucash'] ?? '?').')');

        $holders = $locks->holders();
        $holders === []
            ? $this->info('Lock: none (safe to read)')
            : $this->warn('Lock: held by '.implode(', ', array_map(fn ($h) => "{$h['hostname']} pid {$h['pid']}", $holders)));

        $nodes = $tree->load();
        $this->line(sprintf('Accounts: %d   Transactions: %d   Splits: %d',
            count($nodes), Transaction::count(), Split::count()));

        foreach ($nodes as $n) {
            if ((str_starts_with($n->name, 'Imbalance-') || str_starts_with($n->name, 'Orphan-')) && $n->splitCount > 0) {
                $this->warn("Check: {$n->fullname} holds {$n->balance} across {$n->splitCount} splits");
            }
        }

        return self::SUCCESS;
    }
}
