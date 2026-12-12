<?php

namespace App\Gnucash\Write;

use App\Gnucash\Models\Book;
use App\Gnucash\Services\AccountNode;
use App\Gnucash\Support\AccountType;
use Illuminate\Support\Facades\DB;

/**
 * Turns raw form input into a ValidatedAccount / ValidatedAccountEdit, or throws WriteRejected listing every problem.
 *
 * New account keys: parent (guid, '' for top level), type, name, code, description, placeholder, hidden.
 * Edit keys:        name, code, description, placeholder, hidden. (Type, parent and currency are fixed:
 * changing those moves money between report sections, which is left to GnuCash.)
 */
class AccountValidator
{
    public const MAX_NAME = 100;

    public const MAX_CODE = 100;

    public const MAX_DESCRIPTION = 500;

    /** @param array<string, AccountNode> $nodes visible accounts keyed by guid */
    public function validateNew(array $input, array $nodes): ValidatedAccount
    {
        $errors = [];
        $rootGuid = $this->rootGuid();

        $parentGuid = trim(HeaderInput::text($input['parent'] ?? ''));
        $parent = null;
        if ($parentGuid !== '') {
            $parent = $nodes[$parentGuid] ?? null;
            if ($parent === null) {
                $errors['parent'] = 'Choose an existing parent account, or leave it at the top level.';
            }
        }

        $raw = strtoupper(trim(HeaderInput::text($input['type'] ?? '')));
        $type = AccountType::tryFrom($raw);
        if ($raw === '') {
            $errors['type'] = 'Choose an account type.';
        } elseif ($type === null || ! in_array($type, AccountType::creatable(), true)) {
            $errors['type'] = 'That account type cannot be created here. Use GnuCash for stock, fund and trading accounts.';
            $type = null;
        } elseif ($parent !== null && ! in_array($parent->type, $type->parentTypes(), true)) {
            $errors['type'] = $type->label().' accounts cannot go under a '.mb_strtolower($parent->type->label()).' account. '
                .'Allowed parents: '.implode(', ', array_map(fn (AccountType $t) => mb_strtolower($t->label()), $type->parentTypes())).'.';
        }

        $name = $this->name(HeaderInput::text($input['name'] ?? ''), $errors);
        if ($name !== '' && ! isset($errors['parent'])) {
            $this->assertNameFree($name, $parent?->guid ?? $rootGuid, null, $nodes, $errors);
        }
        [$code, $description] = $this->text($input, $errors);

        // Currency: a child inherits its parent's; a top-level account takes the book's own currency.
        $commodity = null;
        if (! isset($errors['parent'])) {
            $commodity = $this->currencyFor($parent?->guid ?? $rootGuid);
            if ($commodity === null && $parent !== null && ! DB::connection('gnucash')->table('accounts')->where('guid', $parent->guid)->exists()) {
                $errors['parent'] = 'That parent account no longer exists. Reload and try again.';
            } elseif ($commodity === null) {
                $errors['parent'] = $parent === null
                    ? 'The book has no currency to give a new account.'
                    : 'Only accounts held in a currency are supported (no stocks or funds yet).';
            }
        }

        if ($errors !== []) {
            throw new WriteRejected($errors);
        }

        return new ValidatedAccount(
            $name, $type, $parent?->guid ?? $rootGuid, $commodity->guid, (int) $commodity->fraction,
            $code, $description, self::flag($input['hidden'] ?? false), self::flag($input['placeholder'] ?? false),
        );
    }

    /** @param array<string, AccountNode> $nodes */
    public function validateEdit(string $guid, array $input, array $nodes): ValidatedAccountEdit
    {
        $node = $nodes[$guid] ?? null;
        if ($node === null) {
            throw WriteRejected::because('That account no longer exists.');
        }

        $errors = [];
        $name = $this->name(HeaderInput::text($input['name'] ?? ''), $errors);
        if ($name !== '') {
            $this->assertNameFree($name, $node->parentGuid ?? $this->rootGuid(), $guid, $nodes, $errors);
        }
        [$code, $description] = $this->text($input, $errors);

        $placeholder = self::flag($input['placeholder'] ?? false);
        if ($placeholder && ! $node->placeholder && $node->splitCount > 0) {
            $errors['placeholder'] = "This account holds {$node->splitCount} transaction".($node->splitCount === 1 ? '' : 's')
                .'. A placeholder cannot hold transactions, so move them to a sub-account in GnuCash first.';
        }

        if ($errors !== []) {
            throw new WriteRejected($errors);
        }

        return new ValidatedAccountEdit($guid, $node->parentGuid ?? $this->rootGuid(), $name, $code, $description,
            self::flag($input['hidden'] ?? false), $placeholder);
    }

    /** "true", "1", "on", 1 and true are checked; anything else (including arrays) is not. */
    public static function flag(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }

    /** @param array<string,string> $errors */
    private function name(string $raw, array &$errors): string
    {
        $name = HeaderInput::clean($raw);
        if ($name === '') {
            $errors['name'] = 'Enter a name for the account.';
        } elseif (str_contains($name, ':')) {
            $errors['name'] = "An account name cannot contain a colon (:); it is what separates a parent from its child.";
        } elseif (mb_strlen($name) > self::MAX_NAME) {
            $errors['name'] = 'The name is too long (at most '.self::MAX_NAME.' characters).';
        } else {
            return $name;
        }

        return '';
    }

    /**
     * No two siblings may share a name, ignoring case: transactions pick their category by full name, so a
     * duplicate would make "Expenses:Auto" mean two different accounts.
     *
     * @param  string  $parentGuid the real parent row (the root account's guid, for a top-level account)
     * @param  array<string, AccountNode>  $nodes
     * @param  array<string,string>  $errors
     */
    private function assertNameFree(string $name, string $parentGuid, ?string $exceptGuid, array $nodes, array &$errors): void
    {
        $lower = mb_strtolower($name);
        foreach ($nodes as $n) {
            if ($n->parentGuid === $parentGuid && $n->guid !== $exceptGuid && mb_strtolower($n->name) === $lower) {
                // a top-level account's parent is the root account, which is not one of $nodes
                $errors['name'] = isset($nodes[$parentGuid])
                    ? "\"{$nodes[$parentGuid]->fullname}\" already has an account named \"{$n->name}\"."
                    : "There is already a top-level account named \"{$n->name}\".";

                return;
            }
        }
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array<string,string>  $errors
     * @return array{0:string,1:string} code, description
     */
    private function text(array $input, array &$errors): array
    {
        $code = HeaderInput::clean(HeaderInput::text($input['code'] ?? ''));
        $description = HeaderInput::clean(HeaderInput::text($input['description'] ?? ''));
        if (mb_strlen($code) > self::MAX_CODE) {
            $errors['code'] = 'The code is too long (at most '.self::MAX_CODE.' characters).';
        }
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            $errors['description'] = 'The description is too long (at most '.self::MAX_DESCRIPTION.' characters).';
        }

        return [$code, $description];
    }

    private function rootGuid(): string
    {
        return (string) (Book::query()->first()?->root_account_guid ?? throw new WriteRejected(['_' => 'The book has no root account.']));
    }

    /** The currency commodity an account is held in, or null if it is not a plain currency. */
    private function currencyFor(string $accountGuid): ?object
    {
        $row = DB::connection('gnucash')->table('accounts as a')
            ->join('commodities as c', 'c.guid', '=', 'a.commodity_guid')
            ->where('a.guid', $accountGuid)->where('c.namespace', 'CURRENCY')
            ->first(['c.guid', 'c.fraction']);

        return $row !== null && (int) $row->fraction > 0 ? $row : null;
    }
}
