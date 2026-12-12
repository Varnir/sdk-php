<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Reading an identity's tenant membership record (`tm` on its stream).
 *
 * Ported from the TypeScript SDK's src/tenant-membership.ts.
 */
final class TenantMembership
{
    /**
     * The tenant master stream id a membership record names (`m`), or null
     * for an older record without one, a malformed value, or no record. Pass
     * the `tm` field of an identity stream (getIdentityStream()), not the
     * whole stream.
     */
    public static function masterOf(mixed $tm): ?string
    {
        if (!is_array($tm) || array_is_list($tm)) {
            return null;
        }
        $m = $tm['m'] ?? null;

        return is_string($m) && preg_match('/^[0-9a-f]{64}\z/', $m) === 1 ? $m : null;
    }
}
