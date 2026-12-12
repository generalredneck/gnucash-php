<?php

namespace App\Gnucash\Write;

use DateTimeImmutable;

/** Date, number and payee: the fields every transaction editor shares. */
final class HeaderInput
{
    public const MAX_TEXT = 1000;

    public const MAX_NUM = 100;

    /**
     * @param  array<string,mixed>  $input  keys date, num, payee
     * @param  array<string,string>  $errors  appended to
     * @return array{0: string, 1: string, 2: string} date, num, description (as far as they could be read)
     */
    public static function read(array $input, array &$errors): array
    {
        $date = trim(self::text($input['date'] ?? ''));
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            $errors['date'] = 'Enter a valid date.';
        } elseif ((int) $d->format('Y') < 1971 || (int) $d->format('Y') > 2100) {
            $errors['date'] = 'Date must be between 1971 and 2100.';
        }

        $num = self::clean(self::text($input['num'] ?? ''));
        $description = self::clean(self::text($input['payee'] ?? ''));
        if (mb_strlen($num) > self::MAX_NUM) {
            $errors['num'] = 'Number is too long.';
        }
        if (mb_strlen($description) > self::MAX_TEXT) {
            $errors['payee'] = 'Payee is too long.';
        }

        return [$date, $num, $description];
    }

    /** Form values come from the browser: anything that is not a plain string/number reads as empty. */
    public static function text(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /** Trim, drop control characters (keeping nothing that could break a single-line field). */
    public static function clean(string $s): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s));
    }
}
