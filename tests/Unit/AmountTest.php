<?php

use App\Gnucash\Support\Amount;

it('parses decimals exactly and normalises', function () {
    $a = Amount::fromDecimal('1224.75');
    expect($a->num)->toBe(4899)->and($a->denom)->toBe(4);
    expect(Amount::fromDecimal('-0.50')->num)->toBe(-1);
    expect(Amount::fromDecimal('1000')->denom)->toBe(1);
});

it('rejects malformed input', function (string $bad) {
    Amount::fromDecimal($bad);
})->with(['', 'abc', '1.2.3', '1,000.00', '--1'])->throws(InvalidArgumentException::class);

it('has no floating point drift', function () {
    expect(amt('0.1')->add(amt('0.2'))->equals(amt('0.3')))->toBeTrue();
    $sum = Amount::zero();
    for ($i = 0; $i < 1000; $i++) {
        $sum = $sum->add(amt('0.01'));
    }
    expect($sum->toDecimal(2))->toBe('10.00');
});

it('adds and subtracts across different denominators', function () {
    $a = new Amount(1, 3);
    $b = new Amount(1, 6);
    expect($a->add($b)->equals(new Amount(1, 2)))->toBeTrue();
    expect($a->sub($b)->equals(new Amount(1, 6)))->toBeTrue();
    expect(amt('12.34')->sub(amt('12.34'))->isZero())->toBeTrue();
});

it('compares without overflowing', function () {
    $big = new Amount(PHP_INT_MAX, 3);
    $bigger = new Amount(PHP_INT_MAX, 2);
    expect($big->compare($bigger))->toBe(-1)->and($bigger->compare($big))->toBe(1);
    expect(amt('2.50')->compare(amt('2.5')))->toBe(0);
});

it('normalises negative denominators and rejects zero', function () {
    $a = new Amount(5, -10);
    expect($a->num)->toBe(-1)->and($a->denom)->toBe(2);
    new Amount(1, 0);
})->throws(InvalidArgumentException::class);

it('formats exact decimals', function () {
    expect(amt('1224.75')->toDecimal())->toBe('1224.75');
    expect(amt('1000')->toDecimal(null, 2))->toBe('1000.00');
    expect(amt('-42.17')->toDecimal(2))->toBe('-42.17');
    expect((string) amt('5'))->toBe('5.00');
    expect(amt('0.125')->toDecimal())->toBe('0.125');
});

it('rounds half away from zero when a scale is forced', function () {
    expect((new Amount(1, 3))->toDecimal(2))->toBe('0.33');
    expect((new Amount(2, 3))->toDecimal(2))->toBe('0.67');
    expect((new Amount(-2, 3))->toDecimal(2))->toBe('-0.67');
    expect(amt('0.005')->toDecimal(2))->toBe('0.01');
    expect(amt('-0.005')->toDecimal(2))->toBe('-0.01');
});

it('never prints negative zero', function () {
    expect((new Amount(-1, 1000))->toDecimal(2))->toBe('0.00');
});

it('refuses to guess a decimal for a repeating fraction', function () {
    (new Amount(1, 3))->toDecimal();
})->throws(OverflowException::class);

it('throws instead of silently overflowing to float', function () {
    (new Amount(PHP_INT_MAX))->add(new Amount(1));
})->throws(OverflowException::class);

it('negates and takes abs', function () {
    expect(amt('3.20')->negate()->toDecimal(2))->toBe('-3.20');
    expect(amt('-3.20')->abs()->toDecimal(2))->toBe('3.20');
    expect(amt('-1')->isNegative())->toBeTrue();
});
