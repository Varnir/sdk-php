<?php

declare(strict_types=1);

namespace Varnir;

/**
 * What a transfer actually did.
 *
 * A SEND CAN SUCCEED WITHOUT MOVING MONEY. Over the signing key's co-sign
 * threshold the ledger records a proposal instead of executing, and nothing
 * is thrown either way. Treating "no exception" as "money moved" reports a
 * payment that has not happened - so this type makes the caller look.
 */
final class SendResult
{
    public function __construct(
        public readonly string $umid,
        /** True only when the money actually moved. */
        public readonly bool $settled,
        /**
         * True when the transfer is waiting for a co-signature. NO MONEY HAS
         * MOVED and none will until a different key confirms it.
         */
        public readonly bool $held,
        /**
         * The proposal the ledger wrote instead of executing, when it wrote
         * one. Confirm or void it by its id.
         */
        public readonly ?TransferProposal $proposal = null,
        /**
         * Which settlement path Client::send() actually took: 'ledger' when
         * the recipient was a Varnir identity or an address of a Varnir
         * wallet (moved by transferOnLedger, no L1 gas), 'l1' when it went
         * out over the chain (the pre-existing withdrawal path). See
         * Settlement.
         *
         * Null because transferOnLedger() called directly (not through
         * send()) does not set it - only send()'s own result is guaranteed
         * to carry this.
         */
        public readonly ?string $settledOn = null,
        /**
         * The payout speed this L1 withdrawal asked for: send()'s $speed, or
         * PayoutSpeed::Economy when the caller omitted it. Set only on an L1
         * withdrawal that actually went out - null on a ledger settlement
         * (no payout to speed up) and on a held transfer or proposal
         * (nothing went out; the speed is not carried into the proposal, and
         * confirmTransfer() does not record one).
         *
         * Not acted on yet: every withdrawal goes out immediately and is
         * charged at the Standard rate whatever this says.
         */
        public readonly ?PayoutSpeed $speed = null,
        /**
         * Whether Varnir's API stored the speed choice. Set only when the
         * caller passed $speed EXPLICITLY - an omitted speed is the default
         * and is sent nowhere, so this stays null. True when the API answered
         * 2xx (including "already recorded": the first choice for a umid
         * wins). False when it could not be recorded: the API was
         * unreachable or refused it, no apiBaseUrl was configured, or this
         * client's key is not the identity's own onboarding key (the route
         * only accepts that key).
         *
         * FALSE NEVER MEANS THE SEND FAILED. The money already moved; only
         * the record of a preference nothing charges on yet is missing.
         */
        public readonly ?bool $speedRecorded = null,
        /**
         * Set only on a tenant-tagged transfer (transferOnLedger with
         * `tenant`): the tenant shard the transfer wrote, and the fee quote
         * it signed as maxFee (`fee`, `total` = amount + fee, and for a
         * sub-tenant `base` and `overlay`).
         *
         * @var array{shardId: string, quote: array{fee: string, total: string, base?: string, overlay?: string}}|null
         */
        public readonly ?array $tenant = null,
        /**
         * Set when the ledger accepted and DEBITED the payment but is
         * HOLDING it for 24 hours: the new-recipient protection, because this
         * identity has never paid this recipient before
         * (the new-recipient hold design). Like a proposal, the umid is
         * real and the transaction succeeded - but nothing has reached the
         * recipient yet. Check this too before telling anyone the money is
         * on its way.
         *
         * Set on an L1 withdrawal (settledOn 'l1', hold kind 'l1') and on a
         * ledger transfer (settledOn 'ledger', hold kind 'l2'). The owner is
         * emailed a cancel link and a speed-up code; Client::speedUpTransfer
         * releases it at once with the owner key, Client::cancelHeldTransfer
         * puts the amount back, and Client::waitForTransfer refuses a held
         * payment with WITHDRAWAL_HELD rather than polling for a day.
         *
         * Never set while Varnir.CryptoTransfer's hold kill switch is off.
         */
        public readonly ?TransferHold $hold = null,
    ) {
    }
}
