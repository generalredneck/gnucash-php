<?php

namespace App\Gnucash\Write;

use App\Gnucash\Support\AccountType;

/** A new account that passed validation. parentGuid is always a real account row (the root, for top level). */
final class ValidatedAccount
{
    public function __construct(
        public readonly string $name,
        public readonly AccountType $type,
        public readonly string $parentGuid,
        public readonly string $commodityGuid,
        public readonly int $scu,
        public readonly string $code,
        public readonly string $description,
        public readonly bool $hidden,
        public readonly bool $placeholder,
    ) {}
}
