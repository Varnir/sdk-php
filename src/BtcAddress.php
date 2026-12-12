<?php

declare(strict_types=1);

namespace Varnir;

/**
 * A decoded Bitcoin address (see Bitcoin::decode).
 */
final class BtcAddress
{
    public function __construct(
        /** 'p2pkh', 'p2sh', 'p2wpkh', 'p2wsh' or 'p2tr'. */
        public readonly string $type,
        /** The hash or witness program the address commits to, as lower-case hex. */
        public readonly string $hash,
        /** The canonical form (bech32 lower-case, base58 as given). */
        public readonly string $address,
    ) {
    }
}
