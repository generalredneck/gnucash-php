<?php

namespace App\Gnucash\Reconcile;

use App\Gnucash\Services\AccountNode;
use App\Gnucash\Services\AccountTree;
use App\Gnucash\Support\AccountType;
use App\Gnucash\Write\WriteRejected;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * What a reconciliation of one account works with: the splits not yet reconciled (state n or c), and the starting
 * balance (everything already reconciled, state y). Amounts are integers in the account's smallest unit, debit-positive
 * ("raw"): a deposit into a bank account is +, a withdrawal is -. Credit-natured accounts show the opposite sign.
 */
final class ReconcileService
{
    public function __construct(private AccountTree $tree) {}

    /**
     * @return array{account: AccountNode, scale: int, start: int, reconciledCount: int, token: string,
     *               rows: list<array{g:string, tx:string, d:string, n:string, desc:string, memo:string, s:string, a:int}>}
     */
    public function load(string $accountGuid, ?Connection $db = null): array
    {
        $db ??= DB::connection('gnucash');
        $node = $this->tree->load()[$accountGuid] ?? throw WriteRejected::because('Unknown account.');
        if ($node->placeholder || $node->type === AccountType::Root) {
            throw WriteRejected::because('This account is a placeholder and has nothing to reconcile.');
        }
        $namespace = $db->table('accounts as a')->join('commodities as c', 'c.guid', '=', 'a.commodity_guid')->where('a.guid', $accountGuid)->value('c.namespace');
        if ($namespace !== 'CURRENCY') {
            throw WriteRejected::because('Only accounts held in a currency can be reconciled here (not stocks or funds).');
        }
        $denom = 10 ** $node->scale;
        $minor = function (int $num, int $den) use ($denom): int {
            if ($den <= 0) {
                throw WriteRejected::because('A split in this account has an invalid amount.');
            }
            if ($denom % $den === 0) {
                return $num * intdiv($denom, $den);
            }
            if ($den % $denom === 0 && $num % intdiv($den, $denom) === 0) {
                return intdiv($num, intdiv($den, $denom));
            }
            throw WriteRejected::because('A split in this account has an amount finer than the account\'s smallest unit, which cannot be reconciled here.');
        };

        $rows = [];
        $q = $db->table('splits as s')->join('transactions as t', 't.guid', '=', 's.tx_guid')
            ->where('s.account_guid', $accountGuid)->whereIn('s.reconcile_state', ['n', 'c'])
            ->orderBy('t.post_date')->orderBy('t.enter_date')->orderBy('s.guid')
            ->get(['s.guid as g', 's.tx_guid as tx', 't.post_date', 't.num', 't.description', 's.memo', 's.reconcile_state as s', 's.quantity_num as qn', 's.quantity_denom as qd']);
        foreach ($q as $r) {
            $rows[] = ['g' => $r->g, 'tx' => $r->tx, 'd' => substr((string) $r->post_date, 0, 10), 'n' => (string) $r->num, 'desc' => (string) $r->description,
                'memo' => (string) $r->memo, 's' => $r->s, 'a' => $minor((int) $r->qn, (int) $r->qd)];
        }
        $start = 0;
        $count = 0;
        foreach ($db->table('splits')->where('account_guid', $accountGuid)->where('reconcile_state', 'y')->get(['quantity_num as qn', 'quantity_denom as qd']) as $r) {
            $start += $minor((int) $r->qn, (int) $r->qd);
            $count++;
        }

        return [
            'account' => $node, 'scale' => $node->scale, 'start' => $start, 'reconciledCount' => $count, 'rows' => $rows,
            // Changes whenever anything the page shows could have changed, so a stale page cannot be applied.
            'token' => sha1(json_encode([array_map(fn ($r) => [$r['g'], $r['s'], $r['a'], $r['d']], $rows), $start, $count])),
        ];
    }
}
