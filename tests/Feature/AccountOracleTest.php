<?php

use App\Gnucash\Models\Split;
use App\Gnucash\Models\Transaction;
use App\Gnucash\Services\AccountTree;
use App\Gnucash\Services\BalanceCalculator;
use App\Gnucash\Support\AccountType;
use App\Gnucash\Support\Amount;

// "Oracle" tests: expected values were computed by piecash (tools/oracle/generate.py)
// and committed in tests/Fixtures/small.golden.json. PHP must agree exactly.

beforeEach(fn () => useBook(fixturePath()));

function treeByName(?string $asOf = null): array
{
    $out = [];
    foreach (app(AccountTree::class)->load($asOf) as $node) {
        $out[$node->fullname] = $node;
    }

    return $out;
}

it('finds exactly the accounts piecash found (no ROOT, no template tree)', function () {
    $expected = collect(golden()['accounts'])->pluck('fullname')->sort()->values()->all();
    $actual = collect(treeByName())->keys()->sort()->values()->all();
    expect($actual)->toBe($expected);
});

it('matches piecash on type, placeholder flag and split count', function () {
    $nodes = treeByName();
    foreach (golden()['accounts'] as $g) {
        $n = $nodes[$g['fullname']];
        expect($n->guid)->toBe($g['guid'], $g['fullname']);
        expect($n->type->value)->toBe($g['type'], $g['fullname']);
        expect($n->placeholder)->toBe($g['placeholder'], $g['fullname']);
        expect($n->splitCount)->toBe($g['split_count'], $g['fullname']);
    }
});

it('matches piecash raw balances (own and recursive) exactly', function () {
    $nodes = treeByName();
    foreach (golden()['accounts'] as $g) {
        $n = $nodes[$g['fullname']];
        expect($n->balance->equals(amt($g['balance_raw'])))->toBeTrue("{$g['fullname']} own: {$n->balance} vs {$g['balance_raw']}");
        expect($n->totalBalance->equals(amt($g['balance_raw_recursive'])))->toBeTrue("{$g['fullname']} total: {$n->totalBalance} vs {$g['balance_raw_recursive']}");
    }
});

it('matches piecash natural-sign balances', function () {
    $nodes = treeByName();
    foreach (golden()['accounts'] as $g) {
        $n = $nodes[$g['fullname']];
        expect($n->natural($n->balance)->equals(amt($g['balance_natural'])))->toBeTrue($g['fullname']);
        expect($n->natural($n->totalBalance)->equals(amt($g['balance_natural_recursive'])))->toBeTrue($g['fullname']);
    }
});

it('matches piecash counts', function () {
    expect(Transaction::count())->toBe(golden()['transaction_count']);
    expect(Split::count())->toBe(golden()['split_count']);
});

it('computes as-of balances consistent with the piecash register', function (string $account, string $asOf) {
    $rows = array_values(array_filter(golden()['registers'][$account], fn ($r) => $r['date'] <= $asOf));
    $expected = $rows === [] ? Amount::zero() : amt(end($rows)['running']);

    $node = treeByName($asOf)[$account];
    expect($node->balance->equals($expected))->toBeTrue("{$account} @ {$asOf}: {$node->balance} vs {$expected}");
})->with([
    ['Assets:Current Assets:Checking', '2025-12-31'],
    ['Assets:Current Assets:Checking', '2026-01-01'],
    ['Assets:Current Assets:Checking', '2026-01-08'],
    ['Assets:Current Assets:Checking', '2026-01-09'],
    ['Assets:Current Assets:Cash', '2026-01-03'],
    ['Expenses:Food', '2026-01-12'],
]);

it('builds the tree structure with depth and children', function () {
    $nodes = treeByName();
    expect($nodes['Assets']->depth)->toBe(0)
        ->and($nodes['Assets:Current Assets:Checking']->depth)->toBe(2)
        ->and(array_map(fn ($c) => $c->name, $nodes['Assets:Current Assets']->children))->toBe(['Cash', 'Checking'])
        ->and($nodes['Assets:Current Assets:Checking']->type)->toBe(AccountType::Bank);
});

it('balances every transaction to zero (value side)', function () {
    foreach (Transaction::with('splits')->get() as $tx) {
        $sum = $tx->splits->reduce(fn (Amount $c, Split $s) => $c->add($s->value()), Amount::zero());
        expect($sum->isZero())->toBeTrue($tx->description);
    }
});

it('exposes post date, attachment and split amounts', function () {
    $groceries = Transaction::where('description', 'Groceries')->firstOrFail();
    expect($groceries->postDate())->toBe('2026-01-05')
        ->and($groceries->attachment())->toBe('receipt-1.jpg')
        ->and($groceries->splits)->toHaveCount(2);

    $split = $groceries->splits->firstWhere('memo', 'weekly');
    expect($split->value()->toDecimal(2))->toBe('42.17')
        ->and($split->quantity()->equals($split->value()))->toBeTrue();

    expect(Transaction::where('description', 'Cash sale')->first()->attachment())->toBeNull();
});

it('combines splits stored with different denominators exactly', function () {
    // Splits can legally use different denominators (e.g. 100 vs 1000). Verify the calculator copes.
    $path = tempCopy(fixturePath());
    $pdo = new PDO('sqlite:'.$path);
    $guid = $pdo->query("select guid from accounts where name='Checking'")->fetchColumn();
    $tx = $pdo->query("select guid from transactions limit 1")->fetchColumn();
    $pdo->exec("insert into splits (guid, tx_guid, account_guid, memo, action, reconcile_state, value_num, value_denom, quantity_num, quantity_denom) values ('ffffffffffffffffffffffffffffffff','$tx','$guid','','','n',1,1000,1,1000)");
    $pdo = null;
    useBook($path);

    $before = amt(golden()['accounts'][array_search('Assets:Current Assets:Checking', array_column(golden()['accounts'], 'fullname'))]['balance_raw']);
    $after = app(BalanceCalculator::class)->byAccount()[$guid]['balance'];
    expect($after->equals($before->add(amt('0.001'))))->toBeTrue();
});
