<?php

namespace App\Gnucash\Support;

use InvalidArgumentException;
use OverflowException;

/**
 * An exact monetary amount stored the way GnuCash stores it: numerator / denominator.
 *
 * No floats anywhere. All arithmetic is done on 64-bit integers and throws
 * OverflowException instead of silently degrading to float.
 */
final class Amount
{
    public readonly int $num;

    public readonly int $denom;

    public function __construct(int $num, int $denom = 1)
    {
        if ($denom === 0) {
            throw new InvalidArgumentException('Denominator cannot be zero.');
        }
        if ($denom < 0) {
            $num = self::checked(-$num);
            $denom = self::checked(-$denom);
        }
        $g = self::gcd(abs($num), $denom);
        $this->num = intdiv($num, $g);
        $this->denom = intdiv($denom, $g);
    }

    public static function zero(): self
    {
        return new self(0, 1);
    }

    /** Parse "-1234.56", "1000", "0.5" exactly. Scale becomes the denominator (before reduction). */
    public static function fromDecimal(string $value): self
    {
        $value = trim($value);
        if (! preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $value, $m)) {
            throw new InvalidArgumentException("Not a decimal amount: '{$value}'");
        }
        $frac = $m[3] ?? '';
        if (strlen($frac) > 18) {
            throw new OverflowException('Too many decimal places.');
        }
        $digits = ltrim($m[2].$frac, '0');
        $digits = $digits === '' ? '0' : $digits;
        if (bccomp($digits, (string) PHP_INT_MAX) > 0) {
            throw new OverflowException('Amount too large.');
        }
        $num = (int) $digits;
        if ($m[1] === '-') {
            $num = -$num;
        }

        return new self($num, (int) ('1'.str_repeat('0', strlen($frac))));
    }

    public function add(self $o): self
    {
        [$a, $b, $d] = $this->commonTerms($o);

        return new self(self::checked($a + $b), $d);
    }

    public function sub(self $o): self
    {
        return $this->add($o->negate());
    }

    public function negate(): self
    {
        return new self(self::checked(-$this->num), $this->denom);
    }

    public function abs(): self
    {
        return $this->num < 0 ? $this->negate() : $this;
    }

    public function compare(self $o): int
    {
        // Compare num1*den2 with num2*den1 using bcmath, so it can never overflow.
        return bccomp(
            bcmul((string) $this->num, (string) $o->denom),
            bcmul((string) $o->num, (string) $this->denom)
        );
    }

    public function equals(self $o): bool
    {
        return $this->compare($o) === 0;
    }

    public function isZero(): bool
    {
        return $this->num === 0;
    }

    public function isNegative(): bool
    {
        return $this->num < 0;
    }

    /**
     * Exact decimal string. With $scale = null uses the fewest places that
     * represent the value exactly (at least $minScale). With an explicit scale
     * the value is rounded half-away-from-zero.
     */
    public function toDecimal(?int $scale = null, int $minScale = 0): string
    {
        if ($scale === null) {
            $scale = $minScale;
            while ($scale < 18 && bcmod(bcpow('10', (string) $scale), (string) $this->denom) !== '0') {
                $scale++;
            }
            if (bcmod(bcpow('10', (string) $scale), (string) $this->denom) !== '0') {
                throw new OverflowException('Value has no finite decimal representation.');
            }
        }

        // Round half away from zero: add/subtract half a unit in the last place, then truncate.
        $quotient = bcdiv((string) $this->num, (string) $this->denom, $scale + 1);
        $half = '0.'.str_repeat('0', $scale).'5';
        $rounded = bccomp($quotient, '0', $scale + 1) < 0
            ? bcsub($quotient, $half, $scale)
            : bcadd($quotient, $half, $scale);

        // Avoid "-0.00".
        if (bccomp($rounded, '0', $scale) === 0) {
            $rounded = bcadd('0', '0', $scale);
        }

        return $rounded;
    }

    public function __toString(): string
    {
        return $this->toDecimal(null, 2);
    }

    /** @return array{int,int,int} */
    private function commonTerms(self $o): array
    {
        if ($this->denom === $o->denom) {
            return [$this->num, $o->num, $this->denom];
        }
        $g = self::gcd($this->denom, $o->denom);
        $d = self::checked(intdiv($this->denom, $g) * $o->denom);
        $a = self::checked($this->num * intdiv($d, $this->denom));
        $b = self::checked($o->num * intdiv($d, $o->denom));

        return [$a, $b, $d];
    }

    private static function checked(int|float $v): int
    {
        if (! is_int($v)) {
            throw new OverflowException('Amount arithmetic overflowed 64 bits.');
        }

        return $v;
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a === 0 ? 1 : $a;
    }
}
