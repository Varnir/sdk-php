<?php

declare(strict_types=1);

namespace Varnir;

/**
 * One network Varnir settles on, as the ledger names it.
 */
final class Chain
{
    public function __construct(
        public readonly string $alias,
        /**
         * What the ledger and the contracts use. Case is significant and NOT
         * uniform - "TRX-NILE" is upper, "tBNB" is mixed - so it is stored
         * rather than derived from the alias.
         */
        public readonly string $ledgerCode,
        /**
         * Which pregenerated wallet pool a claim draws from. Keyed by key
         * FAMILY, not by chain: every EVM chain draws from the same 'eth'
         * pool, because one secp256k1 keypair is a valid address on all of
         * them.
         */
        public readonly string $poolSymbol,
        public readonly int $nativeDecimals,
        public readonly string $nativeSymbol,
        /**
         * Held back from a native-asset send so the resulting L1 transaction
         * can pay for itself, in smallest units.
         */
        public readonly string $nativeSendGasReserve,
    ) {
    }
}
