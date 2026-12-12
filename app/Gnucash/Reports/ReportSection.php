<?php

namespace App\Gnucash\Reports;

use App\Gnucash\Support\Amount;

final class ReportSection
{
    /** @param list<ReportLine> $lines depth-first */
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly array $lines,
        public readonly Amount $total,   // natural sign
    ) {}
}
