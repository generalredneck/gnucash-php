<?php

use App\Gnucash\Support\Money;

beforeEach(fn () => useBook(base_path('tests/Fixtures/reports.gnucash')));

function csvRows(\Illuminate\Testing\TestResponse $res): array
{
    return array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_values(array_filter(explode("\n", trim($res->getContent())))));
}

/** Only the report itself: the sidebar lists every account, so whole-page assertions on names would be meaningless. */
function reportBody(\Illuminate\Testing\TestResponse $res): string
{
    $html = $res->getContent();

    return substr($html, strpos($html, '<h2>'));
}

// The fixture's last posting is 2026-06-28; the 06-30 golden balances are identical to it.
const LATEST = '2026-06-28';

// ---- pages render with piecash-derived numbers

it('balance sheet page shows the piecash totals for the latest date by default', function () {
    $b = rgolden()['as_of']['2026-06-30'];
    $assets = rawSum($b, 'asset');
    $this->get(route('reports.balance-sheet'))->assertOk()
        ->assertSee('Balance sheet as of '.LATEST)
        ->assertSee(Money::format($assets))
        ->assertSee('Assets equal liabilities plus equity plus net income', false)
        ->assertSee('Imbalance-USD');
});

it('income statement page defaults to the calendar year of the latest transaction', function () {
    $b = rgolden()['ranges']['2026-01-01..2026-06-30'];
    $this->get(route('reports.income-statement'))->assertOk()
        ->assertSee('Income statement, 2026-01-01 to 2026-12-31')
        ->assertSee(Money::format(rawSum($b, 'income')->negate()))
        ->assertSee(Money::format(rawSum($b, 'expense')));
});

it('income statement honours explicit dates and shows net income', function () {
    $b = rgolden()['ranges']['2025-10-01..2025-12-31'];
    $net = rawSum($b, 'income')->negate()->sub(rawSum($b, 'expense'));
    $this->get(route('reports.income-statement', ['from' => '2025-10-01', 'to' => '2025-12-31']))->assertOk()
        ->assertSee('2025-10-01 to 2025-12-31')->assertSee(Money::format($net));
});

it('trial balance page lists debits and credits that match', function () {
    $this->get(route('reports.trial-balance', ['as_of' => '2026-03-15']))->assertOk()
        ->assertSee('Debits equal credits')->assertSee('Assets:Current Assets:Checking');
});

it('hides zero accounts by default and shows them on request', function () {
    $q = ['from' => '2026-02-01', 'to' => '2026-02-28'];
    expect(reportBody($this->get(route('reports.income-statement', $q))))->not->toContain('Unused');
    expect(reportBody($this->get(route('reports.income-statement', $q + ['zero' => 1]))))->toContain('Unused');
});

it('offers quick links for each year in the book', function () {
    $this->get(route('reports.income-statement'))->assertSee('from=2025-01-01', false)->assertSee('All time');
    $this->get(route('reports.balance-sheet'))->assertSee('as_of=2025-12-31', false)->assertSee('Latest ('.LATEST.')', false);
});

// ---- input handling

it('ignores an invalid date, says so, and falls back', function (string $bad) {
    $this->get(route('reports.balance-sheet', ['as_of' => $bad]))->assertOk()
        ->assertSee('Ignored an invalid date')->assertSee('as of '.LATEST);
})->with(['2026-02-30', 'yesterday', '26-1-1', '2026-13-01', '"><script>x</script>']);

it('does not echo a hostile date parameter into the page', function () {
    $this->get(route('reports.balance-sheet', ['as_of' => '"><script>alert(1)</script>']))->assertDontSee('<script>alert(1)</script>', false);
});

it('ignores array-valued dates instead of crashing', function () {
    $this->get('/reports/balance-sheet?as_of[]=x')->assertOk()->assertSee('Ignored an invalid date');
});

it('swaps a reversed range and tells the user', function () {
    $this->get(route('reports.income-statement', ['from' => '2026-03-01', 'to' => '2026-01-01']))->assertOk()
        ->assertSee('were swapped')->assertSee('2026-01-01 to 2026-03-01');
});

it('shows a warning when accounts use more than one currency', function () {
    $path = tempCopy(base_path('tests/Fixtures/reports.gnucash'));
    $pdo = sqlite($path);
    $pdo->exec("insert into commodities (guid,namespace,mnemonic,fullname,cusip,fraction,quote_flag) values ('eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee','CURRENCY','EUR','Euro','',100,0)");
    $pdo->exec("update accounts set commodity_guid='eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee' where name='Savings'");
    useBook($path);
    $this->get(route('reports.balance-sheet'))->assertSee('not converted');
});

it('shows no currency warning for a single-currency book', function () {
    $this->get(route('reports.balance-sheet'))->assertDontSee('not converted');
});

it('shows a clear failure banner if the book is out of balance', function () {
    $path = tempCopy(base_path('tests/Fixtures/reports.gnucash'));
    sqlite($path)->exec("update splits set value_num = value_num + 100, quantity_num = quantity_num + 100 where guid = (select guid from splits limit 1)");
    useBook($path);
    $this->get(route('reports.trial-balance'))->assertSee('Debits and credits differ by')->assertSee('1.00');
    $this->get(route('reports.balance-sheet'))->assertSee('Out of balance by');
});

// ---- CSV

it('exports the trial balance as CSV with the piecash numbers', function () {
    $b = rgolden()['as_of']['2026-03-15'];
    $res = $this->get(route('reports.trial-balance', ['as_of' => '2026-03-15', 'format' => 'csv']));
    $res->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    expect($res->headers->get('Content-Disposition'))->toContain('attachment')->toContain('trial-balance-2026-03-15.csv');
    $rows = csvRows($res);
    expect($rows[0])->toBe(['Account', 'Type', 'Debit', 'Credit']);
    $total = end($rows);
    $debits = Amount0::sumPositive($b);
    expect($total[0])->toBe('Total')->and($total[2])->toBe($debits->toDecimal(2))->and($total[3])->toBe($debits->toDecimal(2));
    $checking = collect($rows)->firstWhere(0, 'Assets:Current Assets:Checking');
    expect($checking[2])->toBe(amt($b['Assets:Current Assets:Checking'])->toDecimal(2));
});

it('exports the income statement as CSV', function () {
    $b = rgolden()['ranges']['2026-01-01..2026-06-30'];
    $res = $this->get(route('reports.income-statement', ['from' => '2026-01-01', 'to' => '2026-06-30', 'format' => 'csv']));
    $rows = csvRows($res);
    $net = collect($rows)->firstWhere(0, 'Net income');
    expect($net[1])->toBe(rawSum($b, 'income')->negate()->sub(rawSum($b, 'expense'))->toDecimal(2));
    expect(collect($rows)->firstWhere(0, 'Total Expenses')[1])->toBe(rawSum($b, 'expense')->toDecimal(2));
});

it('exports the balance sheet as CSV including the zero difference', function () {
    $rows = csvRows($this->get(route('reports.balance-sheet', ['as_of' => '2026-06-30', 'format' => 'csv'])));
    expect(collect($rows)->firstWhere(0, 'Difference (assets - liabilities and equity)')[1])->toBe('0.00');
    expect(collect($rows)->firstWhere(0, 'Total Assets')[1])->toBe(rawSum(rgolden()['as_of']['2026-06-30'], 'asset')->toDecimal(2));
});

it('neutralises a formula in an account name in the CSV', function () {
    $path = tempCopy(base_path('tests/Fixtures/reports.gnucash'));
    sqlite($path)->exec("update accounts set name='=HYPERLINK(\"http://evil\",\"x\")' where name='Imbalance-USD'");
    useBook($path);
    $rows = csvRows($this->get(route('reports.trial-balance', ['as_of' => '2026-06-30', 'format' => 'csv'])));
    $cell = collect($rows)->pluck(0)->first(fn ($c) => str_contains($c, 'HYPERLINK'));
    expect($cell)->toStartWith("'=");
});

// ---- health + overview + nav

it('serves the health page, flagging the planted imbalance', function () {
    $this->get(route('health'))->assertOk()->assertSee('Book health')->assertSee('Money parked in Imbalance')
        ->assertSee('Unknown deposit')->assertSee('Open in register')->assertSee('-33.33');
});

it('health page links straight into the right register search', function () {
    $html = $this->get(route('health'))->getContent();
    preg_match('#href="([^"]*/accounts/[0-9a-f]{32}\?[^"]*q=Unknown[^"]*)"#', $html, $m);
    expect($m)->not->toBe([]);
    $this->get(html_entity_decode($m[1]))->assertOk()->assertSee('Unknown deposit');
});

it('health page says all clear on a clean book', function () {
    $path = tempCopy(base_path('tests/Fixtures/reports.gnucash'));
    $pdo = sqlite($path);
    $tx = $pdo->query("select guid from transactions where description='Unknown deposit'")->fetchColumn();
    $pdo->exec("delete from slots where obj_guid='$tx'; delete from splits where tx_guid='$tx'; delete from transactions where guid='$tx'");
    useBook($path);
    receiptsDir([]);
    $this->get(route('health'))->assertOk()->assertSee('No errors or warnings');
});

it('overview shows a health summary card', function () {
    $this->get('/')->assertOk()->assertSee('Health')->assertSee('0 errors, 1 warnings');
});

it('every page carries the navigation', function () {
    foreach (['/', '/health', '/reports/income-statement', '/reports/balance-sheet', '/reports/trial-balance'] as $url) {
        $this->get($url)->assertOk()->assertSee('Overview')->assertSee('Health')->assertSee('Reports');
    }
});

final class Amount0
{
    public static function sumPositive(array $balances): \App\Gnucash\Support\Amount
    {
        $s = \App\Gnucash\Support\Amount::zero();
        foreach ($balances as $v) {
            $a = \App\Gnucash\Support\Amount::fromDecimal($v);
            if (! $a->isNegative() && ! $a->isZero()) {
                $s = $s->add($a);
            }
        }

        return $s;
    }
}
