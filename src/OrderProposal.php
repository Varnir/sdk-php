<?php

declare(strict_types=1);

namespace Varnir;

/**
 * An order proposal, read off its own `swap.order-proposal` stream - the
 * authority on its terms (treasury trading design,
 * the treasury trading design, section 5.14).
 *
 * An order that needs a second key's approval is raised with Varnir.Swap
 * `proposeOrder`, approved with `approveOrder` (which moves the order's whole
 * give out of the balance into `orderHold[orderHash]` on the identity's own
 * stream) and then settles from that hold.
 */
final class OrderProposal
{
    public function __construct(
        /** The proposal's stream id - what approveOrder and voidOrderProposal take. */
        public readonly string $id,
        /** The identity the order is for. */
        public readonly string $identity,
        /**
         * The order as the proposal carries it: the same signed shape
         * createOrder makes.
         *
         * @var array<string, mixed>
         */
        public readonly array $order,
        /** The order signature, by the proposing key. */
        public readonly string $sig,
        public readonly string $orderHash,
        /** The hash of the key that raised it. The approver must be a different key. */
        public readonly ?string $proposedBy,
        /** When it was raised (the ledger's consensus time), as stored. */
        public readonly ?string $at,
        /** When it stops being approvable, as an absolute ISO instant. */
        public readonly ?string $expiresAt,
        /**
         * Whether it can no longer be approved: past `expiresAt` (a missing
         * one reads as expired, as Varnir.Swap reads it) or past
         * `order.expire`.
         */
        public readonly bool $isExpired,
        /** The approving transaction's umid, else null. */
        public readonly ?string $approved,
        public readonly ?string $approvedAt,
        /** The hash of the key that approved it, else null. */
        public readonly ?string $approvedBy,
        /** The voiding transaction's umid, else null. */
        public readonly ?string $voided,
        public readonly ?string $voidedAt,
        public readonly ?string $voidedBy,
    ) {
    }
}
