<?php

declare(strict_types=1);

namespace Varnir;

/**
 * What Client::placeOrder (and proposeOrder) did with a signed order.
 *
 * Check `status`, the way you check a send for a proposal:
 *  - 'posted': the order is on every gateway's book and can trade on this
 *    key's own signature.
 *  - 'awaiting_approval': it needs a second key's approval first, and has been
 *    raised as a proposal (`proposal` is its stream id, what
 *    Client::approveOrder takes). Nothing is held or moved yet.
 */
final class PlacedOrder
{
    public const POSTED = 'posted';
    public const AWAITING_APPROVAL = 'awaiting_approval';

    public function __construct(
        public readonly SignedOrder $order,
        public readonly string $status,
        /** The proposal stream id; set only when awaiting approval. */
        public readonly ?string $proposal = null,
        /** The proposing transaction's umid; set only when awaiting approval. */
        public readonly ?string $umid = null,
        /** When the proposal stops being approvable (ISO), if the ledger said. */
        public readonly ?string $expiresAt = null,
    ) {
    }
}
