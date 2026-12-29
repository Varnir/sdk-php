<?php

declare(strict_types=1);

namespace Varnir;

use RuntimeException;

/**
 * A Varnir failure carrying a stable code.
 *
 * The property is `errorCode`, not `code`: \Exception already defines an int
 * `$code`, and PHP refuses to redeclare it as a readonly enum. Naming it
 * around that is better than dropping readonly or shadowing a built-in.
 */
class VarnirException extends RuntimeException
{
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
        /**
         * True when the same call may be made again without checking
         * anything: a read nobody answered, or a failure before anything was
         * sent. False on NODE_UNREACHABLE from a submitted write: a node may
         * have committed it and lost the reply, and calling again signs a
         * new transaction, which can pay twice.
         */
        public bool $retryable = false,
        /**
         * Set only when $errorCode is ErrorCode::RepeatPayment: the prior
         * payment's umid and ISO time, parsed from the refusal message.
         * Null otherwise.
         */
        public readonly ?string $priorUmid = null,
        public readonly ?string $priorAt = null,
        /**
         * True when this came from `Transport::submitEnvelope`'s node
         * failover and an EARLIER node in the same call failed at the
         * transport level (a connect error, timeout, or an unreadable/
         * non-JSON reply) before this rejection arrived. That earlier node
         * may have COMMITTED the transaction and only lost the reply, in
         * which case this rejection may be the next node refusing a
         * duplicate or a now-stale stream position - the money may already
         * have moved. A caller must then treat the outcome as unknown, not
         * as a clean refusal it can edit and retry.
         *
         * Also true, with no transport failure, for an answer that does not
         * say whether the transaction committed: "Result not confirmed",
         * "Transaction Expired", "Transaction Exists", "Could not check
         * whether ...", no commits with no errors, or a reply with no
         * `$summary`.
         */
        public readonly bool $afterTransportFailure = false,
        /**
         * Set only when $errorCode is ErrorCode::OutcomeUnknown: the
         * transaction that committed but whose result was not yet readable.
         */
        public readonly ?string $committedUmid = null,
        /**
         * Set only when $errorCode is ErrorCode::IdentityRecovered: the
         * successor identity id the rejection names.
         */
        public readonly ?string $newIdentity = null,
        /**
         * Set only when $errorCode is ErrorCode::WithdrawalHeld: when the
         * hold ends by itself (ISO), and the hold's id when it is known.
         */
        public readonly ?string $holdUntil = null,
        public readonly ?string $holdId = null,
        /**
         * Set only when $errorCode is ErrorCode::PlanLimit: the refusal's
         * facts (see PlanLimits::parse).
         *
         * @var array<string, mixed>|null
         */
        public readonly ?array $planLimit = null,
        /** The underlying failure (e.g. a gateway read that failed), as getPrevious(). */
        ?\Throwable $previous = null,
        /**
         * Set only by Client::createInvoice, and only where THE SDK computed it: the next free
         * invoice amount of a refused (`onAmountTaken: 'refuse'`) clash, worked out locally from
         * an agreed read of the wallet. NEVER taken from node or scanner text, and never set by
         * Errors::fromRejection, so every other error carries null.
         */
        public readonly ?string $nextFreeAmount = null,
        /**
         * The wallet this call claimed before it failed: it belongs to the identity, so use it
         * (createInvoice: as `walletId` on the retry), do not claim another.
         */
        public ?string $walletId = null,
        /**
         * Set by Client::createInvoice on ALREADY_SETTLED when a retry token's create was
         * refused as "Transaction Exists" and the invoice it made is paid, cancelled or
         * expired now: that invoice's ledger id (a new invoice needs a new fixedExpireAt).
         */
        public readonly ?string $invoiceId = null,
        /**
         * The transaction to look up, when an undecided answer names it (the
         * new umid when the node resent it under one). Not finding it does
         * not prove that nothing committed.
         */
        public readonly ?string $umid = null,
        /**
         * Every error the node gave with a rejection, in its order.
         *
         * @var list<string>
         */
        public readonly array $errors = [],
    ) {
        parent::__construct($errorCode->value . ': ' . $message, 0, $previous);
    }

    /**
     * Sets $retryable on a transport failure, for the callers that know
     * whether repeating the call is safe. Any other error is unchanged.
     *
     * @internal
     */
    public function repeatSafe(bool $safe): static
    {
        if ($this->errorCode === ErrorCode::NodeUnreachable) {
            $this->retryable = $safe;
        }

        return $this;
    }

    public function isPolicy(): bool
    {
        return $this->errorCode->isPolicy();
    }
}
