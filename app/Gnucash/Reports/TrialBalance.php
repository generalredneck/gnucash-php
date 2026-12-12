<?php

namespace App\Gnucash\Reports;

use App\Gnucash\Support\Amount;

final class TrialBalance
{
    /** @param list<array{line: ReportLine, debit: ?Amount, credit: ?Amount}> $rows */
    public function __construct(
        public readonly string $asOf,
        public readonly array $rows,
        public readonly Amount $debits,
        public readonly Amount $credits,
    ) {}

    public function balanced(): bool
    {
        return $this->debits->equals($this->credits);
    }
}
