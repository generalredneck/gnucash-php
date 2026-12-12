<?php

namespace App\Gnucash\Reports;

use App\Gnucash\Services\AccountNode;
use App\Gnucash\Services\AccountTree;
use App\Gnucash\Support\Amount;
use Illuminate\Support\Facades\DB;

/**
 * Financial statements built from exact split quantities.
 *
 * Sections are formed by account TYPE (not by position in the tree), so an odd tree such as a
 * BANK-typed "Imbalance-USD" at the top level still lands in Assets and every account is counted
 * exactly once. Within a section, totals roll up only through same-section descendants.
 */
class ReportService
{
    public function __construct(private AccountTree $tree) {}

    /** Inclusive first and last posting dates in the book, or [null, null] when empty. */
    public function bookRange(): array
    {
        $r = DB::connection('gnucash')->table('transactions')
            ->selectRaw('min(substr(post_date,1,10)) as lo, max(substr(post_date,1,10)) as hi')->first();

        return [$r->lo, $r->hi];
    }

    public function trialBalance(string $asOf, bool $showZero = false): TrialBalance
    {
        $nodes = $this->tree->load($asOf);
        $rows = [];
        $debits = $credits = Amount::zero();
        foreach ($nodes as $n) {
            if ($n->balance->isZero() && ! ($showZero && ! $n->placeholder)) {
                continue;
            }
            $raw = $n->balance;
            $line = new ReportLine($n->guid, $n->name, $n->fullname, $n->depth, $n->type, $n->placeholder, $raw, $raw, $n->scale);
            $debit = $raw->isNegative() || $raw->isZero() ? null : $raw;
            $credit = $raw->isNegative() ? $raw->negate() : null;
            $rows[] = ['line' => $line, 'debit' => $debit, 'credit' => $credit];
            $debits = $debit ? $debits->add($debit) : $debits;
            $credits = $credit ? $credits->add($credit) : $credits;
        }

        return new TrialBalance($asOf, $rows, $debits, $credits);
    }

    public function incomeStatement(string $from, string $to, bool $showZero = false): IncomeStatement
    {
        $nodes = $this->tree->load($to, $from);
        $income = $this->section($nodes, 'income', 'Income', $showZero);
        $expense = $this->section($nodes, 'expense', 'Expenses', $showZero);

        return new IncomeStatement($from, $to, $income, $expense, $income->total->sub($expense->total));
    }

    public function balanceSheet(string $asOf, bool $showZero = false): BalanceSheet
    {
        $nodes = $this->tree->load($asOf);
        $assets = $this->section($nodes, 'asset', 'Assets', $showZero);
        $liabilities = $this->section($nodes, 'liability', 'Liabilities', $showZero);
        $equity = $this->section($nodes, 'equity', 'Equity', $showZero);
        $otherRaw = $this->section($nodes, 'other', 'Other', $showZero);
        $other = $otherRaw->total->isZero() && $otherRaw->lines === [] ? null : $otherRaw;

        $incomeExpenseRaw = Amount::zero();
        foreach ($nodes as $n) {
            if (in_array($n->type->section(), ['income', 'expense'], true)) {
                $incomeExpenseRaw = $incomeExpenseRaw->add($n->balance);
            }
        }
        $netIncome = $incomeExpenseRaw->negate();   // credit-heavy (negative raw) = profit

        $totalLE = $liabilities->total->add($equity->total)->add($netIncome)->add($other?->total ?? Amount::zero());

        return new BalanceSheet(
            $asOf, $assets, $liabilities, $equity, $other, $netIncome,
            $assets->total, $totalLE, $assets->total->sub($totalLE),
        );
    }

    /**
     * @param  array<string, AccountNode>  $nodes  depth-first, parents before children
     */
    private function section(array $nodes, string $key, string $title, bool $showZero): ReportSection
    {
        $in = fn (AccountNode $n): bool => $n->type->section() === $key;

        // Roll totals up through same-section parents only (children come after parents, so go in reverse).
        $total = $active = $depth = [];
        foreach ($nodes as $g => $n) {
            if ($in($n)) {
                $total[$g] = $n->balance;
                $active[$g] = ! $n->balance->isZero();
                $parentIn = $n->parentGuid !== null && isset($nodes[$n->parentGuid]) && $in($nodes[$n->parentGuid]);
                $depth[$g] = $parentIn ? $depth[$n->parentGuid] + 1 : 0;
            }
        }
        foreach (array_reverse($nodes, true) as $g => $n) {
            if (! $in($n) || $n->parentGuid === null || ! isset($total[$n->parentGuid])) {
                continue;
            }
            $total[$n->parentGuid] = $total[$n->parentGuid]->add($total[$g]);
            $active[$n->parentGuid] = $active[$n->parentGuid] || $active[$g];
        }

        $sectionTotal = Amount::zero();
        $lines = [];
        foreach ($nodes as $g => $n) {
            if (! $in($n)) {
                continue;
            }
            if ($depth[$g] === 0) {
                $sectionTotal = $sectionTotal->add($total[$g]);
            }
            if (! $showZero && ! $active[$g]) {
                continue;
            }
            $sign = fn (Amount $a) => ($n->type->isCreditNatured() || $key === 'other') ? $a->negate() : $a;
            $lines[] = new ReportLine($g, $n->name, $n->fullname, $depth[$g], $n->type, $n->placeholder,
                $sign($n->balance), $sign($total[$g]), $n->scale);
        }

        // 'other' sits on the liabilities-and-equity side of the sheet, so it is shown credit-natured too.
        $creditNatured = in_array($key, ['liability', 'equity', 'income', 'other'], true);

        return new ReportSection($key, $title, $lines, $creditNatured ? $sectionTotal->negate() : $sectionTotal);
    }
}
