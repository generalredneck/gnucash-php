<?php

namespace App\Gnucash\Reports;

use App\Gnucash\Support\Amount;

final class IncomeStatement
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly ReportSection $income,
        public readonly ReportSection $expense,
        public readonly Amount $net,      // income - expenses
    ) {}
}
