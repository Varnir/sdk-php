<?php

declare(strict_types=1);

namespace Varnir;

/**
 * A proposal on this identity waiting for a treasury key.
 *
 * Read off the identity's own stream, where the contract registers each one
 * as it is created. That matters: proposal streams are readable only by id
 * and nothing indexes them, so without this an approver would have to be
 * told the id out of band - which is precisely what an automated approver
 * cannot arrange.
 */
final class PendingApproval
{
    public function __construct(
        public readonly string $id,
        public readonly string $umid,
        public readonly ?string $network,
        public readonly ?string $token,
        public readonly ?string $amount,
        public readonly ?string $to,
        public readonly ?string $at,
        /** From the PROPOSAL stream, the authority on the terms - not the identity's summary. */
        public readonly ?string $expiresAt,
        public readonly bool $isExpired,
    ) {
    }
}
