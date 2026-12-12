<?php

declare(strict_types=1);

namespace Varnir;

use InvalidArgumentException;

/**
 * Converting between human decimal amounts and the chain's smallest unit.
 *
 * Amounts are STRINGS throughout, and there is deliberately no float overload.
 * A float cannot hold 18 decimal places; at wei scale the rounding error is
 * whole tokens, and an API that accepts one invites a caller to lose precision
 * before this code is reached. Every Varnir SDK makes the same choice.
 *
 * PHP makes this sharper than most: its integers are 64-bit, so an 18-decimal
 * amount overflows silently into a float. The arithmetic below is string-based
 * for that reason, not out of caution.
 */
final class Amounts
{
    /**
     * Converts a human decimal amount to the chain's smallest unit.
     *
     * Excess precision is an ERROR rather than truncation: truncating moves a
     * different amount than the caller wrote, and does it quietly.
     */
    public static function toRaw(string $amount, int $decimals): string
    {
        $trimmed = trim($amount);
        if ($trimmed === '') {
            throw new InvalidArgumentException('amount must not be empty');
        }
        if ($decimals < 0) {
            throw new InvalidArgumentException("decimals must not be negative, got {$decimals}");
        }
        // Reject anything that is not a plain non-negative decimal. Exponential
        // notation is the specific hazard: a caller who formats through a float
        // arrives with "1.0E-7", which would otherwise parse as something else.
        //
        // A LEADING DOT IS VALID: the reference accepts ".5", and the shared
        // vectors pin it to 500000 at 6 decimals. An earlier version of this
        // regex required a digit first and rejected it - a divergence from the
        // other ports that only the vectors caught, because every hand-written
        // example happened to have a leading digit.
        if (preg_match('/^(\d+(\.\d*)?|\.\d+)\z/', $trimmed) !== 1) {
            throw new InvalidArgumentException("\"{$amount}\" is not a plain non-negative decimal amount");
        }

        [$whole, $frac] = array_pad(explode('.', $trimmed, 2), 2, '');
        if (strlen($frac) > $decimals) {
            throw new InvalidArgumentException(
                "\"{$amount}\" has more precision than this asset's {$decimals} decimals - refusing rather "
                . 'than truncating, because truncating would move a different amount than you wrote'
            );
        }

        $digits = $whole . str_pad($frac, $decimals, '0');
        $digits = ltrim($digits, '0');

        return $digits === '' ? '0' : $digits;
    }

    /**
     * Converts a smallest-unit integer back to a human decimal string, with no
     * trailing zeros and no trailing dot.
     */
    public static function fromRaw(string $raw, int $decimals): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw new InvalidArgumentException('raw amount must not be empty');
        }
        if ($decimals < 0) {
            throw new InvalidArgumentException("decimals must not be negative, got {$decimals}");
        }
        if (preg_match('/^\d+\z/', $trimmed) !== 1) {
            throw new InvalidArgumentException("\"{$raw}\" is not a non-negative integer in smallest units");
        }

        $digits = ltrim($trimmed, '0');
        if ($digits === '') {
            $digits = '0';
        }
        if ($decimals === 0) {
            return $digits;
        }

        $digits = str_pad($digits, $decimals + 1, '0', STR_PAD_LEFT);
        $split = strlen($digits) - $decimals;
        $whole = substr($digits, 0, $split);
        $frac = rtrim(substr($digits, $split), '0');

        return $frac === '' ? $whole : "{$whole}.{$frac}";
    }
}
