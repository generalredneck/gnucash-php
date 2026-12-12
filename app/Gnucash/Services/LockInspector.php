<?php

namespace App\Gnucash\Services;

use Illuminate\Support\Facades\DB;

/** Reads GnuCash's advisory lock table. Any row means some process has the book open. */
class LockInspector
{
    /** @return list<array{hostname: ?string, pid: ?int}> */
    public function holders(): array
    {
        // Aliased because real GnuCash databases declare these columns as "Hostname" / "PID".
        return DB::connection('gnucash')->table('gnclock')->selectRaw('hostname as h, pid as p')->get()
            ->map(fn ($r) => ['hostname' => $r->h, 'pid' => $r->p === null ? null : (int) $r->p])
            ->all();
    }

    public function isLocked(): bool
    {
        return $this->holders() !== [];
    }
}
