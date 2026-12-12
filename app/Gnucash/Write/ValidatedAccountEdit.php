<?php

namespace App\Gnucash\Write;

/** An edit to an existing account that passed validation. Type, parent and currency never change here. */
final class ValidatedAccountEdit
{
    public function __construct(
        public readonly string $guid,
        public readonly string $parentGuid,
        public readonly string $name,
        public readonly string $code,
        public readonly string $description,
        public readonly bool $hidden,
        public readonly bool $placeholder,
    ) {}
}
