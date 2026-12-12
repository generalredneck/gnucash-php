<?php

use App\Gnucash\Services\AccountTree;
use App\Gnucash\Support\Money;

it('formats with thousands separators and exact decimals', function () {
    expect(Money::format(amt('1234567.5')))->toBe('1,234,567.50');
    expect(Money::format(amt('-1234.56')))->toBe('-1,234.56');
    expect(Money::format(amt('0')))->toBe('0.00');
    expect(Money::format(amt('999.99')))->toBe('999.99');
    expect(Money::format(amt('1000')))->toBe('1,000.00');
    expect(Money::format(amt('-0.004')))->toBe('0.00');
});

it('honours the account scale', function () {
    expect(Money::format(amt('12'), 0))->toBe('12');
    expect(Money::format(amt('1234.5678'), 4))->toBe('1,234.5678');
});

it('derives decimal places from commodity_scu', function (int $scu, int $scale) {
    expect(AccountTree::scaleFor($scu))->toBe($scale);
})->with([[100, 2], [1, 0], [1000, 3], [10000, 4], [0, 2], [60, 2]]);
