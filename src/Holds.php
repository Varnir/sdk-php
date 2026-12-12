<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;

/**
 * The new-recipient withdrawal hold (the new-recipient hold design): the
 * methods that act on a held payment, and on the protection setting.
 *
 * Composed into Client. The holdrelease / holdcancel / holdconfig / holdlearn
 * entries of Varnir.CryptoTransfer are signed by this identity: `$i.owner`
 * first, the acted-on hold stream on `$o.hold`, `$r` last, like `void`. The
 * contract is inert until its kill switch is on; until then nothing on the
 * ledger carries a `hold`.
 */
trait Holds
{
    /**
     * Holds this client's own sends reported, by umid, so a later
     * waitForTransfer(umid) given only the string still refuses with
     * WITHDRAWAL_HELD. NOT PINNED: results.json passes the hold explicitly.
     *
     * Bounded, for a long-running client: an entry goes when waitForTransfer
     * sees its hold released, when the hold is cancelled through this client,
     * once it is older than a hold lasts (WithdrawalHold::HOLD_MS: the hold
     * has ended by then), and oldest first past KNOWN_HOLDS_CAP. Insertion
     * order is age order. `knownHoldUmids` maps a hold id back to its umid,
     * so forgetting one is a direct lookup.
     *
     * @var array<string, array{hold: TransferHold, at: int}>
     */
    private array $knownHolds = [];

    /** @var array<string, string> */
    private array $knownHoldUmids = [];

    private const KNOWN_HOLDS_CAP = 1000;

    private function rememberHold(string $umid, TransferHold $hold, ?int $now = null): void
    {
        $now ??= (int) floor(microtime(true) * 1000);
        // Lazily, from the oldest: an entry older than a hold lasts names a hold that has ended by itself.
        foreach ($this->knownHolds as $oldUmid => $entry) {
            if ($now - $entry['at'] < WithdrawalHold::HOLD_MS) {
                break;
            }
            $this->forgetUmid((string) $oldUmid);
        }
        $this->forgetUmid($umid); // re-inserted at the end, as the newest
        $this->knownHolds[$umid] = ['hold' => $hold, 'at' => $now];
        $this->knownHoldUmids[$hold->id] = $umid;
        while (count($this->knownHolds) > self::KNOWN_HOLDS_CAP) {
            $this->forgetUmid((string) array_key_first($this->knownHolds));
        }
    }

    private function forgetUmid(string $umid): void
    {
        $entry = $this->knownHolds[$umid] ?? null;
        if ($entry === null) {
            return;
        }
        unset($this->knownHolds[$umid]);
        if (($this->knownHoldUmids[$entry['hold']->id] ?? null) === $umid) {
            unset($this->knownHoldUmids[$entry['hold']->id]);
        }
    }

    private function forgetHold(string $holdId): void
    {
        $umid = $this->knownHoldUmids[$holdId] ?? null;
        if ($umid !== null) {
            $this->forgetUmid($umid);
        }
    }

    /**
     * One stream's document off the gateways, or null for a not-found/error
     * body. A gateway outage is thrown (VarnirException), not read as null.
     *
     * @return array<string, mixed>|null
     */
    private function readStreamDoc(string $id): ?array
    {
        $doc = $this->gateway->getStream($id);
        if (!is_array($doc) || ($doc['notFound'] ?? false) || isset($doc['error'])) {
            return null;
        }

        return $doc;
    }

    /**
     * Whether this client's key is the identity's OWNER key (stake 100). An
     * owner key hashes to its identity (Keys::computeIdentity), which answers
     * without a read; otherwise the authority list is checked, for an owner
     * key that does not hash to the id.
     *
     * NOT PINNED: the vectors only exercise the read path (their key does not
     * hash to {identity}).
     */
    private function signsWithOwnerKey(): bool
    {
        $wire = $this->ownWireKey();
        try {
            if (Keys::computeIdentity($wire) === strtolower($this->identity)) {
                return true;
            }
        } catch (\Throwable) {
            // Not hashable as a key: fall through to the authority list.
        }
        try {
            $own = $this->findLedgerKey($wire);
        } catch (\Throwable) {
            $own = null;
        }

        return $own?->stake === 100;
    }

    /**
     * Signs and submits one hold entry against Varnir.CryptoTransfer as this
     * identity.
     *
     * @param array<string, mixed> $parts `$i`, `$o`?, `$r` - in the order they are signed
     * @return array{umid: string, raw: array<mixed>}
     */
    /**
     * $entryTenant: the entry writes a tenant's shard (a release naming `$o.tenant`), so it enters
     * at that tenant family's node like every tenant write.
     */
    private function submitHoldTx(string $entry, string $action, array $parts, ?string $entryTenant = null): array
    {
        return $this->submitTx(
            $this->buildTx(
                $this->requireOption($this->transferContract, 'transferContract', $action),
                $entry,
                $parts,
            ),
            $action,
            $entryTenant,
        );
    }

    /**
     * Reads a held payment by its hold id (SendResult::$hold->id), or null
     * when that stream carries no hold. `state` is 'released' once `until`
     * has passed, even though the ledger's own record still says held.
     */
    public function getTransferHold(string $id): ?TransferHold
    {
        $doc = $this->readStreamDoc($id);
        // The `hold` block on an `l1.presign` / `l2.hold` stream.
        if ($doc === null || !is_array($doc['hold'] ?? null)) {
            return null;
        }

        return WithdrawalHold::parse($doc['hold'], ['id' => $id, 'kind' => WithdrawalHold::kindOfDoc($doc)]);
    }

    /** Reads a hold for an action on it, refusing a missing or finished one with a typed error before anything is signed. */
    private function requireActiveHold(string $holdId, string $action): TransferHold
    {
        $hold = $this->getTransferHold($holdId)
            ?? throw new VarnirException(ErrorCode::NotFound, "{$holdId} is not a held payment on this network.");
        if ($hold->state !== TransferHold::STATE_HELD) {
            throw new VarnirException(
                ErrorCode::HoldNotActive,
                "{$action}: hold {$holdId} is no longer active - it was "
                . ($hold->state === TransferHold::STATE_CANCELLED ? 'cancelled' : 'released') . '.'
            );
        }

        return $hold;
    }

    /**
     * Releases a held payment now, with the speed-up code from the hold email.
     * Needs the identity's OWNER key (stake 100) - an agent or treasury key is
     * refused (HOLD_OWNER_KEY_REQUIRED), so a stolen key without the mailbox,
     * or the mailbox without the key, cannot release it.
     *
     * A wrong code is not an error: the ledger counts it, and this returns
     * `released: false` with the attempts left. At 0 speed-up is locked and
     * the hold runs its full 24 hours (HOLD_SPEEDUP_LOCKED on the next try). A
     * code that is not even the right shape (16 characters, no 0/1/I/L/O) is
     * refused here with HOLD_CODE_INVALID and costs no attempt.
     *
     * A ledger hold (kind l2) credits its recipient on release, so the hold
     * stream is read twice: once to check it is active, once for `to`, which
     * goes on `$o.recipient`.
     *
     * @return array{umid: string, released: bool, attemptsLeft: int}
     */
    public function speedUpTransfer(string $holdId, string $code): array
    {
        if (!WithdrawalHold::isPlausibleCode($code)) {
            throw new VarnirException(
                ErrorCode::HoldCodeInvalid,
                'That is not a speed-up code: it is 16 letters and digits (no 0, 1, I, L or O), exactly as in the hold email. '
                . 'Nothing was sent, so no attempt was used.'
            );
        }
        if (!$this->signsWithOwnerKey()) {
            throw new VarnirException(
                ErrorCode::HoldOwnerKeyRequired,
                "Speeding up a held payment needs the identity's owner key (stake 100) as well as the code. "
                . 'This client signs with another key. Wait for the hold to end, or use the owner key.'
            );
        }
        $hold = $this->requireActiveHold($holdId, 'speedUpTransfer');
        if ($hold->attemptsLeft <= 0) {
            throw new VarnirException(
                ErrorCode::HoldSpeedupLocked,
                "Speed-up is locked for hold {$holdId} after too many wrong codes. It will be released at {$hold->until}, or can still be cancelled."
            );
        }
        $recipient = null;
        // Decision D3: a hold still holding the payer's tenancy fee (`tenantFee`, state "held") pays it to
        // the payer's shard on release, so the release names that shard as `$o.tenant` and enters at that
        // tenancy family's node (the parent's for a sub-tenancy, read from the shard's copy).
        $feeShard = null;
        $entryTenant = null;
        if ($hold->kind === 'l2') {
            $doc = $this->readStreamDoc($holdId);
            $tf = is_array($doc) && is_array($doc['tenantFee'] ?? null) ? $doc['tenantFee'] : null;
            if (
                $tf !== null && ($tf['state'] ?? null) === 'held'
                && is_string($tf['shard'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $tf['shard']) === 1
                && is_string($tf['tenantId'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $tf['tenantId']) === 1
            ) {
                $feeShard = $tf['shard'];
                $entryTenant = $tf['tenantId'];
                try {
                    $shardDoc = $this->readStreamDoc($feeShard);
                } catch (\Throwable) {
                    $shardDoc = null;
                }
                $parent = is_array($shardDoc) && is_array($shardDoc['copy'] ?? null) ? ($shardDoc['copy']['parentId'] ?? null) : null;
                if (is_string($parent) && preg_match('/^[0-9a-fA-F]{64}$/', $parent) === 1) {
                    $entryTenant = strtolower($parent);
                }
            }
            // A held payment of an invoice (payinvoice) is released with the invoice's streams as outputs
            // (`$o.wallet`, `$o.invoice`, `$o.invoiceTenant`); this call does not name them, so refuse before
            // an attempt is spent.
            if (WithdrawalHold::heldInvoiceWallet($doc) !== null) {
                throw new VarnirException(
                    ErrorCode::Validation,
                    "Hold {$holdId} is a payment of an invoice, and speedUpTransfer cannot release one. "
                    . 'Nothing was sent, so no attempt was used. Wait for the hold to end, or cancel it with cancelHeldTransfer.'
                );
            }
            $recipient = is_array($doc) && is_string($doc['to'] ?? null) && $doc['to'] !== '' ? $doc['to'] : null;
            if ($recipient === null) {
                throw new VarnirException(ErrorCode::NotFound, "Hold {$holdId} does not name its recipient.");
            }
        }

        $outputs = ['hold' => ['$stream' => $holdId]];
        if ($recipient !== null) {
            $outputs['recipient'] = ['$stream' => $recipient];
            if ($feeShard !== null) {
                $outputs['tenant'] = ['$stream' => $feeShard];
            }
        }
        $response = $this->submitHoldTx('holdrelease', 'speedUpTransfer', [
            // The code rides on `$i.owner.code`, normalised the way
            // Varnir.Recovery normalises a guardian code (the contract
            // normalises again).
            '$i' => ['owner' => ['$stream' => $this->identity, 'code' => WithdrawalHold::normaliseCode($code)]],
            '$o' => $outputs,
            '$r' => CanonicalJson::object(),
        ], $entryTenant);

        // The outcome from `$responses` (the contract returns `{hold}` with
        // the new state and failedAttempts, a wrong code included);
        // otherwise read the hold back.
        $after = WithdrawalHold::fromResponses($response['raw']['$responses'] ?? null, $hold->kind);
        if ($after === null) {
            try {
                $after = $this->getTransferHold($holdId);
            } catch (\Throwable) {
                $after = null;
            }
        }
        if ($after !== null && $after->id === $holdId) {
            if ($after->state === TransferHold::STATE_RELEASED_EARLY || $after->state === TransferHold::STATE_RELEASED) {
                $this->forgetHold($holdId);

                return ['umid' => $response['umid'], 'released' => true, 'attemptsLeft' => $after->attemptsLeft];
            }

            return ['umid' => $response['umid'], 'released' => false, 'attemptsLeft' => $after->attemptsLeft];
        }

        // The read-back failed: the attempt is on the ledger either way.
        // Report it as not released and assume one attempt was used.
        return ['umid' => $response['umid'], 'released' => false, 'attemptsLeft' => max(0, $hold->attemptsLeft - 1)];
    }

    /**
     * Cancels a held payment: the amount (and a native withdrawal's gas hold)
     * goes back to this identity's balance and nothing is sent. Any key of the
     * identity that can move funds may cancel (not a read-only or off-ledger
     * key) - cancelling can only ever return money to its owner. The emailed
     * cancel link does the same without a key (through a gateway).
     *
     * A held ledger payment of an invoice (`payinvoice`) reserves the
     * invoice's wallet entry; the cancel then names that wallet as
     * `$o.wallet` (read off the hold stream), which the contract requires so
     * the reservation is cleared. Not yet proven live.
     *
     * @return array{umid: string}
     */
    public function cancelHeldTransfer(string $holdId): array
    {
        $hold = $this->requireActiveHold($holdId, 'cancelHeldTransfer');
        // `$o.hold`, as for holdrelease, plus `$o.wallet` for a held invoice
        // payment. The refund goes to `$i.owner`.
        $outputs = ['hold' => ['$stream' => $holdId]];
        if ($hold->kind === 'l2') {
            $invoiceWallet = WithdrawalHold::heldInvoiceWallet($this->readStreamDoc($holdId));
            if ($invoiceWallet !== null) {
                $outputs['wallet'] = ['$stream' => $invoiceWallet];
            }
        }
        $response = $this->submitHoldTx('holdcancel', 'cancelHeldTransfer', [
            // No amount/network/token/to - a cancel carries none, like void.
            '$i' => ['owner' => ['$stream' => $this->identity]],
            '$o' => $outputs,
            '$r' => CanonicalJson::object(),
        ]);
        $this->forgetHold($holdId);

        return ['umid' => $response['umid']];
    }

    /**
     * This identity's new-recipient protection setting, off its own stream:
     * whether it is on now, a pending turn-off, and the recipients it already
     * counts as known.
     */
    public function getWithdrawalHoldSetting(): WithdrawalHoldSetting
    {
        return WithdrawalHold::readSetting(
            self::asDocument($this->getIdentityStream(), "getWithdrawalHoldSetting: the stream state for '{$this->identity}'")
        );
    }

    /**
     * Turns new-recipient protection on or off, and says when that takes
     * effect. It is off until the owner turns it on. On takes effect at once,
     * with any fund-authority key (and cancels a pending turn-off). Off needs
     * the OWNER key and takes effect 24 hours later, with an email to the
     * owner - so a stolen key cannot switch it off and empty the wallet in the
     * same minute.
     *
     * NOT PINNED: `on` reports the submit time as `effectiveAt`; `off` falls
     * back, when both `$responses` and the read-back fail, to the submit time
     * plus 24 hours.
     *
     * @return array{umid: string, effectiveAt: string}
     */
    public function setWithdrawalHold(bool $enabled): array
    {
        if (!$enabled && !$this->signsWithOwnerKey()) {
            throw new VarnirException(
                ErrorCode::HoldOwnerKeyRequired,
                "Turning new-recipient protection off needs the identity's owner key (stake 100). This client signs with another key."
            );
        }
        $submittedAt = WithdrawalHold::nowMs();
        $response = $this->submitHoldTx('holdconfig', 'setWithdrawalHold', [
            // `$i.owner.enabled` (a boolean; the contract refuses anything else).
            '$i' => ['owner' => ['$stream' => $this->identity, 'enabled' => $enabled]],
            '$r' => CanonicalJson::object(),
        ]);
        if ($enabled) {
            return ['umid' => $response['umid'], 'effectiveAt' => WithdrawalHold::isoFromMs($submittedAt)];
        }

        // The pending turn-off's time, from `$responses` (the contract
        // returns `{withdrawHold: {enabled, disableAt}, effectiveAt}`), else
        // read back off the identity stream, else estimated from the 24-hour
        // delay.
        $fromResponses = WithdrawalHold::disableAtFromResponses($response['raw']['$responses'] ?? null);
        if ($fromResponses !== null) {
            return ['umid' => $response['umid'], 'effectiveAt' => $fromResponses];
        }
        try {
            $setting = $this->getWithdrawalHoldSetting();
        } catch (\Throwable) {
            $setting = null;
        }

        return [
            'umid' => $response['umid'],
            'effectiveAt' => $setting?->disableAt ?? WithdrawalHold::isoFromMs($submittedAt + WithdrawalHold::DISABLE_DELAY_MS),
        ];
    }

    /**
     * Teaches the protection the recipients this identity has already paid, so
     * paying them again is not held. Pass the `l1.sign` stream ids of past
     * successful withdrawals, and optionally the umids of past ledger
     * transfers. The ledger checks each one itself - that it was this
     * identity's, and that it succeeded - so a wrong or foreign id is skipped,
     * never trusted. Sent in batches of 20 (signs and umids counted together).
     *
     * Each id must be 64 hex characters; they are lower-cased and
     * de-duplicated in order, and at least one is required (VALIDATION
     * otherwise). `added` is how many new recipients were learned.
     *
     * @param list<string> $signStreamIds
     * @param list<string> $ledgerTransferUmids
     * @return array{umid: string, umids: list<string>, added: int}
     */
    public function learnKnownAddresses(array $signStreamIds, array $ledgerTransferUmids = []): array
    {
        $clean = static function (array $ids): array {
            $out = [];
            foreach ($ids as $id) {
                if (!is_string($id) || preg_match('/^[0-9a-f]{64}\z/i', $id) !== 1) {
                    throw new VarnirException(
                        ErrorCode::Validation,
                        'learnKnownAddresses: ' . json_encode($id) . ' is not a 64-character hex id.'
                    );
                }
                $lower = strtolower($id);
                if (!in_array($lower, $out, true)) {
                    $out[] = $lower;
                }
            }

            return $out;
        };
        $signs = $clean($signStreamIds);
        $umidsIn = $clean($ledgerTransferUmids);
        if (count($signs) + count($umidsIn) === 0) {
            throw new VarnirException(ErrorCode::Validation, 'learnKnownAddresses: pass at least one id.');
        }

        try {
            $before = $this->getWithdrawalHoldSetting();
        } catch (\Throwable) {
            $before = null;
        }
        $items = [];
        foreach ($signs as $id) {
            $items[] = ['kind' => 'sign', 'id' => $id];
        }
        foreach ($umidsIn as $id) {
            $items[] = ['kind' => 'umid', 'id' => $id];
        }

        $umids = [];
        $reported = 0;
        $allReported = true;
        foreach (array_chunk($items, WithdrawalHold::LEARN_BATCH) as $batch) {
            $batchUmids = [];
            $refs = [];
            $n = 0;
            foreach ($batch as $item) {
                if ($item['kind'] === 'umid') {
                    $batchUmids[] = $item['id'];
                } else {
                    // `$r.sign<N>` for l1.sign streams: the contract reads
                    // every `$r` label matching /^sign\d+$/, up to 20 items
                    // together with `umids`.
                    $refs['sign' . $n++] = $item['id'];
                }
            }
            $owner = ['$stream' => $this->identity];
            if ($batchUmids !== []) {
                // Past ledger transfers named by umid: the contract reads
                // each `<umid>:umid` document and skips any that raised a
                // proposal or was held and not released.
                $owner['umids'] = $batchUmids;
            }
            $response = $this->submitHoldTx('holdlearn', 'learnKnownAddresses', [
                '$i' => ['owner' => $owner],
                '$r' => $refs === [] ? CanonicalJson::object() : $refs,
            ]);
            $umids[] = $response['umid'];
            $added = WithdrawalHold::addedFromResponses($response['raw']['$responses'] ?? null);
            if ($added === null) {
                $allReported = false;
            } else {
                $reported += $added;
            }
        }
        $added = $reported;
        if (!$allReported) {
            try {
                $after = $this->getWithdrawalHoldSetting();
            } catch (\Throwable) {
                $after = null;
            }
            $added = $before !== null && $after !== null
                ? max(0, count($after->known) - count($before->known))
                : $reported;
        }

        return ['umid' => $umids[count($umids) - 1], 'umids' => $umids, 'added' => $added];
    }

    /**
     * Polls getTransfer until the transfer reaches a terminal state, and
     * returns the receipt.
     *
     * $transfer is the umid, a SendResult, or `['umid' => ..., 'hold' => ...]`
     * (a TransferHold or its array form). A payment held by the new-recipient
     * protection produces no receipt for up to 24 hours - far past any
     * sensible timeout - so it is refused AT ONCE with WITHDRAWAL_HELD
     * instead of polled. Only a hold this call can SEE counts: the one
     * passed in, or one this client's own send() reported. Its state is
     * re-read first (it may have been sped up or cancelled since); a read
     * that fails falls back to what was known. A cancelled hold is
     * CONTRACT_REJECTED; a released one polls as normal.
     *
     * A receipt reporting `success: false` (a withdrawal that failed on L1
     * and was refunded) is CONTRACT_REJECTED at once, not a timeout. The
     * timeout itself is a plain \RuntimeException, not a VarnirException.
     *
     * @param string|SendResult|array{umid: string, hold?: TransferHold|array<string, mixed>|null} $transfer
     * @return array<mixed>
     */
    public function waitForTransfer(string|SendResult|array $transfer, int $timeoutMs = 120000, int $intervalMs = 2000): array
    {
        $passedHold = null;
        if (is_string($transfer)) {
            $umid = $transfer;
        } elseif ($transfer instanceof SendResult) {
            $umid = $transfer->umid;
            $passedHold = $transfer->hold;
        } else {
            $umid = (string) ($transfer['umid'] ?? '');
            $given = $transfer['hold'] ?? null;
            $passedHold = $given instanceof TransferHold
                ? $given
                : (is_array($given) ? WithdrawalHold::parse($given) : null);
        }

        $knownHold = $passedHold ?? ($this->knownHolds[$umid]['hold'] ?? null);
        if ($knownHold !== null) {
            try {
                $hold = $this->getTransferHold($knownHold->id) ?? $knownHold;
            } catch (\Throwable) {
                $hold = $knownHold;
            }
            // Released is final (a released hold cannot be cancelled), so there is nothing left to remember.
            if ($hold->state === TransferHold::STATE_RELEASED || $hold->state === TransferHold::STATE_RELEASED_EARLY) {
                $this->forgetHold($hold->id);
            }
            if ($hold->state === TransferHold::STATE_HELD) {
                throw new VarnirException(
                    ErrorCode::WithdrawalHeld,
                    "Transfer {$umid} is held until {$hold->until}: it is the first payment to this recipient, and new-recipient protection "
                    . 'holds it for 24 hours. Nothing has gone out yet. The owner can cancel it or speed it up with the emailed code '
                    . "(cancelHeldTransfer / speedUpTransfer on hold {$hold->id}).",
                    holdUntil: $hold->until,
                    holdId: $hold->id,
                );
            }
            if ($hold->state === TransferHold::STATE_CANCELLED) {
                throw new VarnirException(
                    ErrorCode::ContractRejected,
                    "Transfer {$umid} was held and then cancelled (hold {$hold->id}); the full amount went back to the sender's balance."
                );
            }
            // released / released-early: it now goes through the normal queue.
        }

        $deadline = WithdrawalHold::nowMs() + $timeoutMs;
        while (WithdrawalHold::nowMs() < $deadline) {
            $receipt = $this->getTransfer($umid);
            if ($receipt !== null) {
                if (($receipt['success'] ?? null) === false) {
                    $gasFee = $receipt['confirmed']['gasFee'] ?? null;
                    $charged = $gasFee !== null && $gasFee !== '' && $gasFee !== 0 && $gasFee !== false;
                    throw new VarnirException(
                        ErrorCode::ContractRejected,
                        "Transfer {$umid} failed on-chain and was refunded" . ($charged ? ' (gas fee ' . (is_scalar($gasFee) ? $gasFee : json_encode($gasFee)) . ' charged)' : '') . '.'
                    );
                }

                return $receipt;
            }
            usleep(max(0, $intervalMs) * 1000);
        }

        throw new \RuntimeException("Transfer {$umid} had not completed after {$timeoutMs}ms.");
    }
}
