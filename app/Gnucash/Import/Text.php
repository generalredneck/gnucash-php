<?php

namespace App\Gnucash\Import;

/** Word-level helpers for comparing bank descriptions. */
final class Text
{
    /** Lower-case words, split on whitespace, with punctuation trimmed from each end ("ID:42;" -> "id:42"). Order kept. */
    public static function words(string $s): array
    {
        $out = [];
        foreach (preg_split('/\s+/u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            $w = (string) preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $w);
            if ($w !== '') {
                $out[] = $w;
            }
        }

        return $out;
    }

    public static function normalize(string $s): string
    {
        return implode(' ', self::words($s));
    }

    /** 0..1: how alike two descriptions are. A description contained in the other counts as a strong match. */
    public static function similarity(string $a, string $b): float
    {
        $wa = array_unique(self::words($a));
        $wb = array_unique(self::words($b));
        if ($wa === [] || $wb === []) {
            return 0.0;
        }
        $union = count(array_unique(array_merge($wa, $wb)));
        $score = count(array_intersect($wa, $wb)) / $union;
        $na = implode(' ', $wa);
        $nb = implode(' ', $wb);
        if ((mb_strlen($na) >= 3 && str_contains($nb, $na)) || (mb_strlen($nb) >= 3 && str_contains($na, $nb))) {
            $score = max($score, 0.8);
        }

        return $score;
    }
}
