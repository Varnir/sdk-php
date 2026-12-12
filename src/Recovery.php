<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;
use Activeledger\JsonObject;

/**
 * Social recovery with guardian identities (Varnir.Recovery, scheme
 * identity-v1): the client methods. The inputs, constants and helpers are in
 * SocialRecovery. Contract: Varnir.Recovery. Needs
 * the `recoveryContract` option.
 *
 * Composed into Client. Every request goes straight to the ledger nodes (the
 * `nodes` option) and every read comes from them, never from a gateway, so
 * recovery keeps working without Varnir's gateways. A read needs 2 agreeing
 * nodes (`allowSingleNodeRecoveryReads` lowers it, for a private dev or test
 * ledger only); one that cannot get them throws NODE_UNREACHABLE, never "no
 * recovery".
 *
 * Callers:
 *  - the OWNER: setupRecovery, updateRecovery, disableRecovery,
 *    cancelRecovery, getRecoveryConfig.
 *  - a GUARDIAN: acknowledgeGuardian, approveRecovery.
 *  - the PAYER of the bond: getRecoveryBond, bondRecovery,
 *    releaseRecoveryBond.
 *  - the person who lost the key, on the client startRecovery returns (whose
 *    identity IS the recovery record): finalizeRecovery, expireRecovery,
 *    getRecovery.
 */
trait Recovery
{
    /** The clock the recovery statements read (ms since the epoch); null is the system clock. For tests. */
    private ?\Closure $recoveryClock = null;

    /** The same, for every client including the one startRecovery makes; null is the system clock. For tests. */
    private static ?\Closure $recoveryClockForTests = null;

    private function recoveryNowMs(): int
    {
        $clock = $this->recoveryClock ?? self::$recoveryClockForTests;

        return $clock !== null ? (int) $clock() : (int) floor(microtime(true) * 1000);
    }

    /**
     * The $expire a recovery transaction carries: the recovery clock (the one
     * its statements read) plus the client's lifetime, as the reference
     * stamps both from one clock.
     */
    private function recoveryExpire(): int
    {
        return $this->recoveryNowMs() + $this->expireAfterSeconds * 1000;
    }

    /**
     * A recovery envelope in the reference's order: {$tx, $sigs}, and
     * {$selfsign, $tx, $sigs} for start. The signature covers $tx alone, so
     * the order is for byte-identical requests, not validity.
     */
    private static function recoveryEnvelope(bool $selfSign, JsonObject $tx, string $sigKey, string $signature): JsonObject
    {
        $envelope = CanonicalJson::object();
        if ($selfSign) {
            $envelope->set('$selfsign', true);
        }

        return $envelope->set('$tx', $tx)->set('$sigs', CanonicalJson::object()->set($sigKey, $signature));
    }

    /**
     * Signs a Varnir.Recovery transaction with this client's key, keyed by
     * this identity, and sends it to the ledger nodes. $expire is stamped
     * before signing, in the field order the reference sends.
     */
    private function sendRecoveryTx(string $action, string $entry, JsonObject $i, ?JsonObject $o = null): string
    {
        $contract = $this->requireOption($this->recoveryContract, 'recoveryContract', $action);
        $tx = SocialRecovery::txBody(self::contractRef($contract), $this->namespace, $entry, $i, $o, $this->recoveryExpire());
        $signature = Signing::signPayload(Transactions::canonical($tx), $this->privateKey);

        return $this->submitRecoveryEnvelope($action, self::recoveryEnvelope(false, $tx, $this->identity, $signature));
    }

    private function submitRecoveryEnvelope(string $action, JsonObject $envelope): string
    {
        $umid = $this->nodes->submitEnvelope($envelope)['umid'];
        if ($umid === '') {
            throw new VarnirException(
                ErrorCode::OutcomeUnknown,
                "The ledger accepted the {$action} but returned no transaction id to track it by."
            );
        }

        return $umid;
    }

    /**
     * The number of agreeing ledger nodes a recovery read needs: at least 2
     * (no testnet exception, and never the gateway fallback). Only
     * `allowSingleNodeRecoveryReads` lowers it to `nodeReadQuorum`. It covers
     * the epoch a guardian signs, the record fields it signs, the owner's
     * config version and setupUmid, the acknowledgements and the active
     * recovery: one lying node cannot set any of them alone.
     */
    private function recoveryQuorum(): int
    {
        return $this->allowSingleNodeRecoveryReads ? $this->nodeReadQuorum : max($this->nodeReadQuorum, 2);
    }

    /**
     * One stream's state from recoveryQuorum agreeing ledger nodes, or null
     * when they agree it does not exist. A read that failed or on which the
     * nodes disagree is a retryable NODE_UNREACHABLE (nothing has been signed
     * or sent); fewer nodes than the agreement needs is VALIDATION.
     *
     * @return array<string, mixed>|null
     */
    private function readRecoveryStream(string $action, string $id): ?array
    {
        $need = $this->recoveryQuorum();
        $have = $this->nodeReads->nodeCount();
        if ($have < $need) {
            throw new VarnirException(
                ErrorCode::Validation,
                "{$action}: give at least {$need} ledger nodes (recovery reads need {$need} agreeing nodes; "
                . "allowSingleNodeRecoveryReads is only for a private dev/test ledger). Got {$have}."
            );
        }
        $read = NodeRead::read($this->nodeReads, [$id], $need)[$id];
        if (!$read['ok']) {
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                "{$action} could not read {$id} from {$need} agreeing ledger nodes, so nothing was sent: " . ($read['reason'] ?? 'no quorum'),
                retryable: true,
            );
        }

        return $read['doc'];
    }

    /**
     * The record `$action` acts on: NOT_FOUND when it is not one, NODE_UNREACHABLE when the read failed.
     *
     * @return array<string, mixed>
     */
    private function requireRecoveryRecord(string $action, string $recordId): array
    {
        return SocialRecovery::asRecord($recordId, $this->readRecoveryStream($action, $recordId))
            ?? throw new VarnirException(ErrorCode::NotFound, "{$action}: {$recordId} is not a guardian-key recovery record on the ledger.");
    }

    /**
     * Turns social recovery on for this identity, at once: 3 to 10 guardian
     * identity ids and a threshold from 2 to the guardian count minus 1.
     * Signed with this identity's owner key. The contract refuses it when
     * recovery is already set up (use updateRecovery) or a recovery is
     * active. Each guardian should then acknowledge (acknowledgeGuardian); a
     * wallet shows the identity as protected only once threshold of them have
     * (SocialRecovery::isProtected). Returns the umid.
     *
     * @param list<string> $guardians
     */
    public function setupRecovery(array $guardians, int $threshold): string
    {
        return $this->sendRecoveryTx('setupRecovery', 'setup', SocialRecovery::setupInput($this->identity, $guardians, $threshold));
    }

    /**
     * Stages a new guardian set, applied 48 hours later (the config's
     * `pending`), or drops a staged change with `revert: true` (alone). The
     * new version needs fresh acknowledgements. Refused while a recovery is
     * active; a recovery already started keeps the guardians it started with.
     *
     * @param list<string>|null $guardians
     */
    public function updateRecovery(?array $guardians = null, ?int $threshold = null, bool $revert = false): string
    {
        return $this->sendRecoveryTx('updateRecovery', 'update', SocialRecovery::updateInput($this->identity, $guardians, $threshold, $revert));
    }

    /** Stages turning recovery off, applied 48 hours later. Refused while a recovery is active. */
    public function disableRecovery(): string
    {
        return $this->sendRecoveryTx('disableRecovery', 'disable', SocialRecovery::disableInput($this->identity));
    }

    /**
     * The owner's veto: cancels this identity's active recovery at any point
     * while it is open, during the 48-hour wait too. The bond is burnt. Needs
     * this identity's single live owner key.
     */
    public function cancelRecovery(string $recordId): string
    {
        $io = SocialRecovery::cancelInput($this->identity, $recordId);

        return $this->sendRecoveryTx('cancelRecovery', 'cancel', $io['i'], $io['o']);
    }

    /**
     * As a guardian of `$owner`: "I agree to guard this identity at its
     * current guardian list". Reads the owner's configuration in force from
     * the ledger nodes and signs its version and the umid of the setup or
     * update that made it. Needs this identity's single owner key. NOT_FOUND
     * when `$owner` has no guardian configuration, VALIDATION when this
     * identity is not one of its guardians. `$expectedVersion` and
     * `$expectedSetupUmid` (optional, together) are the list a person was
     * shown: a list that changed since is refused rather than acknowledged
     * unseen.
     */
    public function acknowledgeGuardian(string $owner, ?int $expectedVersion = null, ?string $expectedSetupUmid = null): string
    {
        $doc = $this->readRecoveryStream('acknowledgeGuardian', $owner);
        $block = is_array($doc['recovery'] ?? null) ? $doc['recovery'] : null;
        $config = SocialRecovery::effectiveConfig($block, $this->recoveryNowMs());
        if ($config === null || !SocialRecovery::isConfigured($config) || !is_string($config['setupUmid'] ?? null)) {
            throw new VarnirException(ErrorCode::NotFound, "acknowledgeGuardian: {$owner} has no guardian configuration on the ledger.");
        }
        if (!in_array($this->identity, $config['guardians'], true)) {
            throw new VarnirException(ErrorCode::Validation, "acknowledgeGuardian: {$this->identity} is not a guardian of {$owner}.");
        }
        $version = is_int($config['version'] ?? null) ? $config['version'] : 0;
        if (($expectedVersion !== null || $expectedSetupUmid !== null)
            && ($expectedVersion !== $version || $expectedSetupUmid !== $config['setupUmid'])) {
            throw new VarnirException(
                ErrorCode::Validation,
                "acknowledgeGuardian: {$owner}'s guardian list changed since it was shown (now version {$version}); nothing was sent. Review it again."
            );
        }
        $io = SocialRecovery::acknowledgeInput($this->identity, $owner, $version, $config['setupUmid']);

        return $this->sendRecoveryTx('acknowledgeGuardian', 'acknowledge', $io['i'], $io['o']);
    }

    /**
     * The bond in force (credits) from Varnir.Recovery's contract data, read
     * from every configured ledger node: the answer MORE THAN HALF of them
     * give (an amount, or "none set"). null means more than half agree no
     * amount is set (recovery is not open on this network). When no answer
     * has that majority (nodes unreachable or disagreeing) it is a retryable
     * NODE_UNREACHABLE: one node's answer is never enough on its own.
     */
    public function getRecoveryBond(): ?int
    {
        $contract = $this->requireOption($this->recoveryContract, 'recoveryContract', 'getRecoveryBond');
        $dataId = explode('@', $contract, 2)[0] . ':data';
        $hosts = $this->nodeReads->hosts();
        $replies = $this->nodeReads->postStreamMany($hosts, json_encode(['$streams' => [$dataId]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        /** @var list<array{answer: int|null, count: int}> $votes */
        $votes = [];
        foreach ($replies as $reply) {
            if ($reply === null || $reply['status'] < 200 || $reply['status'] >= 300) {
                continue;
            }
            $items = json_decode($reply['body'], true);
            if (!is_array($items) || !array_is_list($items)) {
                continue;
            }
            $answer = null;
            foreach ($items as $item) {
                if (is_array($item) && ($item['_id'] ?? null) === $dataId) {
                    $credits = is_array($item['data'] ?? null) ? ($item['data']['bondCredits'] ?? null) : null;
                    $answer = is_int($credits) ? $credits
                        : (is_float($credits) && floor($credits) === $credits && abs($credits) <= 9_007_199_254_740_991 ? (int) $credits : null);
                    break;
                }
            }
            $found = false;
            foreach ($votes as &$vote) {
                if ($vote['answer'] === $answer) {
                    $vote['count']++;
                    $found = true;
                    break;
                }
            }
            unset($vote);
            if (!$found) {
                $votes[] = ['answer' => $answer, 'count' => 1];
            }
        }
        $seen = [];
        foreach ($votes as $vote) {
            if ($vote['count'] * 2 > count($hosts)) {
                return $vote['answer'];
            }
            $seen[] = '[' . ($vote['answer'] ?? 'null') . ",{$vote['count']}]";
        }

        throw new VarnirException(
            ErrorCode::NodeUnreachable,
            'getRecoveryBond: no answer from more than half of the ' . count($hosts) . ' ledger nodes ([' . implode(',', $seen) . ']).',
            retryable: true,
        );
    }

    /**
     * As the PAYER (this identity, a hub identity holding the credits): holds
     * the bond for a recovery of `$target` by the key `$newPublicKey` (the
     * hold is bound to its hash). `$credits` null is the bond in force
     * (getRecoveryBond). The hold lasts one hour; startRecovery naming this
     * payer takes it. The whole bond is lost if the owner cancels or the
     * recovery expires; 90% comes back to the recovered account if it
     * completes. Needs this identity's single owner key.
     */
    public function bondRecovery(string $newPublicKey, string $target, ?int $credits = null): string
    {
        if ($credits === null) {
            $credits = $this->getRecoveryBond()
                ?? throw new VarnirException(ErrorCode::NotFound, 'bondRecovery: no recovery bond amount is set on this network, so nothing was sent.');
        }
        try {
            [, $publicKey] = Keys::onWirePublicKey($newPublicKey);
        } catch (\InvalidArgumentException $e) {
            throw new VarnirException(ErrorCode::Validation, $e->getMessage(), previous: $e);
        }
        $input = SocialRecovery::bondInput($this->identity, $publicKey, $target, $credits, $this->recoveryNowMs());

        return $this->sendRecoveryTx('bondRecovery', 'bond', $input);
    }

    /** As the payer: gives an untaken bond hold back to this identity's credits. */
    public function releaseRecoveryBond(): string
    {
        return $this->sendRecoveryTx('releaseRecoveryBond', 'releaseBond', SocialRecovery::releaseBondInput($this->identity));
    }

    /**
     * The `recovery` block on an identity's state, as stored
     * (SocialRecovery::effectiveConfig applies a due staged change), read
     * from agreeing ledger nodes: this client's own identity when null. null
     * means the nodes agree there is none (or no such identity). A read that
     * failed, or on which the nodes disagree, is a retryable
     * NODE_UNREACHABLE: "could not read" is never reported as "no recovery",
     * so an owner cannot miss an active recovery.
     *
     * @return array<string, mixed>|null scheme, guardians, threshold, guardianCount, version, setupUmid, acks, pending?, active?, frozen?, lastClosedAt?
     */
    public function getRecoveryConfig(?string $identity = null): ?array
    {
        $doc = $this->readRecoveryStream('getRecoveryConfig', $identity ?? $this->identity);

        return is_array($doc['recovery'] ?? null) ? $doc['recovery'] : null;
    }

    /**
     * Starts a recovery of `$target` with a brand-new key, self-signed
     * ($selfsign, signature under "otk"), taking the bond the `$payer`
     * identity holds for this key (bondRecovery, first). Sent straight to the
     * ledger nodes. Never onboard the recovery key: the contract refuses a key
     * that already has an identity.
     *
     * Returns a client whose identity IS the record (the one finalizeRecovery
     * and expireRecovery are called on), the record id, the identity the
     * recovery will create, and the start's umid.
     *
     * `$carryKeys` names non-owner keys of `$target` (their hash, from
     * listLedgerKeys) to keep on the recovered identity; every co-sign
     * (stake-80) key and the treasury key must be included.
     *
     * @param list<string> $nodes the ledger nodes, in node order
     * @param list<string> $carryKeys
     * @param list<string>|null $gateways
     * @return array{client: Client, recordId: string, newIdentity: string, umid: string}
     */
    public static function startRecovery(
        string $privateKey,
        string $target,
        string $payer,
        array $nodes,
        string $recoveryContract,
        array $carryKeys = [],
        string $namespace = 'varnir',
        ?array $gateways = null,
        string $apiBaseUrl = '',
        ?HttpClient $http = null,
        int $nodeReadQuorum = NodeRead::DEFAULT_QUORUM,
        bool $allowSingleNodeRecoveryReads = false,
    ): array {
        if ($recoveryContract === '') {
            throw new VarnirException(
                ErrorCode::Validation,
                'startRecovery needs the Varnir.Recovery contract id. Pass recoveryContract to Client::startRecovery().'
            );
        }
        // The UNTAGGED public key and its type, separately - exactly as they
        // go in the $i input. A falcon-512 key is refused by publicKeyFor.
        [$keyType, $onWire] = Keys::onWirePublicKey(Signing::publicKeyFor($privateKey));
        $ids = Keys::recoveryIds($onWire);
        $io = SocialRecovery::startInput($onWire, $keyType, $target, $payer, $carryKeys);

        $client = self::create(
            identity: $ids['recordId'],
            privateKey: $privateKey,
            nodes: $nodes,
            namespace: $namespace,
            gateways: $gateways,
            apiBaseUrl: $apiBaseUrl,
            http: $http,
            nodeReadQuorum: $nodeReadQuorum,
            recoveryContract: $recoveryContract,
            allowSingleNodeRecoveryReads: $allowSingleNodeRecoveryReads,
        );
        $tx = SocialRecovery::txBody(self::contractRef($recoveryContract), $namespace, 'start', $io['i'], $io['o'], $client->recoveryExpire());
        // Nothing on the ledger vouches for this key yet: the transaction
        // carries the key inline and signs for itself, keyed "otk", as
        // onboarding does.
        $signature = Signing::signPayload(Transactions::canonical($tx), $privateKey);
        $umid = $client->submitRecoveryEnvelope('recovery start', self::recoveryEnvelope(true, $tx, 'otk', $signature));

        return ['client' => $client, 'recordId' => $ids['recordId'], 'newIdentity' => $ids['newIdentity'], 'umid' => $umid];
    }

    /**
     * As a guardian (this identity): approves recovery `$recordId`. Reads the
     * record from the ledger nodes and signs a statement naming the record,
     * the hash of its new key, the target, the carried keys and this
     * guardian's epoch (its withdraw count on the record); the statement
     * expires 50 minutes after signing. Only approve after checking the new
     * key's fingerprint with the person by phone or in person. Needs this
     * identity's single owner key.
     */
    public function approveRecovery(string $recordId): string
    {
        $record = $this->requireRecoveryRecord('approveRecovery', $recordId);
        if (!in_array($this->identity, $record['guardians'], true)) {
            throw new VarnirException(ErrorCode::Validation, "approveRecovery: {$this->identity} is not a guardian of recovery {$recordId}.");
        }
        $newKey = is_array($record['newKey'] ?? null) && is_string($record['newKey']['public'] ?? null) ? $record['newKey']['public'] : '';
        $carryKeys = is_array($record['carryKeys'] ?? null) ? array_values(array_filter($record['carryKeys'], 'is_string')) : [];
        $a = SocialRecovery::approveInput(
            $this->identity,
            $recordId,
            $newKey,
            $record['target'],
            $carryKeys,
            SocialRecovery::epochOf($record, $this->identity),
            $this->recoveryNowMs(),
        );

        return $this->sendRecoveryTx('approveRecovery', 'approve', $a['i'], $a['o']);
    }

    /**
     * The record this session client acts on (finalize, expire): NOT_FOUND
     * when missing, NODE_UNREACHABLE when the read failed.
     *
     * @return array<string, mixed>
     */
    private function requireOwnRecovery(string $action): array
    {
        return SocialRecovery::asRecord($this->identity, $this->readRecoveryStream($action, $this->identity))
            ?? throw new VarnirException(
                ErrorCode::NotFound,
                "No recovery record found for {$this->identity} - was this client built from startRecovery?"
            );
    }

    /**
     * Completes the recovery once the 48-hour wait (the record's `finalAt`)
     * has passed: the account moves to the new identity derived from the new
     * key, which also gets 90% of the bond, and the old identity is
     * tombstoned. Called on the client startRecovery returned (or one built
     * with `identity` set to the record id and the same key). Work then
     * continues from the new identity, not from this client.
     */
    public function finalizeRecovery(): string
    {
        $record = $this->requireOwnRecovery('finalizeRecovery');
        $io = SocialRecovery::finalizeInput($this->identity, $record['target']);

        return $this->sendRecoveryTx('finalizeRecovery', 'finalize', $io['i'], $io['o']);
    }

    /** Closes this recovery as expired once its 7-day session has passed without enough approvals. The bond is burnt. Called on the session client. */
    public function expireRecovery(): string
    {
        $record = $this->requireOwnRecovery('expireRecovery');
        $io = SocialRecovery::expireInput($this->identity, $record['target']);

        return $this->sendRecoveryTx('expireRecovery', 'expire', $io['i'], $io['o']);
    }

    /**
     * A recovery record from agreeing ledger nodes: this client's own
     * identity when null (the record, for a client startRecovery returned).
     * null means the nodes agree `$recordId` is not a guardian-key recovery
     * record. A read that failed, or on which the nodes disagree, is a
     * retryable NODE_UNREACHABLE, never null.
     *
     * @return array<string, mixed>|null the record, with its `id`
     */
    public function getRecovery(?string $recordId = null): ?array
    {
        $recordId ??= $this->identity;

        return SocialRecovery::asRecord($recordId, $this->readRecoveryStream('getRecovery', $recordId));
    }
}
