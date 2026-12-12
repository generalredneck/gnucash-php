<?php

namespace App\Gnucash\Reports;

use App\Gnucash\Support\AccountType;
use App\Gnucash\Support\Amount;

/** One account line in a statement. Amounts are in the account's natural sign. */
final class ReportLine
{
    public function __construct(
        public readonly string $guid,
        public readonly string $name,
        public readonly string $fullname,
        public readonly int $depth,
        public readonly AccountType $type,
        public readonly bool $placeholder,
        public readonly Amount $own,     // this account only
        public readonly Amount $total,   // this account + descendants in the same section
        public readonly int $scale,
    ) {}
}
