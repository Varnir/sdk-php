<?php

declare(strict_types=1);

namespace Varnir;

/**
 * The plan-limit refusal every gate answers with (HTTP 403, `code:
 * "plan_limit"`), and the neutral sentence for it.
 *
 * The sentence is rebuilt locally rather than trusting the server's words, so
 * a client always shows the same neutral text whatever the server sent: no
 * prices, no upgrade wording, no links - safe on every client including the
 * phone apps (App Store rule 3.1.1).
 *
 * Ported from @varnir/plan-limits (parsePlanLimit, planLimitMessage) and
 * pinned by the `parsePlanLimit` section of tests/vectors/core.json.
 */
final class PlanLimits
{
    public const LIMIT_NAMES = ['standardWallets', 'advancedWallets', 'pendingInvoices', 'openOrders', 'csvExport'];

    /** The built-in published plans' display names. */
    private const PLAN_NAMES = [
        'free' => 'Free',
        'lite' => 'Lite',
        'hobbyist' => 'Hobbyist',
        'trader' => 'Trader',
        'enterprise' => 'Enterprise',
    ];

    private static function num(int|float $n): string
    {
        return is_float($n) && floor($n) === $n && abs($n) < 1e15 ? (string) (int) $n : (string) $n;
    }

    private static function plural(int|float $n, string $one, string $many): string
    {
        return self::num($n) . ' ' . ($n == 1 ? $one : $many);
    }

    /**
     * The plain sentence for a refusal's facts.
     *
     * @param array<string, mixed> $refusal limit, planName, count, cap, network?, over?, stale?
     */
    public static function message(array $refusal): string
    {
        if (($refusal['stale'] ?? false) === true) {
            return "This account's plan couldn't be checked just now, so the Free plan's limits were applied. Try again shortly.";
        }
        $name = (string) $refusal['planName'];
        $plan = "The {$name} plan";
        $network = isset($refusal['network']) && $refusal['network'] !== '' ? (string) $refusal['network'] : null;
        $where = $network !== null ? ' on ' . strtoupper($network) : '';
        $limit = $refusal['limit'];
        $cap = $refusal['cap'];
        $count = self::num($refusal['count']);
        if (($refusal['over'] ?? false) === true && ($limit === 'standardWallets' || $limit === 'advancedWallets')) {
            $kind = $limit === 'standardWallets' ? 'Standard' : 'Advanced';

            return "{$plan} allows " . self::plural($cap, "{$kind} wallet", "{$kind} wallets") . "{$where}, and this account has {$count}. "
                . 'New wallets, invoices and orders are paused while it has more than that. Deposits and withdrawals keep working.';
        }

        return match ($limit) {
            'pendingInvoices' => "{$plan} allows " . self::plural($cap, 'pending invoice', 'pending invoices')
                . ", and this account has {$count}. An invoice stops counting once it is paid, cancelled or expired.",
            'openOrders' => "{$plan} allows " . self::plural($cap, 'open order', 'open orders')
                . " on the book, and this account has {$count}. Cancel one, or wait for one to fill or expire.",
            'standardWallets' => "{$plan} allows " . self::plural($cap, 'Standard wallet', 'Standard wallets') . "{$where}, and this account has {$count}.",
            'advancedWallets' => $cap == 0
                ? "Advanced (MPC-TSS) wallets are not included in the {$name} plan."
                : "{$plan} allows " . self::plural($cap, 'Advanced wallet', 'Advanced wallets') . "{$where}, and this account has {$count}.",
            'csvExport' => "CSV export is not included in the {$name} plan.",
            default => '',
        };
    }

    /**
     * A `plan_limit` refusal out of any parsed response body, or null.
     *
     * @return array<string, mixed>|null code, limit, planId, planName, count, cap, network?, stale?, over?, error
     */
    public static function parse(mixed $body): ?array
    {
        if (!is_array($body) || array_is_list($body) || ($body['code'] ?? null) !== 'plan_limit') {
            return null;
        }
        $limit = $body['limit'] ?? null;
        if (!is_string($limit) || !in_array($limit, self::LIMIT_NAMES, true)) {
            return null;
        }
        $planId = $body['planId'] ?? null;
        $count = $body['count'] ?? null;
        $cap = $body['cap'] ?? null;
        if (!is_string($planId) || $planId === '' || !(is_int($count) || is_float($count)) || !(is_int($cap) || is_float($cap))) {
            return null;
        }
        $planName = is_string($body['planName'] ?? null) && $body['planName'] !== ''
            ? mb_substr($body['planName'], 0, 60)
            : (self::PLAN_NAMES[$planId] ?? 'current');
        $facts = [
            'code' => 'plan_limit',
            'limit' => $limit,
            'planId' => $planId,
            'planName' => $planName,
            'count' => $count,
            'cap' => $cap,
        ];
        if (is_string($body['network'] ?? null) && $body['network'] !== '') {
            $facts['network'] = $body['network'];
        }
        if (($body['stale'] ?? null) === true) {
            $facts['stale'] = true;
        }
        if (($body['over'] ?? null) === true) {
            $facts['over'] = true;
        }
        $facts['error'] = self::message($facts);

        return $facts;
    }
}
