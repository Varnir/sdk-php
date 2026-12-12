<?php

declare(strict_types=1);

namespace Varnir;

/**
 * What a key added with Client::addKey may do. A role is a bundle of the
 * ledger's stake and label, so no caller needs to know either.
 *
 *  - offledger: signs only Varnir's own REST API (scoped by `scopes`); the
 *    money contracts refuse it any fund movement.
 *  - proposer:  may ask to spend but not confirm - what an agent gets. The
 *    default: a key added without a role becomes a proposer, never an owner.
 *  - verifier:  may confirm a proposal but not raise one.
 *  - dual:      raises AND confirms - the peer arrangement.
 *  - readonly:  reads only; rejected by every write path.
 *
 * NO ROLE MAY CONFIRM ITS OWN PROPOSAL. That is enforced by key hash rather
 * than by role. The identity's original onboarding key is stake 100 and is not
 * in this list: it is the one key that sends unilaterally and the only one that
 * can add or remove others, and there is no way to mint a second.
 */
enum KeyRole: string
{
    case Offledger = 'offledger';
    case Proposer = 'proposer';
    case Verifier = 'verifier';
    case Dual = 'dual';
    case Readonly = 'readonly';
}
