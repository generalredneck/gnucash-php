<?php

namespace App\Gnucash\Write;

use App\Gnucash\Support\Amount;

/** A fully checked, ready-to-store two-split transaction. $ownValue is debit-positive for the viewed account. */
final class ValidatedTransaction
{
    public function __construct(
        public readonly string $date,            // Y-m-d
        public readonly string $num,
        public readonly string $description,
        public readonly string $memo,
        public readonly string $ownAccountGuid,
        public readonly string $otherAccountGuid,
        public readonly string $currencyGuid,
        public readonly int $denom,              // e.g. 100
        public readonly int $ownNum,             // value/quantity numerator for the viewed account's split
    ) {}

    public function ownAmount(): Amount
    {
        return new Amount($this->ownNum, $this->denom);
    }
}
