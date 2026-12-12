<?php

namespace App\Gnucash\Write;

use App\Gnucash\Services\AccountNode;
use App\Gnucash\Support\AccountType;
use App\Gnucash\Support\Amount;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use OverflowException;
use InvalidArgumentException;

/**
 * Turns raw form input into a ValidatedTransaction, or throws WriteRejected listing every problem.
 *
 * Input keys: date (Y-m-d), num, payee, category (full account name), memo, debit, credit.
 * Exactly one of debit/credit must hold the amount. Only same-currency, two-split
 * transactions between real (non-placeholder) accounts are supported.
 */
class TransactionValidator
{
    private const MAX_TEXT = 1000;

    private const MAX_NUM = 100;

    /** Amounts above this are almost certainly typos (and would risk 64-bit overflow in sums). */
    private const MAX_MAJOR_UNITS = '999999999999';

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

        // Date
        $date = trim((string) ($input['date'] ?? ''));
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            $errors['date'] = 'Enter a valid date.';
        } elseif ((int) $d->format('Y') < 1971 || (int) $d->format('Y') > 2100) {
            $errors['date'] = 'Date must be between 1971 and 2100.';
        }

        // Text fields
        $num = $this->clean((string) ($input['num'] ?? ''));
        $description = $this->clean((string) ($input['payee'] ?? ''));
        $memo = $this->clean((string) ($input['memo'] ?? ''));
        if (mb_strlen($num) > self::MAX_NUM) {
            $errors['num'] = 'Number is too long.';
        }
        if (mb_strlen($description) > self::MAX_TEXT) {
            $errors['payee'] = 'Payee is too long.';
        }
        if (mb_strlen($memo) > self::MAX_TEXT) {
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
        $debit = trim((string) ($input['debit'] ?? ''));
        $credit = trim((string) ($input['credit'] ?? ''));
        $ownNum = null;
        $denom = 10 ** $own->scale;
        if ($debit !== '' && $credit !== '') {
            $errors['debit'] = 'Enter an amount in one column only.';
        } elseif ($debit === '' && $credit === '') {
            $errors['debit'] = 'Enter an amount.';
        } else {
            $raw = str_replace(',', '', $debit !== '' ? $debit : $credit);
            $field = $debit !== '' ? 'debit' : 'credit';
            try {
                $amount = Amount::fromDecimal($raw);
                if ($amount->isZero()) {
                    $errors[$field] = 'Amount cannot be zero.';
                } elseif ($amount->isNegative()) {
                    $errors[$field] = 'Enter a positive amount; use the other column for the opposite direction.';
                } elseif (bccomp($amount->toDecimal(6), self::MAX_MAJOR_UNITS, 6) > 0) {
                    $errors[$field] = 'Amount is too large.';
                } elseif ($denom % $amount->denom !== 0) {
                    $errors[$field] = "This account allows at most {$own->scale} decimal places.";
                } else {
                    $ownNum = intdiv($denom, $amount->denom) * $amount->num;
                    if ($credit !== '') {
                        $ownNum = -$ownNum;
                    }
                }
            } catch (InvalidArgumentException|OverflowException) {
                $errors[$field] = 'Enter a plain number such as 12.34.';
            }
        }

        if ($errors !== []) {
            throw new WriteRejected($errors);
        }

        return new ValidatedTransaction($date, $num, $description, $memo, $own->guid, $other->guid, $currencyGuid, $denom, $ownNum);
    }

    /** Trim, drop control characters (keeping nothing that could break a single-line field). */
    private function clean(string $s): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s));
    }
}
