<?php

namespace App\Gnucash\Health;

use App\Gnucash\Services\AccountTree;
use App\Gnucash\Services\ReceiptResolver;
use App\Gnucash\Support\Amount;
use App\Gnucash\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Data-quality checks over the book. Read-only: it reports, the register (Phase 2 editor) fixes.
 * Each check lists at most LIMIT findings but always reports the true total.
 */
class HealthService
{
    public const LIMIT = 100;

    public function __construct(private AccountTree $tree, private ReceiptResolver $receipts) {}

    /** @return list<CheckResult> errors first, then warnings, then info */
    public function run(): array
    {
        $nodes = $this->tree->load();
        $results = [
            $this->unbalancedTransactions($nodes),
            $this->emptyTransactions(),
            $this->orphanSplits(),
            $this->imbalanceAccounts($nodes),
            $this->singleSplitTransactions($nodes),
            $this->placeholderSplits($nodes),
            $this->valueQuantityMismatch($nodes),
            $this->missingReceipts(),
            $this->possibleDuplicates($nodes),
            $this->emptyPayees($nodes),
        ];
        $rank = [CheckResult::ERROR => 0, CheckResult::WARNING => 1, CheckResult::INFO => 2];
        usort($results, fn ($a, $b) => [$rank[$a->severity], ! $a->hasFindings()] <=> [$rank[$b->severity], ! $b->hasFindings()]);

        return $results;
    }

    /** @param list<CheckResult> $results @return array{errors:int, warnings:int, info:int} counts of *findings* */
    public static function summarize(array $results): array
    {
        $s = ['errors' => 0, 'warnings' => 0, 'info' => 0];
        foreach ($results as $r) {
            $key = ['error' => 'errors', 'warning' => 'warnings', 'info' => 'info'][$r->severity];
            $s[$key] += $r->total;
        }

        return $s;
    }

    private function db(): \Illuminate\Database\Connection
    {
        return DB::connection('gnucash');
    }

    private function result(string $code, string $title, string $severity, string $why, iterable $findings): CheckResult
    {
        $all = is_array($findings) ? $findings : iterator_to_array($findings, false);

        return new CheckResult($code, $title, $severity, $why, array_slice($all, 0, self::LIMIT), count($all));
    }

    private function name(array $nodes, ?string $guid): string
    {
        return $guid !== null && isset($nodes[$guid]) ? $nodes[$guid]->fullname : '(unknown account)';
    }

    // ------------------------------------------------------------------ errors

    private function unbalancedTransactions(array $nodes): CheckResult
    {
        // SQL narrows to transactions where some denominator group does not sum to zero; PHP then
        // sums all splits exactly, because mixed denominators can still balance overall.
        $candidates = $this->db()->table('splits')->selectRaw('tx_guid')->groupBy('tx_guid', 'value_denom')
            ->havingRaw('sum(value_num) != 0')->pluck('tx_guid')->unique()->values()->all();

        $findings = [];
        foreach (array_chunk($candidates, 400) as $chunk) {
            $byTx = [];
            foreach ($this->db()->table('splits')->whereIn('tx_guid', $chunk)->get(['tx_guid', 'account_guid', 'value_num', 'value_denom']) as $s) {
                $byTx[$s->tx_guid][] = $s;
            }
            $txs = $this->db()->table('transactions')->whereIn('guid', $chunk)->get(['guid', 'description', 'post_date'])->keyBy('guid');
            foreach ($byTx as $guid => $splits) {
                $sum = array_reduce($splits, fn (Amount $c, $s) => $c->add(new Amount((int) $s->value_num, (int) $s->value_denom)), Amount::zero());
                if ($sum->isZero() || ! isset($txs[$guid])) {
                    continue;
                }
                $findings[] = new Finding(
                    $txs[$guid]->description !== '' ? $txs[$guid]->description : '(no payee)',
                    'Splits add up to '.Money::format($sum).' instead of 0.00.',
                    substr($txs[$guid]->post_date, 0, 10), $splits[0]->account_guid, ['q' => $txs[$guid]->description],
                );
            }
        }
        usort($findings, fn ($a, $b) => strcmp((string) $b->date, (string) $a->date));

        return $this->result('unbalanced', 'Unbalanced transactions', CheckResult::ERROR,
            'Debits and credits must be equal. GnuCash normally prevents this; it can come from interrupted edits or imports.', $findings);
    }

    private function emptyTransactions(): CheckResult
    {
        $rows = $this->db()->table('transactions as t')->whereNotExists(fn (Builder $q) => $q->from('splits')->whereColumn('splits.tx_guid', 't.guid'))
            ->orderByDesc('t.post_date')->get(['t.description', 't.post_date']);

        return $this->result('no_splits', 'Transactions with no splits', CheckResult::ERROR,
            'A transaction without splits moves no money and cannot be opened in any register.',
            $rows->map(fn ($r) => new Finding($r->description ?: '(no payee)', 'No splits, so it appears in no account register.', substr($r->post_date, 0, 10)))->all());
    }

    private function orphanSplits(): CheckResult
    {
        $db = $this->db();
        $findings = [];
        $noTx = $db->table('splits as s')->whereNotExists(fn (Builder $q) => $q->from('transactions')->whereColumn('transactions.guid', 's.tx_guid'))
            ->get(['s.account_guid', 's.value_num', 's.value_denom']);
        foreach ($noTx as $s) {
            $findings[] = new Finding('Split with no transaction', 'Amount '.Money::format(new Amount((int) $s->value_num, (int) $s->value_denom)).'.', null, $s->account_guid);
        }
        $noAcct = $db->table('splits as s')->join('transactions as t', 't.guid', '=', 's.tx_guid')
            ->whereNotExists(fn (Builder $q) => $q->from('accounts')->whereColumn('accounts.guid', 's.account_guid'))
            ->get(['t.description', 't.post_date', 's.value_num', 's.value_denom']);
        foreach ($noAcct as $s) {
            $findings[] = new Finding($s->description ?: '(no payee)', 'A split points at an account that does not exist ('.Money::format(new Amount((int) $s->value_num, (int) $s->value_denom)).').', substr($s->post_date, 0, 10));
        }

        return $this->result('orphan_splits', 'Orphaned splits', CheckResult::ERROR,
            'Splits must belong to an existing transaction and account; otherwise balances silently exclude them.', $findings);
    }

    // ------------------------------------------------------------------ warnings

    private function imbalanceAccounts(array $nodes): CheckResult
    {
        $guids = array_keys(array_filter($nodes, fn ($n) => preg_match('/^(Imbalance|Orphan)-/', $n->name) === 1));
        $findings = [];
        if ($guids !== []) {
            $rows = $this->db()->table('splits as s')->join('transactions as t', 't.guid', '=', 's.tx_guid')
                ->whereIn('s.account_guid', $guids)->orderByDesc('t.post_date')
                ->get(['s.account_guid', 't.description', 't.post_date', 's.quantity_num', 's.quantity_denom']);
            foreach ($rows as $r) {
                $findings[] = new Finding(
                    $r->description !== '' ? $r->description : '(no payee)',
                    $this->name($nodes, $r->account_guid).' holds '.Money::format(new Amount((int) $r->quantity_num, (int) $r->quantity_denom)).'. Re-categorise it to its real account.',
                    substr($r->post_date, 0, 10), $r->account_guid, ['q' => $r->description],
                );
            }
        }

        return $this->result('imbalance', 'Money parked in Imbalance / Orphan accounts', CheckResult::WARNING,
            'GnuCash parks amounts it could not categorise here. Open the transaction and choose the real category.', $findings);
    }

    private function singleSplitTransactions(array $nodes): CheckResult
    {
        $rows = $this->db()->table('splits as s')->join('transactions as t', 't.guid', '=', 's.tx_guid')
            ->groupBy('t.guid', 't.description', 't.post_date')->havingRaw('count(*) = 1')
            ->orderByDesc('t.post_date')
            ->get(['t.guid', 't.description', 't.post_date', DB::raw('min(s.account_guid) as account_guid'), DB::raw('min(s.value_num) as vn'), DB::raw('min(s.value_denom) as vd')]);

        return $this->result('single_split', 'Transactions with only one split', CheckResult::INFO,
            'A lone split must be worth zero (otherwise the transaction is unbalanced and is reported as an error). These are harmless but usually leftovers from an import or an abandoned edit, and can be deleted.',
            $rows->map(fn ($r) => new Finding($r->description ?: '(no payee)',
                'Only split: '.$this->name($nodes, $r->account_guid).', '.Money::format(new Amount((int) $r->vn, (int) $r->vd)).'.',
                substr($r->post_date, 0, 10), $r->account_guid, ['q' => $r->description]))->all());
    }

    private function placeholderSplits(array $nodes): CheckResult
    {
        $rows = $this->db()->table('splits as s')->join('accounts as a', 'a.guid', '=', 's.account_guid')
            ->join('transactions as t', 't.guid', '=', 's.tx_guid')->where('a.placeholder', 1)->orderByDesc('t.post_date')
            ->get(['s.account_guid', 't.description', 't.post_date', 's.quantity_num', 's.quantity_denom']);

        return $this->result('placeholder_splits', 'Transactions in placeholder accounts', CheckResult::WARNING,
            'Placeholder accounts are headings only and should not hold transactions directly.',
            $rows->map(fn ($r) => new Finding($r->description ?: '(no payee)',
                $this->name($nodes, $r->account_guid).' is a placeholder but holds '.Money::format(new Amount((int) $r->quantity_num, (int) $r->quantity_denom)).'.',
                substr($r->post_date, 0, 10), $r->account_guid, ['q' => $r->description]))->all());
    }

    private function valueQuantityMismatch(array $nodes): CheckResult
    {
        $rows = $this->db()->table('splits as s')->join('transactions as t', 't.guid', '=', 's.tx_guid')
            ->join('accounts as a', 'a.guid', '=', 's.account_guid')
            ->whereColumn('a.commodity_guid', 't.currency_guid')
            ->whereRaw('(s.value_num * 1.0 / s.value_denom) != (s.quantity_num * 1.0 / s.quantity_denom)')
            ->orderByDesc('t.post_date')
            ->get(['s.account_guid', 't.description', 't.post_date', 's.value_num', 's.value_denom', 's.quantity_num', 's.quantity_denom']);

        return $this->result('value_quantity', 'Value and quantity disagree', CheckResult::WARNING,
            'In an account that uses the transaction\'s own currency, a split\'s value and quantity must be equal; otherwise balances and statements differ.',
            $rows->map(fn ($r) => new Finding($r->description ?: '(no payee)',
                'Value '.Money::format(new Amount((int) $r->value_num, (int) $r->value_denom)).' but quantity '.Money::format(new Amount((int) $r->quantity_num, (int) $r->quantity_denom)).' in '.$this->name($nodes, $r->account_guid).'.',
                substr($r->post_date, 0, 10), $r->account_guid, ['q' => $r->description]))->all());
    }

    private function missingReceipts(): CheckResult
    {
        $rows = $this->db()->table('slots as sl')->join('transactions as t', 't.guid', '=', 'sl.obj_guid')
            ->where('sl.name', 'assoc_uri')->whereNotNull('sl.string_val')->where('sl.string_val', '!=', '')
            ->orderByDesc('t.post_date')
            ->get(['sl.string_val', 't.guid', 't.description', 't.post_date']);

        $findings = [];
        $exists = [];
        foreach ($rows as $r) {
            $exists[$r->string_val] ??= $this->receipts->exists($r->string_val);
            if ($exists[$r->string_val]) {
                continue;
            }
            $acct = $this->db()->table('splits')->where('tx_guid', $r->guid)->value('account_guid');
            $findings[] = new Finding($r->description ?: '(no payee)', 'Attached file not found: '.rawurldecode($r->string_val),
                substr($r->post_date, 0, 10), $acct, ['q' => $r->description]);
        }

        return $this->result('missing_receipts', 'Missing receipt files', CheckResult::WARNING,
            'The transaction references an attachment that is not in the receipts folder (moved, renamed or never copied).', $findings);
    }

    // ------------------------------------------------------------------ info

    private function possibleDuplicates(array $nodes): CheckResult
    {
        $rows = $this->db()->table('splits as s')->join('transactions as t', 't.guid', '=', 's.tx_guid')
            ->groupBy('s.account_guid', 't.description', DB::raw('substr(t.post_date,1,10)'), 's.quantity_num', 's.quantity_denom')
            ->havingRaw('count(*) > 1')->where('t.description', '!=', '')
            ->orderByRaw('substr(t.post_date,1,10) desc')
            ->get(['s.account_guid', 't.description', DB::raw('substr(t.post_date,1,10) as d'), 's.quantity_num', 's.quantity_denom', DB::raw('count(*) as c')]);

        return $this->result('duplicates', 'Possible duplicate transactions', CheckResult::INFO,
            'Same account, date, payee and amount more than once. Often legitimate (two identical sales), sometimes a double import.',
            $rows->map(fn ($r) => new Finding($r->description,
                $r->c.' × '.Money::format(new Amount((int) $r->quantity_num, (int) $r->quantity_denom)).' in '.$this->name($nodes, $r->account_guid).'.',
                $r->d, $r->account_guid, ['q' => $r->description, 'from' => $r->d, 'to' => $r->d]))->all());
    }

    private function emptyPayees(array $nodes): CheckResult
    {
        $rows = $this->db()->table('transactions as t')->where('t.description', '')->orderByDesc('t.post_date')
            ->get(['t.guid', 't.post_date']);
        $findings = [];
        foreach ($rows as $r) {
            $s = $this->db()->table('splits')->where('tx_guid', $r->guid)->orderBy('guid')->first(['account_guid', 'quantity_num', 'quantity_denom']);
            $findings[] = new Finding('(no payee)', $s ? $this->name($nodes, $s->account_guid).', '.Money::format(new Amount((int) $s->quantity_num, (int) $s->quantity_denom)).'.' : '',
                substr($r->post_date, 0, 10), $s->account_guid ?? null, ['from' => substr($r->post_date, 0, 10), 'to' => substr($r->post_date, 0, 10)]);
        }

        return $this->result('empty_payee', 'Transactions without a payee', CheckResult::INFO,
            'A description makes transactions searchable and enables payee suggestions when you add new ones.', $findings);
    }
}
