<?php

namespace App\Gnucash\Write;

use RuntimeException;

/** The request is invalid. $errors maps a form field (or "_" for general) to a message. */
class WriteRejected extends RuntimeException
{
    /** @param array<string,string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }

    public static function because(string $message, string $field = '_'): self
    {
        return new self([$field => $message]);
    }
}
