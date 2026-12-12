<?php

namespace App\Gnucash\Import;

/** A first guess at a mapping for a file nobody has described yet: from the header words, else from what the cells look like. */
final class MappingGuesser
{
    private const HEADER_WORDS = [
        'date' => ['date', 'posted', 'posting date', 'transaction date', 'created', 'created (utc)'],
        'description' => ['description', 'payee', 'name', 'merchant', 'details', 'narrative', 'reference'],
        'memo' => ['memo', 'note', 'notes'],
        'num' => ['number', 'num', 'check', 'check number', 'check no', 'id'],
        'deposit' => ['deposit', 'deposits', 'credit', 'credits', 'money in', 'paid in'],
        'withdrawal' => ['withdrawal', 'withdrawals', 'debit', 'debits', 'money out', 'paid out'],
        'amount' => ['amount', 'net', 'value', 'total'],
        'balance' => ['balance', 'running balance', 'running bal.', 'running bal', 'bal.'],
    ];

    /** @param list<array{line:int, cells:list<string>}> $records */
    public static function guess(array $records, ?string $delimiter = null): ImportMapping
    {
        $m = new ImportMapping(delimiter: $delimiter);
        $width = 0;
        foreach (array_slice($records, 0, 50) as $r) {
            $width = max($width, count($r['cells']));
        }
        $m->roles = array_fill(0, $width, 'none');
        if ($records === []) {
            return $m;
        }

        $isDate = fn (string $s) => $s !== '' && DateParser::candidates([$s]) !== [];
        $rowHasDate = fn (array $r) => count(array_filter($r['cells'], $isDate)) > 0;
        // Everything before the first line that holds a date is heading or preamble (bank exports often put a summary
        // above the column headings); the last of those lines is the header, if there is one.
        $m->skipTop = 0;
        foreach (array_slice($records, 0, 30) as $i => $r) {
            if ($rowHasDate($r)) {
                $m->skipTop = $i;
                break;
            }
        }
        $header = $m->skipTop > 0 ? ($records[$m->skipTop - 1]['cells'] ?? []) : [];

        // header words, when there is a header
        if (array_filter($header, fn ($c) => $c !== '') !== []) {
            $used = [];
            foreach ($header as $c => $h) {
                $h = mb_strtolower(trim($h));
                foreach (self::HEADER_WORDS as $role => $words) {
                    if (in_array($h, $words, true) && ! isset($used[$role])) {
                        $m->roles[$c] = $role;
                        $used[$role] = true;
                        break;
                    }
                }
            }
            if (isset($used['deposit']) && isset($used['withdrawal']) && isset($used['amount'])) {
                $m->roles = array_map(fn ($r) => $r === 'amount' ? 'none' : $r, $m->roles);
                $used['amount'] = false;
            }
            if (isset($used['date']) && (isset($used['amount']) || isset($used['deposit']) || isset($used['withdrawal']))) {
                if (! isset($used['description'])) {
                    self::guessDescription($m, $records);
                }
                self::guessDecimal($m, $records);

                return $m;
            }
            $m->roles = array_fill(0, $width, 'none');
        }

        // by content: the first column of dates, the first money column, the widest text column
        $sample = array_slice($records, $m->skipTop, 30);
        $roleOf = [];
        for ($c = 0; $c < $width; $c++) {
            $vals = array_values(array_filter(array_map(fn ($r) => (string) ($r['cells'][$c] ?? ''), $sample), fn ($v) => $v !== ''));
            if ($vals === []) {
                continue;
            }
            $dates = count(array_filter($vals, $isDate));
            $money = count(array_filter($vals, fn ($v) => AmountParser::parse($v)[1] === null && preg_match('/\d[.,]\d{2}\D*$/', $v)));
            $roleOf[$c] = ['date' => $dates / count($vals), 'money' => $money / count($vals), 'len' => array_sum(array_map('mb_strlen', $vals)) / count($vals)];
        }
        foreach ($roleOf as $c => $s) {
            if ($s['date'] > 0.8 && ! in_array('date', $m->roles, true)) {
                $m->roles[$c] = 'date';
            }
        }
        foreach ($roleOf as $c => $s) {
            if ($m->roles[$c] === 'none' && $s['money'] > 0.8 && ! in_array('amount', $m->roles, true)) {
                $m->roles[$c] = 'amount';
            }
        }
        self::guessDescription($m, $records);
        self::guessDecimal($m, $records);

        return $m;
    }

    /** The widest remaining text column. */
    private static function guessDescription(ImportMapping $m, array $records): void
    {
        $best = null;
        $bestLen = 0;
        foreach ($m->roles as $c => $role) {
            if ($role !== 'none') {
                continue;
            }
            $vals = array_filter(array_map(fn ($r) => (string) ($r['cells'][$c] ?? ''), array_slice($records, $m->skipTop, 30)), fn ($v) => $v !== '' && ! preg_match('/^[\d.,$()\- ]+$/', $v));
            $len = $vals === [] ? 0 : array_sum(array_map('mb_strlen', $vals)) / count($vals);
            if ($len > $bestLen) {
                [$best, $bestLen] = [$c, $len];
            }
        }
        if ($best !== null) {
            $m->roles[$best] = 'description';
        }
    }

    /** Decimal comma when the money columns write "1.234,56" / "12,50". */
    private static function guessDecimal(ImportMapping $m, array $records): void
    {
        $comma = $dot = 0;
        foreach ($m->columns('amount', 'amount_neg', 'deposit', 'withdrawal') as $c) {
            foreach (array_slice($records, $m->skipTop, 30) as $r) {
                $v = (string) ($r['cells'][$c] ?? '');
                $comma += preg_match('/,\d{1,2}\D*$/', $v) ? 1 : 0;
                $dot += preg_match('/\.\d{1,2}\D*$/', $v) ? 1 : 0;
            }
        }
        $m->decimal = $comma > $dot ? ',' : '.';
    }
}
