<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Exact arithmetic on non-negative decimal integer strings.
 *
 * PHP's integers are 64-bit and this SDK routinely handles values that do not
 * fit in one: 10 ETH in wei is 1e19, already past PHP_INT_MAX, and the order
 * maths multiplies two such amounts together. There is no bcmath and no gmp
 * in every build this package supports - the Activeledger SDK's own secp256k1
 * code works around their absence too - so the arithmetic is done here on
 * digits.
 *
 * Silently overflowing into a float is what this exists to prevent. At wei
 * scale the rounding error is whole tokens, and it appears as a fill that
 * leaves dust rather than as an error.
 *
 * Every input must be a plain non-negative decimal integer. Anything else
 * throws rather than being coerced: the reference treats a malformed amount
 * as "not evidence of anything" and so must this.
 */
final class Integers
{
    public static function isInteger(string $value): bool
    {
        return preg_match('/^\d+\z/', $value) === 1;
    }

    /** -1, 0 or 1, the way a comparator wants it. */
    public static function cmp(string $a, string $b): int
    {
        $x = self::normalise($a);
        $y = self::normalise($b);
        if (strlen($x) !== strlen($y)) {
            return strlen($x) < strlen($y) ? -1 : 1;
        }

        return $x <=> $y;
    }

    public static function add(string $a, string $b): string
    {
        $x = self::normalise($a);
        $y = self::normalise($b);
        $out = '';
        $carry = 0;
        for ($i = strlen($x) - 1, $j = strlen($y) - 1; $i >= 0 || $j >= 0 || $carry > 0; $i--, $j--) {
            $sum = $carry
                + ($i >= 0 ? (int) $x[$i] : 0)
                + ($j >= 0 ? (int) $y[$j] : 0);
            $out = (string) ($sum % 10) . $out;
            $carry = intdiv($sum, 10);
        }

        return $out === '' ? '0' : $out;
    }

    /** $a - $b. Refuses a negative result: nothing here has a use for one. */
    public static function sub(string $a, string $b): string
    {
        $x = self::normalise($a);
        $y = self::normalise($b);
        if (self::cmp($x, $y) < 0) {
            throw new VarnirException(ErrorCode::Validation, "{$a} - {$b} would be negative");
        }

        $out = '';
        $borrow = 0;
        for ($i = strlen($x) - 1, $j = strlen($y) - 1; $i >= 0; $i--, $j--) {
            $digit = (int) $x[$i] - $borrow - ($j >= 0 ? (int) $y[$j] : 0);
            $borrow = $digit < 0 ? 1 : 0;
            $out = (string) ($digit + ($borrow * 10)) . $out;
        }

        return self::normalise($out);
    }

    public static function mul(string $a, string $b): string
    {
        $x = self::normalise($a);
        $y = self::normalise($b);
        if ($x === '0' || $y === '0') {
            return '0';
        }

        $digits = array_fill(0, strlen($x) + strlen($y), 0);
        for ($i = strlen($x) - 1; $i >= 0; $i--) {
            $carry = 0;
            for ($j = strlen($y) - 1; $j >= 0; $j--) {
                $at = $i + $j + 1;
                $value = $digits[$at] + ((int) $x[$i] * (int) $y[$j]) + $carry;
                $digits[$at] = $value % 10;
                $carry = intdiv($value, 10);
            }
            // The carry out of the inner loop can be more than one digit, so
            // it propagates rather than being dropped into position $i whole
            // - a digit above 9 would implode into two characters and the
            // product would be silently wrong.
            for ($at = $i; $carry > 0; $at--) {
                $value = $digits[$at] + $carry;
                $digits[$at] = $value % 10;
                $carry = intdiv($value, 10);
            }
        }

        return self::normalise(implode('', $digits));
    }

    /**
     * Long division. Returns [quotient, remainder].
     *
     * @return array{0: string, 1: string}
     */
    public static function divmod(string $a, string $b): array
    {
        $divisor = self::normalise($b);
        if ($divisor === '0') {
            throw new VarnirException(ErrorCode::Validation, 'division by zero');
        }

        $quotient = '';
        $remainder = '0';
        foreach (str_split(self::normalise($a)) as $digit) {
            $remainder = self::normalise(($remainder === '0' ? '' : $remainder) . $digit);
            // At most nine subtractions per digit, which is what makes this
            // schoolbook rather than a search.
            $count = 0;
            while (self::cmp($remainder, $divisor) >= 0) {
                $remainder = self::sub($remainder, $divisor);
                $count++;
            }
            $quotient .= (string) $count;
        }

        return [self::normalise($quotient), $remainder];
    }

    public static function div(string $a, string $b): string
    {
        return self::divmod($a, $b)[0];
    }

    public static function mod(string $a, string $b): string
    {
        return self::divmod($a, $b)[1];
    }

    public static function gcd(string $a, string $b): string
    {
        $x = self::normalise($a);
        $y = self::normalise($b);
        while ($y !== '0') {
            [$x, $y] = [$y, self::mod($x, $y)];
        }

        return $x;
    }

    public static function isZero(string $a): bool
    {
        return self::normalise($a) === '0';
    }

    private static function normalise(string $value): string
    {
        $trimmed = trim($value);
        if (!self::isInteger($trimmed)) {
            throw new VarnirException(
                ErrorCode::Validation,
                "\"{$value}\" is not a decimal integer string in smallest units"
            );
        }
        $stripped = ltrim($trimmed, '0');

        return $stripped === '' ? '0' : $stripped;
    }
}
