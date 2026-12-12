<?php

namespace App\Gnucash\Import;

/** Reads the date formats bank and payment-processor exports use. Always returns Y-m-d, or null. */
final class DateParser
{
    /** key => [label, order of the three parts] */
    public const FORMATS = [
        'ymd' => ['y-m-d  (2026-01-31)', ['y', 'm', 'd']],
        'mdy' => ['m-d-y  (01/31/2026)', ['m', 'd', 'y']],
        'dmy' => ['d-m-y  (31/01/2026)', ['d', 'm', 'y']],
    ];

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    public static function parse(string $value, string $format): ?string
    {
        if (! isset(self::FORMATS[$format])) {
            return null;
        }
        $s = trim($value);
        // drop a time of day (and zone) after the date: "2026-01-05 13:45:10", "2026-01-05T13:45:10Z", "1/5/2026 1:45 PM"
        $s = (string) preg_replace('/(?:[ T]+\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?\s*(?:[AaPp][Mm])?\s*(?:Z|UTC|[+-]\d{2}:?\d{2})?)$/', '', $s);
        if (preg_match('/^\d{8}$/', $s) && $format === 'ymd') {
            $parts = [substr($s, 0, 4), substr($s, 4, 2), substr($s, 6, 2)];
        } else {
            $parts = preg_split('/[-\/.\s,\']+/', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (count($parts) !== 3) {
            return null;
        }
        $got = [];
        foreach (self::FORMATS[$format][1] as $i => $role) {
            $got[$role] = $parts[$i];
        }
        $month = ctype_digit($got['m']) ? (int) $got['m'] : (self::MONTHS[strtolower(substr($got['m'], 0, 3))] ?? 0);
        if (! ctype_digit($got['d']) || ! ctype_digit($got['y']) || $month < 1) {
            return null;
        }
        $year = (int) $got['y'];
        if (strlen($got['y']) <= 2) {
            $year += $year < 70 ? 2000 : 1900;
        } elseif (strlen($got['y']) !== 4) {
            return null;
        }
        $day = (int) $got['d'];
        if ($year < 1971 || $year > 2100 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * Which formats read every sample? One entry means it is unambiguous; several (01/02/2026) mean the file alone
     * cannot say whether the day or the month comes first.
     *
     * @param  list<string>  $samples
     * @return list<string> format keys, most likely first
     */
    public static function candidates(array $samples): array
    {
        $samples = array_values(array_filter(array_map('trim', $samples), fn ($s) => $s !== ''));
        if ($samples === []) {
            return [];
        }
        $ok = [];
        foreach (array_keys(self::FORMATS) as $key) {
            foreach ($samples as $s) {
                if (self::parse($s, $key) === null) {
                    continue 2;
                }
            }
            $ok[] = $key;
        }

        return $ok;
    }
}
