<?php

namespace App\Gnucash\Reports;

use App\Gnucash\Support\Amount;

/**
 * Minimal CSV writer for report exports.
 *
 * Text cells that a spreadsheet could interpret as a formula (leading = + - @ tab or CR) are prefixed
 * with an apostrophe, so a hostile payee or account name cannot execute when the file is opened.
 * Amount cells are written as plain decimals and are never altered.
 */
final class Csv
{
    /** @param list<list<string|int|Amount|null>> $rows */
    public static function render(array $rows, int $scale = 2): string
    {
        $fh = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($fh, array_map(fn ($c) => self::cell($c, $scale), $row), ',', '"', '');
        }
        rewind($fh);
        $out = stream_get_contents($fh);
        fclose($fh);

        return $out;
    }

    public static function cell(string|int|Amount|null $c, int $scale = 2): string
    {
        if ($c === null) {
            return '';
        }
        if ($c instanceof Amount) {
            return $c->toDecimal($scale);
        }
        if (is_int($c)) {
            return (string) $c;
        }

        return preg_match('/^[=+\-@\t\r]/', $c) ? "'".$c : $c;
    }
}
