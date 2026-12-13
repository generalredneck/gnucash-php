<?php

use App\Livewire\Register;
use Livewire\Livewire;

beforeEach(function () {
    useBook(fixturePath());
    config(['gnucash.receipts_path' => sys_get_temp_dir()]);
});

/** the class of each transaction's <tbody> in the register, top to bottom, as 'alt' or 'plain' (the add-row editor is not a transaction) */
function stripePattern(string $html): array
{
    preg_match_all('#<tbody x-data="\{ open: false \}" wire:key="[0-9a-f]{32}"([^>]*)>#', $html, $m);

    return array_map(fn ($attrs) => str_contains($attrs, 'alt') ? 'alt' : 'plain', $m[1]);
}

function stripeChecking(): string
{
    return accountGuid('Assets:Current Assets:Checking');
}

it('marks every second transaction, starting with the first as plain', function () {
    $pattern = stripePattern($this->get(route('accounts.show', stripeChecking()))->getContent());
    expect(count($pattern))->toBeGreaterThanOrEqual(5);
    foreach ($pattern as $i => $kind) {
        expect($kind)->toBe($i % 2 === 0 ? 'plain' : 'alt');
    }
});

it('stripes by transaction, not by table row, so a split transaction stays one stripe', function () {
    $html = $this->get(route('accounts.show', stripeChecking()))->getContent();
    preg_match_all('#<tbody x-data[^>]*>(.*?)</tbody>#s', $html, $m);
    $split = collect($m[0])->first(fn ($t) => str_contains($t, 'class="sub"'));
    expect($split)->not->toBeNull()->and(substr_count($split, '<tbody'))->toBe(1)->and(substr_count($split, 'class="sub"'))->toBeGreaterThanOrEqual(2);
    // and the class sits on the <tbody>, never on individual rows or cells
    expect($html)->not->toMatch('#<tr[^>]*class="[^"]*\balt\b#')->not->toMatch('#<td[^>]*class="[^"]*\balt\b#');
});

it('follows the order shown: oldest first starts plain again', function () {
    $c = Livewire::test(Register::class, ['guid' => stripeChecking()]);
    $newest = stripePattern($c->html());
    $oldest = stripePattern($c->set('order', 'asc')->html());
    expect($newest[0])->toBe('plain')->and($oldest[0])->toBe('plain')->and($oldest)->toBe($newest);
});

it('re-stripes after filtering, so the visible rows always alternate', function () {
    $c = Livewire::test(Register::class, ['guid' => stripeChecking()]);
    $all = stripePattern($c->html());
    $filtered = stripePattern($c->set('search', 'Costco')->html());
    expect(count($filtered))->toBeLessThan(count($all))->and($filtered[0])->toBe('plain');
    foreach ($filtered as $i => $kind) {
        expect($kind)->toBe($i % 2 === 0 ? 'plain' : 'alt');
    }
});

it('does not shift the stripes when the add-row editor opens, and never stripes the editor itself', function () {
    writableBook();
    $c = Livewire::test(Register::class, ['guid' => stripeChecking()]);
    $before = stripePattern($c->html());
    $c->call('startNew', '2026-02-01');
    $html = $c->html();
    expect(stripePattern($html))->toBe($before);
    preg_match('#<tbody wire:key="new-row"([^>]*)>#', $html, $m);
    expect($m[1])->not->toContain('alt');
});

it('restarts the pattern on each page', function () {
    $path = tempCopy(fixturePath());
    $pdo = new PDO('sqlite:'.$path);
    $cash = $pdo->query("select guid from accounts where name='Cash'")->fetchColumn();
    $sales = $pdo->query("select guid from accounts where name='Sales'")->fetchColumn();
    $cur = $pdo->query('select currency_guid from transactions limit 1')->fetchColumn();
    $pdo->beginTransaction();
    for ($i = 1; $i <= 130; $i++) {
        $t = sprintf('%032x', $i);
        $pdo->exec("insert into transactions (guid,currency_guid,num,post_date,enter_date,description) values ('$t','$cur','','2027-01-01 10:59:00','2027-01-01 10:59:00','bulk $i')");
        $pdo->exec("insert into splits (guid,tx_guid,account_guid,memo,action,reconcile_state,value_num,value_denom,quantity_num,quantity_denom) values ('a".substr($t, 1)."','$t','$cash','','','n',100,100,100,100)");
        $pdo->exec("insert into splits (guid,tx_guid,account_guid,memo,action,reconcile_state,value_num,value_denom,quantity_num,quantity_denom) values ('b".substr($t, 1)."','$t','$sales','','','n',-100,100,-100,100)");
    }
    $pdo->commit();
    $pdo = null;
    useBook($path);

    $c = Livewire::test(Register::class, ['guid' => $cash]);
    $p1 = stripePattern($c->html());
    $p2 = stripePattern($c->call('goToPage', 2)->html());
    expect(count($p1))->toBe(100)->and($p1[0])->toBe('plain')->and($p1[99])->toBe('alt')->and($p2[0])->toBe('plain');
});

it('gives the stripe, hover and detail colors to the theme, not to hard-coded one-offs in the register rules', function () {
    $css = file_get_contents(public_path('css/ledger.css'));
    expect($css)->toMatch('/--stripe:\s*#[0-9a-f]{6}/i')->toMatch('/--hover:\s*#[0-9a-f]{6}/i')
        ->toContain('.reg tbody.alt > tr > td { background: var(--stripe); }')
        ->toContain('.reg tbody:hover > tr:first-child:not(.editrow) > td { background: var(--hover); }');
});
