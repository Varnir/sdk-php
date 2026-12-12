<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;
use Activeledger\JsonObject;

/**
 * Social recovery with guardian identities (Varnir.Recovery, scheme
 * identity-v1): the pure part - constants, the input of every entry, the
 * transaction body, and the helpers that read what the ledger stores. The
 * client methods are in the Recovery trait.
 *
 * The contract, Varnir.Recovery, is the source of
 * truth for every entry, field and refusal. This is a port of
 * the TypeScript SDK's src/recovery.ts, held to the same bytes by
 * tests/vectors/recovery-guardian.json.
 *
 * The owner names 3 to 10 guardian identities and a threshold; each guardian
 * acknowledges. Someone who lost the key has a payer identity hold the bond,
 * then starts a recovery with a brand-new key. Guardians approve with their
 * own keys after checking the new key's fingerprint with the person. Once the
 * threshold is met a 48-hour wait starts, during which the owner can cancel;
 * after it, finalize moves the account to the new key.
 */
final class SocialRecovery
{
    /** The only configuration scheme the contract accepts: guardians are Varnir identity ids. */
    public const SCHEME = 'identity-v1';

    /** The domain tags of the signed statements, as the contract's DOMAIN_* constants. */
    public const DOMAIN_APPROVE = 'varnir.recovery.approve.v1';
    public const DOMAIN_WITHDRAW = 'varnir.recovery.withdraw.v1';
    public const DOMAIN_ACKNOWLEDGE = 'varnir.recovery.acknowledge.v1';
    public const DOMAIN_BOND = 'varnir.recovery.bond.v1';

    /** At least 3 guardians, at most 10, threshold from 2 to the count minus 1. */
    public const MIN_GUARDIANS = 3;
    public const MAX_GUARDIANS = 10;
    public const MIN_THRESHOLD = 2;
    /** A signed approve or withdraw statement's expiresAt must be at most this far ahead of the ledger's clock. */
    public const STATEMENT_WINDOW_MS = 60 * 60 * 1000;
    /** What this client signs: 50 minutes, inside the window so node clock skew does not refuse it. */
    public const STATEMENT_TTL_MS = 50 * 60 * 1000;
    /** A bond hold lasts this long; startRecovery must take it before then. */
    public const BOND_HOLD_MS = 60 * 60 * 1000;
    /** From the threshold being met to finalAt: the owner's window to cancel. */
    public const WAIT_MS = 48 * 60 * 60 * 1000;
    /** On a completed recovery this share of the bond is added to the recovered account; the rest is burnt. */
    public const BOND_REFUND_PERCENT = 90;
    /** The bond's bounds (credits; 1 credit = US$0.01). The amount in force is contract data. */
    public const BOND_MIN_CREDITS = 10_000;
    public const BOND_MAX_CREDITS = 100_000;

    /**
     * Every kind of Varnir.Recovery refusal, in the order refusal() tries
     * them: the contract texts that identify it (each a substring of the
     * refusal) and the reason to show a person.
     *
     * @var list<array{kind: string, match: list<string>, reason: string}>
     */
    public const REFUSALS = [
        ['kind' => 'alreadySetUp', 'match' => ['Recovery setup - already set up'], 'reason' => 'Recovery is already set up on this identity. Change the guardians with an update instead.'],
        ['kind' => 'notSetUp', 'match' => ['recovery is not set up'], 'reason' => 'Recovery is not set up on this identity.'],
        ['kind' => 'emailedCodeConfig', 'match' => ['emailed-code guardians are no longer supported'], 'reason' => 'This identity still has the old email guardians, which no longer work. The owner must set up guardian identities.'],
        ['kind' => 'emailRefused', 'match' => ['email fields are refused'], 'reason' => 'Guardians are Varnir identities. An email address is never accepted.'],
        ['kind' => 'invalidGuardianSet', 'match' => ['Recovery setup - between', 'Recovery setup - each guardian', 'Recovery setup - duplicate guardian', 'Recovery setup - the owner cannot guard itself', 'Recovery setup - threshold must be', 'Recovery setup - scheme must be', 'Recovery setup - unknown field'], 'reason' => 'Choose 3 to 10 different guardian identities, not your own, and a threshold from 2 to the number of guardians minus 1.'],
        ['kind' => 'guardianNotEligible', 'match' => ['Recovery - guardian '], 'reason' => 'One of the guardians cannot act as a guardian (not an ordinary identity with one owner key, recovered, frozen or a Varnir service). Choose another.'],
        ['kind' => 'guardianKey', 'match' => ['a guardian signs with its single stake-100 owner key alone'], 'reason' => 'A guardian must sign with its own owner key. Agent, scoped and co-sign keys can\'t.'],
        ['kind' => 'ownerKey', 'match' => ['Recovery cancel - requires the identity\'s single live stake-100 owner key', 'Recovery - requires the identity\'s stake-100 owner key'], 'reason' => 'Only the identity\'s owner key can do this.'],
        ['kind' => 'recoveryActive', 'match' => ['a recovery is already active on this identity', 'refused while a recovery is active'], 'reason' => 'A recovery is already in progress on this identity.'],
        ['kind' => 'cooldown', 'match' => ['cooldown: wait 24h'], 'reason' => 'A recovery closed less than 24 hours ago. Try again after the 24-hour cooldown.'],
        ['kind' => 'frozen', 'match' => ['Identity frozen - a social recovery is in its 48h waiting period'], 'reason' => 'This identity is frozen while a recovery is in its 48-hour wait.'],
        ['kind' => 'configChanged', 'match' => ['Recovery acknowledge - the configuration is now version', 'Recovery acknowledge - setupUmid does not name'], 'reason' => 'The owner\'s guardian list has changed. Read it again and acknowledge the current version.'],
        ['kind' => 'alreadyAcknowledged', 'match' => ['already acknowledged at this version'], 'reason' => 'You have already acknowledged this guardian list.'],
        ['kind' => 'notGuardian', 'match' => ['Recovery approve - not a guardian of this recovery', 'Recovery acknowledge - not a guardian of this identity'], 'reason' => 'This identity is not one of the guardians.'],
        ['kind' => 'noBondConfigured', 'match' => ['Recovery bond - no bond amount is configured', 'Recovery start - recovery is not configured (no bond amount)'], 'reason' => 'Recovery is not open on this network yet: no bond amount is set.'],
        ['kind' => 'bondAmountChanged', 'match' => ['Recovery bond - the bond in force is', 'Recovery start - the payer\'s bond is not the'], 'reason' => 'The bond amount has changed. Read it again; release the old hold if there is one, then bond again.'],
        ['kind' => 'bondRequestExpired', 'match' => ['Recovery bond - the signed request has expired', 'Recovery bond - notAfter is too far ahead'], 'reason' => 'The bond request expired before it reached the ledger. Sign it again.'],
        ['kind' => 'bondHoldOpen', 'match' => ['a bond hold is already open'], 'reason' => 'The payer already holds a bond. Release it before holding another.'],
        ['kind' => 'bondKeyUsed', 'match' => ['a recovery already took a bond for that key'], 'reason' => 'A recovery already used a bond for this key. Make a fresh key.'],
        ['kind' => 'noBondHold', 'match' => ['the payer holds no recovery bond', 'Recovery releaseBond - no bond hold is open'], 'reason' => 'The payer holds no bond. The payer must hold the bond before the recovery starts.'],
        ['kind' => 'bondMismatch', 'match' => ['the payer\'s bond is bound to another key', 'the payer\'s bond is bound to another target'], 'reason' => 'The payer\'s bond is for another key or another identity. Release it and bond again.'],
        ['kind' => 'bondHoldExpired', 'match' => ['the payer\'s bond hold has expired'], 'reason' => 'The payer\'s bond hold has expired (it lasts one hour). Release it and bond again.'],
        ['kind' => 'payerIsTarget', 'match' => ['the payer cannot be the identity being recovered'], 'reason' => 'The payer must be a different identity from the one being recovered.'],
        ['kind' => 'memberPayer', 'match' => ['the payer belongs to a tenancy; only a hub identity can pay a recovery bond'], 'reason' => 'The payer belongs to a tenancy. Only a Varnir identity outside a tenancy can pay a recovery bond.'],
        ['kind' => 'notEnoughCredits', 'match' => ['Credits - not enough credits'], 'reason' => 'The payer does not have enough credits for the bond.'],
        ['kind' => 'keyHasIdentity', 'match' => ['that key already has an identity'], 'reason' => 'This key already has an identity. Make a fresh key for the recovery and never onboard it.'],
        ['kind' => 'carryKeys', 'match' => ['Recovery start - carryKeys'], 'reason' => 'The keys to carry over are not valid: name only the identity\'s own non-owner keys, including every co-sign key and the treasury key.'],
        ['kind' => 'statementExpired', 'match' => ['the signed statement has expired', 'expiresAt is more than 1 hour ahead', 'expiresAt must be an ISO time'], 'reason' => 'The signed statement expired before it reached the ledger. Sign it again.'],
        ['kind' => 'alreadyApproved', 'match' => ['Recovery approve - this guardian already approved'], 'reason' => 'This guardian has already approved this recovery.'],
        ['kind' => 'sameSigningKey', 'match' => ['that signing key already approved for another guardian'], 'reason' => 'The same key already approved as another guardian. Each guardian must use its own key.'],
        ['kind' => 'oldEpoch', 'match' => ['Recovery approve - the statement names epoch'], 'reason' => 'This approval was signed before the guardian withdrew. Sign a new approval.'],
        ['kind' => 'statementMismatch', 'match' => ['the statement names another record', 'the statement or $o.target names another target', 'the statement names another new key', 'the statement names other carried keys', 'the statement names another approval', '$o.owner is not the identity named in the statement'], 'reason' => 'The signed statement does not match the recovery on the ledger. Read the recovery again and sign afresh.'],
        ['kind' => 'notAwaiting', 'match' => ['the threshold is met; only the owner\'s cancel can stop this recovery now'], 'reason' => 'Enough guardians have approved. Only the owner can stop this recovery now.'],
        ['kind' => 'noApproval', 'match' => ['this guardian has no approval to withdraw'], 'reason' => 'This guardian has no approval to withdraw.'],
        ['kind' => 'sessionExpired', 'match' => ['session expired; submit an expire transaction'], 'reason' => 'This recovery has passed its 7 days and can only be closed as expired.'],
        ['kind' => 'notExpired', 'match' => ['Recovery expire - not expired'], 'reason' => 'This recovery has not expired yet.'],
        ['kind' => 'notWaiting', 'match' => ['Recovery finalize - record is not waiting'], 'reason' => 'This recovery is not in its waiting period, so it cannot be completed.'],
        ['kind' => 'finalAtNotReached', 'match' => ['Recovery finalize - finalAt has not been reached'], 'reason' => 'The 48-hour wait has not ended yet.'],
        ['kind' => 'recordNotOpen', 'match' => ['record is not open', 'is not a guardian-key recovery record', 'Recovery - not this identity\'s active recovery'], 'reason' => 'This recovery is closed or is not the active recovery of that identity.'],
        ['kind' => 'removedEntry', 'match' => ['was removed with the emailed codes'], 'reason' => 'Emailed recovery codes are gone. Guardians approve with their own Varnir keys.'],
    ];

    /** sha256 hex of a UTF-8 string, as the contract's this.sha256. */
    public static function sha256(string $s): string
    {
        return hash('sha256', $s);
    }

    /**
     * JSON.stringify of a list of strings and whole numbers.
     *
     * @param list<string|int> $items
     */
    private static function json(array $items): string
    {
        return json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * What a guardian signs for the carried keys: sha256 of the JSON of the list, sorted.
     *
     * @param list<string> $carryKeys
     */
    public static function carryKeysHash(array $carryKeys): string
    {
        sort($carryKeys, SORT_STRING);

        return self::sha256(self::json(array_values($carryKeys)));
    }

    private static function refuse(string $message): VarnirException
    {
        return new VarnirException(ErrorCode::Validation, $message);
    }

    private static function requireId(string $value, string $what): void
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $value) !== 1) {
            throw self::refuse("{$what} must be a Varnir identity or stream id (64 lower-case hex).");
        }
    }

    /**
     * Checks a guardian set before anything is signed: 3 to 10 distinct
     * identity ids, none the owner's own, and a threshold from 2 to the count
     * minus 1. The contract checks all of it again, and also that each
     * guardian is an existing, eligible identity. Never an email: a recovery
     * setup is public on the ledger and permanent.
     *
     * @param list<mixed> $guardians
     * @return list<string>
     */
    private static function guardianSet(string $method, string $owner, array $guardians, int $threshold): array
    {
        $count = count($guardians);
        if ($count < self::MIN_GUARDIANS || $count > self::MAX_GUARDIANS) {
            throw self::refuse(sprintf('%s needs %d to %d guardians.', $method, self::MIN_GUARDIANS, self::MAX_GUARDIANS));
        }
        $seen = [];
        foreach ($guardians as $id) {
            if (!is_string($id)) {
                throw self::refuse("{$method}: each guardian must be a Varnir identity or stream id (64 lower-case hex).");
            }
            self::requireId($id, "{$method}: each guardian");
            if (isset($seen[$id])) {
                throw self::refuse("{$method}: guardian {$id} is listed twice.");
            }
            $seen[$id] = true;
            if ($id === $owner) {
                throw self::refuse("{$method}: an identity cannot be its own guardian.");
            }
        }
        if ($threshold < self::MIN_THRESHOLD || $threshold > $count - 1) {
            throw self::refuse(sprintf(
                '%s: the threshold must be a whole number from %d to %d (the guardian count minus 1).',
                $method,
                self::MIN_THRESHOLD,
                $count - 1,
            ));
        }

        return array_values($guardians);
    }

    /** Both identity ids, and never the same one (the contract refuses it too). */
    private static function requirePayerAndTarget(string $method, string $payer, string $target): void
    {
        self::requireId($target, "{$method}: the identity being recovered");
        self::requireId($payer, "{$method}: the payer");
        if ($payer === $target) {
            throw self::refuse("{$method}: the payer must be a different identity from the one being recovered.");
        }
    }

    private static function stream(string $id): JsonObject
    {
        return CanonicalJson::object()->set('$stream', $id);
    }

    /** An ISO 8601 UTC time with milliseconds, as JavaScript's toISOString. */
    public static function iso(int $ms): string
    {
        $seconds = intdiv($ms, 1000);
        $millis = $ms % 1000;
        if ($millis < 0) {
            $seconds -= 1;
            $millis += 1000;
        }

        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $millis);
    }

    // -- inputs, one per entry ------------------------------------------------

    /**
     * `setup`'s $i, signed by the owner's single stake-100 key.
     *
     * @param list<string> $guardians
     */
    public static function setupInput(string $owner, array $guardians, int $threshold): JsonObject
    {
        $guardians = self::guardianSet('setupRecovery', $owner, $guardians, $threshold);

        return CanonicalJson::object()->set('owner', self::stream($owner)
            ->set('scheme', self::SCHEME)
            ->set('guardians', $guardians)
            ->set('threshold', $threshold));
    }

    /**
     * `update`'s $i, signed by the owner: a new guardian set (applied after 48
     * hours), or `$revert` alone to drop a staged change.
     *
     * @param list<string>|null $guardians
     */
    public static function updateInput(string $owner, ?array $guardians = null, ?int $threshold = null, bool $revert = false): JsonObject
    {
        if ($revert) {
            if ($guardians !== null || $threshold !== null) {
                throw self::refuse('updateRecovery: a revert carries only {revert: true}.');
            }

            return CanonicalJson::object()->set('owner', self::stream($owner)->set('revert', true));
        }
        $guardians = self::guardianSet('updateRecovery', $owner, $guardians ?? [], $threshold ?? 0);

        return CanonicalJson::object()->set('owner', self::stream($owner)
            ->set('scheme', self::SCHEME)
            ->set('guardians', $guardians)
            ->set('threshold', $threshold));
    }

    /** `disable`'s $i, signed by the owner: turns recovery off after 48 hours. */
    public static function disableInput(string $owner): JsonObject
    {
        return CanonicalJson::object()->set('owner', self::stream($owner));
    }

    /**
     * `acknowledge`, signed by the guardian: bound to the owner's config
     * version and the umid of the setup or update that made it.
     *
     * @return array{i: JsonObject, o: JsonObject}
     */
    public static function acknowledgeInput(string $guardian, string $owner, int $configVersion, string $setupUmid): array
    {
        return [
            'i' => CanonicalJson::object()->set('guardian', self::stream($guardian)
                ->set('domain', self::DOMAIN_ACKNOWLEDGE)
                ->set('owner', $owner)
                ->set('configVersion', $configVersion)
                ->set('setupUmid', $setupUmid)),
            'o' => CanonicalJson::object()->set('owner', self::stream($owner)),
        ];
    }

    /**
     * `bond`'s $i, signed by the payer: holds `$credits` for a recovery of
     * `$target` by the key whose on-wire public key is `$newPublicKey` (the
     * hold is bound to its sha256). notAfter is 55 minutes from `$now` (ms),
     * inside the contract's 1-hour limit.
     */
    public static function bondInput(string $payer, string $newPublicKey, string $target, int $credits, int $now): JsonObject
    {
        self::requirePayerAndTarget('bondRecovery', $payer, $target);
        if ($credits < self::BOND_MIN_CREDITS || $credits > self::BOND_MAX_CREDITS) {
            throw self::refuse(sprintf(
                'bondRecovery: the bond must be a whole number of credits from %d to %d; got %d.',
                self::BOND_MIN_CREDITS,
                self::BOND_MAX_CREDITS,
                $credits,
            ));
        }
        if ($newPublicKey === '') {
            throw self::refuse("bondRecovery: give the recovery's new public key.");
        }

        return CanonicalJson::object()->set('payer', self::stream($payer)
            ->set('domain', self::DOMAIN_BOND)
            ->set('keyHash', self::sha256($newPublicKey))
            ->set('target', $target)
            ->set('credits', $credits)
            ->set('notAfter', $now + self::BOND_HOLD_MS - 5 * 60 * 1000));
    }

    /** `releaseBond`'s $i, signed by the payer: gives an untaken bond hold back. */
    public static function releaseBondInput(string $payer): JsonObject
    {
        return CanonicalJson::object()->set('payer', self::stream($payer));
    }

    /**
     * `start`, self-signed by the new key ($selfsign, signature under "otk"),
     * naming the payer whose hold it takes.
     *
     * @param list<string> $carryKeys
     * @return array{i: JsonObject, o: JsonObject}
     */
    public static function startInput(string $newPublicKey, string $keyType, string $target, string $payer, array $carryKeys = []): array
    {
        self::requirePayerAndTarget('startRecovery', $payer, $target);

        return [
            'i' => CanonicalJson::object()->set('otk', CanonicalJson::object()
                ->set('publicKey', $newPublicKey)
                ->set('type', $keyType)
                ->set('target', $target)
                ->set('carryKeys', array_values($carryKeys))),
            'o' => CanonicalJson::object()->set('target', self::stream($target))->set('payer', self::stream($payer)),
        ];
    }

    /**
     * `approve`, signed by the guardian, and `body`: the hash the contract
     * stores for this approval.
     * `$newPublicKey` is the record's newKey.public, `$carryKeys` its
     * carryKeys, `$epoch` the guardian's withdraw count on it (epochOf),
     * `$now` ms; the statement expires STATEMENT_TTL_MS later.
     *
     * @param list<string> $carryKeys
     * @return array{i: JsonObject, o: JsonObject, body: string}
     */
    public static function approveInput(
        string $guardian,
        string $record,
        string $newPublicKey,
        string $target,
        array $carryKeys,
        int $epoch,
        int $now,
    ): array {
        $newKey = self::sha256($newPublicKey);
        $carry = self::carryKeysHash($carryKeys);
        $expiresAt = self::iso($now + self::STATEMENT_TTL_MS);

        return [
            'i' => CanonicalJson::object()->set('guardian', self::stream($guardian)
                ->set('domain', self::DOMAIN_APPROVE)
                ->set('record', $record)
                ->set('newKey', $newKey)
                ->set('target', $target)
                ->set('carryKeys', $carry)
                ->set('epoch', $epoch)
                ->set('expiresAt', $expiresAt)),
            'o' => CanonicalJson::object()->set('record', self::stream($record))->set('target', self::stream($target)),
            'body' => self::sha256(self::json([$guardian, self::DOMAIN_APPROVE, $record, $newKey, $target, $carry, $epoch, $expiresAt])),
        ];
    }

    /**
     * `cancel` (the owner's veto), signed by the target's single stake-100 key.
     *
     * @return array{i: JsonObject, o: JsonObject}
     */
    public static function cancelInput(string $owner, string $record): array
    {
        return ['i' => CanonicalJson::object()->set('owner', self::stream($owner)), 'o' => CanonicalJson::object()->set('record', self::stream($record))];
    }

    /**
     * `finalize`, signed by the new key on the record stream, once finalAt has passed.
     *
     * @return array{i: JsonObject, o: JsonObject}
     */
    public static function finalizeInput(string $record, string $target): array
    {
        return ['i' => CanonicalJson::object()->set('record', self::stream($record)), 'o' => CanonicalJson::object()->set('target', self::stream($target))];
    }

    /**
     * `expire`, signed by the new key on the record stream, once a record still awaiting approvals is past expiresAt.
     *
     * @return array{i: JsonObject, o: JsonObject}
     */
    public static function expireInput(string $record, string $target): array
    {
        return ['i' => CanonicalJson::object()->set('record', self::stream($record)), 'o' => CanonicalJson::object()->set('target', self::stream($target))];
    }

    /**
     * One unsigned Varnir.Recovery transaction body, fields in the order the
     * reference signs them. `$contract` is "<id>@<version>"; a null `$o`
     * leaves $o out.
     */
    public static function txBody(string $contract, string $namespace, string $entry, JsonObject $i, ?JsonObject $o, int $expire): JsonObject
    {
        $tx = CanonicalJson::object()
            ->set('$namespace', $namespace)
            ->set('$contract', $contract)
            ->set('$entry', $entry)
            ->set('$expire', $expire)
            ->set('$i', $i);

        return $o === null ? $tx : $tx->set('$o', $o);
    }

    // -- what the ledger stores (decoded JSON: the `recovery` block and the record) --

    /** JavaScript truthiness of a decoded JSON value (an array, list or object, is always truthy). */
    private static function truthy(mixed $v): bool
    {
        return match (true) {
            $v === null => false,
            is_bool($v) => $v,
            is_int($v), is_float($v) => $v != 0 && !is_nan((float) $v),
            is_string($v) => $v !== '',
            default => true,
        };
    }

    /** A whole JSON number (JavaScript's Number.isInteger), or null. */
    private static function whole(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= 9_007_199_254_740_991) {
            return (int) $v;
        }

        return null;
    }

    /**
     * Whether `$config` (an identity's `recovery` block) is a guardian configuration the current contract accepts.
     *
     * @param array<string, mixed>|null $config
     */
    public static function isConfigured(?array $config): bool
    {
        return $config !== null && ($config['scheme'] ?? null) === self::SCHEME && is_array($config['guardians'] ?? null)
            && array_is_list($config['guardians']);
    }

    /**
     * The configuration in force at `$now` (ms), as the contract's
     * effective() reads it: a staged change whose effectiveAt has passed is
     * applied (unless a recovery is active), starting a new version with no
     * acknowledgements. An acknowledgement must name this version and its
     * setupUmid, even before the next owner transaction writes it.
     *
     * @param array<string, mixed>|null $config
     * @return array<string, mixed>|null
     */
    public static function effectiveConfig(?array $config, int $now): ?array
    {
        if ($config === null) {
            return null;
        }
        $pending = $config['pending'] ?? null;
        if (!self::isConfigured($config) || !is_array($pending) || self::truthy($config['active'] ?? null)) {
            return $config;
        }
        // An effectiveAt that does not parse never holds a change back (the reference's NaN comparison).
        $at = self::parseIsoMs($pending['effectiveAt'] ?? null);
        if ($at !== null && $now < $at) {
            return $config;
        }
        $base = ['version' => (self::whole($config['version'] ?? null) ?? 0) + 1];
        if (self::truthy($config['lastClosedAt'] ?? null)) {
            $base['lastClosedAt'] = $config['lastClosedAt'];
        }
        if (($pending['disable'] ?? null) === true) {
            return $base;
        }
        $guardians = $pending['guardians'] ?? null;
        $threshold = self::whole($pending['threshold'] ?? null);
        if (!is_array($guardians) || !array_is_list($guardians) || $threshold === null) {
            unset($config['pending']);

            return $config;
        }
        $base['scheme'] = self::SCHEME;
        $base['guardians'] = $guardians;
        $base['threshold'] = $threshold;
        $base['guardianCount'] = count($guardians);
        if (array_key_exists('umid', $pending)) {
            $base['setupUmid'] = $pending['umid'];
        }
        $base['acks'] = [];

        return $base;
    }

    /** Date.parse of an ISO time, in ms; null when it does not parse. */
    private static function parseIsoMs(mixed $value): ?int
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,3})?(Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            return null;
        }
        try {
            return (int) (new \DateTimeImmutable($value))->format('Uv');
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The guardians that acknowledged the configuration's current version. A
     * wallet shows the identity as protected only once at least the threshold
     * of them have: acknowledging is not required for approvals to count, but
     * it shows the guardian's key works and that it agreed.
     *
     * @param array<string, mixed>|null $config
     * @return list<string>
     */
    public static function acknowledgedGuardians(?array $config): array
    {
        if ($config === null || !self::isConfigured($config)) {
            return [];
        }
        $version = $config['version'] ?? null;
        $acks = is_array($config['acks'] ?? null) ? $config['acks'] : [];
        $out = [];
        foreach ($config['guardians'] as $g) {
            if (!is_string($g) || !array_key_exists($g, $acks)) {
                continue;
            }
            $ack = $acks[$g];
            $same = (is_int($ack) || is_float($ack)) && (is_int($version) || is_float($version))
                ? (float) $ack === (float) $version
                : $ack === $version && $ack !== null;
            if ($same) {
                $out[] = $g;
            }
        }

        return $out;
    }

    /**
     * Whether at least the threshold of guardians acknowledged the current version (see acknowledgedGuardians).
     *
     * @param array<string, mixed>|null $config
     */
    public static function isProtected(?array $config): bool
    {
        if ($config === null || !self::isConfigured($config)) {
            return false;
        }
        $threshold = $config['threshold'] ?? null;

        return (is_int($threshold) || is_float($threshold)) && count(self::acknowledgedGuardians($config)) >= $threshold;
    }

    /**
     * The epoch a guardian's next approval must name: its withdraw count on the record; absent or malformed is 0.
     *
     * @param array<string, mixed>|null $record
     */
    public static function epochOf(?array $record, string $guardian): int
    {
        $withdrawals = $record['withdrawals'] ?? null;
        $n = is_array($withdrawals) ? self::whole($withdrawals[$guardian] ?? null) : null;

        return $n !== null && $n > 0 ? $n : 0;
    }

    /**
     * How a bond of `$credits` is split when the recovery completes: `refund`
     * is added to the recovered account, `burnt` is destroyed.
     *
     * @return array{refund: int, burnt: int}
     */
    public static function bondSplit(int $credits): array
    {
        $refund = intdiv($credits * self::BOND_REFUND_PERCENT, 100);

        return ['refund' => $refund, 'burnt' => $credits - $refund];
    }

    /**
     * The plain reason for a Varnir.Recovery refusal message, or null when it
     * is not one. The first matching kind wins, in REFUSALS order.
     *
     * @return array{kind: string, reason: string, message: string}|null
     */
    public static function refusal(?string $message): ?array
    {
        if ($message === null || $message === '') {
            return null;
        }
        foreach (self::REFUSALS as $r) {
            foreach ($r['match'] as $m) {
                if (str_contains($message, $m)) {
                    return ['kind' => $r['kind'], 'reason' => $r['reason'], 'message' => $message];
                }
            }
        }

        return null;
    }

    /**
     * refusal() of an error a recovery method threw (a ledger rejection carries the contract's text in its message).
     *
     * @return array{kind: string, reason: string, message: string}|null
     */
    public static function refusalOf(?\Throwable $error): ?array
    {
        return $error === null ? null : self::refusal($error->getMessage());
    }

    /**
     * The recovery record id and the new identity id a public key would get,
     * computed locally: sha256(publicKey + "recovery") and
     * sha256(publicKey + "identity") over the untagged on-wire key, exactly as
     * Varnir.Recovery's start names them.
     *
     * @return array{recordId: string, newIdentity: string}
     */
    public static function ids(string $publicKey): array
    {
        return Keys::recoveryIds($publicKey);
    }

    /**
     * A record of the current contract (its state, `_id` and `_rev` dropped,
     * with `id`), or null for anything else (a missing stream, an emailed-code
     * record, no target).
     *
     * @param array<string, mixed>|null $doc
     * @return array<string, mixed>|null
     */
    public static function asRecord(string $id, ?array $doc): ?array
    {
        if ($doc === null || ($doc['scheme'] ?? null) !== self::SCHEME || !is_string($doc['target'] ?? null) || $doc['target'] === ''
            || !is_array($doc['guardians'] ?? null)) {
            return null;
        }
        unset($doc['_id'], $doc['_rev']);
        $doc['id'] = $id;

        return $doc;
    }
}
