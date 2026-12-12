<?php

namespace App\Gnucash\Reports;

use App\Gnucash\Support\Amount;

final class BalanceSheet
{
    public function __construct(
        public readonly string $asOf,
        public readonly ReportSection $assets,
        public readonly ReportSection $liabilities,
        public readonly ReportSection $equity,
        public readonly ?ReportSection $other,
        public readonly Amount $netIncome,           // income - expenses to date, not yet closed into equity
        public readonly Amount $totalAssets,
        public readonly Amount $totalLiabilitiesAndEquity,
        public readonly Amount $difference,          // assets - (liabilities + equity + net income); 0 when sound
    ) {}
}
