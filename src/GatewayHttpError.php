<?php

declare(strict_types=1);

namespace Varnir;

use RuntimeException;

/**
 * A gateway GET answering with a non-2xx status, carrying that status so a
 * caller can tell "this gateway said 404" from any other failure without
 * inspecting getMessage(). Thrown only by Transport::getChecked.
 *
 * Mirrors the reference's GatewayHttpError (the TypeScript SDK's src/
 * gateway-get.ts) - a plain exception rather than a VarnirException: this is
 * a transport-level distinction (Client::send's routing lookup needing to
 * tell "not a Varnir address" from a real outage), not a ledger rejection
 * with a stable ErrorCode.
 */
final class GatewayHttpError extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
    ) {
        parent::__construct($message);
    }
}
