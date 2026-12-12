<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\JsonObject;

/**
 * An atomic two-leg swap, and the signatures collected for it so far.
 *
 * BOTH parties are inputs, so a swap needs BOTH signatures: maker builds,
 * maker signs, taker signs, either submits. One ledger transaction settles
 * both legs or neither.
 *
 * The signatures are a separate ordered map rather than part of the
 * transaction because the transaction is what gets signed - adding a
 * signature to the thing being signed would change what the next signature
 * covers.
 *
 * Why this is a type at all: submitting an UNSIGNED swap sends an empty
 * `$sigs`, which the ledger refuses in a way that reads like a key problem.
 * Keeping the signatures here, and refusing to submit without any, makes
 * that step hard to skip rather than easy to forget.
 */
final class SwapTx
{
    /** @var array<string, string> stream id => signature, in signing order */
    private array $sigs = [];

    public function __construct(public readonly JsonObject $tx)
    {
    }

    /** Adds one party's signature. */
    public function sign(string $identity, string $signature): self
    {
        $this->sigs[$identity] = $signature;

        return $this;
    }

    public function isSigned(): bool
    {
        return $this->sigs !== [];
    }

    /** @return array<string, string> */
    public function sigs(): array
    {
        return $this->sigs;
    }
}
