<?php

namespace App\Gnucash\Write;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The single door through which anything writes to the book. Every write, whatever it changes, goes through run():
 *
 *   writable flag -> not the real book under test -> nobody else holds the lock
 *   -> backup -> take our lock -> DB transaction (the caller re-checks, writes and verifies) -> release lock
 */
class WriteGate
{
    public function __construct(private LockManager $locks, private BackupService $backups) {}

    /** Why editing is unavailable right now, or null when it is available. */
    public function unavailableReason(): ?string
    {
        if (! config('gnucash.writable')) {
            return 'Editing is turned off (GNUCASH_WRITABLE=false).';
        }
        $others = $this->locks->foreignHolders();
        if ($others !== []) {
            $who = implode(', ', array_map(fn ($h) => ($h['hostname'] ?? '?').' pid '.($h['pid'] ?? '?'), $others));

            return "The book is locked by {$who}. Close GnuCash, or clear a stale lock with: php artisan gnucash:unlock";
        }

        return null;
    }

    /** @template T @param Closure(Connection): T $work @return T */
    public function run(Closure $work): mixed
    {
        if (! config('gnucash.writable')) {
            throw WriteRejected::because('Editing is turned off (GNUCASH_WRITABLE=false).');
        }
        $this->refuseRealBookUnderTest();
        $this->locks->assertFree();
        $this->backups->ensureRecent();

        return $this->locks->withLock(function () use ($work) {
            $db = DB::connection('gnucash_rw');

            return $db->transaction(fn () => $work($db));
        });
    }

    /** Safety net: a test run must never be able to write to the developer's real book. */
    private function refuseRealBookUnderTest(): void
    {
        if (! app()->environment('testing')) {
            return;
        }
        $real = realpath(base_path('storage/gnucash/book.gnucash'));
        $current = realpath((string) config('database.connections.gnucash_rw.database'));
        if ($real !== false && $current === $real) {
            throw new \LogicException('Refusing to write to the real book while running tests.');
        }
    }
}
