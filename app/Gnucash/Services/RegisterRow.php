<?php

namespace App\Gnucash\Services;

use App\Gnucash\Support\Amount;

/** One split of the viewed account, shown as a register line. Amounts are raw (debit-positive). */
class RegisterRow
{
    /**
     * @param  list<array{account: string, memo: string, amount: Amount}>  $others  the transaction's other splits
     */
    public function __construct(
        public readonly string $splitGuid,
        public readonly string $txGuid,
        public readonly string $date,
        public readonly string $num,
        public readonly string $description,
        public readonly string $memo,
        public readonly string $category,
        public readonly bool $isSplit,
        public readonly array $others,
        public readonly Amount $quantity,
        public readonly string $reconcile,
        public readonly ?string $attachment,
        public readonly int $txSplitCount,
        public Amount $running,
    ) {}

    public function debit(): ?Amount
    {
        return $this->quantity->isNegative() ? null : ($this->quantity->isZero() ? null : $this->quantity);
    }

    public function credit(): ?Amount
    {
        return $this->quantity->isNegative() ? $this->quantity->negate() : null;
    }
}
