<?php

declare(strict_types=1);

namespace Varnir;

/**
 * An L1 wallet assigned to an identity.
 *
 * The identity does NOT hold this wallet's key: it is a pool wallet whose
 * key is split across the node quorum. What the identity owns is the L2
 * balance the wallet's deposits credit.
 */
final class VarnirWallet
{
    public function __construct(
        /** The wallet's own ledger stream id. */
        public readonly string $id,
        public readonly string $address,
        /** The chain alias - 'niles', 'sep', 'tbnb'. */
        public readonly string $chain,
        /**
         * 'standard' splits the key with Shamir across the node quorum in a
         * single confidential VM; 'mpc-tss' generates it through the 2-party
         * threshold protocol instead.
         */
        public readonly string $keyMethod,
    ) {
    }

    /**
     * Builds one from a wallet-index row, or null when the row names a
     * network this SDK does not know.
     *
     * Null rather than a guess: a wallet on an unknown chain has unknown
     * decimals, and an amount scaled by a guess is a wrong payment.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): ?self
    {
        $chain = Networks::chainConfig((string) ($row['network'] ?? ''));
        if ($chain === null) {
            return null;
        }

        return new self(
            (string) ($row['id'] ?? ''),
            (string) ($row['address'] ?? ''),
            $chain->alias,
            (string) ($row['key_method'] ?? 'standard'),
        );
    }
}
