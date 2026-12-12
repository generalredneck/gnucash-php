<?php

namespace App\Gnucash\Services;

use App\Gnucash\Support\AccountType;
use App\Gnucash\Support\Amount;

/** One account in the tree, with balances. Raw balances are debit-positive. */
class AccountNode
{
    /** @var list<AccountNode> */
    public array $children = [];

    public Amount $balance;       // this account only (raw, debit-positive)

    public Amount $totalBalance;  // this account + all descendants (raw)

    public int $splitCount = 0;

    public function __construct(
        public readonly string $guid,
        public readonly string $name,
        public readonly string $fullname,
        public readonly AccountType $type,
        public readonly bool $placeholder,
        public readonly bool $hidden,
        public readonly ?string $parentGuid,
        public readonly int $depth,
        public readonly int $scale = 2,
    ) {
        $this->balance = Amount::zero();
        $this->totalBalance = Amount::zero();
    }

    /** Balance with GnuCash's "natural" sign (liability/income/equity shown positive when credit). */
    public function natural(Amount $raw): Amount
    {
        return $this->type->isCreditNatured() ? $raw->negate() : $raw;
    }
}
