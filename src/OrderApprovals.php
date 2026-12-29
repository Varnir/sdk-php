<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Approved exchange orders (treasury trading design,
 * the treasury trading design, sections 5 and
 * 5.14): Varnir.Swap's propose / approve / void / release, with the order
 * signed off-ledger as createOrder does.
 *
 * Composed into Client. An order that needs a second key's approval is raised
 * with proposeOrder, approved with approveOrder (which moves the order's whole
 * give out of the balance into `orderHold[orderHash]` on the identity's own
 * stream) and then settles from that hold.
 */
trait OrderApprovals
{
    /**
     * Signs an order and places it: posted to every gateway's book when it can
     * trade on this key's own signature, or raised for approval
     * (proposeOrder) when it needs a second key's - in the same way send()
     * reports a held transfer. Check `status`. Whether approval is needed is
     * read from this identity's state and this key's policy; the contract
     * stays the authority.
     *
     * When this client judged that no approval was needed but the gateways
     * refuse the order with APPROVAL_REQUIRED (state changed between the read
     * and the post, say), it raises THAT signed order for approval once and
     * returns awaiting_approval. It does not retry again after that. The same
     * when one gateway asked for approval and another did not answer: the
     * proposal names the same order, so it settles once whatever that one
     * booked.
     */
    public function placeOrder(OrderLeg $give, OrderLeg $want, int $expireMs, ?string $salt = null): PlacedOrder
    {
        if ($this->orderNeedsApprovalFor($give)) {
            return $this->proposeOrder($give, $want, $expireMs, $salt);
        }
        $signed = $this->createOrder($give, $want, $expireMs, $salt);
        try {
            $this->postOrder($signed);
        } catch (VarnirException $e) {
            if ($e->errorCode === ErrorCode::TreasuryGated) {
                return $this->submitOrderProposal($signed);
            }
            $refusal = $e->getPrevious();
            if ($refusal instanceof VarnirException && $refusal->errorCode === ErrorCode::TreasuryGated) {
                try {
                    return $this->submitOrderProposal($signed);
                } catch (VarnirException $proposal) {
                    // A refused proposal does not settle whether the order is on a book.
                    throw $proposal->errorCode === ErrorCode::OutcomeUnknown ? $proposal : $e;
                }
            }
            throw $e;
        }

        return new PlacedOrder($signed, PlacedOrder::POSTED);
    }

    /** Whether this key's order giving `$give` needs a second key's approval (OrderProposals::needsApproval). */
    private function orderNeedsApprovalFor(OrderLeg $give): bool
    {
        $leg = $this->resolveAssetLeg($give->chain, $give->token, $give->amount, 'order give');
        // The reference reads the authorities and the identity state together
        // (Promise.all): both are asked for, and a failure of the first is what
        // is reported - so the state is read even when the authorities cannot be.
        $keysError = null;
        $own = null;
        try {
            $own = $this->ownLedgerKey();
        } catch (\Throwable $e) {
            $keysError = $e;
        }
        $stream = $this->getIdentityStream();
        if ($keysError !== null) {
            throw $keysError;
        }
        if ($own === null) {
            return false;
        }

        return OrderProposals::needsApproval($stream, ['stake' => $own->stake, 'policy' => $own->policy], $leg);
    }

    /**
     * Raises an order for approval (Varnir.Swap `proposeOrder`): signs it as
     * createOrder does and records it on the ledger as a proposal. Moves and
     * holds nothing. The order's expireMs must be at most 7 days away; the
     * proposal itself can be approved for 24 hours.
     */
    public function proposeOrder(OrderLeg $give, OrderLeg $want, int $expireMs, ?string $salt = null): PlacedOrder
    {
        $this->requireOption($this->swapContract, 'swapContract', 'proposing orders');

        return $this->submitOrderProposal($this->createOrder($give, $want, $expireMs, $salt));
    }

    /** Submits Varnir.Swap `proposeOrder` for an order this client has already signed. */
    private function submitOrderProposal(SignedOrder $signed): PlacedOrder
    {
        $contract = $this->requireOption($this->swapContract, 'swapContract', 'proposing orders');
        $response = $this->submitTx($this->buildTx($contract, 'proposeOrder', [
            // The proposing key signs both the order and this transaction;
            // the contract requires the two to be the same key.
            '$i' => ['maker' => ['$stream' => $this->identity, 'order' => $signed->order, 'sig' => $signed->sig]],
        ]), 'order proposal');

        $reply = null;
        $responses = $response['raw']['$responses'] ?? [];
        foreach (is_array($responses) ? $responses : [] as $candidate) {
            if (is_array($candidate) && is_string($candidate['proposal'] ?? null)) {
                $reply = $candidate;
                break;
            }
        }
        $newStreams = $response['raw']['$streams']['new'] ?? [];
        $proposal = $reply['proposal'] ?? (is_array($newStreams) && is_array($newStreams[0] ?? null) && is_string($newStreams[0]['id'] ?? null) ? $newStreams[0]['id'] : null);
        if ($proposal === null || $proposal === '') {
            throw new VarnirException(
                ErrorCode::OutcomeUnknown,
                "Order proposal {$response['umid']} COMMITTED, but the ledger named no proposal stream. Do NOT resend: "
                . 'check listPendingOrderApprovals() once the gateways catch up.',
                committedUmid: $response['umid'],
            );
        }

        return new PlacedOrder(
            $signed,
            PlacedOrder::AWAITING_APPROVAL,
            $proposal,
            $response['umid'],
            is_string($reply['expiresAt'] ?? null) ? $reply['expiresAt'] : null,
        );
    }

    /** An order proposal by its stream id, or null when that stream is not one. */
    public function getOrderProposal(string $id): ?OrderProposal
    {
        return OrderProposals::fromDoc($id, $this->readStreamDoc($id));
    }

    /**
     * Order proposals on this identity waiting for an approving key. Read off
     * the identity's own `pendingOrderApprovals` and checked against each
     * proposal stream, so one already approved or voided is not reported.
     *
     * @return list<PendingOrderApproval>
     */
    public function listPendingOrderApprovals(): array
    {
        $stream = $this->getIdentityStream();
        $pending = is_array($stream['pendingOrderApprovals'] ?? null) ? $stream['pendingOrderApprovals'] : [];
        $approvals = [];
        foreach ($pending as $id => $summary) {
            try {
                $proposal = $this->getOrderProposal((string) $id);
            } catch (\Throwable) {
                $proposal = null;
            }
            if ($proposal === null || $proposal->approved !== null || $proposal->voided !== null) {
                continue;
            }
            $summary = is_array($summary) ? $summary : [];
            $expire = $proposal->order['expire'] ?? null;
            $approvals[] = new PendingOrderApproval(
                (string) $id,
                $proposal->orderHash,
                is_array($summary['give'] ?? null) ? $summary['give'] : (is_array($proposal->order['give'] ?? null) ? $proposal->order['give'] : []),
                is_array($summary['want'] ?? null) ? $summary['want'] : (is_array($proposal->order['want'] ?? null) ? $proposal->order['want'] : []),
                (is_int($expire) || is_float($expire) || (is_string($expire) && is_numeric($expire))) ? (int) $expire : null,
                $proposal->proposedBy,
                $proposal->at,
                $proposal->expiresAt,
                $proposal->isExpired,
            );
        }

        return $approvals;
    }

    /**
     * Approves an order proposal (Varnir.Swap `approveOrder`). This moves the
     * order's whole give from the balance into a hold on this identity's
     * stream and lets the gateways book it. Needs a key with stake 80 or more
     * that is not read-only or off-ledger and did not raise the proposal, and
     * the transaction is signed by that one key alone. Checked here first;
     * the contract is the enforcement, and also refuses when the balance does
     * not cover the order or the proposer's period cap would be exceeded.
     *
     * @return array{proposal: string, orderHash: string, umid: string}
     */
    public function approveOrder(string $proposalId): array
    {
        $contract = $this->requireOption($this->swapContract, 'swapContract', 'approving orders');
        $proposal = $this->getOrderProposal($proposalId)
            ?? throw new VarnirException(ErrorCode::NotFound, "{$proposalId} is not an order proposal on this network.");
        if ($proposal->approved !== null) {
            throw new VarnirException(ErrorCode::AlreadySettled, "Order proposal {$proposalId} was already approved by {$proposal->approvedBy}.");
        }
        if ($proposal->voided !== null) {
            throw new VarnirException(
                ErrorCode::AlreadySettled,
                "Order proposal {$proposalId} was voided by {$proposal->voidedBy} and cannot be approved."
            );
        }
        if ($proposal->isExpired) {
            throw new VarnirException(
                ErrorCode::Expired,
                OrderProposals::isInstantPast($proposal->expiresAt, WithdrawalHold::nowMs())
                    ? "Order proposal {$proposalId} can no longer be approved: its approval window ended"
                        . ($proposal->expiresAt !== null ? " at {$proposal->expiresAt}" : '') . '. Void it, or raise it again.'
                    : "Order proposal {$proposalId} can no longer be approved: the order itself has expired. Void it."
            );
        }
        $ownKey = $this->ownLedgerKey();
        if ($ownKey === null || !$ownKey->hasTreasuryAuthority() || $ownKey->isExpired) {
            throw new VarnirException(
                ErrorCode::NotOwner,
                "This key cannot approve order proposal {$proposalId}: approving needs a live key with stake >= 80 that is not "
                . 'read-only or off-ledger, and this key '
                . ($ownKey !== null
                    ? "has role '{$ownKey->role}' at stake {$ownKey->stake}" . ($ownKey->isExpired ? ' and has expired' : '')
                    : 'is not attached to this identity at all')
                . '.'
            );
        }
        if ($proposal->proposedBy !== null && $proposal->proposedBy === $this->ownKeyHash()) {
            throw new VarnirException(
                ErrorCode::TreasuryGated,
                "Cannot verify your own proposal: {$proposalId} was raised by this same key. Approve it with a different key."
            );
        }
        $response = $this->submitTx($this->buildTx($contract, 'approveOrder', [
            '$i' => ['maker' => ['$stream' => $this->identity]],
            // The terms are re-read by the contract from this stream; nothing
            // about them is sent.
            '$o' => ['proposal' => ['$stream' => $proposalId]],
        ]), 'approval');

        return ['proposal' => $proposalId, 'orderHash' => $proposal->orderHash, 'umid' => $response['umid']];
    }

    /**
     * Retires an unapproved order proposal (Varnir.Swap `voidOrder`). Open to
     * the key that raised it, or any key with stake 80 or more that is not
     * read-only or off-ledger; allowed after it expires. Moves nothing. An
     * approved order is cancelled with cancelOrder instead, which also
     * returns what is left in its hold.
     *
     * @return array{proposal: string, umid: string}
     */
    public function voidOrderProposal(string $proposalId): array
    {
        $contract = $this->requireOption($this->swapContract, 'swapContract', 'voiding order proposals');
        $proposal = $this->getOrderProposal($proposalId)
            ?? throw new VarnirException(ErrorCode::NotFound, "{$proposalId} is not an order proposal on this network.");
        if ($proposal->approved !== null) {
            throw new VarnirException(
                ErrorCode::AlreadySettled,
                "Order proposal {$proposalId} was already approved. Cancel the order with cancelOrder('{$proposal->orderHash}') instead."
            );
        }
        if ($proposal->voided !== null) {
            throw new VarnirException(ErrorCode::AlreadySettled, "Order proposal {$proposalId} was already voided by {$proposal->voidedBy}.");
        }
        $isProposer = $proposal->proposedBy !== null && $proposal->proposedBy === $this->ownKeyHash();
        $ownKey = $this->ownLedgerKey();
        $readOrOffledger = $ownKey !== null && ($ownKey->role === 'readonly' || $ownKey->role === 'offledger');
        if ($readOrOffledger || (!$isProposer && ($ownKey === null || !$ownKey->hasTreasuryAuthority()))) {
            throw new VarnirException(
                ErrorCode::NotOwner,
                "This key cannot void order proposal {$proposalId}: voiding needs the key that raised it or a key with stake >= 80, "
                . 'never a read-only or off-ledger key, and this key '
                . ($ownKey !== null ? "has role '{$ownKey->role}' at stake {$ownKey->stake}" : 'is not attached to this identity at all')
                . '.'
            );
        }
        $response = $this->submitTx($this->buildTx($contract, 'voidOrder', [
            '$i' => ['maker' => ['$stream' => $this->identity]],
            '$o' => ['proposal' => ['$stream' => $proposalId]],
        ]), 'void');

        return ['proposal' => $proposalId, 'umid' => $response['umid']];
    }

    /**
     * Returns an approved order's hold to its owner's balance (Varnir.Swap
     * `release`), once the order can no longer settle: closed, expired, its
     * proposing key gone, or moved by social recovery. Permissionless - this
     * client only submits it, and the contract credits nobody but `$owner`
     * (this identity by default). The gateways sweep these themselves; this is
     * for not waiting on them.
     *
     * @return array{umid: string}
     */
    public function releaseOrderHold(string $orderHash, ?string $owner = null): array
    {
        $contract = $this->requireOption($this->swapContract, 'swapContract', 'releasing order holds');
        $response = $this->submitTx($this->buildTx($contract, 'release', [
            '$i' => ['submitter' => ['$stream' => $this->identity]],
            '$o' => ['owner' => ['$stream' => $owner ?? $this->identity, 'orderHash' => $orderHash]],
        ]), 'release');

        return ['umid' => $response['umid']];
    }
}
