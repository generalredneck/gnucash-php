<?php

namespace App\Gnucash\Write;

use App\Gnucash\Receipts\ReceiptStore;
use App\Gnucash\Services\AccountTree;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Writes transactions. Every public method runs through WriteGate::run() (see there for the safety pipeline);
 * inside it each method re-checks the fingerprint, writes and verifies.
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
        private SplitTransactionValidator $splitValidator,
        private WriteGate $gate,
        private ReceiptStore $receipts,
    ) {}

    /** Why editing is unavailable right now, or null when it is available. */
    public function unavailableReason(): ?string
    {
        return $this->gate->unavailableReason();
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

    // ------------------------------------------------------------------ transactions with any number of splits

    /**
     * Why a transaction cannot be opened in the split editor, or null if it can. Looks only at structure that
     * GnuCash would lose or that we cannot represent; account problems are left for the editor to show and fix.
     */
    public function splitEditBlocker(string $txGuid): ?string
    {
        $splits = DB::connection('gnucash')->table('splits')->where('tx_guid', $txGuid)->get();

        return $this->blocker($splits);
    }

    /**
     * Create a transaction with two or more splits. $accountGuid is the register it is entered from: one line must use it,
     * so the new transaction shows up where the person is looking.
     *
     * @param  array<string,mixed>  $input  see SplitTransactionValidator
     */
    public function createSplit(string $accountGuid, array $input): string
    {
        $v = $this->splitValidator->validate($input, $this->tree->load(), $accountGuid);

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
            foreach ($v->lines as $line) {
                $this->insertSplit($db, $txGuid, $line['account'], $line['memo'], $line['num'], $v->denom);
            }
            $this->setSlot($db, $txGuid, 'date-posted', gdate: str_replace('-', '', $v->date));
            $this->assertBalanced($db, $txGuid);

            return $txGuid;
        });
    }

    /**
     * Replace the lines of the transaction containing $splitGuid. A line that carries the guid of an existing split
     * keeps that split (so its cleared state, action text and slots survive); lines without a guid are new splits;
     * existing splits that no line mentions are deleted.
     *
     * @param  array<string,mixed>  $input  see SplitTransactionValidator
     */
    public function updateSplit(string $splitGuid, string $token, array $input): void
    {
        $anchor = DB::connection('gnucash')->table('splits')->where('guid', $splitGuid)->first();
        if ($anchor === null) {
            throw WriteRejected::because('That transaction no longer exists.');
        }
        $v = $this->splitValidator->validate($input, $this->tree->load());

        $this->guarded(function (Connection $db) use ($splitGuid, $token, $v) {
            $anchor = $db->table('splits')->where('guid', $splitGuid)->first();
            if ($anchor === null) {
                throw new ConflictDetected('That transaction was deleted elsewhere.');
            }
            $txGuid = $anchor->tx_guid;
            $this->assertFingerprint($db, $txGuid, $token);
            $existing = $db->table('splits')->where('tx_guid', $txGuid)->get();
            if (($reason = $this->blocker($existing)) !== null) {
                throw WriteRejected::because($reason);
            }

            // The form is client-supplied: a line may only claim a split that belongs to THIS transaction.
            $existingGuids = $existing->pluck('guid')->all();
            $claimed = [];
            foreach ($v->lines as $i => $line) {
                if ($line['guid'] === null) {
                    continue;
                }
                if (! in_array($line['guid'], $existingGuids, true)) {
                    throw new WriteRejected(["lines.$i.guid" => 'Line '.($i + 1).': This line does not match a split of the transaction. Reload and try again.']);
                }
                $claimed[] = $line['guid'];
            }

            $db->table('transactions')->where('guid', $txGuid)->update([
                'currency_guid' => $v->currencyGuid,
                'num' => $v->num,
                'post_date' => $v->date.' 10:59:00',
                'description' => $v->description,
            ]);

            $removed = array_values(array_diff($existingGuids, $claimed));
            if ($removed !== []) {
                $db->table('slots')->whereIn('obj_guid', $removed)->delete();
                $db->table('splits')->whereIn('guid', $removed)->delete();
            }
            foreach ($v->lines as $line) {
                if ($line['guid'] === null) {
                    $this->insertSplit($db, $txGuid, $line['account'], $line['memo'], $line['num'], $v->denom);
                } else {
                    $db->table('splits')->where('guid', $line['guid'])->update([
                        'account_guid' => $line['account'],
                        'memo' => $line['memo'],
                        'value_num' => $line['num'], 'value_denom' => $v->denom,
                        'quantity_num' => $line['num'], 'quantity_denom' => $v->denom,
                    ]);
                }
            }
            $this->setSlot($db, $txGuid, 'date-posted', gdate: str_replace('-', '', $v->date));
            $this->assertBalanced($db, $txGuid);
        });
    }

    /** Structural reasons we must not rewrite a transaction's splits, shared by the split editor and its guard. */
    private function blocker($splits): ?string
    {
        if ($splits->isEmpty()) {
            return 'This transaction has no splits.';
        }
        if ($splits->contains(fn ($s) => $s->reconcile_state === 'y')) {
            return 'This transaction has a reconciled split. Un-reconcile it in GnuCash first.';
        }
        if ($splits->contains(fn ($s) => $s->value_denom != $s->quantity_denom || $s->value_num != $s->quantity_num)) {
            return 'This transaction spans different commodities and cannot be edited here.';
        }

        return null;
    }

    // ------------------------------------------------------------------ receipts (the assoc_uri link on a transaction)

    /**
     * Attach an uploaded file to a transaction as its receipt, replacing any link it already had.
     * The file lands in the receipts folder under a generated name, which is also what the book stores.
     * Nothing is deleted: a replaced receipt's file stays in the folder. Returns the stored file name.
     *
     * Order matters: the book is checked, locked and backed up first, and the file is only copied in once
     * that has succeeded, so a locked book never leaves an orphan file behind.
     */
    public function attachReceipt(string $txGuid, string $uploadedPath): string
    {
        $ext = $this->receipts->inspect($uploadedPath);
        $placed = null;
        try {
            return $this->guarded(function (Connection $db) use ($txGuid, $uploadedPath, $ext, &$placed) {
                $tx = $db->table('transactions')->where('guid', $txGuid)->first();
                if ($tx === null) {
                    throw new ConflictDetected('That transaction no longer exists.');
                }
                $taken = fn (string $name) => $db->table('slots')->where('name', 'assoc_uri')->where('string_val', $name)->exists();
                $placed = $this->receipts->place($uploadedPath, $ext, substr($tx->post_date, 0, 10), (string) $tx->description, $taken);
                $this->setSlot($db, $txGuid, 'assoc_uri', string: $placed);

                return $placed;
            });
        } catch (\Throwable $e) {
            // Undo the file copy, unless the book does point at it (a failure after the commit must not break the link).
            if ($placed !== null && ! DB::connection('gnucash')->table('slots')->where('name', 'assoc_uri')->where('string_val', $placed)->exists()) {
                $this->receipts->discard($placed);
            }
            throw $e;
        }
    }

    /** Remove a transaction's receipt link. The file itself is left in the receipts folder. False if there was no link. */
    public function detachReceipt(string $txGuid): bool
    {
        $link = fn ($q) => $q->where('obj_guid', $txGuid)->where('name', 'assoc_uri');
        if (! $link(DB::connection('gnucash')->table('slots'))->exists()) {
            return false;
        }

        return $this->guarded(fn (Connection $db) => $link($db->table('slots'))->delete() > 0);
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

    /**
     * Imports reviewed CSV rows into one account as ONE guarded write: all of them land, or none do.
     *
     *   add    a new two-split transaction (this account against the row's category), stamped with an
     *          "online_id" slot on this account's split so the same line is recognised if it is imported again
     *   clear  mark an existing split cleared (n -> c) and stamp the same online_id on it
     *
     * Rows are validated first (errors come back keyed "rows.<n>"); under the lock, lines already imported are skipped,
     * so a double submit cannot import twice, and a "clear" whose split changed since the preview aborts the import.
     *
     * @param  list<array{i:int, action:string, date:string, num?:string, payee:string, memo?:string, category?:string, amount:int, id:string, split?:?string}>  $rows
     * @return array{added:int, cleared:int, skipped:int}
     */
    public function importRows(string $accountGuid, array $rows): array
    {
        if (count($rows) > (int) config('gnucash.import_max_rows')) {
            throw WriteRejected::because('Too many rows in one import.');
        }
        $nodes = $this->tree->load();
        $own = $nodes[$accountGuid] ?? throw WriteRejected::because('Unknown account.');
        $errors = [];
        $adds = $clears = [];
        $seenIds = [];
        foreach ($rows as $row) {
            $n = (int) ($row['i'] ?? 0);
            $action = $row['action'] ?? '';
            if ($action === 'skip') {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            if (! in_array($action, ['add', 'clear'], true) || ! preg_match('/^csv1:[0-9a-f]{40}$/', $id) || isset($seenIds[$id])) {
                $errors["rows.$n"] = 'This row cannot be imported.';

                continue;
            }
            $seenIds[$id] = true;
            $amount = (int) ($row['amount'] ?? 0);
            if ($amount === 0) {
                $errors["rows.$n"] = 'The amount is zero.';

                continue;
            }
            if ($action === 'clear') {
                $split = (string) ($row['split'] ?? '');
                if (! preg_match('/^[0-9a-f]{32}$/', $split)) {
                    $errors["rows.$n"] = 'There is no transaction to clear.';

                    continue;
                }
                $clears[] = ['id' => $id, 'split' => $split, 'amount' => $amount, 'n' => $n];

                continue;
            }
            $dec = (new \App\Gnucash\Support\Amount(abs($amount), 10 ** $own->scale))->toDecimal($own->scale);
            try {
                $adds[] = ['id' => $id, 'v' => $this->validator->validate($accountGuid, [
                    'date' => $row['date'] ?? '', 'num' => $row['num'] ?? '', 'payee' => $row['payee'] ?? '', 'memo' => $row['memo'] ?? '',
                    'category' => $row['category'] ?? '', $amount > 0 ? 'debit' : 'credit' => $dec,
                ], $nodes)];
            } catch (WriteRejected $e) {
                $errors["rows.$n"] = implode(' ', $e->errors);
            }
        }
        if ($errors !== []) {
            throw new WriteRejected($errors);
        }
        if ($adds === [] && $clears === []) {
            return ['added' => 0, 'cleared' => 0, 'skipped' => count($rows)];
        }

        $scaleDenom = 10 ** $own->scale;

        return $this->guarded(function (Connection $db) use ($accountGuid, $adds, $clears, $rows, $scaleDenom) {
            $ids = array_merge(array_column($adds, 'id'), array_column($clears, 'id'));
            $done = $db->table('slots as o')->join('splits as s', 's.guid', '=', 'o.obj_guid')
                ->where('o.name', 'online_id')->where('s.account_guid', $accountGuid)->whereIn('o.string_val', $ids)
                ->pluck('o.string_val')->flip()->all();
            $now = gmdate('Y-m-d H:i:s');
            $added = $cleared = 0;

            foreach ($adds as $a) {
                if (isset($done[$a['id']])) {
                    continue;
                }
                $v = $a['v'];
                $txGuid = self::guid();
                $db->table('transactions')->insert([
                    'guid' => $txGuid, 'currency_guid' => $v->currencyGuid, 'num' => $v->num,
                    'post_date' => $v->date.' 10:59:00', 'enter_date' => $now, 'description' => $v->description,
                ]);
                $own = $this->insertSplitReturning($db, $txGuid, $v->ownAccountGuid, $v->memo, $v->ownNum, $v->denom);
                $this->insertSplit($db, $txGuid, $v->otherAccountGuid, '', -$v->ownNum, $v->denom);
                $this->setSlot($db, $txGuid, 'date-posted', gdate: str_replace('-', '', $v->date));
                $this->setSlot($db, $own, 'online_id', $a['id']);
                $this->assertBalanced($db, $txGuid);
                $added++;
            }
            foreach ($clears as $c) {
                if (isset($done[$c['id']])) {
                    continue;
                }
                $split = $db->table('splits')->where('guid', $c['split'])->where('account_guid', $accountGuid)->first();
                if ($split === null || (int) $split->quantity_denom === 0) {
                    throw new ConflictDetected('A transaction you were going to mark cleared no longer exists. Review the import again.');
                }
                // the amount must still be what the preview saw (cross-multiplied: no division, no rounding)
                $denom = (int) $split->quantity_denom;
                if ((int) $split->quantity_num * $scaleDenom !== $c['amount'] * $denom) {
                    throw new ConflictDetected('A transaction you were going to mark cleared was changed. Review the import again.');
                }
                if ($split->reconcile_state === 'n') {
                    $db->table('splits')->where('guid', $c['split'])->update(['reconcile_state' => 'c', 'reconcile_date' => $now]);
                    $cleared++;
                }
                $this->setSlot($db, $c['split'], 'online_id', $c['id']);
            }

            return ['added' => $added, 'cleared' => $cleared, 'skipped' => count($rows) - $added - $cleared];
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
        return $this->gate->run($work);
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
        $this->insertSplitReturning($db, $txGuid, $accountGuid, $memo, $num, $denom);
    }

    private function insertSplitReturning(Connection $db, string $txGuid, string $accountGuid, string $memo, int $num, int $denom): string
    {
        $guid = self::guid();
        $db->table('splits')->insert([
            'guid' => $guid,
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

        return $guid;
    }

    /** Upsert a slot the way GnuCash lays it out. */
    private function setSlot(Connection $db, string $objGuid, string $name, ?string $string = null, ?string $gdate = null): void
    {
        Slots::put($db, $objGuid, $name, $string, $gdate);
    }

    private static function guid(): string
    {
        return bin2hex(random_bytes(16));
    }
}
