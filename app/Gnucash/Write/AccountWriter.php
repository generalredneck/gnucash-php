<?php

namespace App\Gnucash\Write;

use App\Gnucash\Services\AccountTree;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Creates and edits accounts, through the same WriteGate (lock, backup, one DB transaction) as every other write.
 *
 * Row layout mirrors what GnuCash writes (checked against a GnuCash 5 book): text columns are '' rather than NULL,
 * commodity_scu is the currency's fraction (100 for USD), non_std_scu 0, and the placeholder/hidden flags live in
 * BOTH the column and a string slot "true" on the account (the slot is removed when the flag is cleared).
 *
 * Deliberately not here: moving an account, changing its type or currency, and deleting it. Each changes balances
 * in every report, or has to decide what happens to its transactions, so those stay in GnuCash.
 */
class AccountWriter
{
    public function __construct(
        private WriteGate $gate,
        private AccountTree $tree,
        private AccountValidator $validator,
    ) {}

    public function unavailableReason(): ?string
    {
        return $this->gate->unavailableReason();
    }

    /** @param array<string,mixed> $input see AccountValidator::validateNew @return string the new account's guid */
    public function create(array $input): string
    {
        $v = $this->validator->validateNew($input, $this->tree->load());

        return $this->gate->run(function (Connection $db) use ($v) {
            if (! $db->table('accounts')->where('guid', $v->parentGuid)->exists()) {
                throw new ConflictDetected('The parent account was deleted elsewhere. Reload and try again.');
            }
            // Re-checked under the lock: the form may have been open while something else added the same name.
            $this->assertSiblingFree($db, $v->parentGuid, $v->name, null);

            $guid = bin2hex(random_bytes(16));
            $db->table('accounts')->insert([
                'guid' => $guid,
                'name' => $v->name,
                'account_type' => $v->type->value,
                'commodity_guid' => $v->commodityGuid,
                'commodity_scu' => $v->scu,
                'non_std_scu' => 0,
                'parent_guid' => $v->parentGuid,
                'code' => $v->code,
                'description' => $v->description,
                'hidden' => $v->hidden ? 1 : 0,
                'placeholder' => $v->placeholder ? 1 : 0,
            ]);
            $this->syncFlagSlots($db, $guid, $v->hidden, $v->placeholder);

            return $guid;
        });
    }

    /**
     * @param  array<string,mixed>  $input see AccountValidator::validateEdit
     * @param  string  $token from fingerprint(), as it was when the form opened
     */
    public function update(string $guid, string $token, array $input): void
    {
        $v = $this->validator->validateEdit($guid, $input, $this->tree->load());

        $this->gate->run(function (Connection $db) use ($guid, $token, $v) {
            if (! $db->table('accounts')->where('guid', $guid)->exists()) {
                throw new ConflictDetected('That account was deleted elsewhere.');
            }
            if (! hash_equals($this->fingerprint($guid, $db), $token)) {
                throw new ConflictDetected('This account was changed somewhere else since you opened it. Reload and try again.');
            }
            $this->assertSiblingFree($db, $v->parentGuid, $v->name, $guid);
            if ($v->placeholder && $db->table('splits')->where('account_guid', $guid)->exists()) {
                throw WriteRejected::because('This account now has transactions, so it cannot be a placeholder.', 'placeholder');
            }

            $db->table('accounts')->where('guid', $guid)->update([
                'name' => $v->name,
                'code' => $v->code,
                'description' => $v->description,
                'hidden' => $v->hidden ? 1 : 0,
                'placeholder' => $v->placeholder ? 1 : 0,
            ]);
            $this->syncFlagSlots($db, $guid, $v->hidden, $v->placeholder);
        });
    }

    /** Opaque fingerprint of everything an edit could change; the form sends it back on save. '' if no such account. */
    public function fingerprint(string $guid, ?Connection $db = null): string
    {
        $db ??= DB::connection('gnucash');
        $a = $db->table('accounts')->where('guid', $guid)->first();
        if ($a === null) {
            return '';
        }
        $splits = $db->table('splits')->where('account_guid', $guid)->count();

        return sha1(implode("\x1f", array_map('strval', [
            $a->guid, $a->name, $a->account_type, $a->parent_guid, $a->code, $a->description, $a->hidden, $a->placeholder, $splits,
        ])));
    }

    private function assertSiblingFree(Connection $db, string $parentGuid, string $name, ?string $exceptGuid): void
    {
        $lower = mb_strtolower($name);
        $query = $db->table('accounts')->where('parent_guid', $parentGuid);
        if ($exceptGuid !== null) {
            $query->where('guid', '!=', $exceptGuid);
        }
        foreach ($query->pluck('name') as $existing) {
            if (mb_strtolower((string) $existing) === $lower) {
                throw WriteRejected::because("There is already an account named \"{$existing}\" there.", 'name');
            }
        }
    }

    private function syncFlagSlots(Connection $db, string $guid, bool $hidden, bool $placeholder): void
    {
        foreach (['hidden' => $hidden, 'placeholder' => $placeholder] as $name => $on) {
            $on ? Slots::put($db, $guid, $name, 'true') : Slots::remove($db, $guid, $name);
        }
    }
}
