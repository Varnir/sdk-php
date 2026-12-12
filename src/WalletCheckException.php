<?php

declare(strict_types=1);

namespace Varnir;

/**
 * A wallet-check failure (`checkWallet` and its companions). A
 * VarnirException, so `errorCode` branches as usual - but it also says what to
 * DO about it.
 *
 * The reference has a class per code (WalletCheckNotEnabledError,
 * InsufficientCreditsError ...); here one class carries the code, and the
 * fields that only some of them have are null on the others.
 *
 * `retry` is one of:
 *  - 'same-ref'  retry `checkWallet(..., ref: $e->ref)`; never charges twice.
 *  - 'new-quote' start again without a ref (nothing was charged).
 *  - 'later'     wait (`retryAfterMs` when known), then retry.
 *  - 'never'     not retryable as is (fund the account, change plan, fix the request).
 *
 * `retryable` is true for 'same-ref' and 'later': it means "retry with the
 * same ref (or after the wait)", which the ref makes safe. VarnirException's
 * own rule (NODE_UNREACHABLE only) is about resending signed bytes, which this
 * is not.
 */
class WalletCheckException extends VarnirException
{
    public const RETRY_SAME_REF = 'same-ref';
    public const RETRY_NEW_QUOTE = 'new-quote';
    public const RETRY_LATER = 'later';
    public const RETRY_NEVER = 'never';

    /** The HTTP status, when the backend answered. */
    public readonly ?int $status;

    /** The backend's own `error` code (e.g. `quote_expired`), or a client-side one (`malformed_response`, `ledger`, `network`, `chain_read`). */
    public readonly ?string $serverCode;

    /** The idempotency key of the attempt, once a quote was issued. */
    public readonly ?string $ref;

    public readonly string $retry;

    public readonly ?int $retryAfterMs;

    /**
     * UPLOAD_REJECTED only: the backend's validation errors or spot-check
     * reasons, when given.
     *
     * @var list<string>
     */
    public readonly array $reasons;

    /** CHARGE_PENDING only: the check's id and its stored result. */
    public readonly ?string $id;

    /** @var array<string, mixed>|null */
    public readonly ?array $result;

    /** PRICE_TOO_HIGH only. */
    public readonly ?int $price;

    public readonly ?int $maxPrice;

    /**
     * @param array{status?: int|null, serverCode?: string|null, ref?: string|null, retry?: string, retryAfterMs?: int|null,
     *              reasons?: list<string>, id?: string|null, result?: array<string, mixed>|null, price?: int|null, maxPrice?: int|null} $details
     */
    public function __construct(ErrorCode $code, string $message, array $details = [])
    {
        $retry = $details['retry'] ?? self::RETRY_NEVER;
        parent::__construct($code, $message, retryable: $retry === self::RETRY_SAME_REF || $retry === self::RETRY_LATER);
        $this->status = $details['status'] ?? null;
        $this->serverCode = $details['serverCode'] ?? null;
        $this->ref = $details['ref'] ?? null;
        $this->retry = $retry;
        $this->retryAfterMs = $details['retryAfterMs'] ?? null;
        $this->reasons = $details['reasons'] ?? [];
        $this->id = $details['id'] ?? null;
        $this->result = $details['result'] ?? null;
        $this->price = $details['price'] ?? null;
        $this->maxPrice = $details['maxPrice'] ?? null;
    }
}
