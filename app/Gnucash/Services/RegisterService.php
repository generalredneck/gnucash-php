<?php

namespace App\Gnucash\Services;

use App\Gnucash\Support\Amount;
use App\Gnucash\Support\TransactionOrder;
use Illuminate\Support\Facades\DB;

class RegisterService
{
    public const SPLIT_LABEL = '-- Split Transaction --';

    public function __construct(private AccountTree $tree) {}

    /** @param ?array<string, AccountNode> $nodes pass an already-loaded tree to avoid reloading */
    public function forAccount(string $guid, ?array $nodes = null): ?Register
    {
        $nodes ??= $this->tree->load();
        $account = $nodes[$guid] ?? null;
        if ($account === null) {
            return null;
        }

        $db = DB::connection('gnucash');
        $own = $db->table('splits as s')
            ->join('transactions as t', 't.guid', '=', 's.tx_guid')
            ->where('s.account_guid', $guid)
            ->get(['s.guid as split_guid', 's.tx_guid', 's.memo', 's.reconcile_state',
                's.quantity_num', 's.quantity_denom',
                't.num', 't.post_date', 't.enter_date', 't.description'])
            ->map(fn ($r) => [
                'r' => $r,
                'date' => substr($r->post_date, 0, 10),
                'num' => (string) $r->num,
                'enter' => (string) $r->enter_date,
                'description' => (string) $r->description,
                'guid' => $r->split_guid,
            ])->all();

        usort($own, TransactionOrder::compare(...));

        $txGuids = array_values(array_unique(array_map(fn ($o) => $o['r']->tx_guid, $own)));
        $splitsByTx = $this->splitsByTransaction($txGuids);
        $attachments = $this->attachments($txGuids);

        $rows = [];
        $running = Amount::zero();
        $cleared = Amount::zero();
        foreach ($own as $o) {
            $r = $o['r'];
            $qty = new Amount((int) $r->quantity_num, (int) $r->quantity_denom);
            $running = $running->add($qty);
            if (in_array($r->reconcile_state, ['c', 'y'], true)) {
                $cleared = $cleared->add($qty);
            }

            $others = [];
            foreach ($splitsByTx[$r->tx_guid] ?? [] as $s) {
                if ($s->guid === $r->split_guid) {
                    continue;
                }
                $others[] = [
                    'account' => $nodes[$s->account_guid]->fullname ?? '(unknown account)',
                    'memo' => (string) $s->memo,
                    'amount' => new Amount((int) $s->value_num, (int) $s->value_denom),
                ];
            }

            $rows[] = new RegisterRow(
                splitGuid: $r->split_guid,
                txGuid: $r->tx_guid,
                date: $o['date'],
                num: $o['num'],
                description: $o['description'],
                memo: (string) $r->memo,
                category: match (count($others)) {
                    0 => '',
                    1 => $others[0]['account'],
                    default => self::SPLIT_LABEL,
                },
                isSplit: count($others) > 1,
                others: $others,
                quantity: $qty,
                reconcile: (string) $r->reconcile_state,
                attachment: $attachments[$r->tx_guid] ?? null,
                txSplitCount: count($others) + 1,
                running: $running,
            );
        }

        return new Register($account, $rows, $running, $cleared);
    }

    /** @return array<string, list<object>> */
    private function splitsByTransaction(array $txGuids): array
    {
        $out = [];
        foreach (array_chunk($txGuids, 500) as $chunk) {
            $rows = DB::connection('gnucash')->table('splits')->whereIn('tx_guid', $chunk)
                ->orderBy('guid')
                ->get(['guid', 'tx_guid', 'account_guid', 'memo', 'value_num', 'value_denom']);
            foreach ($rows as $row) {
                $out[$row->tx_guid][] = $row;
            }
        }

        return $out;
    }

    /** @return array<string, string> tx guid => stored assoc_uri value */
    private function attachments(array $txGuids): array
    {
        $out = [];
        foreach (array_chunk($txGuids, 500) as $chunk) {
            $rows = DB::connection('gnucash')->table('slots')->where('name', 'assoc_uri')
                ->whereIn('obj_guid', $chunk)->get(['obj_guid', 'string_val']);
            foreach ($rows as $row) {
                if ($row->string_val !== null && $row->string_val !== '') {
                    $out[$row->obj_guid] = $row->string_val;
                }
            }
        }

        return $out;
    }
}
