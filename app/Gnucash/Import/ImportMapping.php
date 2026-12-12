<?php

namespace App\Gnucash\Import;

/**
 * How to read one kind of CSV: which lines to skip, how dates and numbers are written, and what each column is.
 * It mirrors what GnuCash's own import settings hold, so its saved presets map onto it one-to-one.
 */
final class ImportMapping
{
    /** role => label. Several columns may share a role: amounts add up; text is joined; the first non-empty date/number wins. */
    public const ROLES = [
        'none' => 'Ignore',
        'date' => 'Date',
        'description' => 'Description',
        'amount' => 'Amount',
        'amount_neg' => 'Amount (negated)',
        'deposit' => 'Deposit',
        'withdrawal' => 'Withdrawal',
        'num' => 'Number',
        'memo' => 'Memo',
        'category' => 'Other account',
        'id' => 'Transaction ID',
        'balance' => 'Balance',
        'notes' => 'Notes',
    ];

    /** @param list<string> $roles one role per column, in file order */
    public function __construct(
        public string $name = '',
        public ?string $delimiter = null,       // null = detect
        public string $encoding = 'auto',
        public int $skipTop = 1,
        public int $skipBottom = 0,
        public bool $skipAlt = false,
        public string $dateFormat = 'auto',     // auto | ymd | mdy | dmy
        public string $decimal = '.',
        public array $roles = [],
        public ?string $accountGuid = null,
        public ?string $accountName = null,
    ) {}

    /** @param array<string,mixed> $a anything: saved JSON, a browser form. Every field is coerced and whitelisted. */
    public static function fromArray(array $a): self
    {
        $str = fn ($v, string $d = '') => is_string($v) ? $v : (is_int($v) || is_float($v) ? (string) $v : $d);
        $roles = [];
        foreach (is_array($a['roles'] ?? null) ? array_slice(array_values($a['roles']), 0, CsvReader::MAX_COLUMNS) : [] as $r) {
            $r = $str($r, 'none');
            $roles[] = isset(self::ROLES[$r]) ? $r : 'none';
        }
        $delim = $a['delimiter'] ?? null;
        $date = $str($a['dateFormat'] ?? 'auto', 'auto');
        $guid = $str($a['accountGuid'] ?? '');

        return new self(
            name: mb_substr(trim($str($a['name'] ?? '')), 0, 80),
            delimiter: is_string($delim) && in_array($delim, CsvReader::DELIMITERS, true) ? $delim : null,
            encoding: mb_substr($str($a['encoding'] ?? 'auto', 'auto'), 0, 30),
            skipTop: max(0, min(1000, (int) ($a['skipTop'] ?? 0))),
            skipBottom: max(0, min(1000, (int) ($a['skipBottom'] ?? 0))),
            skipAlt: filter_var($a['skipAlt'] ?? false, FILTER_VALIDATE_BOOLEAN),
            dateFormat: $date === 'auto' || isset(DateParser::FORMATS[$date]) ? $date : 'auto',
            decimal: ($a['decimal'] ?? '.') === ',' ? ',' : '.',
            roles: $roles,
            accountGuid: preg_match('/^[0-9a-f]{32}$/', $guid) ? $guid : null,
            accountName: ($n = trim($str($a['accountName'] ?? ''))) !== '' ? mb_substr($n, 0, 300) : null,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name, 'delimiter' => $this->delimiter, 'encoding' => $this->encoding,
            'skipTop' => $this->skipTop, 'skipBottom' => $this->skipBottom, 'skipAlt' => $this->skipAlt,
            'dateFormat' => $this->dateFormat, 'decimal' => $this->decimal, 'roles' => $this->roles,
            'accountGuid' => $this->accountGuid, 'accountName' => $this->accountName,
        ];
    }

    /** @return list<int> the columns assigned a role */
    public function columns(string ...$roles): array
    {
        return array_keys(array_filter($this->roles, fn ($r) => in_array($r, $roles, true)));
    }

    /** What stops this mapping from importing anything. */
    public function problems(): array
    {
        $problems = [];
        if ($this->columns('date') === []) {
            $problems[] = 'Choose which column holds the date.';
        }
        if ($this->columns('amount', 'amount_neg', 'deposit', 'withdrawal') === []) {
            $problems[] = 'Choose which column holds the amount (or a deposit and a withdrawal column).';
        }

        return $problems;
    }
}
