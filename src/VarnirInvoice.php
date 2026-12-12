<?php

declare(strict_types=1);

namespace Varnir;

/**
 * An invoice created ON THE LEDGER by Client::createInvoice (every field is
 * filled). The payer pays exactly `amount` to `address`.
 */
final class VarnirInvoice
{
    public function __construct(
        /** sha256(umid . "invoice"), hex. */
        public readonly string $id,
        /** The hosted page's path on the API origin (`/pay/<id>`). */
        public readonly string $path,
        /** The hosted page's URL (API base + path). */
        public readonly string $url,
        /**
         * The one wallet the invoice is paid to, from the agreed ledger state.
         *
         * @var list<VarnirWallet>
         */
        public readonly array $wallets,
        /** The address the payer pays into: the LEDGER's address of the wallet, never the gateway's listing. */
        public readonly string $address,
        /** The chain alias ('niles') the invoice is on. */
        public readonly string $chain,
        /** '#native' or the token's address, as the ledger keys it. */
        public readonly string $token,
        /**
         * What the invoice asks, as a human decimal and in raw units. When the requested
         * amount was already open on the wallet and onAmountTaken allowed it, this is the
         * NEXT FREE amount, not the one asked for: `amountAdjusted` says so, and the payer
         * must pay exactly this.
         */
        public readonly string $amount,
        public readonly string $rawAmount,
        public readonly bool $amountAdjusted,
        /** The invoice's wallet stream id. */
        public readonly string $walletId,
        /** The invoice's expiry, ms since the epoch. */
        public readonly int $expiresAt,
        /** The `create` transaction that made it (the invoice id derives from it). */
        public readonly ?string $umid,
        /**
         * Whether the scanner holds the display copy (name, description, reference, webhook
         * URL). False means the invoice EXISTS on the ledger and is payable, but the scanner
         * would not take its display copy: `registrationError` says why; fix it and call
         * Client::registerInvoice (never create the invoice again).
         */
        public readonly bool $registered = true,
        public readonly ?string $registrationError = null,
        /**
         * A tenancy (member-signed) invoice: `['id' => tenancy id, 'shardId' => the member's
         * shard, 'fees' => the fee terms signed into it]`; null for a hub invoice.
         *
         * @var array{id: string, shardId: string, fees: array<string, mixed>}|null
         */
        public readonly ?array $tenant = null,
    ) {
    }

    /** A copy with the scanner's own path and URL, or marked unregistered. */
    public function with(?string $path = null, ?string $url = null, ?bool $registered = null, ?string $registrationError = null): self
    {
        return new self(
            $this->id,
            $path ?? $this->path,
            $url ?? $this->url,
            $this->wallets,
            $this->address,
            $this->chain,
            $this->token,
            $this->amount,
            $this->rawAmount,
            $this->amountAdjusted,
            $this->walletId,
            $this->expiresAt,
            $this->umid,
            $registered ?? $this->registered,
            $registrationError ?? $this->registrationError,
            $this->tenant,
        );
    }
}
