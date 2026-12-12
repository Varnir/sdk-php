<?php

declare(strict_types=1);

namespace Varnir;

/**
 * A transfer the ledger recorded instead of executing, waiting for a
 * co-signature. NO MONEY HAS MOVED and none will until a treasury key
 * confirms it.
 */
final class TransferProposal
{
    public function __construct(
        /** The proposal's own stream id - how it is confirmed or voided. */
        public readonly string $id,
        public readonly string $umid,
        /** The terms the ledger stored. These, not anything passed later, are what a confirm executes. @var array<string, mixed> */
        public readonly array $request,
        public readonly ?string $approvedBy,
        public readonly ?string $approvedAt,
        /** The hash of the key that RAISED it - the same key may not also confirm it. */
        public readonly ?string $proposedBy,
        public readonly ?string $voidedBy,
        public readonly ?string $voidedAt,
        public readonly ?string $expiresAt,
        public readonly bool $isExpired,
        /**
         * 'transfer' for an on-ledger transfer, 'payinvoice' for an invoice paid
         * from the balance (payInvoice()), 'sign' for an L1 withdrawal.
         */
        public readonly ?string $entry = null,
        /**
         * Who an on-ledger transfer credits, as stored at the raise: 'stream',
         * plus 'wallet' / 'toAddress' when named. The contract restores these
         * on confirm. Null on a withdrawal, and on a transfer proposal raised
         * before the ledger stored a recipient - void and resubmit that one.
         *
         * @var array<string, string>|null
         */
        public readonly ?array $recipient = null,
        /**
         * The shard a co-sign raise holds this proposal's tenancy fee for, in
         * escrow (`tenantFee.state` "held"): confirmTransfer() names it as
         * `$o.tenant`, as the ledger requires. Null when none is held.
         */
        public readonly ?string $tenantFeeShard = null,
        /**
         * The tenancy fee a co-sign raise holds in escrow, as the ledger stored
         * it (`state` "held" until the confirm pays it to `shard`, refunded on a
         * void or expiry). M-B: a member's tagged invoice payment raised with
         * tag-free fees on. Null when the proposal holds none.
         *
         * @var array<string, mixed>|null
         */
        public readonly ?array $tenantFee = null,
        /**
         * The invoice a `payinvoice` proposal pays, as the ledger stored it at
         * the raise: `['id' => ..., 'wallet' => ...]`. confirmTransfer() names
         * both again (`$o.invoice`, `$o.wallet`), as the ledger requires. Null on
         * any other entry; a `payinvoice` proposal without it cannot be
         * confirmed (void it and pay again).
         *
         * @var array{id: string, wallet: string}|null
         */
        public readonly ?array $invoice = null,
    ) {
    }

    /**
     * Reads a stream document as a proposal, or null when that stream is not
     * one - the ordinary send path creates streams of its own.
     *
     * @param array<string, mixed> $doc
     */
    public static function fromStream(string $id, array $doc): ?self
    {
        if (isset($doc['notFound']) || isset($doc['error']) || ($doc['requiresTreasury'] ?? null) !== true) {
            return null;
        }

        $expiresAt = is_string($doc['expiresAt'] ?? null) ? $doc['expiresAt'] : null;

        return new self(
            $id,
            (string) ($doc['umid'] ?? ''),
            is_array($doc['request'] ?? null) ? $doc['request'] : [],
            is_string($doc['approved'] ?? null) ? $doc['approved'] : null,
            is_string($doc['approvedAt'] ?? null) ? $doc['approvedAt'] : null,
            is_string($doc['proposedBy'] ?? null) ? $doc['proposedBy'] : null,
            is_string($doc['voided'] ?? null) ? $doc['voided'] : null,
            is_string($doc['voidedAt'] ?? null) ? $doc['voidedAt'] : null,
            $expiresAt,
            self::hasExpired($expiresAt),
            is_string($doc['entry'] ?? null) ? $doc['entry'] : null,
            self::recipientOf($doc['recipient'] ?? null),
            TenantTag::proposalEscrowShard($doc),
            is_array($doc['tenantFee'] ?? null) && !array_is_list($doc['tenantFee']) ? $doc['tenantFee'] : null,
            self::invoiceOf($doc['invoice'] ?? null),
        );
    }

    /**
     * The stored invoice of a `payinvoice` proposal: both `id` and `wallet`
     * strings (other fields dropped), else null.
     *
     * @return array{id: string, wallet: string}|null
     */
    private static function invoiceOf(mixed $raw): ?array
    {
        if (!is_array($raw) || !is_string($raw['id'] ?? null) || !is_string($raw['wallet'] ?? null)) {
            return null;
        }

        return ['id' => $raw['id'], 'wallet' => $raw['wallet']];
    }

    /**
     * The stored recipient, or null when absent or malformed.
     *
     * @return array<string, string>|null
     */
    private static function recipientOf(mixed $raw): ?array
    {
        if (!is_array($raw) || !is_string($raw['stream'] ?? null)) {
            return null;
        }
        $recipient = ['stream' => $raw['stream']];
        foreach (['wallet', 'toAddress'] as $field) {
            if (is_string($raw[$field] ?? null)) {
                $recipient[$field] = $raw[$field];
            }
        }

        return $recipient;
    }

    /**
     * FAILS CLOSED: a proposal with no `expiresAt` at all reads as EXPIRED.
     *
     * The same rule Varnir.CryptoTransfer's confirm branch enforces. A
     * proposal is a pre-authorised PAYMENT; one raised before expiry existed
     * carries no honest deadline to infer, and treating it as unbounded is
     * the invoice paid twice.
     *
     * THIS IS THE OPPOSITE OF LedgerKey::hasExpired, which fails OPEN, and
     * the two must never be copied onto each other. That one guards a key's
     * existence, where failing closed would report every identity as locked
     * out. Getting either backwards reads as "the control does nothing".
     *
     * Wall clock on purpose: the ledger is the real enforcement and uses its
     * consensus timestamp; this is a client-side courtesy that saves a round
     * trip.
     */
    public static function hasExpired(?string $expiresAt, ?int $nowMs = null): bool
    {
        if ($expiresAt === null || $expiresAt === '') {
            return true;
        }
        $at = strtotime($expiresAt);
        if ($at === false) {
            return true;
        }

        return ($nowMs ?? (int) round(microtime(true) * 1000)) >= $at * 1000;
    }
}
