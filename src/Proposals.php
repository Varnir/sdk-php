<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Treasury proposals: reading them, confirming them, retiring them.
 *
 * Composed into Client. A proposal is a transfer the ledger RECORDED
 * INSTEAD OF EXECUTING, and everything here exists because that distinction
 * is invisible from the outside - same shape of success, same umid.
 */
trait Proposals
{
    /**
     * Reads a treasury proposal by its stream id, or NULL when that stream
     * is not one.
     *
     * Null rather than an exception, because the ordinary send path creates
     * streams of its own: "this is not a proposal" is a normal answer to
     * ask about a stream, not a failure to read it.
     */
    public function getTransferProposal(string $id): ?TransferProposal
    {
        $doc = $this->gateway->getStream($id);
        if (!is_array($doc)) {
            return null;
        }

        return TransferProposal::fromStream($id, $doc);
    }

    /**
     * Proposals on this identity waiting for a treasury key.
     *
     * Read off the identity's own stream, where the contract registers each
     * one as it is created - proposal streams are readable only by id and
     * nothing indexes them.
     *
     * Each entry is VERIFIED against the proposal stream itself before being
     * returned, so one left behind by a confirmation that could not tidy up
     * after itself is not reported as still pending.
     *
     * @return list<PendingApproval>
     */
    public function listPendingApprovals(): array
    {
        $stream = $this->getIdentityStream();
        $pending = $stream['pendingTreasury'] ?? [];
        if (!is_array($pending) || $pending === []) {
            return [];
        }

        $approvals = [];
        foreach ($pending as $id => $summary) {
            if (!is_array($summary)) {
                continue;
            }
            try {
                $proposal = $this->getTransferProposal((string) $id);
            } catch (VarnirException) {
                // The identity's entry is a SUMMARY; the proposal stream is
                // the truth. A stream that cannot be read is not evidence
                // that work is waiting.
                continue;
            }
            if ($proposal === null || $proposal->approvedBy !== null || $proposal->voidedBy !== null) {
                continue;
            }

            $approvals[] = new PendingApproval(
                (string) $id,
                (string) ($summary['umid'] ?? ''),
                self::stringOrNull($summary['network'] ?? null),
                self::stringOrNull($summary['token'] ?? null),
                self::stringOrNull($summary['amount'] ?? null),
                self::stringOrNull($summary['to'] ?? null),
                self::stringOrNull($summary['at'] ?? null),
                $proposal->expiresAt,
                $proposal->isExpired,
            );
        }

        return $approvals;
    }

    /**
     * A watcher that reports each proposal waiting on this identity ONCE, as
     * it appears: drive it with `run()` (blocking), or call `poll()` from your
     * own scheduler. It lists with listPendingApprovals(); an id is reported
     * at most once per watcher. See PendingApprovalWatcher for the exact
     * algorithm (the first poll is immediate, the next is scheduled only after
     * the last finishes, errors go to `$onError` and never end the watcher).
     *
     * @param callable(PendingApproval): void $onPending
     * @param callable(\Throwable): void|null $onError
     * @param callable(int): void|null $sleep replaces the wait between polls (tests)
     */
    public function watchPendingApprovals(
        callable $onPending,
        int $intervalMs = 15000,
        ?callable $onError = null,
        ?callable $sleep = null,
    ): PendingApprovalWatcher {
        return new PendingApprovalWatcher(fn (): array => $this->listPendingApprovals(), $onPending, $intervalMs, $onError, $sleep);
    }

    /**
     * Confirms a treasury proposal, which executes the transfer ON THE TERMS
     * THE LEDGER STORED - not on anything passed here.
     *
     * Needs a key holding treasury authority on this identity. The three
     * checks below all happen BEFORE anything is submitted, and the third is
     * not politeness: without it, a key that cannot confirm still gets a
     * umid back, because the contract's cosign-confirm branch falls through
     * to the ordinary agent path and quietly re-files the request as a BRAND
     * NEW PROPOSAL instead of executing or rejecting. That is the SDK's own
     * silent-success bug, and this is the guard for it.
     *
     * A proposal is single-use: confirming one twice is rejected as
     * "Approved Already" rather than sending twice, so a retry after an
     * ambiguous timeout is safe.
     *
     * The WRITE below is not pinned by requests.json - the recorded run
     * stopped at the proposal read, because the recorded stream was not a
     * proposal. It comes from the reference client's `confirmTransfer`.
     */
    public function confirmTransfer(string $proposalId): string
    {
        $proposal = $this->getTransferProposal($proposalId)
            ?? throw new VarnirException(
                ErrorCode::NotFound,
                "{$proposalId} is not a treasury proposal on this network"
            );

        if ($proposal->approvedBy !== null) {
            throw new VarnirException(
                ErrorCode::AlreadySettled,
                "proposal {$proposalId} was already confirmed by {$proposal->approvedBy}. Proposals are single-use."
            );
        }
        if ($proposal->isExpired) {
            // The contract enforces this too; catching it here only saves
            // the round trip. Fail-closed, the same way it is: a proposal
            // with no expiresAt at all reads as expired, not as unbounded.
            throw new VarnirException(
                ErrorCode::Expired,
                $proposal->expiresAt !== null
                    ? "proposal {$proposalId} expired at {$proposal->expiresAt} and can no longer be confirmed - void it instead"
                    : "proposal {$proposalId} carries no expiresAt at all, which reads as already expired "
                      . '(fail-closed, same as the contract) - void it instead'
            );
        }

        // A transfer raised before the ledger stored its recipient has nobody
        // to credit; the contract refuses it in the vote with this same
        // message.
        if ($proposal->entry === 'transfer' && $proposal->recipient === null) {
            throw new VarnirException(
                ErrorCode::Validation,
                "proposal {$proposalId}: proposal predates recipient storage; void and resubmit"
            );
        }
        // A payinvoice proposal is confirmed by naming its own recipient,
        // invoice and wallet again; the ledger refuses it with this same
        // message when it recorded none of them.
        $paysInvoice = $proposal->entry === 'payinvoice';
        if ($paysInvoice && ($proposal->recipient === null || $proposal->invoice === null)) {
            throw new VarnirException(
                ErrorCode::Validation,
                "Proposal {$proposalId}: PayInvoice - the proposal does not record its invoice; void it and pay again."
            );
        }

        $ownKey = $this->ownLedgerKey();
        if ($ownKey === null || !$ownKey->hasTreasuryAuthority()) {
            throw new VarnirException(
                ErrorCode::NotOwner,
                "this key cannot confirm proposal {$proposalId}: confirming needs stake >= "
                . LedgerKey::TREASURY_STAKE . ' and a role that is not read-only or off-ledger, and this key '
                . ($ownKey === null
                    ? 'is not attached to this identity at all'
                    : "has role '{$ownKey->role}' at stake {$ownKey->stake}")
            );
        }

        // Separation of duties, matching the contract's own "Cannot verify
        // your own proposal": the key that RAISED it may not also confirm it.
        if ($proposal->proposedBy !== null && $proposal->proposedBy === $this->ownKeyHash()) {
            throw new VarnirException(
                ErrorCode::TreasuryGated,
                "cannot verify your own proposal: {$proposalId} was raised by this same key. "
                . "Confirm it with a different treasury key that didn't propose it."
            );
        }

        // A payinvoice proposal (M-B) is paid on the ledger: for a tenancy
        // invoice the confirm names the creator's shard as $o.invoiceTenant,
        // worked out now from the agreed node read (the ledger re-runs every
        // invoice check at the confirm).
        $invoiceTenant = $paysInvoice ? $this->confirmInvoiceTenant($proposal->invoice['id']) : null;

        $tx = Transactions::confirmTransfer(
            $this->identity,
            $proposal->request,
            $proposalId,
            self::contractRef($this->requireOption($this->transferContract, 'transferContract', 'confirmTransfer')),
            $this->namespace,
            $this->expire(),
            $proposal->recipient['stream'] ?? null,
        );
        // R2: a proposal holding its tenancy fee in escrow names that shard,
        // which the confirm pays; the ledger refuses a confirm without it.
        if ($proposal->tenantFeeShard !== null) {
            $tx->get('$o')->set('tenant', \Activeledger\CanonicalJson::object()->set('$stream', $proposal->tenantFeeShard));
        }
        // The invoice and its wallet as stored, then the creator's shard.
        if ($paysInvoice) {
            $outputs = $tx->get('$o');
            $outputs->set('invoice', \Activeledger\CanonicalJson::object()->set('$stream', $proposal->invoice['id']));
            $outputs->set('wallet', \Activeledger\CanonicalJson::object()->set('$stream', $proposal->invoice['wallet']));
            if ($invoiceTenant !== null) {
                $outputs->set('invoiceTenant', \Activeledger\CanonicalJson::object()->set('$stream', $invoiceTenant));
            }
        }

        return $this->submit($tx);
    }

    /**
     * Retires a held proposal without executing it. Moves no money, and
     * cannot: the contract's void branch returns before it reaches the
     * treasury or amount logic.
     *
     * WHO MAY VOID: the key that RAISED the proposal, or any key that could
     * have CONFIRMED it. Note that this checks ROLE, not a bare stake
     * comparison - a legacy read-only key carries stake 9000, which clears
     * any >= 80 test while the contract refuses it unconditionally.
     *
     * Like confirmTransfer, the WRITE is from the reference client rather
     * than from a recorded request.
     */
    public function voidTransfer(string $proposalId): string
    {
        $proposal = $this->getTransferProposal($proposalId)
            ?? throw new VarnirException(
                ErrorCode::NotFound,
                "{$proposalId} is not a treasury proposal on this network"
            );

        if ($proposal->approvedBy !== null) {
            throw new VarnirException(
                ErrorCode::AlreadySettled,
                "proposal {$proposalId} was already confirmed by {$proposal->approvedBy}. "
                . 'A confirmed proposal cannot be voided.'
            );
        }
        if ($proposal->voidedBy !== null) {
            throw new VarnirException(
                ErrorCode::AlreadySettled,
                "proposal {$proposalId} was already voided by {$proposal->voidedBy}. "
                . 'Voiding is single-use, the same as confirming.'
            );
        }

        $isProposer = $proposal->proposedBy !== null && $proposal->proposedBy === $this->ownKeyHash();
        $ownKey = $this->ownLedgerKey();
        if (!$isProposer && ($ownKey === null || !$ownKey->hasTreasuryAuthority())) {
            throw new VarnirException(
                ErrorCode::NotOwner,
                "this key cannot void proposal {$proposalId}: voiding needs either the key that raised it or a "
                . 'key with treasury authority (stake >= ' . LedgerKey::TREASURY_STAKE
                . ', excluding read-only and off-ledger), and this key '
                . ($ownKey === null
                    ? 'is not attached to this identity at all'
                    : "has role '{$ownKey->role}' at stake {$ownKey->stake}")
            );
        }

        return $this->submit(Transactions::voidTransfer(
            $this->identity,
            $proposalId,
            self::contractRef($this->requireOption($this->transferContract, 'transferContract', 'voidTransfer')),
            $this->namespace,
            $this->expire(),
        ));
    }

    /**
     * Backoff, in ms, between reads in readCreatedStream(): six reads over
     * ~7.75 s. Static only so tests can shorten it; not public API.
     *
     * @var list<int>
     */
    private static array $createdStreamRetryDelaysMs = [250, 500, 1000, 2000, 4000];

    /**
     * A stream the transaction just created, read until it is visible.
     *
     * Read-after-write: the gateway may read a node that has not yet written
     * this commit (Activeledger v5's P2P commit replies before every peer has
     * written). A not-found read used to mean "not a proposal", which
     * reported a treasury-held send as settled. Every id in `$streams.new`
     * exists once the commit has landed, so not-found here is lag: retry with
     * backoff, and if it never appears, throw OutcomeUnknown carrying the
     * committed umid rather than guess. It is not a resend signal.
     *
     * @return array<mixed>
     */
    private function readCreatedStream(string $id, string $umid): array
    {
        $delays = self::$createdStreamRetryDelaysMs;
        for ($attempt = 0; ; $attempt++) {
            try {
                $doc = $this->gateway->getStream($id);
            } catch (VarnirException $e) {
                if ($e->errorCode === ErrorCode::Validation) {
                    throw $e;
                }
                $doc = null;
            }
            if (is_array($doc) && !isset($doc['notFound']) && !isset($doc['error'])) {
                return $doc;
            }
            if ($attempt >= count($delays)) {
                break;
            }
            usleep(max(0, $delays[$attempt]) * 1000);
        }

        throw new VarnirException(
            ErrorCode::OutcomeUnknown,
            sprintf(
                'Transaction %s COMMITTED, but the stream it created (%s) could not be read back, so whether it '
                . 'was held for co-sign is unknown. Do NOT resend: check getTransferProposal(\'%s\') once the '
                . 'gateways catch up.',
                $umid,
                $id,
                $id,
            ),
            committedUmid: $umid,
        );
    }

    /**
     * This client's own authority on this identity, or null when its key is
     * not attached at all.
     *
     * Matched on the UNTAGGED public key. For a post-quantum key the tagged
     * form is what this SDK carries but the untagged one is what the ledger
     * stores and the contract hashes, so comparing the tagged form would
     * silently never match - and "never matches" reads exactly like "this
     * key has no authority".
     */
    private function ownLedgerKey(): ?LedgerKey
    {
        return $this->findLedgerKey($this->ownWireKey());
    }

    /** The hash the contract records in `proposedBy`, from the same untagged key. */
    private function ownKeyHash(): string
    {
        return hash('sha256', $this->ownWireKey());
    }

    private function ownWireKey(): string
    {
        [, $onWire] = Keys::onWirePublicKey(Signing::publicKeyFor($this->privateKey));

        return $onWire;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }
}
