<?php

use App\Gnucash\Reports\ReportService;
use App\Gnucash\Support\AccountType;
use App\Gnucash\Support\Amount;

// Expected numbers are derived from piecash's per-account balances (tests/Fixtures/reports.golden.json)
// with plain arithmetic by account type and name prefix. They never call the code under test.

beforeEach(fn () => useBook(base_path('tests/Fixtures/reports.gnucash')));

function rgolden(): array
{
    static $g;

    return $g ??= json_decode(file_get_contents(base_path('tests/Fixtures/reports.golden.json')), true, flags: JSON_THROW_ON_ERROR);
}

function rtypes(): array
{
    return collect(rgolden()['accounts'])->pluck('type', 'fullname')->all();
}

function sectionOfType(string $type): string
{
    return AccountType::from($type)->section();
}

/** Sum raw balances of golden accounts matching a section. */
function rawSum(array $balances, string $section): Amount
{
    $sum = Amount::zero();
    foreach ($balances as $name => $v) {
        if (sectionOfType(rtypes()[$name]) === $section) {
            $sum = $sum->add(amt($v));
        }
    }

    return $sum;
}

/** Expected natural-sign rolled-up total for a line, from golden data only. */
function expectedLineTotal(array $balances, string $fullname): Amount
{
    $type = rtypes()[$fullname];
    $section = sectionOfType($type);
    $sum = Amount::zero();
    foreach ($balances as $name => $v) {
        if (($name === $fullname || str_starts_with($name, $fullname.':')) && sectionOfType(rtypes()[$name]) === $section) {
            $sum = $sum->add(amt($v));
        }
    }

    return AccountType::from($type)->isCreditNatured() ? $sum->negate() : $sum;
}

function svc(): ReportService
{
    return app(ReportService::class);
}

// ------------------------------------------------------------------ trial balance

it('trial balance matches piecash at every as-of date', function (string $date) {
    $balances = rgolden()['as_of'][$date];
    $tb = svc()->trialBalance($date);

    $expectedRows = array_filter($balances, fn ($v) => ! amt($v)->isZero());
    expect(collect($tb->rows)->map(fn ($r) => $r['line']->fullname)->sort()->values()->all())
        ->toBe(collect($expectedRows)->keys()->sort()->values()->all());

    $debits = $credits = Amount::zero();
    foreach ($tb->rows as $r) {
        $raw = amt($balances[$r['line']->fullname]);
        if ($raw->isNegative()) {
            expect($r['debit'])->toBeNull()->and($r['credit']->equals($raw->negate()))->toBeTrue($r['line']->fullname);
            $credits = $credits->add($raw->negate());
        } else {
            expect($r['credit'])->toBeNull()->and($r['debit']->equals($raw))->toBeTrue($r['line']->fullname);
            $debits = $debits->add($raw);
        }
    }
    expect($tb->debits->equals($debits))->toBeTrue()->and($tb->credits->equals($credits))->toBeTrue()
        ->and($tb->balanced())->toBeTrue();
})->with(array_keys(json_decode(file_get_contents(__DIR__.'/../Fixtures/reports.golden.json'), true)['as_of']));

it('trial balance is empty before the book starts and can show zero accounts on request', function () {
    expect(svc()->trialBalance('2025-09-30')->rows)->toBe([]);
    $all = svc()->trialBalance('2026-06-30', showZero: true);
    expect(collect($all->rows)->pluck('line.fullname')->contains('Expenses:Unused'))->toBeTrue();
    expect(collect($all->rows)->pluck('line.fullname')->contains('Expenses'))->toBeFalse();   // placeholders never listed
});

// ------------------------------------------------------------------ income statement

it('income statement matches piecash for every date range', function (string $range) {
    [$from, $to] = explode('..', $range);
    $balances = rgolden()['ranges'][$range];
    $is = svc()->incomeStatement($from, $to);

    $income = rawSum($balances, 'income')->negate();
    $expense = rawSum($balances, 'expense');
    expect($is->income->total->equals($income))->toBeTrue("income {$is->income->total} vs {$income}");
    expect($is->expense->total->equals($expense))->toBeTrue("expense {$is->expense->total} vs {$expense}");
    expect($is->net->equals($income->sub($expense)))->toBeTrue();

    foreach ([$is->income, $is->expense] as $section) {
        foreach ($section->lines as $line) {
            $expected = expectedLineTotal($balances, $line->fullname);
            expect($line->total->equals($expected))->toBeTrue("{$line->fullname}: {$line->total} vs {$expected}");
        }
    }
})->with(array_keys(json_decode(file_get_contents(__DIR__.'/../Fixtures/reports.golden.json'), true)['ranges']));

it('income statement counts boundary days inclusively on both ends', function () {
    // 2025-12-31 sale of 77.77 and 2026-01-01 sale of 88.88 sit on the year boundary.
    $oneDay = svc()->incomeStatement('2026-01-01', '2026-01-01');
    expect(collect($oneDay->income->lines)->firstWhere('fullname', 'Income:Sales:Cash Sales')->total->toDecimal(2))->toBe('88.88');
    $both = svc()->incomeStatement('2025-12-31', '2026-01-01');
    $cash = collect($both->income->lines)->firstWhere('fullname', 'Income:Sales:Cash Sales')->total;
    $dec31 = amt(rgolden()['ranges']['2025-12-31..2026-01-01']['Income:Sales:Cash Sales'])->negate();
    expect($cash->equals($dec31))->toBeTrue();
});

it('income statement hides inactive accounts unless asked, and keeps parents of active children', function () {
    $is = svc()->incomeStatement('2026-02-01', '2026-02-28');
    $names = collect($is->expense->lines)->pluck('fullname');
    expect($names)->toContain('Expenses', 'Expenses:Utilities', 'Expenses:Utilities:Electric', 'Expenses:Rent')
        ->not->toContain('Expenses:Unused');
    $all = svc()->incomeStatement('2026-02-01', '2026-02-28', showZero: true);
    expect(collect($all->expense->lines)->pluck('fullname'))->toContain('Expenses:Unused');
    expect($all->net->equals($is->net))->toBeTrue();
});

it('income statement indents lines by their depth within the section', function () {
    $lines = collect(svc()->incomeStatement('2025-10-01', '2026-06-30')->income->lines)->keyBy('fullname');
    expect($lines['Income']->depth)->toBe(0)->and($lines['Income:Sales']->depth)->toBe(1)->and($lines['Income:Sales:Cash Sales']->depth)->toBe(2);
});

it('income statement is empty for a period with no activity', function () {
    $is = svc()->incomeStatement('2027-01-01', '2027-12-31');
    expect($is->income->lines)->toBe([])->and($is->expense->lines)->toBe([])->and($is->net->isZero())->toBeTrue();
});

// ------------------------------------------------------------------ balance sheet

it('balance sheet matches piecash at every as-of date and balances', function (string $date) {
    $balances = rgolden()['as_of'][$date];
    $bs = svc()->balanceSheet($date);

    $assets = rawSum($balances, 'asset');
    $liabilities = rawSum($balances, 'liability')->negate();
    $equity = rawSum($balances, 'equity')->negate();
    $netIncome = rawSum($balances, 'income')->add(rawSum($balances, 'expense'))->negate();

    expect($bs->assets->total->equals($assets))->toBeTrue("assets {$bs->assets->total} vs {$assets}");
    expect($bs->liabilities->total->equals($liabilities))->toBeTrue();
    expect($bs->equity->total->equals($equity))->toBeTrue();
    expect($bs->netIncome->equals($netIncome))->toBeTrue("net income {$bs->netIncome} vs {$netIncome}");
    expect($bs->totalLiabilitiesAndEquity->equals($liabilities->add($equity)->add($netIncome)))->toBeTrue();
    // The accounting identity, from piecash's numbers alone:
    expect($assets->equals($liabilities->add($equity)->add($netIncome)))->toBeTrue();
    expect($bs->difference->isZero())->toBeTrue("difference {$bs->difference}");
    expect($bs->other)->toBeNull();

    foreach ([$bs->assets, $bs->liabilities, $bs->equity] as $section) {
        foreach ($section->lines as $line) {
            expect($line->total->equals(expectedLineTotal($balances, $line->fullname)))->toBeTrue($line->fullname);
        }
    }
})->with(array_keys(json_decode(file_get_contents(__DIR__.'/../Fixtures/reports.golden.json'), true)['as_of']));

it('balance sheet puts a BANK-typed Imbalance account under assets and lists it', function () {
    $bs = svc()->balanceSheet('2026-06-30');
    $imb = collect($bs->assets->lines)->firstWhere('fullname', 'Imbalance-USD');
    expect($imb)->not->toBeNull()->and($imb->own->toDecimal(2))->toBe('-33.33')->and($imb->depth)->toBe(0);
});

it('every account is counted in exactly one section', function () {
    $nodes = app(\App\Gnucash\Services\AccountTree::class)->load('2027-01-01');
    $bs = svc()->balanceSheet('2027-01-01');
    $is = svc()->incomeStatement('2000-01-01', '2027-01-01');
    $rawAll = array_reduce($nodes, fn (Amount $c, $n) => $c->add($n->balance), Amount::zero());
    expect($rawAll->isZero())->toBeTrue();
    // assets + (-liabs) + (-equity) raw + income/expense raw == 0, via the reports' own natural totals:
    expect($bs->totalAssets->sub($bs->liabilities->total)->sub($bs->equity->total)->sub($is->net)->isZero())->toBeTrue();
});

it('shows an Other section if an account type falls outside the five, so the sheet still balances', function () {
    $path = tempCopy(base_path('tests/Fixtures/reports.gnucash'));
    $pdo = sqlite($path);
    $pdo->exec("update accounts set account_type='TRADING' where name='Unused'");   // an expense account with no splits
    $guid = $pdo->query("select guid from accounts where name='Interest'")->fetchColumn();
    $pdo->exec("update accounts set account_type='TRADING' where guid='$guid'");
    useBook($path);

    $bs = svc()->balanceSheet('2026-06-30');
    expect($bs->other)->not->toBeNull()->and($bs->difference->isZero())->toBeTrue();
});
