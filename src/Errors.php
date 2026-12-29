<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Turning what a ledger said into a code a caller can branch on.
 *
 * The codes themselves are ErrorCode, and the failure that carries one is
 * VarnirException - each in its own file, because this autoloader is pure
 * PSR-4 and a class sharing another's file is invisible until that other one
 * is loaded.
 */
final class Errors
{
    /**
     * Varnir.CryptoTransfer's repeat-guard refusal; captures the prior umid
     * and its ISO time. Matches the TypeScript reference's
     * REPEAT_PAYMENT_PATTERN exactly - same groups, same case-insensitivity,
     * unanchored.
     */
    private const REPEAT_PAYMENT_PATTERN =
        '/repeat payment: identical to (\S+) at (\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z)/i';

    /**
     * [priorUmid, priorAt] from a REPEAT_PAYMENT refusal, else null.
     *
     * @return array{priorUmid: string, priorAt: string}|null
     */
    public static function parseRepeatRefusal(string $message): ?array
    {
        if (preg_match(self::REPEAT_PAYMENT_PATTERN, $message, $matches) !== 1) {
            return null;
        }

        return ['priorUmid' => $matches[1], 'priorAt' => $matches[2]];
    }

    /**
     * Maps a ledger rejection string to a stable code.
     *
     * THE ORDER OF THESE CHECKS IS LOAD-BEARING, and every ordering
     * constraint below was paid for in an earlier port. Anything unrecognised
     * becomes CONTRACT_REJECTED - the honest answer, rather than a guess that
     * sends a caller to fix the wrong thing.
     *
     * Kept semantically aligned with the other five ports. A code that means
     * one thing in PHP and another in Python is worse than no code.
     */
    /** Matches Varnir.Recovery's outgoing rejection and captures the successor identity id. */
    private const IDENTITY_RECOVERED_PATTERN = '/identity recovered\s*-\s*new identity is ([0-9a-f]{64})/i';

    /** The ISO release time a "held until" refusal names. */
    private const WITHDRAWAL_HELD_UNTIL_PATTERN =
        '/(?:withdrawal|transfer|payment)\s+held\s+until\s+(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z)/i';

    /** The ISO release time a WITHDRAWAL_HELD refusal names, or null. */
    public static function parseHeldUntil(string $message): ?string
    {
        return preg_match(self::WITHDRAWAL_HELD_UNTIL_PATTERN, $message, $matches) === 1 ? $matches[1] : null;
    }

    /** The successor identity an IDENTITY_RECOVERED refusal names, or null. */
    public static function parseRecoveredIdentity(string $message): ?string
    {
        return preg_match(self::IDENTITY_RECOVERED_PATTERN, $message, $matches) === 1 ? strtolower($matches[1]) : null;
    }

    /**
     * Which hold code a (lower-cased) rejection names, or null. Checked before
     * every broader bucket, as the reference does.
     */
    private static function classifyHold(string $m): ?ErrorCode
    {
        if (str_contains($m, 'hold_owner_key_required')
            || preg_match('/(speed-?up|holdrelease|release|turn\w* (?:it )?off|disabl\w*|holdconfig)[^.]{0,60}needs? the owner key/', $m) === 1) {
            return ErrorCode::HoldOwnerKeyRequired;
        }
        if (str_contains($m, 'hold_speedup_locked') || preg_match('/speed-?up (?:is )?locked/', $m) === 1) {
            return ErrorCode::HoldSpeedupLocked;
        }
        if (str_contains($m, 'hold_code_invalid')
            || preg_match('/invalid (?:hold|speed-?up) code/', $m) === 1
            || preg_match('/(?:hold|speed-?up) code (?:is )?invalid/', $m) === 1) {
            return ErrorCode::HoldCodeInvalid;
        }
        if (str_contains($m, 'hold_not_active')
            || preg_match('/hold (?:is )?not active/', $m) === 1
            || preg_match('/hold (?:already|was already) (?:released|cancel)/', $m) === 1) {
            return ErrorCode::HoldNotActive;
        }
        if (str_contains($m, 'withdrawal_held')
            || preg_match(self::WITHDRAWAL_HELD_UNTIL_PATTERN, $m) === 1
            || preg_match('/withdrawal (?:is )?held/', $m) === 1) {
            return ErrorCode::WithdrawalHeld;
        }

        return null;
    }

    public static function classifyRejection(string $message): ErrorCode
    {
        $m = strtolower($message);
        $has = static fn (string $needle): bool => str_contains($m, $needle);

        if (preg_match(self::IDENTITY_RECOVERED_PATTERN, $message) === 1) {
            return ErrorCode::IdentityRecovered;
        }

        // REPEAT_PAYMENT: the repeat-payment guard. This port has no
        // IDENTITY_RECOVERED classification (checked separately, by
        // substring, against the raw error in Client::send), so this check
        // runs FIRST, matching the Python, .NET and Kotlin ports' ordering
        // for a port in that shape.
        if (self::parseRepeatRefusal($message) !== null) {
            return ErrorCode::RepeatPayment;
        }

        // The new-recipient hold. Before ALREADY_SETTLED ("hold already
        // cancelled" would land in its `already cancel` match) and before
        // NOT_OWNER (the owner-key refusal is more specific).
        $hold = self::classifyHold($m);
        if ($hold !== null) {
            return $hold;
        }

        // TREASURY_GATED before ALREADY_SETTLED: "approval mismatched" would
        // otherwise read as a settled state when it is an authority problem.
        if (($has('treasury') && $has('gated'))
            || $has('approval mismatched')
            || $has('cannot verify your own proposal')
            || $has('verifier key cannot raise')) {
            return ErrorCode::TreasuryGated;
        }

        if ($has('already filled') || $has('already fully filled') || $has('order already')
            || $has('approved already')
            // The void lifecycle: a second void, and a confirm of a voided
            // proposal. Terminal in the same way "approved already" is.
            || $has('voided already') || $has('proposal voided')
            || $has('already signed') || $has('already settled')
            || preg_match('/already\s+(filled|settled|cancel)/', $m) === 1
            // onboard is idempotent: an existing stream name is a success,
            // not a failure, so it buckets as already-settled.
            || $has('stream name exists')) {
            return ErrorCode::AlreadySettled;
        }

        // Note the contract's own "to low" typo - matched as written.
        if ($has('part-balance') || $has('balance to low') || $has('balance too low')) {
            return ErrorCode::InsufficientBalance;
        }

        // Spend-policy rejections carry the code verbatim as the reject
        // string, so they precede the generic authority and fallback buckets.
        foreach ([
            'policy_per_tx_exceeded' => ErrorCode::PolicyPerTxExceeded,
            'policy_asset_denied' => ErrorCode::PolicyAssetDenied,
            'policy_recipient_denied' => ErrorCode::PolicyRecipientDenied,
            'policy_period_cap_exceeded' => ErrorCode::PolicyPeriodCapExceeded,
            'policy_cosign_required' => ErrorCode::PolicyCosignRequired,
        ] as $needle => $code) {
            if ($has($needle)) {
                return $code;
            }
        }

        if ($has('off-ledger key')) {
            return ErrorCode::NotOwner;
        }

        if ($has('scope_denied') || preg_match("/does not have the '.*' permission/", $m) === 1) {
            return ErrorCode::ScopeDenied;
        }

        // BEFORE the NOT_OWNER block, and that placement is the point.
        // Activeledger 4.8.0 rejects a lapsed AUTHORITY with 1235 "Signature
        // Expired", distinct from the 1220 "Signature Incorrect" it raises for
        // a key that is not yours. Bucketing them together would tell a caller
        // "that is not your key" about a key that IS theirs and worked
        // yesterday - sending them to re-provision when they need to re-date.
        if ($has('signature expired')) {
            return ErrorCode::Expired;
        }

        if ($has('stake permission') || $has('incorrect signing key') || $has('afx missing')
            || $has('read-only and cannot') || $has('no owner found')
            || $has('no contract authority') || $has('no authority to void')
            // The repeat-payment guard's override: only the stake-100 owner
            // key may set repeat:true.
            || $has('repeat override needs the owner key')
            || $has('needs exactly one stake-100 owner key')
            || $has('an owner trade needs exactly one')) {
            return ErrorCode::NotOwner;
        }

        if ($has('has expired') || $has('order expired') || $has('proposal expired')
            // scanner-web's REST refusal for an authority whose `expire` is
            // present but unparseable. It is ABOUT expiry, so the generic
            // bucket would tell a caller nothing about why a key they believe
            // is live was refused.
            || $has('expiry could not be read')) {
            return ErrorCode::Expired;
        }

        if ($has('is not a treasury proposal') || $has('not a proposal') || $has('proposal mismatched')
            || preg_match('/unknown token|token .* not found/', $m) === 1) {
            return ErrorCode::NotFound;
        }

        if ($has('is not in the token registry') || $has('is missing $stream')
            || $has('must be a decimal integer') || $has('decimal integer string')
            || $has('missing proposal to void')
            // The repeat-payment guard's own malformed-input checks.
            || $has('invalid repeat flag') || $has('invalid payment ref')
            || $has('onboard - extraidentities is not accepted')
            || $has('recovery start - carrykeys may only name stake-0 or stake-80 keys')) {
            return ErrorCode::Validation;
        }

        return ErrorCode::ContractRejected;
    }

    /**
     * Builds an exception from a ledger rejection string.
     *
     * @param list<string> $errors
     */
    public static function fromRejection(
        string $message,
        bool $afterTransportFailure = false,
        ?string $umid = null,
        array $errors = [],
    ): VarnirException {
        $code = self::classifyRejection($message);
        $prior = $code === ErrorCode::RepeatPayment ? self::parseRepeatRefusal($message) : null;
        $successor = $code === ErrorCode::IdentityRecovered ? self::parseRecoveredIdentity($message) : null;
        $heldUntil = $code === ErrorCode::WithdrawalHeld ? self::parseHeldUntil($message) : null;

        // Only transport failures are worth retrying unchanged; a contract
        // that refused will refuse the same transaction again.
        return new VarnirException(
            $code,
            $message,
            $code === ErrorCode::NodeUnreachable,
            priorUmid: $prior['priorUmid'] ?? null,
            priorAt: $prior['priorAt'] ?? null,
            afterTransportFailure: $afterTransportFailure,
            newIdentity: $successor,
            holdUntil: $heldUntil,
            umid: $umid,
            errors: $errors,
        );
    }

    /**
     * The rejection for a node's answer in which nothing committed.
     *
     * Every error is read: an undecided one is the message wherever it is in
     * the list, so the code is never that of the refusal beside it (a caller
     * would act on that). The one exception is onboarding's "Stream Name
     * Exists": that name is taken whatever became of this transaction.
     *
     * The undecided texts are the entry node's own, and anchored: a contract's
     * refusal that merely quotes one of them is still a refusal.
     *
     * @internal
     */
    public static function rejectionOf(mixed $answer, bool $hadTransportFailure): VarnirException
    {
        $summary = is_array($answer) ? ($answer['$summary'] ?? null) : null;
        $listed = is_array($summary) ? ($summary['errors'] ?? null) : null;
        $errors = array_map(
            static fn (mixed $e): string => is_string($e) ? $e : ($e === null ? '' : (string) json_encode($e)),
            is_array($listed) && array_is_list($listed) ? $listed : [],
        );

        $notConfirmed = '/^Result not confirmed\b/';
        $undecided = '/^(Transaction (Expired|Exists)\b|Could not check whether [0-9a-f]{64} was already accepted\b)/';
        $found = array_values(preg_grep($notConfirmed, $errors) ?: preg_grep($undecided, $errors) ?: [])[0] ?? null;
        if ($found !== null) {
            // The umid the node resent the transaction under, when it says so.
            $named = preg_match('/\(resent as ([0-9a-f]{64})\)\z/', $found, $m) === 1
                || preg_match('/([0-9a-f]{64})/', $found, $m) === 1;
            $exists = array_values(preg_grep('/Stream Name Exists/i', $errors) ?: [])[0] ?? $found;

            return self::fromRejection($exists, true, $named ? $m[1] : null, $errors);
        }
        if ($errors !== []) {
            return self::fromRejection(implode('; ', $errors), $hadTransportFailure, null, $errors);
        }

        $message = is_array($summary)
            ? 'the ledger answered no commits and no errors: the outcome is unknown'
            : 'the node answered without a result (' . substr((string) json_encode($answer), 0, 200) . '): the outcome is unknown';

        return self::fromRejection($message, true, null, [$message]);
    }
}
