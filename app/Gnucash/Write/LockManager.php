<?php

namespace App\Gnucash\Write;

use Illuminate\Support\Facades\DB;

/**
 * GnuCash's advisory lock lives in the gnclock table (one row = "someone has this book open").
 * This app takes the lock only while a write is in flight, so desktop GnuCash cannot open the
 * book mid-write, and refuses to write while anyone else holds it.
 */
class LockManager
{
    public function ownHost(): string
    {
        return (string) gethostname();
    }

    public function ownPid(): int
    {
        return (int) getmypid();
    }

    /** @return list<array{hostname: ?string, pid: ?int}> */
    public function holders(): array
    {
        return DB::connection('gnucash_rw')->table('gnclock')->selectRaw('hostname as h, pid as p')->get()
            ->map(fn ($r) => ['hostname' => $r->h, 'pid' => $r->p === null ? null : (int) $r->p])->all();
    }

    /** Lock holders that are not this very process. */
    public function foreignHolders(): array
    {
        return array_values(array_filter(
            $this->holders(),
            fn ($h) => ! ($h['hostname'] === $this->ownHost() && $h['pid'] === $this->ownPid())
        ));
    }

    public function assertFree(): void
    {
        $others = $this->foreignHolders();
        if ($others !== []) {
            $who = implode(', ', array_map(fn ($h) => ($h['hostname'] ?? '?').' pid '.($h['pid'] ?? '?'), $others));
            throw new BookLocked("The book is locked by {$who}. Close GnuCash, or if the lock is stale run: php artisan gnucash:unlock");
        }
    }

    /** Run $work while this process holds the lock; always release it. */
    public function withLock(callable $work): mixed
    {
        $db = DB::connection('gnucash_rw');
        $this->assertFree();
        $db->table('gnclock')->insert(['hostname' => $this->ownHost(), 'pid' => $this->ownPid()]);
        try {
            return $work();
        } finally {
            $db->table('gnclock')->where('hostname', $this->ownHost())->where('pid', $this->ownPid())->delete();
        }
    }

    /** Remove one specific (stale) lock row. Returns how many rows were removed. */
    public function clear(string $hostname, int $pid): int
    {
        return DB::connection('gnucash_rw')->table('gnclock')
            ->where('hostname', $hostname)->where('pid', $pid)->delete();
    }
}
