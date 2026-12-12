<?php

namespace App\Gnucash\Write;

/**
 * A fully checked, ready-to-store transaction with two or more splits.
 * Each line is [guid => existing split guid or null, account => account guid, memo, num => signed numerator over $denom].
 * Numerators are debit-positive and sum to exactly zero.
 */
final class ValidatedSplitTransaction
{
    /** @param list<array{guid: ?string, account: string, memo: string, num: int}> $lines */
    public function __construct(
        public readonly string $date,
        public readonly string $num,
        public readonly string $description,
        public readonly string $currencyGuid,
        public readonly int $denom,
        public readonly array $lines,
    ) {}
}
