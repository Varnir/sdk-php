<?php

declare(strict_types=1);

namespace Varnir;

/**
 * THE ONE place a transaction's status is turned into words - the scanner's
 * lists and tx page, the web wallet and the phone's Activity all call this, so
 * a payout can never read "Confirmed" in one place and "Failed" in another.
 *
 * TWO SEPARATE IDEAS, deliberately not merged:
 *  - the row's `status` says whether the LEDGER transaction committed;
 *  - a withdrawal's `outcome` (Varnir.ConfirmWithdraw's billing record) says
 *    what happened to the L1 payout: 'sent', 'failed-on-chain' or
 *    'failed-before-inclusion'. A failed outcome is ALWAYS refunded in full on
 *    the ledger, so it reads "Failed - refunded", never "Confirmed".
 *
 * Pure and dependency-free. Ported from the TypeScript SDK's src/payout-status.ts
 * and pinned by the `payoutStatus` section of tests/vectors/core.json.
 */
final class PayoutStatus
{
    public const FAILED_REFUNDED_LABEL = "Failed \u{2014} refunded";
    public const AWAITING_REFUND_LABEL = 'Awaiting refund';
    private const REFUSED = 'The network refused this send to the recipient address (for example, a contract that does not accept coin sends)';

    public static function isOutcome(mixed $value): bool
    {
        return in_array($value, ['sent', 'failed-on-chain', 'failed-before-inclusion'], true);
    }

    /**
     * @param array{status: string, outcome?: string|null, kind?: string|null, hold?: string|null} $input
     * @return array{tone: string, label: string, detail: string|null, final: bool}
     */
    public static function of(array $input): array
    {
        $status = $input['status'] ?? null;
        $outcome = $input['outcome'] ?? null;
        $kind = $input['kind'] ?? null;
        $hold = $input['hold'] ?? null;
        // Set when the network refused the payout at the gas estimate: when it is refunded, as the reader should see it.
        $refundAt = $input['refundAt'] ?? null;

        if ($hold === 'held') {
            return [
                'tone' => 'held',
                'label' => 'Held',
                'detail' => 'The first payment to a new recipient waits 24 hours. Nothing has been sent yet.',
                'final' => false,
            ];
        }
        if ($hold === 'cancelled') {
            return ['tone' => 'cancelled', 'label' => 'Cancelled', 'detail' => 'Cancelled while held. Nothing was sent.', 'final' => true];
        }
        if (is_string($refundAt) && $refundAt !== '') {
            if ($outcome === 'failed-on-chain' || $outcome === 'failed-before-inclusion' || $status === 'failed') {
                return [
                    'tone' => 'failed',
                    'label' => self::FAILED_REFUNDED_LABEL,
                    'detail' => self::REFUSED . ', so the full amount was refunded to your balance and Varnir covered any network fee. Recorded on the ledger.',
                    'final' => true,
                ];
            }
            if ($status === 'confirmed' || $outcome === 'sent') {
                return ['tone' => 'confirmed', 'label' => 'Confirmed', 'detail' => null, 'final' => true];
            }
            return [
                'tone' => 'held',
                'label' => self::AWAITING_REFUND_LABEL,
                'detail' => self::REFUSED . '. Varnir keeps re-checking it; if it is still refused at ' . $refundAt . ', the full amount is refunded to your balance automatically.',
                'final' => false,
            ];
        }
        if ($outcome === 'failed-on-chain') {
            return [
                'tone' => 'failed',
                'label' => self::FAILED_REFUNDED_LABEL,
                'detail' => 'The payout was included on chain but failed. The full amount was refunded to your balance and Varnir covered the network fee. Recorded on the ledger.',
                'final' => true,
            ];
        }
        if ($outcome === 'failed-before-inclusion') {
            return [
                'tone' => 'failed',
                'label' => self::FAILED_REFUNDED_LABEL,
                'detail' => 'The payout never made it into a block (cancelled or expired). The full amount was refunded to your balance. Recorded on the ledger.',
                'final' => true,
            ];
        }
        if ($status === 'failed') {
            return $kind === 'withdrawal'
                ? ['tone' => 'failed', 'label' => self::FAILED_REFUNDED_LABEL, 'detail' => 'The payout failed and the full amount was refunded.', 'final' => true]
                : ['tone' => 'failed', 'label' => 'Failed', 'detail' => null, 'final' => true];
        }
        if ($status === 'confirmed' || $outcome === 'sent') {
            return ['tone' => 'confirmed', 'label' => 'Confirmed', 'detail' => null, 'final' => true];
        }

        return ['tone' => 'pending', 'label' => 'Pending', 'detail' => null, 'final' => false];
    }
}
