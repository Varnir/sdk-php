<?php

declare(strict_types=1);

namespace Varnir;

/**
 * An order proposal waiting for an approving key, as summarised on the
 * identity's own stream and checked against the proposal stream itself.
 */
final class PendingOrderApproval
{
    public function __construct(
        /** The proposal's stream id. */
        public readonly string $id,
        public readonly string $orderHash,
        /** @var array<string, mixed> */
        public readonly array $give,
        /** @var array<string, mixed> */
        public readonly array $want,
        /** The order's own expiry, ms since epoch. */
        public readonly ?int $expire,
        public readonly ?string $proposedBy,
        public readonly ?string $at,
        public readonly ?string $expiresAt,
        public readonly bool $isExpired,
    ) {
    }
}
