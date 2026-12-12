<?php

declare(strict_types=1);

namespace Varnir;

/**
 * One side of an order or a swap, in the terms a caller has them: a chain, a
 * human decimal amount, and the token's L1 contract address for anything but
 * the chain's native asset.
 *
 * The scaling to smallest units happens inside the client, against the
 * registry, because that is the only place the token's decimals are known.
 */
final class OrderLeg
{
    public function __construct(
        /** The chain alias ('niles') or its ledger code ('TRX-NILE'). */
        public readonly string $chain,
        /** A human decimal STRING. There is deliberately no float overload. */
        public readonly string $amount,
        /** The token's L1 contract address. Omit for the chain's native asset. */
        public readonly ?string $token = null,
    ) {
    }
}
