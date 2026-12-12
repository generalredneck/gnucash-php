<?php

namespace App\Gnucash\Write;

use App\Gnucash\Support\Amount;
use InvalidArgumentException;
use OverflowException;

/** Parses a debit/credit pair typed by a person into a signed integer numerator. One rule set for every editor. */
final class AmountInput
{
    /** Amounts above this are almost certainly typos (and would risk 64-bit overflow in sums). */
    public const MAX_MAJOR_UNITS = '999999999999';

    /**
     * @param  int  $scale  decimal places the account allows (2 => denominator 100)
     * @return array{0: ?int, 1: ?string, 2: ?string} [signed numerator over 10^scale, field with the error, message]
     *                                                debit => positive, credit => negative (raw, debit-positive)
     */
    public static function parse(string $debit, string $credit, int $scale): array
    {
        $debit = trim($debit);
        $credit = trim($credit);
        if ($debit !== '' && $credit !== '') {
            return [null, 'debit', 'Enter an amount in one column only.'];
        }
        if ($debit === '' && $credit === '') {
            return [null, 'debit', 'Enter an amount.'];
        }
        $field = $debit !== '' ? 'debit' : 'credit';
        $raw = str_replace(',', '', $debit !== '' ? $debit : $credit);
        $denom = 10 ** $scale;
        try {
            $amount = Amount::fromDecimal($raw);
        } catch (InvalidArgumentException|OverflowException) {
            return [null, $field, 'Enter a plain number such as 12.34.'];
        }
        if ($amount->isZero()) {
            return [null, $field, 'Amount cannot be zero.'];
        }
        if ($amount->isNegative()) {
            return [null, $field, 'Enter a positive amount; use the other column for the opposite direction.'];
        }
        if (bccomp($amount->toDecimal(6), self::MAX_MAJOR_UNITS, 6) > 0) {
            return [null, $field, 'Amount is too large.'];
        }
        if ($denom % $amount->denom !== 0) {
            return [null, $field, "This account allows at most {$scale} decimal places."];
        }
        $num = intdiv($denom, $amount->denom) * $amount->num;

        return [$field === 'credit' ? -$num : $num, null, null];
    }
}
