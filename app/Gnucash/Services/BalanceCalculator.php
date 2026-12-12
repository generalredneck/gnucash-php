<?php

namespace App\Gnucash\Services;

use App\Gnucash\Support\Amount;
use Illuminate\Support\Facades\DB;

/**
 * Per-account balances computed from split QUANTITIES (the amount in the account's
 * own commodity), summed exactly. Splits can use different denominators, so the SQL
 * groups by denominator and the sums are combined with exact fraction arithmetic.
 */
class BalanceCalculator
{
    /**
     * @param  ?string  $asOf  inclusive Y-m-d upper bound on the transaction post date
     * @param  ?string  $from  inclusive Y-m-d lower bound (for period activity such as an income statement)
     * @return array<string, array{balance: Amount, count: int}> keyed by account guid
     */
    public function byAccount(?string $asOf = null, ?string $from = null): array
    {
        $q = DB::connection('gnucash')->table('splits as s')
            ->selectRaw('s.account_guid, s.quantity_denom as denom, sum(s.quantity_num) as num, count(*) as n')
            ->groupBy('s.account_guid', 's.quantity_denom');

        if ($asOf !== null || $from !== null) {
            $q->join('transactions as t', 't.guid', '=', 's.tx_guid');
            if ($asOf !== null) {
                $q->whereRaw('substr(t.post_date, 1, 10) <= ?', [$asOf]);
            }
            if ($from !== null) {
                $q->whereRaw('substr(t.post_date, 1, 10) >= ?', [$from]);
            }
        }

        $out = [];
        foreach ($q->get() as $row) {
            $guid = $row->account_guid;
            $amount = new Amount((int) $row->num, (int) $row->denom);
            $out[$guid] = [
                'balance' => isset($out[$guid]) ? $out[$guid]['balance']->add($amount) : $amount,
                'count' => ($out[$guid]['count'] ?? 0) + (int) $row->n,
            ];
        }

        return $out;
    }
}
