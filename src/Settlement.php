<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Where Client::send() settles a payment. The zero-effort choice is Auto:
 * a caller that never mentions this settles on the ledger (no L1 gas)
 * whenever the recipient can be reached that way, and falls back to L1 only
 * when it cannot.
 *
 * See Client::send()'s own doc comment for the exact rule per case - this
 * enum only names the three modes, the same three the reference client's
 * SendOptions.settlement documents.
 */
enum Settlement: string
{
    /**
     * Settle on the ledger when `to` is a Varnir identity, or an address of
     * a Varnir wallet whose owner can still be credited; otherwise fall back
     * to the L1 path. A lookup outage, or a wallet whose owner was recovered
     * to a successor identity, also falls back here - Auto never blocks a
     * payment on the ledger route not being available.
     */
    case Auto = 'auto';

    /**
     * Always withdraw over the chain, exactly as send() always did before
     * this enum existed. The address lookup is never even attempted.
     */
    case L1 = 'l1';

    /**
     * Only ever settle on the ledger; refuse (VALIDATION, nothing sent)
     * rather than fall back to L1, including on a lookup failure or a
     * recovered-identity refusal.
     */
    case Ledger = 'ledger';
}
