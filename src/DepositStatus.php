<?php

declare(strict_types=1);

namespace Varnir;

/**
 * What is known about one L1 deposit, from two independent best-effort
 * signals: has Varnir credited it, and has the chain even seen it.
 */
final class DepositStatus
{
    /** Varnir has credited it: the ledger ran the deposit's commit. */
    public const CONFIRMED = 'confirmed';
    /** The chain has it, Varnir has not credited it yet. */
    public const PENDING = 'pending';
    /**
     * Neither signal answered yes. NOT proof the deposit never happened -
     * no pull provider may cover this chain, or none could find it right
     * now. Treating 'unknown' as 'never arrived' is how a real deposit gets
     * told it does not exist.
     */
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $chain,
        public readonly string $txHash,
        public readonly string $status,
        public readonly ?string $umid,
        public readonly ?string $userStream,
        /** The independent RPC cross-check, when one answered. @var array<string, mixed>|null */
        public readonly ?array $l1,
    ) {
    }
}
