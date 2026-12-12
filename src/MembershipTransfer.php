<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\JsonObject;

/** A built, unsigned tenant-tagged transfer: see TenantTag::buildMembershipTransfer. */
final class MembershipTransfer
{
    public function __construct(
        /** The unsigned `$tx`, in the exact key order that is signed. */
        public readonly JsonObject $tx,
        public readonly string $shardId,
        /**
         * The fee the tag carries as maxFee (in the transfer's own asset),
         * amount + fee, and for a sub-tenant the base/overlay split.
         *
         * @var array{fee: string, total: string, base?: string, overlay?: string}
         */
        public readonly array $quote,
        /** The entry-node label: the tenant family root (the parent's id for a sub-tenant). */
        public readonly string $entryLabel,
    ) {
    }
}
