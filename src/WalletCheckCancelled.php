<?php

declare(strict_types=1);

namespace Varnir;

use RuntimeException;

/**
 * A wallet check the caller cancelled (the `isCancelled` callable returned
 * true). The reference rejects with an `AbortError`; PHP has no AbortSignal,
 * so the same moments are polled through that callable instead.
 *
 * Before the credit hold nothing is charged. After it, retry with `ref`: the
 * ledger ignores a repeat hold for a ref, and the backend answers a repeat
 * ref with the stored result, never a second charge.
 */
final class WalletCheckCancelled extends RuntimeException
{
    public function __construct(public readonly ?string $ref = null)
    {
        parent::__construct('The check was cancelled.');
    }
}
