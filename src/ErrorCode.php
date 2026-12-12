<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Varnir's stable error vocabulary.
 *
 * The string VALUES cross a process boundary and are matched on by callers in
 * every language, so they are the contract - not the PHP case names.
 */
enum ErrorCode: string
{
    case InsufficientBalance = 'INSUFFICIENT_BALANCE';
    case NotOwner = 'NOT_OWNER';
    case AlreadySettled = 'ALREADY_SETTLED';
    case Expired = 'EXPIRED';
    case TreasuryGated = 'TREASURY_GATED';
    case ContractRejected = 'CONTRACT_REJECTED';
    case NotFound = 'NOT_FOUND';
    case Validation = 'VALIDATION';
    case NodeUnreachable = 'NODE_UNREACHABLE';

    case PolicyPerTxExceeded = 'POLICY_PER_TX_EXCEEDED';
    case PolicyAssetDenied = 'POLICY_ASSET_DENIED';
    case PolicyRecipientDenied = 'POLICY_RECIPIENT_DENIED';
    case PolicyPeriodCapExceeded = 'POLICY_PERIOD_CAP_EXCEEDED';
    case PolicyCosignRequired = 'POLICY_COSIGN_REQUIRED';
    case ScopeDenied = 'SCOPE_DENIED';

    /**
     * The repeat-payment guard's own refusal: an identical payment (same
     * sender, asset, amount, recipient and ref) was already sent within the
     * last 10 minutes. VarnirException::$priorUmid/$priorAt carry the prior
     * payment's identity.
     */
    case RepeatPayment = 'REPEAT_PAYMENT';

    /**
     * The transaction COMMITTED (VarnirException::$committedUmid) but what it
     * created could not be read back in time, so whether it moved money or is
     * held for co-sign is not known yet. Never resend: confirm first.
     */
    case OutcomeUnknown = 'OUTCOME_UNKNOWN';

    /**
     * An off-ledger plan cap refused a create (the gateway's `plan_limit`
     * body). Not retryable as-is: free up room or change plan first.
     */
    case PlanLimit = 'PLAN_LIMIT';

    /**
     * Tenant-tagged transfers (Client::transferOnLedger with `tenant`). All
     * four are raised client-side, before anything is signed or sent.
     *
     * TENANT_NOT_MEMBER: no membership record, one that is not this
     * identity's, or one the tenant revoked. TENANT_MEMBERSHIP_EXPIRED: no longer
     * raised (no membership lease, 2026-11-30). TENANT_NEEDS_GATEWAY: the tenant
     * signs every transfer itself (`live`), so only its gateway can send.
     * TENANT_READ_FAILED: the ledger nodes did not agree on the tenant master,
     * a sub-tenant's parent or this identity's own stream; it never means
     * "not a member", and nothing was signed.
     */
    case TenantNotMember = 'TENANT_NOT_MEMBER';
    case TenantMembershipExpired = 'TENANT_MEMBERSHIP_EXPIRED';
    case TenantNeedsGateway = 'TENANT_NEEDS_GATEWAY';
    case TenantReadFailed = 'TENANT_READ_FAILED';

    /**
     * An OUTGOING transaction named an identity social recovery has migrated
     * to a successor. The rejection names the successor, which
     * VarnirException::$newIdentity carries.
     */
    case IdentityRecovered = 'IDENTITY_RECOVERED';

    /**
     * The new-recipient hold family (the new-recipient hold design).
     *
     * WITHDRAWAL_HELD: the payment is held for the first-payment-to-this-
     * recipient delay and nothing has gone out; VarnirException::$holdUntil
     * says when it releases by itself. HOLD_CODE_INVALID: the speed-up code is
     * not a code at all (a well-formed wrong code is NOT an error).
     * HOLD_SPEEDUP_LOCKED: five wrong codes. HOLD_OWNER_KEY_REQUIRED: speed-up
     * and turning the protection off need the stake-100 owner key.
     * HOLD_NOT_ACTIVE: the hold was already released, sped up or cancelled.
     */
    case WithdrawalHeld = 'WITHDRAWAL_HELD';
    case HoldCodeInvalid = 'HOLD_CODE_INVALID';
    case HoldSpeedupLocked = 'HOLD_SPEEDUP_LOCKED';
    case HoldOwnerKeyRequired = 'HOLD_OWNER_KEY_REQUIRED';
    case HoldNotActive = 'HOLD_NOT_ACTIVE';

    /**
     * The wallet-check codes, thrown only as WalletCheckException, whose own
     * `retry` field says what to do (https://docs.varnir.site/sdk/wallet-check).
     */
    case CheckNotEnabled = 'CHECK_NOT_ENABLED';
    case InsufficientCredits = 'INSUFFICIENT_CREDITS';
    case QuoteExpired = 'QUOTE_EXPIRED';
    case HoldRejected = 'HOLD_REJECTED';
    case PriceTooHigh = 'PRICE_TOO_HIGH';
    case UploadRejected = 'UPLOAD_REJECTED';
    case RateLimited = 'RATE_LIMITED';
    case ChargePending = 'CHARGE_PENDING';
    case CheckUnavailable = 'CHECK_UNAVAILABLE';

    /** Whether this is a spend-policy refusal - the key was bounded, not broken. */
    public function isPolicy(): bool
    {
        return in_array($this, [
            self::PolicyPerTxExceeded,
            self::PolicyAssetDenied,
            self::PolicyRecipientDenied,
            self::PolicyPeriodCapExceeded,
            self::PolicyCosignRequired,
            self::ScopeDenied,
        ], true);
    }
}
