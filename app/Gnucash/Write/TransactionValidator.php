<?php

namespace App\Gnucash\Write;

use App\Gnucash\Services\AccountNode;
use App\Gnucash\Support\AccountType;
use Illuminate\Support\Facades\DB;

/**
 * Turns raw form input into a ValidatedTransaction, or throws WriteRejected listing every problem.
 *
 * Input keys: date (Y-m-d), num, payee, category (full account name), memo, debit, credit.
 * Exactly one of debit/credit must hold the amount. Only same-currency, two-split
 * transactions between real (non-placeholder) accounts are supported.
 */
class TransactionValidator
{
    /** @param array<string, AccountNode> $nodes visible accounts keyed by guid */
    public function validate(string $ownAccountGuid, array $input, array $nodes): ValidatedTransaction
    {
        $errors = [];
        $own = $nodes[$ownAccountGuid] ?? null;
        if ($own === null) {
            throw WriteRejected::because('Unknown account.');
        }
        if ($own->placeholder || $own->type === AccountType::Root) {
            throw WriteRejected::because('This account is a placeholder and cannot hold transactions.');
        }

        [$date, $num, $description] = HeaderInput::read($input, $errors);
        $memo = HeaderInput::clean((string) ($input['memo'] ?? ''));
        if (mb_strlen($memo) > HeaderInput::MAX_TEXT) {
            $errors['memo'] = 'Memo is too long.';
        }

        // Category
        $categoryName = trim((string) ($input['category'] ?? ''));
        $other = null;
        foreach ($nodes as $n) {
            if ($n->fullname === $categoryName) {
                $other = $n;
                break;
            }
        }
        if ($categoryName === '') {
            $errors['category'] = 'Choose a category (the other account).';
        } elseif ($other === null) {
            $errors['category'] = 'No account with that exact name.';
        } elseif ($other->placeholder || $other->type === AccountType::Root) {
            $errors['category'] = 'That account is a placeholder; pick one of its sub-accounts.';
        } elseif ($other->guid === $own->guid) {
            $errors['category'] = 'Category must be a different account.';
        }

        // Currency: both accounts must share one currency commodity.
        $currencyGuid = null;
        if (! isset($errors['category']) && $other !== null) {
            $commodities = DB::connection('gnucash')->table('accounts as a')
                ->join('commodities as c', 'c.guid', '=', 'a.commodity_guid')
                ->whereIn('a.guid', [$own->guid, $other->guid])
                ->get(['a.guid as account', 'c.guid as commodity', 'c.namespace']);
            $byAccount = $commodities->keyBy('account');
            $c1 = $byAccount[$own->guid] ?? null;
            $c2 = $byAccount[$other->guid] ?? null;
            if ($c1 === null || $c2 === null || $c1->namespace !== 'CURRENCY' || $c2->namespace !== 'CURRENCY') {
                $errors['category'] = 'Only accounts held in a currency are supported (no stocks or funds yet).';
            } elseif ($c1->commodity !== $c2->commodity) {
                $errors['category'] = 'Both accounts must use the same currency (multi-currency is not supported yet).';
            } else {
                $currencyGuid = $c1->commodity;
            }
        }

        // Amount
        $denom = 10 ** $own->scale;
        [$ownNum, $amountField, $amountMessage] = AmountInput::parse((string) ($input['debit'] ?? ''), (string) ($input['credit'] ?? ''), $own->scale);
        if ($amountMessage !== null) {
            $errors[$amountField] = $amountMessage;
        }

        if ($errors !== []) {
            throw new WriteRejected($errors);
        }

        return new ValidatedTransaction($date, $num, $description, $memo, $own->guid, $other->guid, $currencyGuid, $denom, $ownNum);
    }
}
