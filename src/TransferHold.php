<?php

declare(strict_types=1);

namespace Varnir;

/**
 * A payment the ledger accepted and debited but is HOLDING for 24 hours
 * because it is this identity's first payment to that recipient (the
 * new-recipient protection, the new-recipient hold design).
 *
 * Like a proposal, the umid of such a send is real and the transaction
 * succeeded - but nothing has reached the recipient yet. See
 * SendResult::$hold.
 */
final class TransferHold
{
    public const STATE_HELD = 'held';
    public const STATE_RELEASED_EARLY = 'released-early';
    public const STATE_CANCELLED = 'cancelled';
    public const STATE_RELEASED = 'released';

    public function __construct(
        /**
         * The hold's own stream id: the `l1.presign` for a withdrawal, the
         * `l2.hold` for a ledger transfer. What Client::speedUpTransfer and
         * Client::cancelHeldTransfer take.
         */
        public readonly string $id,
        /** ISO instant the hold ends by itself, on the ledger's consensus clock. */
        public readonly string $until,
        /**
         * held | released-early | cancelled | released. "released" is
         * implicit on the ledger (its own state still says held); it is
         * worked out here from the clock.
         */
        public readonly string $state,
        /**
         * Whether the owner was emailed the cancel link and speed-up code:
         * true once the gateway recorded the send, null when not known yet.
         * The ledger never records "no email on file", so false never comes
         * from here.
         */
        public readonly ?bool $emailed,
        /** 'l1' for an on-chain withdrawal, 'l2' for a transfer on the Varnir ledger. */
        public readonly string $kind,
        /** Wrong speed-up codes left before speed-up locks for good (5 in all). */
        public readonly int $attemptsLeft,
        public readonly string $reason = 'new-address',
    ) {
    }

    /** @return array{id: string, until: string, state: string, reason: string, emailed: bool|null, kind: string, attemptsLeft: int} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'until' => $this->until,
            'state' => $this->state,
            'reason' => $this->reason,
            'emailed' => $this->emailed,
            'kind' => $this->kind,
            'attemptsLeft' => $this->attemptsLeft,
        ];
    }
}
