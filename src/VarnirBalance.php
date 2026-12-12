<?php

declare(strict_types=1);

namespace Varnir;

/**
 * One balance on this identity's own ledger stream: a network and a token
 * (or the network's native coin), with what is spendable of it.
 *
 * L2, not L1: this is the ledger's own book-keeping, the running totals
 * Varnir.Deposit maintains as deposits are credited, already summed across
 * however many wallets fed them.
 */
final class VarnirBalance
{
    public function __construct(
        /** The network's alias ('niles', 'sep'), or null when this SDK build does not know the ledger code. */
        public readonly ?string $chain,
        /** The token's L2 partition key (its normalised contract address), or null for the network's native coin. */
        public readonly ?string $token,
        /** The ticker the registry (or the legacy table) knows it by; the raw key when neither does. */
        public readonly string $symbol,
        /** Smallest units, exactly as the ledger stores them. */
        public readonly string $raw,
        /** A human decimal string, or null when the scale is unknown. */
        public readonly ?string $amount,
        public readonly ?int $decimals,
        /**
         * Smallest units this identity has committed to its OWN open resting
         * orders on this partition (advisory; see $reservedKnown).
         */
        public readonly string $reserved,
        /** raw minus reserved, floored at 0. */
        public readonly string $available,
        /**
         * False when the order book could not be read, so `reserved` is not
         * evidence of anything: raw is still exact, available is not.
         */
        public readonly bool $reservedKnown,
        /** Smallest units held for this identity's APPROVED orders (`orderHold`); already out of `raw`. */
        public readonly string $held,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'chain' => $this->chain,
            'token' => $this->token,
            'symbol' => $this->symbol,
            'raw' => $this->raw,
            'amount' => $this->amount,
            'decimals' => $this->decimals,
            'reserved' => $this->reserved,
            'available' => $this->available,
            'reservedKnown' => $this->reservedKnown,
            'held' => $this->held,
        ];
    }
}
