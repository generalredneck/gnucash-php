<?php

namespace App\Gnucash\Support;

final class Money
{
    /** "-1,234.50": exact decimal string with thousands separators. */
    public static function format(Amount $amount, int $scale = 2): string
    {
        $dec = $amount->toDecimal($scale);
        $neg = str_starts_with($dec, '-');
        $dec = ltrim($dec, '-');
        [$int, $frac] = array_pad(explode('.', $dec, 2), 2, null);
        $int = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $int);

        return ($neg ? '-' : '').$int.($frac !== null ? '.'.$frac : '');
    }
}
