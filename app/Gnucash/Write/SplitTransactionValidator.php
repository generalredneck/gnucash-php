<?php

namespace App\Gnucash\Write;

use App\Gnucash\Services\AccountNode;
use App\Gnucash\Support\AccountType;
use App\Gnucash\Support\Amount;
use App\Gnucash\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Validates a transaction with any number of splits (two or more).
 *
 * Input: date, num, payee, and lines[] each with account (full name), memo, debit, credit and,
 * when editing, guid (the existing split the line stands for). Lines that are completely blank are
 * dropped. Every problem is reported at once, keyed so the UI can mark the exact field:
 * "date", "num", "payee", "lines" (whole-transaction problems) and "lines.<n>.account|debit|credit|memo|guid".
 * Messages for a specific line are prefixed "Line n:" (n counts from 1 as the person sees it).
 *
 * Rules: real (non-placeholder) accounts, all held in the same currency and with the same decimal
 * precision; each line in exactly one of Debit/Credit; and debits must equal credits to the cent.
 */
class SplitTransactionValidator
{
    public const MAX_LINES = 100;

    /**
     * @param  array<string, AccountNode>  $nodes  visible accounts keyed by guid
     * @param  ?string  $mustIncludeAccount  guid of an account that at least one line must use (the register a new transaction is entered from)
     */
    public function validate(array $input, array $nodes, ?string $mustIncludeAccount = null): ValidatedSplitTransaction
    {
        $errors = [];
        [$date, $num, $description] = HeaderInput::read($input, $errors);

        $raw = $input['lines'] ?? null;
        if (! is_array($raw)) {
            throw new WriteRejected($errors + ['lines' => 'Add at least two lines.']);
        }
        if (count($raw) > self::MAX_LINES) {
            throw new WriteRejected($errors + ['lines' => 'A transaction can have at most '.self::MAX_LINES.' lines.']);
        }

        $byName = [];
        foreach ($nodes as $n) {
            $byName[$n->fullname] ??= $n;
        }

        // First pass: everything that can be judged line by line.
        $kept = [];
        $seenGuids = [];
        foreach (array_values($raw) as $i => $line) {
            $label = 'Line '.($i + 1).': ';
            $line = is_array($line) ? $line : [];
            $account = trim(HeaderInput::text($line['account'] ?? ''));
            $memo = HeaderInput::clean(HeaderInput::text($line['memo'] ?? ''));
            $debit = trim(HeaderInput::text($line['debit'] ?? ''));
            $credit = trim(HeaderInput::text($line['credit'] ?? ''));
            $guid = ($g = HeaderInput::text($line['guid'] ?? '')) !== '' ? $g : null;

            if ($account === '' && $memo === '' && $debit === '' && $credit === '') {
                continue;   // a blank line: ignored (for an existing split, that means "remove it")
            }
            if ($guid !== null) {
                if (preg_match('/^[0-9a-f]{32}$/', $guid) !== 1 || isset($seenGuids[$guid])) {
                    $errors["lines.$i.guid"] = $label.'This line does not match a split of the transaction. Reload and try again.';
                }
                $seenGuids[$guid] = true;
            }
            if (mb_strlen($memo) > HeaderInput::MAX_TEXT) {
                $errors["lines.$i.memo"] = $label.'Memo is too long.';
            }

            $node = null;
            if ($account === '') {
                $errors["lines.$i.account"] = $label.'Choose an account.';
            } elseif (($node = $byName[$account] ?? null) === null) {
                $errors["lines.$i.account"] = $label.'No account with that exact name.';
            } elseif ($node->placeholder || $node->type === AccountType::Root) {
                $errors["lines.$i.account"] = $label.'That account is a placeholder; pick one of its sub-accounts.';
                $node = null;
            }

            // Amounts are read at the line's own account precision; a missing/unknown account falls back to cents
            // only so the amount can still be checked and reported in the same pass.
            [$numerator, $field, $message] = AmountInput::parse($debit, $credit, $node?->scale ?? 2);
            if ($message !== null) {
                $errors["lines.$i.$field"] = $label.$message;
            }

            $kept[] = ['i' => $i, 'guid' => $guid, 'node' => $node, 'memo' => $memo, 'num' => $numerator];
        }

        if (count($kept) < 2) {
            $errors['lines'] = 'A transaction needs at least two lines.';
        }

        // Whole-transaction rules, only once the lines themselves are readable.
        $nodesOk = array_filter($kept, fn ($k) => $k['node'] !== null);
        $currencyGuid = null;
        $denom = 100;
        if ($nodesOk !== []) {
            $currencyGuid = $this->commonCurrency($kept, $errors);
            $scales = array_unique(array_map(fn ($k) => $k['node']->scale, $nodesOk));
            if (count($scales) > 1) {
                $errors['lines'] ??= 'These accounts use different decimal precision, which this editor cannot combine. Use GnuCash.';
            } else {
                $denom = 10 ** $scales[array_key_first($scales)];
            }
        }
        if ($mustIncludeAccount !== null && $nodesOk !== []
            && ! array_filter($nodesOk, fn ($k) => $k['node']->guid === $mustIncludeAccount)) {
            $errors['lines'] ??= 'Include a line for '.($this->nameOf($nodes, $mustIncludeAccount)).', the account you are entering this in.';
        }

        if ($errors === [] && ! $this->balances($kept, $denom, $total)) {
            $errors['lines'] = $total;
        }

        if ($errors !== []) {
            throw new WriteRejected($errors);
        }

        return new ValidatedSplitTransaction(
            $date, $num, $description, $currencyGuid, $denom,
            array_map(fn ($k) => ['guid' => $k['guid'], 'account' => $k['node']->guid, 'memo' => $k['memo'], 'num' => $k['num']], $kept),
        );
    }

    /** Every account must be a currency, and all the same one. Returns that commodity guid (null if undecidable). */
    private function commonCurrency(array $kept, array &$errors): ?string
    {
        $guids = array_values(array_unique(array_map(fn ($k) => $k['node']->guid, array_filter($kept, fn ($k) => $k['node'] !== null))));
        $rows = DB::connection('gnucash')->table('accounts as a')
            ->join('commodities as c', 'c.guid', '=', 'a.commodity_guid')
            ->whereIn('a.guid', $guids)->get(['a.guid as account', 'c.guid as commodity', 'c.namespace'])->keyBy('account');

        $first = null;
        foreach ($kept as $k) {
            if ($k['node'] === null) {
                continue;
            }
            $label = 'Line '.($k['i'] + 1).': ';
            $row = $rows[$k['node']->guid] ?? null;
            if ($row === null || $row->namespace !== 'CURRENCY') {
                $errors["lines.{$k['i']}.account"] ??= $label.'Only accounts held in a currency are supported (no stocks or funds yet).';

                continue;
            }
            $first ??= $row->commodity;
            if ($row->commodity !== $first) {
                $errors["lines.{$k['i']}.account"] ??= $label.'All accounts must use the same currency (multi-currency is not supported yet).';
            }
        }

        return $first;
    }

    /** True when debits equal credits; otherwise sets $message describing the exact difference. */
    private function balances(array $kept, int $denom, ?string &$message): bool
    {
        $debits = $credits = Amount::zero();
        foreach ($kept as $k) {
            $a = new Amount($k['num'], $denom);
            if ($a->isNegative()) {
                $credits = $credits->add($a->negate());
            } else {
                $debits = $debits->add($a);
            }
        }
        if ($debits->equals($credits)) {
            return true;
        }
        $message = sprintf('Debits %s and credits %s differ by %s. They must be equal.',
            Money::format($debits), Money::format($credits), Money::format($debits->sub($credits)->abs()));

        return false;
    }

    private function nameOf(array $nodes, string $guid): string
    {
        return isset($nodes[$guid]) ? $nodes[$guid]->fullname : 'that account';
    }
}
