<?php

declare(strict_types=1);

namespace Varnir;

/**
 * What the client reads off the ledger for approved exchange orders. Pure
 * functions, so they need no network and are pinned by core.json
 * (`orderNeedsApproval`).
 *
 * Ported from the TypeScript SDK's src/order-proposals.ts.
 */
final class OrderProposals
{
    private static function str(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Fail-closed, as the contract reads it: a missing or unreadable instant is already past. */
    public static function isInstantPast(?string $at, int $nowMs): bool
    {
        if ($at === null || $at === '') {
            return true;
        }
        $ms = WithdrawalHold::parseInstant($at);

        return $ms === null || $nowMs >= $ms;
    }

    /**
     * An order proposal from its stream document, or null when the document
     * is not one (`kind: "swap-order"`).
     *
     * @param array<mixed>|null $doc
     */
    public static function fromDoc(string $id, ?array $doc, ?int $nowMs = null): ?OrderProposal
    {
        if ($doc === null || ($doc['kind'] ?? null) !== 'swap-order' || !is_array($doc['order'] ?? null)) {
            return null;
        }
        $now = $nowMs ?? WithdrawalHold::nowMs();
        $expiresAt = self::str($doc['expiresAt'] ?? null);
        $order = $doc['order'];
        $orderExpire = $order['expire'] ?? null;
        $expireMs = is_int($orderExpire) || is_float($orderExpire) || (is_string($orderExpire) && is_numeric($orderExpire))
            ? (float) $orderExpire
            : NAN;

        return new OrderProposal(
            $id,
            self::str($doc['identity'] ?? null) ?? '',
            $order,
            self::str($doc['sig'] ?? null) ?? '',
            self::str($doc['orderHash'] ?? null) ?? '',
            self::str($doc['proposedBy'] ?? null),
            self::str($doc['at'] ?? null),
            $expiresAt,
            self::isInstantPast($expiresAt, $now) || !($expireMs > $now),
            self::str($doc['approved'] ?? null),
            self::str($doc['approvedAt'] ?? null),
            self::str($doc['approvedBy'] ?? null),
            self::str($doc['voided'] ?? null),
            self::str($doc['voidedAt'] ?? null),
            self::str($doc['voidedBy'] ?? null),
        );
    }

    /**
     * Whether an order giving `$give` needs a second key's approval before it
     * can trade - Varnir.Swap's rule (spec 5.9), as far as the client can
     * judge it from the identity's state and the signing key:
     *
     *  - a treasury identity (`hasTreasury`) and a non-owner key (stake below
     *    100), with the WHOLE give over `requiresTreasury` (a string, or keyed
     *    `<network>.<token>`; "-1" never, "0" or missing always); or
     *  - the key's own `coSignOver`, per asset first and then the top-level
     *    value, armed at 0 and above, exceeded by the give.
     *
     * The contract stays the authority; this decides whether to propose.
     *
     * @param array<string, mixed>|null $state
     * @param array{stake: int, policy?: array<string, mixed>|null} $key
     * @param array{network: string, token: string, amount: string} $give
     */
    public static function needsApproval(?array $state, array $key, array $give): bool
    {
        $amount = $give['amount'];
        if (!empty($state['hasTreasury']) && $key['stake'] < 100) {
            $req = $state['requiresTreasury'] ?? null;
            $min = is_string($req)
                ? $req
                : (is_array($req) && is_string($req["{$give['network']}.{$give['token']}"] ?? null) ? $req["{$give['network']}.{$give['token']}"] : '0');
            if ($min !== '-1') {
                // BigInt("") is 0 and BigInt(" 12 ") trims in JS; nothing else parses.
                $trimmed = trim($min);
                $threshold = $trimmed === '' ? '0' : (preg_match('/^\d+\z/', $trimmed) === 1 ? $trimmed : null);
                if ($threshold === null || Integers::isZero($threshold) || Integers::cmp($threshold, $amount) < 0) {
                    return true;
                }
            }
        }
        $policy = $key['policy'] ?? null;
        if (is_array($policy)) {
            $rule = null;
            $rules = is_array($policy['rules'] ?? null) ? $policy['rules'] : [];
            foreach ($rules as $ruleKey => $candidate) {
                $ruleKey = (string) $ruleKey;
                $sep = strpos($ruleKey, ':');
                $net = $sep === false ? (string) substr($ruleKey, 0, -1) : substr($ruleKey, 0, $sep);
                $tok = $sep === false ? $ruleKey : substr($ruleKey, $sep + 1);
                if (strtolower($net) === strtolower($give['network']) && strtolower($tok) === strtolower($give['token'])) {
                    $rule = is_array($candidate) ? $candidate : [];
                    break;
                }
            }
            $coSignOver = $rule !== null && isset($rule['coSignOver']) ? $rule['coSignOver'] : ($policy['coSignOver'] ?? null);
            if ($coSignOver !== null) {
                $text = is_string($coSignOver) ? trim($coSignOver) : (is_int($coSignOver) ? (string) $coSignOver : null);
                // An unreadable threshold is the contract's to judge; a negative one means "off".
                if ($text !== null && preg_match('/^\d+\z/', $text) === 1 && Integers::cmp($amount, $text) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What an identity's approved orders hold, per partition key
     * (`<network>:<token>`), raw units. Empty for a recovered identity
     * (`recoveredTo` set): recovery copies its state, holds included, to the
     * new identity, which is where they count.
     *
     * @param array<string, mixed>|null $state
     * @return array<string, string>
     */
    public static function heldByPartition(?array $state): array
    {
        $held = [];
        if ($state === null || (is_string($state['recoveredTo'] ?? null) && $state['recoveredTo'] !== '')) {
            return $held;
        }
        $holds = is_array($state['orderHold'] ?? null) ? $state['orderHold'] : [];
        foreach ($holds as $hold) {
            if (!is_array($hold) || !is_string($hold['network'] ?? null)) {
                continue;
            }
            $token = is_string($hold['token'] ?? null) && $hold['token'] !== '' ? $hold['token'] : '#native';
            $raw = $hold['amount'] ?? null;
            $amount = is_string($raw) ? trim($raw) : (is_int($raw) ? (string) $raw : '');
            if ($amount === '' || preg_match('/^\d+\z/', $amount) !== 1) {
                continue;
            }
            $key = $hold['network'] . ':' . $token;
            $held[$key] = Integers::add($held[$key] ?? '0', $amount);
        }

        return $held;
    }

    /**
     * The order hashes an identity holds funds for - its approved orders,
     * which `reserved` must not count again.
     *
     * @param array<string, mixed>|null $state
     * @return array<string, true>
     */
    public static function heldOrderHashes(?array $state): array
    {
        $out = [];
        foreach (is_array($state['orderHold'] ?? null) ? array_keys($state['orderHold']) : [] as $hash) {
            $out[(string) $hash] = true;
        }

        return $out;
    }
}
