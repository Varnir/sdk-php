<?php

declare(strict_types=1);

namespace Varnir;

/**
 * An invoice paid from a ledger balance (`payinvoice`), as Client::payInvoice reports it.
 *
 * `held`: the new-recipient hold took the payment (debited, the invoice reserved; `hold` names it,
 * cancelHeldTransfer returns it). `proposal`: the payment was over a co-sign or treasury threshold,
 * nothing moved and a proposal awaits its confirmers.
 */
final class VarnirInvoicePayment
{
    public function __construct(
        public readonly string $invoiceId,
        public readonly string $umid,
        public readonly bool $held = false,
        public readonly ?TransferHold $hold = null,
        public readonly ?TransferProposal $proposal = null,
        /**
         * About the most the invoice's tenancy takes from the amount (`s`, the invoice's snapshot terms; "0"
         * for a hub or malformed invoice). The ledger takes the lower of the snapshot and the tenancy's
         * current rule, so usually less; it is fee-free when the creator has left or the tenancy is
         * suspended. The merchant receives amount - s.
         */
        public readonly string $serviceFee = '0',
        /** The payer's own tenancy fee `t`, debited on top of the amount (the tag's maxFee; "0" untagged). */
        public readonly string $payerFee = '0',
        /**
         * The tenancy shards the payment writes: the invoice creator's (`invoice`) and the member payer's own (`payer`).
         *
         * @var array{invoice?: string, payer?: string}
         */
        public readonly array $shardIds = [],
    ) {
    }
}
