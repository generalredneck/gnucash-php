<?php

use App\Gnucash\Support\Money;

beforeEach(fn () => useBook(base_path('tests/Fixtures/reports.gnucash')));

function rowHtml(string $html, string $name): ?string
{
    preg_match('#<tr id="r-[0-9a-f]+(?:-own)?"[^>]*>(?:(?!</tr>).)*?>'.preg_quote($name, '#').'</a>(?:(?!</tr>).)*</tr>#s', $html, $m);

    return $m[0] ?? null;
}

it('marks parent accounts as expandable and leaves leaf accounts plain', function () {
    $html = $this->get(route('reports.income-statement', ['from' => '2025-10-01', 'to' => '2026-06-30']))->getContent();
    $utilities = rowHtml($html, 'Utilities');
    expect($utilities)->toContain('class="parent"')->toContain('class="stmt-toggle"')->toContain('aria-expanded');
    $electric = rowHtml($html, 'Electric');
    expect($electric)->toContain('class="leaf"')->not->toContain('stmt-toggle');
});

it('links every child row to its parent and indents by depth', function () {
    $html = $this->get(route('reports.income-statement', ['from' => '2025-10-01', 'to' => '2026-06-30']))->getContent();
    preg_match('#<tr id="r-([0-9a-f]+)"[^>]*class="parent"[^>]*>(?:(?!</tr>).)*?>Utilities</a>#s', $html, $m);
    $utilGuid = $m[1];
    foreach (['Electric', 'Water'] as $child) {
        expect(rowHtml($html, $child))->toContain('data-parent="r-'.$utilGuid.'"')->toContain('--depth: 2');
    }
    expect(rowHtml($html, 'Utilities'))->toContain('--depth: 1')->not->toContain('data-parent="r-'.$utilGuid.'"');
});

it('shows the parent subtotal on the collapsed row', function () {
    $b = rgolden()['ranges']['2000-01-01..2100-01-01'];
    $subtotal = amt($b['Expenses:Utilities:Electric'])->add(amt($b['Expenses:Utilities:Water']));
    $html = $this->get(route('reports.income-statement', ['from' => '2025-10-01', 'to' => '2026-06-30']))->getContent();
    expect(rowHtml($html, 'Utilities'))->toContain(Money::format($subtotal));
});

it('adds an "itself" row when a parent has its own transactions, so children add up to the subtotal', function () {
    $path = tempCopy(base_path('tests/Fixtures/reports.gnucash'));
    $pdo = sqlite($path);
    $util = $pdo->query("select guid from accounts where name='Utilities'")->fetchColumn();
    $water = $pdo->query("select guid from accounts where name='Water'")->fetchColumn();
    $pdo->exec("update accounts set placeholder=0 where guid='$util'");
    $pdo->exec("update splits set account_guid='$util' where account_guid='$water' and value_num > 0 and tx_guid in (select guid from transactions where description='Water co' and post_date like '2025-10%')");
    useBook($path);

    $q = ['from' => '2025-10-01', 'to' => '2026-06-30'];
    $html = $this->get(route('reports.income-statement', $q))->getContent();
    $own = rowHtml($html, 'Utilities itself');
    expect($own)->not->toBeNull()->toContain('class="leaf own"')->toContain('--depth: 2')->toContain('31.33');   // the one Oct-2025 water bill moved up (30+1 .33)

    // The subtotal on the parent equals the sum of everything shown beneath it.
    $b = rgolden()['ranges']['2000-01-01..2100-01-01'];
    expect(rowHtml($html, 'Utilities'))->toContain(Money::format(amt($b['Expenses:Utilities:Electric'])->add(amt($b['Expenses:Utilities:Water']))));
});

it('does not add an "itself" row to pure placeholder parents', function () {
    $html = $this->get(route('reports.income-statement', ['from' => '2025-10-01', 'to' => '2026-06-30']))->getContent();
    expect($html)->not->toContain(' itself</a>');
});

it('offers expand/collapse controls and loads the script on income statement and balance sheet only', function () {
    foreach (['reports.income-statement', 'reports.balance-sheet'] as $route) {
        $this->get(route($route))->assertSee('data-statement-action="expand"', false)->assertSee('data-statement-action="collapse"', false)->assertSee('js/statement.js', false);
    }
    $this->get(route('reports.trial-balance'))->assertDontSee('statement.js', false);
});

it('the accordion also covers the balance sheet', function () {
    $html = $this->get(route('reports.balance-sheet'))->getContent();
    expect(rowHtml($html, 'Current Assets'))->toContain('class="stmt-toggle"');
    expect(rowHtml($html, 'Checking'))->toContain('class="leaf"');
});

it('serves the accordion script', function () {
    expect(file_get_contents(base_path('public/js/statement.js')))->toContain('data-collapsible')->toContain("closest('a')");
});
