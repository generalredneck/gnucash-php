<?php

namespace App\Gnucash\Write;

use App\Gnucash\Services\AccountTree;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The only code that writes to the book. Every public method runs through guarded():
 *
 *   writable flag -> not the real book under test -> nobody else holds the lock
 *   -> backup -> take our lock -> DB transaction (re-check fingerprint, write, verify) -> release lock
 *
 * Row layout mirrors what GnuCash itself writes (verified against a GnuCash 5 book):
 *   - post_date "YYYY-MM-DD 10:59:00", enter_date = now (UTC), a "date-posted" gdate slot "YYYYMMDD"
 *   - splits: memo/action as '' (never NULL), lot_guid NULL,
 *     reconcile_date '1970-01-01 00:00:00' when unreconciled
 *   - slots: int64_val 0, timespec_val '1970-01-01 00:00:00', numeric 0/1 in unused columns
 */
class TransactionWriter
{
    public const EPOCH = '1970-01-01 00:00:00';

    public function __construct(
        private AccountTree $tree,
        private TransactionValidator $validator,
        private LockManager $locks,
        private BackupService $backups,
    ) {}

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

    /** @param array<string,mixed> $input see TransactionValidator */
    public function create(string $accountGuid, array $input): string
    {
        $v = $this->validator->validate($accountGuid, $input, $this->tree->load());

        return $this->guarded(function (Connection $db) use ($v) {
            $txGuid = self::guid();
            $db->table('transactions')->insert([
                'guid' => $txGuid,
                'currency_guid' => $v->currencyGuid,
                'num' => $v->num,
                'post_date' => $v->date.' 10:59:00',
                'enter_date' => gmdate('Y-m-d H:i:s'),
                'description' => $v->description,
            ]);
            $this->insertSplit($db, $txGuid, $v->ownAccountGuid, $v->memo, $v->ownNum, $v->denom);
            $this->insertSplit($db, $txGuid, $v->otherAccountGuid, '', -$v->ownNum, $v->denom);
            $this->setSlot($db, $txGuid, 'date-posted', gdate: str_replace('-', '', $v->date));
            $this->assertBalanced($db, $txGuid);

            return $txGuid;
        });
    }

    /**
     * Edit the two-split transaction that contains $splitGuid (the split of the account being viewed).
     *
     * @param  array<string,mixed>  $input
     */
    public function update(string $splitGuid, string $token, array $input): void
    {
        $ownSplit = DB::connection('gnucash')->table('splits')->where('guid', $splitGuid)->first();
        if ($ownSplit === null) {
            throw WriteRejected::because('That transaction no longer exists.');
        }
        $v = $this->validator->validate($ownSplit->account_guid, $input, $this->tree->load());
        // The viewed account is fixed by the split being edited; only the category can change.

        $this->guarded(function (Connection $db) use ($splitGuid, $token, $v) {
            $own = $db->table('splits')->where('guid', $splitGuid)->first();
            if ($own === null) {
                throw new ConflictDetected('That transaction was deleted elsewhere.');
            }
            $txGuid = $own->tx_guid;
            $this->assertFingerprint($db, $txGuid, $token);
            $splits = $db->table('splits')->where('tx_guid', $txGuid)->get();
            $this->assertEditable($splits);

            $other = $splits->first(fn ($s) => $s->guid !== $splitGuid);
            $db->table('transactions')->where('guid', $txGuid)->update([
                'currency_guid' => $v->currencyGuid,
                'num' => $v->num,
                'post_date' => $v->date.' 10:59:00',
                'description' => $v->description,
            ]);
            $db->table('splits')->where('guid', $splitGuid)->update([
                'memo' => $v->memo,
                'value_num' => $v->ownNum, 'value_denom' => $v->denom,
                'quantity_num' => $v->ownNum, 'quantity_denom' => $v->denom,
            ]);
            $db->table('splits')->where('guid', $other->guid)->update([
                'account_guid' => $v->otherAccountGuid,
                'value_num' => -$v->ownNum, 'value_denom' => $v->denom,
                'quantity_num' => -$v->ownNum, 'quantity_denom' => $v->denom,
            ]);
            $this->setSlot($db, $txGuid, 'date-posted', gdate: str_replace('-', '', $v->date));
            $this->assertBalanced($db, $txGuid);
        });
    }

    public function delete(string $txGuid, string $token): void
    {
        $this->guarded(function (Connection $db) use ($txGuid, $token) {
            if (! $db->table('transactions')->where('guid', $txGuid)->exists()) {
                throw new ConflictDetected('That transaction was already deleted.');
            }
            $this->assertFingerprint($db, $txGuid, $token);
            $splits = $db->table('splits')->where('tx_guid', $txGuid)->get();
            if ($splits->contains(fn ($s) => $s->reconcile_state === 'y')) {
                throw WriteRejected::because('This transaction has a reconciled split. Un-reconcile it in GnuCash first.');
            }

            $guids = $splits->pluck('guid')->all();
            if ($guids !== []) {
                $db->table('slots')->whereIn('obj_guid', $guids)->delete();
            }
            $db->table('slots')->where('obj_guid', $txGuid)->delete();
            $db->table('splits')->where('tx_guid', $txGuid)->delete();
            $db->table('transactions')->where('guid', $txGuid)->delete();
        });
    }

    /** Toggle between not-cleared (n) and cleared (c). Reconciled (y) is left to GnuCash. */
    public function setCleared(string $splitGuid, bool $cleared): void
    {
        $this->guarded(function (Connection $db) use ($splitGuid, $cleared) {
            $split = $db->table('splits')->where('guid', $splitGuid)->first();
            if ($split === null) {
                throw new ConflictDetected('That transaction no longer exists.');
            }
            if ($split->reconcile_state === 'y') {
                throw WriteRejected::because('Reconciled splits can only be changed in GnuCash.');
            }
            $db->table('splits')->where('guid', $splitGuid)->update([
                'reconcile_state' => $cleared ? 'c' : 'n',
                'reconcile_date' => $cleared ? gmdate('Y-m-d H:i:s') : self::EPOCH,
            ]);
        });
    }

    /** Opaque fingerprint of everything an edit could change; the editor sends it back on save. */
    public function fingerprint(string $txGuid, ?Connection $db = null): string
    {
        $db ??= DB::connection('gnucash');
        $tx = $db->table('transactions')->where('guid', $txGuid)->first();
        if ($tx === null) {
            return '';
        }
        $parts = [$tx->guid, $tx->currency_guid, $tx->num, $tx->post_date, $tx->description];
        foreach ($db->table('splits')->where('tx_guid', $txGuid)->orderBy('guid')->get() as $s) {
            array_push($parts, $s->guid, $s->account_guid, $s->memo, $s->reconcile_state,
                $s->value_num, $s->value_denom, $s->quantity_num, $s->quantity_denom);
        }

        return sha1(implode("\x1f", array_map('strval', $parts)));
    }

    // ------------------------------------------------------------------ internals

    /** @template T @param Closure(Connection): T $work @return T */
    private function guarded(Closure $work): mixed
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

    private function assertFingerprint(Connection $db, string $txGuid, string $token): void
    {
        if (! hash_equals($this->fingerprint($txGuid, $db), $token)) {
            throw new ConflictDetected('This transaction was changed somewhere else since you opened it. Reload and try again.');
        }
    }

    private function assertEditable($splits): void
    {
        if ($splits->count() !== 2) {
            throw WriteRejected::because('Only two-split transactions can be edited here. Use GnuCash for split transactions.');
        }
        if ($splits->contains(fn ($s) => $s->reconcile_state === 'y')) {
            throw WriteRejected::because('This transaction has a reconciled split. Un-reconcile it in GnuCash first.');
        }
        if ($splits->contains(fn ($s) => $s->value_denom != $s->quantity_denom || $s->value_num != $s->quantity_num)) {
            throw WriteRejected::because('This transaction spans different commodities and cannot be edited here.');
        }
    }

    private function assertBalanced(Connection $db, string $txGuid): void
    {
        $sums = $db->table('splits')->where('tx_guid', $txGuid)
            ->selectRaw('value_denom as d, sum(value_num) as n')->groupBy('value_denom')->get();
        foreach ($sums as $row) {
            if ((int) $row->n !== 0) {
                throw new \LogicException('Refusing to save an unbalanced transaction.');
            }
        }
    }

    private function insertSplit(Connection $db, string $txGuid, string $accountGuid, string $memo, int $num, int $denom): void
    {
        $db->table('splits')->insert([
            'guid' => self::guid(),
            'tx_guid' => $txGuid,
            'account_guid' => $accountGuid,
            'memo' => $memo,
            'action' => '',
            'reconcile_state' => 'n',
            'reconcile_date' => self::EPOCH,
            'value_num' => $num, 'value_denom' => $denom,
            'quantity_num' => $num, 'quantity_denom' => $denom,
            'lot_guid' => null,
        ]);
    }

    /** Upsert a slot the way GnuCash lays it out. */
    private function setSlot(Connection $db, string $objGuid, string $name, ?string $string = null, ?string $gdate = null): void
    {
        $row = [
            'slot_type' => $gdate !== null ? 10 : 4,
            'int64_val' => 0,
            'string_val' => $string,
            'double_val' => null,
            'timespec_val' => self::EPOCH,
            'guid_val' => null,
            'numeric_val_num' => 0,
            'numeric_val_denom' => 1,
            'gdate_val' => $gdate,
        ];
        $updated = $db->table('slots')->where('obj_guid', $objGuid)->where('name', $name)->update($row);
        if ($updated === 0) {
            $db->table('slots')->insert($row + ['obj_guid' => $objGuid, 'name' => $name]);
        }
    }

    private static function guid(): string
    {
        return bin2hex(random_bytes(16));
    }
}
