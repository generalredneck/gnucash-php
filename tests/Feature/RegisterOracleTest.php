<?php

use App\Gnucash\Services\AccountTree;
use App\Gnucash\Services\RegisterService;
use App\Gnucash\Support\Amount;

beforeEach(fn () => useBook(fixturePath()));

function registerFor(string $fullname)
{
    $nodes = app(AccountTree::class)->load();
    $guid = collect($nodes)->first(fn ($n) => $n->fullname === $fullname)->guid;

    return app(RegisterService::class)->forAccount($guid, $nodes);
}

it('reproduces every piecash register: order, amounts, reconcile state and running balance', function () {
    foreach (golden()['registers'] as $fullname => $expectedRows) {
        $register = registerFor($fullname);
        expect(count($register->rows))->toBe(count($expectedRows), $fullname);

        foreach ($register->rows as $i => $row) {
            $e = $expectedRows[$i];
            $where = "{$fullname} row {$i} ({$e['description']})";
            expect($row->date)->toBe($e['date'], $where);
            expect($row->description)->toBe($e['description'], $where);
            expect($row->num)->toBe($e['num'], $where);
            expect($row->memo)->toBe($e['memo'], $where);
            expect($row->reconcile)->toBe($e['reconcile'], $where);
            expect($row->txSplitCount)->toBe($e['split_count'], $where);
            expect($row->quantity->equals(amt($e['value'])))->toBeTrue("{$where}: amount {$row->quantity} vs {$e['value']}");
            expect($row->running->equals(amt($e['running'])))->toBeTrue("{$where}: running {$row->running} vs {$e['running']}");
        }
    }
});

it('ends every register on the account balance', function () {
    foreach (golden()['accounts'] as $g) {
        $register = registerFor($g['fullname']);
        expect($register->balance->equals(amt($g['balance_raw'])))->toBeTrue($g['fullname']);
        expect($register->rows === [] || $register->rows[array_key_last($register->rows)]->running->equals($register->balance))->toBeTrue($g['fullname']);
    }
});

it('labels the transfer account, or marks a split transaction', function () {
    $checking = registerFor('Assets:Current Assets:Checking');
    $byDesc = collect($checking->rows)->keyBy('description');

    expect($byDesc['Deposit cash']->category)->toBe('Assets:Current Assets:Cash')
        ->and($byDesc['Deposit cash']->isSplit)->toBeFalse()
        ->and($byDesc['Costco']->category)->toBe(RegisterService::SPLIT_LABEL)
        ->and($byDesc['Costco']->isSplit)->toBeTrue()
        ->and($byDesc['Costco']->others)->toHaveCount(2)
        ->and(collect($byDesc['Costco']->others)->pluck('account')->sort()->values()->all())
        ->toBe(['Expenses:Food', 'Expenses:Supplies']);

    $others = collect($byDesc['Costco']->others)->keyBy('account');
    expect($others['Expenses:Food']['amount']->toDecimal(2))->toBe('60.00')
        ->and($others['Expenses:Supplies']['amount']->toDecimal(2))->toBe('15.25');
});

it('splits an amount into the debit or credit column', function () {
    $rows = collect(registerFor('Assets:Current Assets:Checking')->rows)->keyBy('description');
    expect($rows['Deposit cash']->debit()->toDecimal(2))->toBe('300.00')->and($rows['Deposit cash']->credit())->toBeNull()
        ->and($rows['Costco']->credit()->toDecimal(2))->toBe('75.25')->and($rows['Costco']->debit())->toBeNull();
});

it('computes the cleared balance from c and y splits only', function () {
    $register = registerFor('Assets:Current Assets:Checking');
    $expected = collect(golden()['registers']['Assets:Current Assets:Checking'])
        ->whereIn('reconcile', ['c', 'y'])
        ->reduce(fn (Amount $c, $r) => $c->add(amt($r['value'])), Amount::zero());
    expect($register->clearedBalance->equals($expected))->toBeTrue()->and($expected->isZero())->toBeFalse();
});

it('returns the stored attachment name for a transaction', function () {
    $food = collect(registerFor('Expenses:Food')->rows)->keyBy('description');
    expect($food['Groceries']->attachment)->toBe('receipt-1.jpg')->and($food['Costco']->attachment)->toBeNull();
});

it('returns null for an unknown account', function () {
    expect(app(RegisterService::class)->forAccount('does-not-exist'))->toBeNull();
});

it('orders the sidebar tree: assets, liabilities, income, expenses, equity', function () {
    $top = collect(app(AccountTree::class)->load())->filter(fn ($n) => $n->depth === 0)->pluck('name')->all();
    expect($top)->toBe(['Assets', 'Liabilities', 'Income', 'Expenses', 'Equity', 'Imbalance-USD']);
});
