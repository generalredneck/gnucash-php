<?php

namespace App\Gnucash\Import;

/** Reads money as exports write it: "1,234.50", "(12.00)", "-$5", "12.00-", "1.234,50" (decimal comma). Exact; no floats. */
final class AmountParser
{
    public const MAX_DIGITS = 12;

    /**
     * @param  string  $decimal '.' or ','
     * @return array{0: ?string, 1: ?string} normalized signed decimal ("-1234.5"), or [null, error]; [null, null] when empty
     */
    public static function parse(string $raw, string $decimal = '.'): array
    {
        $s = trim(str_replace(["\u{00A0}", "\u{2212}", "\u{2009}"], [' ', '-', ' '], $raw));
        if ($s === '' || $s === '-') {
            return [null, null];
        }
        $negative = false;
        if (preg_match('/^\((.*)\)$/', $s, $m)) {
            $negative = true;
            $s = trim($m[1]);
        }
        if (str_starts_with($s, '-')) {
            $negative = ! $negative;
            $s = ltrim(substr($s, 1));
        } elseif (str_starts_with($s, '+')) {
            $s = ltrim(substr($s, 1));
        }
        if (str_ends_with($s, '-')) {
            $negative = ! $negative;
            $s = rtrim(substr($s, 0, -1));
        }
        $s = (string) preg_replace('/^(?:[$€£¥]|USD|EUR|GBP)\s*|\s*(?:[$€£¥]|USD|EUR|GBP)$/iu', '', $s);
        if (str_starts_with($s, '-')) {                      // "$-5.00"
            $negative = ! $negative;
            $s = ltrim(substr($s, 1));
        }
        $s = str_replace(' ', '', $s);

        $thousands = $decimal === ',' ? '.' : ',';
        $d = preg_quote($decimal, '/');
        $t = preg_quote($thousands, '/');
        if (! preg_match("/^(?:\\d{1,3}(?:{$t}\\d{3})+|\\d+)?(?:{$d}\\d+)?\$/", $s) || ! preg_match('/\d/', $s)) {
            return [null, "\"{$raw}\" is not an amount."];
        }
        $s = str_replace($thousands, '', $s);
        if ($decimal === ',') {
            $s = str_replace(',', '.', $s);
        }
        [$int, $frac] = array_pad(explode('.', $s, 2), 2, '');
        $int = ltrim($int, '0');
        if (strlen($int) > self::MAX_DIGITS) {
            return [null, "\"{$raw}\" is too large."];
        }
        $out = ($int === '' ? '0' : $int).($frac !== '' ? '.'.$frac : '');

        return [($negative && trim($out, '0.') !== '' ? '-' : '').$out, null];
    }

    /**
     * Exact minor units (cents) for a normalized amount; extra decimal places are accepted only if they are zeros.
     *
     * @return array{0: ?int, 1: ?string}
     */
    public static function toMinor(string $normalized, int $scale): array
    {
        $negative = str_starts_with($normalized, '-');
        [$int, $frac] = array_pad(explode('.', ltrim($normalized, '-'), 2), 2, '');
        if (strlen($frac) > $scale) {
            if (trim(substr($frac, $scale), '0') !== '') {
                return [null, "\"{$normalized}\" has more than {$scale} decimal places."];
            }
            $frac = substr($frac, 0, $scale);
        }
        $minor = (int) ($int.str_pad($frac, $scale, '0'));

        return [$negative ? -$minor : $minor, null];
    }
}
