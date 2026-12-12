<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Address poisoning: is a destination a LOOKALIKE of one the user already
 * pays? (the address-poisoning design)
 *
 * An attacker sends dust from an address that shares the first and last few
 * characters with one the victim uses, hoping the victim later copies the
 * lookalike out of their history. This pure function is the one rule every
 * client uses, so they all agree.
 *
 * TRUSTED means addresses the user has PAID or SAVED (contacts), plus their
 * own wallets. NEVER pass addresses that have only sent TO the user: that is
 * exactly where the attacker's dust address lives.
 *
 * A null result means "no lookalike" ONLY if the address parsed. An
 * unparseable candidate also gives null, so callers must first validate the
 * exact string they will send (L1Address::problem) and pass that same string
 * here. Cleaning it differently (lower-casing a bech32, stripping a URI
 * prefix, removing zero-width characters) would silently switch this check
 * off.
 *
 * STRONG: the first 3 and last 4 characters match. WEAK: the first 2 and last
 * 2, or 6 or more at ONE end alone - a banner, not a stop.
 *
 * Ported from the TypeScript SDK's src/address-lookalike.ts and pinned by
 * the `findLookalike` section of tests/vectors/core.json.
 */
final class AddressLookalike
{
    public const STRONG_START = 3;
    public const STRONG_END = 4;
    public const WEAK_START = 2;
    public const WEAK_END = 2;
    /** Matching characters at one end alone that make a weak lookalike. */
    public const ONE_END = 6;

    private const BASE58 = '[1-9A-HJ-NP-Za-km-z]';

    /**
     * The part of an address that is compared, normalised, tagged with its
     * kind so different kinds never meet. Null for anything that is not an
     * address of a kind we compare.
     *
     * @return array{kind: string, part: string, full: string}|null
     */
    public static function comparablePart(string $network, string $address): ?array
    {
        $family = Networks::family($network);
        if ($family === null) {
            return null;
        }
        $a = trim($address);
        switch ($family) {
            case 'evm':
                return preg_match('/^0x[0-9a-fA-F]{40}\z/', $a) === 1
                    ? ['kind' => 'evm', 'part' => strtolower(substr($a, 2)), 'full' => strtolower($a)]
                    : null;
            case 'tron':
                return preg_match('/^T' . self::BASE58 . '{33}\z/', $a) === 1
                    ? ['kind' => 'tron', 'part' => substr($a, 1), 'full' => $a]
                    : null;
            case 'bitcoin':
                // bech32 / bech32m: one case only; drop `hrp` + `1` + the witness-version letter.
                if (preg_match('/^(?:bc|tb|bcrt)1[a-z0-9]{10,}\z/i', $a) === 1 && ($a === strtolower($a) || $a === strtoupper($a))) {
                    $lower = strtolower($a);
                    $hrp = str_starts_with($lower, 'bcrt') ? 4 : 2;

                    return ['kind' => 'bech32', 'part' => substr($lower, $hrp + 2), 'full' => $lower];
                }

                // Legacy base58: drop the version character; case matters.
                return preg_match('/^[123mn]' . self::BASE58 . '{25,34}\z/', $a) === 1
                    ? ['kind' => 'base58', 'part' => substr($a, 1), 'full' => $a]
                    : null;
            default:
                return null;
        }
    }

    private static function sharedPrefix(string $a, string $b): int
    {
        $max = min(strlen($a), strlen($b));
        $i = 0;
        while ($i < $max && $a[$i] === $b[$i]) {
            $i++;
        }

        return $i;
    }

    private static function sharedSuffix(string $a, string $b, int $limit): int
    {
        $max = min(strlen($a), strlen($b), $limit);
        $i = 0;
        while ($i < $max && $a[strlen($a) - 1 - $i] === $b[strlen($b) - 1 - $i]) {
            $i++;
        }

        return $i;
    }

    /** True when both are the same address on this network (case rules above). */
    public static function same(string $network, string $a, string $b): bool
    {
        $x = self::comparablePart($network, $a);
        $y = self::comparablePart($network, $b);

        return $x !== null && $y !== null && $x['kind'] === $y['kind'] && $x['full'] === $y['full'];
    }

    /**
     * The trusted address `$candidate` most resembles, or null. `$trusted` is
     * every address for THIS network the user has PAID or SAVED. A candidate
     * equal to a trusted address is known, not a lookalike.
     *
     * @param list<string> $trusted
     * @return array{of: string, level: string, start: int, end: int}|null
     */
    public static function find(string $network, string $candidate, array $trusted): ?array
    {
        $c = self::comparablePart($network, $candidate);
        if ($c === null) {
            return null;
        }
        // Base58 kinds are matched ignoring case at the ends; equality below stays exact.
        $folded = $c['kind'] === 'tron' || $c['kind'] === 'base58';
        $cmp = static fn (string $part): string => $folded ? strtolower($part) : $part;
        $cPart = $cmp($c['part']);
        $best = null;
        $bestScore = -1;
        foreach ($trusted as $k) {
            $p = self::comparablePart($network, (string) $k);
            if ($p === null || $p['kind'] !== $c['kind']) {
                continue;
            }
            // The very same address (the full normalised string) is known, not a lookalike.
            if ($p['full'] === $c['full']) {
                return null;
            }
            $pPart = $cmp($p['part']);
            // Same compared part but a different prefix (bc1q vs bc1p, 1 vs 3) or only a different case on a base58 kind.
            if ($pPart === $cPart) {
                $score = 2000 + strlen($cPart);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = ['of' => (string) $k, 'level' => 'strong', 'start' => strlen($cPart), 'end' => 0];
                }
                continue;
            }
            $start = self::sharedPrefix($cPart, $pPart);
            // The suffix counts only what the prefix has not already covered.
            $end = self::sharedSuffix($cPart, $pPart, min(strlen($cPart), strlen($pPart)) - $start);
            $level = null;
            if ($start >= self::STRONG_START && $end >= self::STRONG_END) {
                $level = 'strong';
            } elseif (($start >= self::WEAK_START && $end >= self::WEAK_END) || $start >= self::ONE_END || $end >= self::ONE_END) {
                $level = 'weak';
            }
            if ($level === null) {
                continue;
            }
            $score = ($level === 'strong' ? 1000 : 0) + $start + $end;
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = ['of' => (string) $k, 'level' => $level, 'start' => $start, 'end' => $end];
            }
        }

        return $best;
    }
}
