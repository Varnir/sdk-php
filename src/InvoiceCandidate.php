<?php

declare(strict_types=1);

namespace Varnir;

/**
 * A wallet an invoice may be paid to, with its LEDGER state read lazily (one
 * wallet at a time) and bound to this identity and chain before anything is
 * signed for it. Internal to Client::createInvoice.
 *
 * @internal
 */
final class InvoiceCandidate
{
    /** True once the ledger state has been read and checked. */
    public bool $loaded = false;

    /** The agreed ledger document, or null (unreadable, or agreed absent). @var array<string, mixed>|null */
    public ?array $state = null;

    /** Why the agreed ledger state does not bind this wallet to this identity and chain (null when it does). */
    public ?string $problem = null;

    /** The read FAILED (no agreeing nodes): an outage, as opposed to nodes agreeing the wallet does not exist. */
    public bool $unreadable = false;

    /** The read's own reason when it failed. */
    public string $why = '';

    public function __construct(
        public readonly string $id,
        /** The pay-to address: the gateway's listing until the ledger state is read, then the ledger's. */
        public string $address,
        /** The wallet as it is returned (its address is replaced by the ledger's once bound). */
        public VarnirWallet $wallet,
        /** True for a wallet this call has just claimed: the ledger may not show it yet. */
        public readonly bool $claimed = false,
    ) {
    }
}
