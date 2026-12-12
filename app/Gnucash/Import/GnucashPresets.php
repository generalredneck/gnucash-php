<?php

namespace App\Gnucash\Import;

/**
 * Reads the saved CSV import settings out of one of GnuCash's per-book state files (the "*.gcm" key files in
 * ~/.local/share/gnucash/books/, or ~/.var/app/org.gnucash.GnuCash/data/gnucash/books/ for the Flatpak).
 * Only the "Import csv,transaction - <name>" groups are looked at; nothing else in the file is read or kept.
 */
final class GnucashPresets
{
    public const MAX_BYTES = 1048576;

    private const GROUP = 'Import csv,transaction - ';

    /** GnuCash's column-type names, as it writes them into ColumnTypes. */
    private const ROLE_OF = [
        'None' => 'none', 'Date' => 'date', 'Number' => 'num', 'Description' => 'description', 'Notes' => 'notes',
        'Memo' => 'memo', 'Amount' => 'amount', 'Amount (Negated)' => 'amount_neg', 'Deposit' => 'deposit',
        'Withdrawal' => 'withdrawal', 'Balance' => 'balance', 'Transaction ID' => 'id', 'Transfer Account' => 'category',
    ];

    /** GnuCash's date-format menu, by the index it saves. */
    private const DATE_FORMATS = [0 => 'ymd', 1 => 'dmy', 2 => 'mdy'];

    /**
     * @return array{presets: list<ImportMapping>, skipped: array<string,string>, notes: array<string,list<string>>}
     */
    public static function read(string $contents): array
    {
        $presets = $skipped = $notes = [];
        foreach (self::groups($contents) as $group => $keys) {
            if (! str_starts_with($group, self::GROUP)) {
                continue;
            }
            $name = trim($keys['Name'] ?? substr($group, strlen(self::GROUP)));
            if ($name === '') {
                continue;
            }
            if (($keys['CsvFormat'] ?? 'true') !== 'true') {
                $skipped[$name] = 'It uses fixed-width columns, which this importer does not support.';

                continue;
            }
            if (($keys['MultiSplit'] ?? 'false') === 'true') {
                $skipped[$name] = 'It uses GnuCash\'s multi-split mode, which this importer does not support yet.';

                continue;
            }
            if (trim($keys['ColumnTypes'] ?? '', "; \t") === '') {
                $skipped[$name] = 'It has no column assignments.';

                continue;
            }
            $roles = [];
            $ignored = [];
            foreach (array_slice(explode(';', rtrim($keys['ColumnTypes'] ?? '', ';')), 0, CsvReader::MAX_COLUMNS) as $i => $type) {
                $type = trim($type);
                $role = self::ROLE_OF[$type] ?? 'none';
                if ($role === 'none' && $type !== 'None' && $type !== '') {
                    $ignored[$type] = true;
                }
                $roles[] = $role;
            }
            $date = self::DATE_FORMATS[(int) ($keys['DateFormat'] ?? 0)] ?? null;
            $mapping = ImportMapping::fromArray([
                'name' => $name,
                'delimiter' => self::separator($keys['Separators'] ?? ','),
                'encoding' => $keys['Encoding'] ?? 'auto',
                'skipTop' => $keys['SkipStartLines'] ?? 0,
                'skipBottom' => $keys['SkipEndLines'] ?? 0,
                'skipAlt' => ($keys['SkipAltLines'] ?? 'false') === 'true',
                'dateFormat' => $date ?? 'auto',
                'decimal' => (int) ($keys['CurrencyFormat'] ?? 0) === 2 ? ',' : '.',   // 0 = locale (here: period), 1 = period, 2 = comma
                'roles' => $roles,
                'accountGuid' => $keys['BaseAccountGuid'] ?? null,
                'accountName' => $keys['BaseAccount'] ?? null,
            ]);
            $presets[] = $mapping;
            $note = [];
            if ($date === null) {
                $note[] = 'Its date format is not one this importer supports, so the format will be detected from the file.';
            }
            if ($ignored !== []) {
                $note[] = 'Columns of type '.implode(', ', array_map(fn ($t) => "\"$t\"", array_keys($ignored))).' are ignored.';
            }
            if ($note !== []) {
                $notes[$name] = $note;
            }
        }

        return ['presets' => $presets, 'skipped' => $skipped, 'notes' => $notes];
    }

    /** A GKeyFile separator set ("," or "\t" or ";,") reduced to the one delimiter we use, or null for detection. */
    private static function separator(string $raw): ?string
    {
        $chars = self::unescape($raw);

        return strlen($chars) === 1 && in_array($chars, CsvReader::DELIMITERS, true) ? $chars : null;
    }

    /** @return array<string, array<string,string>> group => key => value, in file order */
    private static function groups(string $text): array
    {
        $out = [];
        $current = null;
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if ($line[0] === '[' && str_ends_with($line, ']')) {
                $current = substr($line, 1, -1);
                $out[$current] ??= [];
            } elseif ($current !== null && ($eq = strpos($line, '=')) !== false) {
                $out[$current][rtrim(substr($line, 0, $eq))] = self::unescape(ltrim(substr($line, $eq + 1)));
            }
        }

        return $out;
    }

    /** GKeyFile string escapes: \s space, \n, \t, \r, \\ . */
    private static function unescape(string $v): string
    {
        return (string) preg_replace_callback('/\\\\(.)/s', fn ($m) => ['s' => ' ', 'n' => "\n", 't' => "\t", 'r' => "\r", '\\' => '\\'][$m[1]] ?? $m[1], $v);
    }
}
