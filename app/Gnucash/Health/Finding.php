<?php

namespace App\Gnucash\Health;

/** One concrete problem, with enough context to find it and a register to fix it in. */
final class Finding
{
    /** @param array<string,string> $query extra query-string for the register link (e.g. a search) */
    public function __construct(
        public readonly string $title,
        public readonly string $detail = '',
        public readonly ?string $date = null,
        public readonly ?string $accountGuid = null,
        public readonly array $query = [],
    ) {}
}
