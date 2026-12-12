<?php

namespace App\Http\Controllers;

use App\Gnucash\Reports\Csv;
use App\Gnucash\Reports\ReportSection;
use App\Gnucash\Reports\ReportService;
use App\Gnucash\Services\AccountTree;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function __construct(private ReportService $reports) {}

    public function trialBalance(Request $request)
    {
        [$lo, $hi] = $this->range();
        [$asOf, $notes] = $this->date($request, 'as_of', $hi);
        $showZero = $request->boolean('zero');
        $report = $this->reports->trialBalance($asOf, $showZero);

        if ($request->query('format') === 'csv') {
            $rows = [['Account', 'Type', 'Debit', 'Credit']];
            foreach ($report->rows as $r) {
                $rows[] = [$r['line']->fullname, $r['line']->type->value, $r['debit'], $r['credit']];
            }
            $rows[] = ['Total', '', $report->debits, $report->credits];

            return $this->csv('trial-balance-'.$asOf, $rows);
        }

        return view('reports.trial-balance', $this->common($asOf, $notes) + [
            'report' => $report, 'showZero' => $showZero,
            'presets' => $this->asOfPresets($lo, $hi),
        ]);
    }

    public function incomeStatement(Request $request)
    {
        [$lo, $hi] = $this->range();
        $defaultYear = $hi ? substr($hi, 0, 4) : gmdate('Y');
        [$from, $n1] = $this->date($request, 'from', "{$defaultYear}-01-01");
        [$to, $n2] = $this->date($request, 'to', "{$defaultYear}-12-31");
        $notes = array_merge($n1, $n2);
        if ($from > $to) {
            [$from, $to] = [$to, $from];
            $notes[] = 'The From date was after the To date, so the two were swapped.';
        }
        $showZero = $request->boolean('zero');
        $report = $this->reports->incomeStatement($from, $to, $showZero);

        if ($request->query('format') === 'csv') {
            $rows = [['Account', 'Amount']];
            foreach ([$report->income, $report->expense] as $section) {
                $rows[] = [$section->title, ''];
                foreach ($section->lines as $l) {
                    $rows[] = [str_repeat('  ', $l->depth + 1).$l->name, $l->total];
                }
                $rows[] = ['Total '.$section->title, $section->total];
            }
            $rows[] = ['Net income', $report->net];

            return $this->csv("income-statement-{$from}-to-{$to}", $rows);
        }

        return view('reports.income-statement', [
            'report' => $report, 'from' => $from, 'to' => $to, 'showZero' => $showZero, 'notes' => $notes,
            'presets' => $this->rangePresets($lo, $hi), 'mixed' => $this->mixedCommodities(),
        ]);
    }

    public function balanceSheet(Request $request)
    {
        [$lo, $hi] = $this->range();
        [$asOf, $notes] = $this->date($request, 'as_of', $hi);
        $showZero = $request->boolean('zero');
        $report = $this->reports->balanceSheet($asOf, $showZero);

        if ($request->query('format') === 'csv') {
            $rows = [['Account', 'Amount']];
            $emit = function (ReportSection $s) use (&$rows) {
                $rows[] = [$s->title, ''];
                foreach ($s->lines as $l) {
                    $rows[] = [str_repeat('  ', $l->depth + 1).$l->name, $l->total];
                }
                $rows[] = ['Total '.$s->title, $s->total];
            };
            $emit($report->assets);
            $emit($report->liabilities);
            $emit($report->equity);
            if ($report->other) {
                $emit($report->other);
            }
            $rows[] = ['Net income (not yet closed to equity)', $report->netIncome];
            $rows[] = ['Total liabilities and equity', $report->totalLiabilitiesAndEquity];
            $rows[] = ['Difference (assets - liabilities and equity)', $report->difference];

            return $this->csv('balance-sheet-'.$asOf, $rows);
        }

        return view('reports.balance-sheet', $this->common($asOf, $notes) + [
            'report' => $report, 'showZero' => $showZero, 'presets' => $this->asOfPresets($lo, $hi),
        ]);
    }

    // ------------------------------------------------------------------ helpers

    private function common(string $asOf, array $notes): array
    {
        return ['asOf' => $asOf, 'notes' => $notes, 'mixed' => $this->mixedCommodities()];
    }

    /** @return array{0: ?string, 1: ?string} first and last posting dates */
    private function range(): array
    {
        return $this->reports->bookRange();
    }

    /**
     * Read a Y-m-d date from the query string; fall back to $default and explain why.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function date(Request $request, string $key, ?string $default): array
    {
        $default ??= gmdate('Y-m-d');
        $raw = $request->query($key);
        if ($raw === null || $raw === '') {
            return [$default, []];
        }
        $d = is_string($raw) ? DateTimeImmutable::createFromFormat('!Y-m-d', $raw) : false;
        if ($d === false || $d->format('Y-m-d') !== $raw) {
            return [$default, ['Ignored an invalid date for "'.$key.'"; showing '.$default.' instead.']];
        }

        return [$raw, []];
    }

    private function csv(string $name, array $rows)
    {
        return response(Csv::render($rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/', '_', $name).'.csv"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** True when accounts with activity use more than one commodity: amounts are not converted. */
    private function mixedCommodities(): bool
    {
        return DB::connection('gnucash')->table('accounts as a')
            ->whereExists(fn ($q) => $q->from('splits')->whereColumn('splits.account_guid', 'a.guid'))
            ->distinct()->count('a.commodity_guid') > 1;
    }

    /** @return list<array{label: string, as_of: string}> */
    private function asOfPresets(?string $lo, ?string $hi): array
    {
        if ($lo === null) {
            return [];
        }
        $out = [['label' => 'Latest ('.$hi.')', 'as_of' => $hi]];
        for ($y = (int) substr($hi, 0, 4); $y >= (int) substr($lo, 0, 4); $y--) {
            $end = "{$y}-12-31";
            if ($end < $hi) {
                $out[] = ['label' => "End of {$y}", 'as_of' => $end];
            }
        }

        return $out;
    }

    /** @return list<array{label: string, from: string, to: string}> */
    private function rangePresets(?string $lo, ?string $hi): array
    {
        if ($lo === null) {
            return [];
        }
        $out = [];
        for ($y = (int) substr($hi, 0, 4); $y >= (int) substr($lo, 0, 4); $y--) {
            $out[] = ['label' => (string) $y, 'from' => "{$y}-01-01", 'to' => "{$y}-12-31"];
        }
        $out[] = ['label' => 'All time', 'from' => $lo, 'to' => $hi];

        return $out;
    }
}
