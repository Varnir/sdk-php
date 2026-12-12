<?php

declare(strict_types=1);

namespace Varnir;

/** A cancelled ledger invoice: its id and the `cancel` transaction. */
final class VarnirInvoiceCancel
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $umid,
    ) {
    }
}
