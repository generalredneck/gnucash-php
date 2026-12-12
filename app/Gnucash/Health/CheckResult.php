<?php

namespace App\Gnucash\Health;

final class CheckResult
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    public const INFO = 'info';

    /** @param list<Finding> $findings capped for display; $total is the real count */
    public function __construct(
        public readonly string $code,
        public readonly string $title,
        public readonly string $severity,
        public readonly string $why,
        public readonly array $findings,
        public readonly int $total,
    ) {}

    public function hasFindings(): bool
    {
        return $this->total > 0;
    }
}
