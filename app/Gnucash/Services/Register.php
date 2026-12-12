<?php

namespace App\Gnucash\Services;

use App\Gnucash\Support\Amount;

/** An account's full register: every row in GnuCash order with running balances. */
class Register
{
    /** @param list<RegisterRow> $rows ascending (oldest first) */
    public function __construct(
        public readonly AccountNode $account,
        public readonly array $rows,
        public readonly Amount $balance,
        public readonly Amount $clearedBalance,
    ) {}
}
