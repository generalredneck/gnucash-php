<?php

namespace App\Gnucash\Support;

/**
 * GnuCash "standard order" for register rows: posted date, then transaction number
 * (numerically when both are plain integers, otherwise as strings), then entry time,
 * then description, with the GUID as a final deterministic tie-break.
 */
final class TransactionOrder
{
    /**
     * @param  array{date: string, num: string, enter: string, description: string, guid: string}  $a
     * @param  array{date: string, num: string, enter: string, description: string, guid: string}  $b
     */
    public static function compare(array $a, array $b): int
    {
        if ($a['date'] !== $b['date']) {
            return $a['date'] <=> $b['date'];
        }
        if ($a['num'] !== $b['num']) {
            return self::compareNum($a['num'], $b['num']);
        }

        return [$a['enter'], $a['description'], $a['guid']] <=> [$b['enter'], $b['description'], $b['guid']];
    }

    private static function compareNum(string $a, string $b): int
    {
        if (ctype_digit($a) && ctype_digit($b)) {
            return bccomp($a, $b);
        }

        return strcmp($a, $b) <=> 0;
    }
}
