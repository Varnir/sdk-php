<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Leaving a tenancy (Varnir.Tenants). Composed into Client; needs the
 * `tenantsContract` option.
 */
trait Tenancy
{
    /**
     * Leaves a tenancy: Varnir.Tenants `leave` clears this identity's
     * membership record (`tm`), whichever tenant wrote it, signed with
     * exactly one of this identity's own live stake-100 owner keys and
     * nothing from the tenant, so a user never needs the tenant's help to
     * leave. Only this identity's own stream is an input.
     *
     * `$tenantId` (optional, 64 lowercase hex) names the tenant as `$r.tenant`
     * (read-only): the ledger then refuses unless the record is that tenant's.
     *
     * Returns `umid` with `alreadyLeft: false` when the record was cleared.
     * When the ledger answers that this identity holds no membership record,
     * it returns `umid: null, alreadyLeft: true`: that is the outcome of a
     * resend after a lost reply (the first leave committed), and also of an
     * identity that never joined; either way it is not a member now. Any other
     * refusal throws the usual VarnirException (a recovered identity is
     * IDENTITY_RECOVERED, a record of another tenant than `$tenantId` is
     * CONTRACT_REJECTED). Bad input and a missing contract id throw
     * VALIDATION before anything is signed; a committed answer carrying no
     * umid is OUTCOME_UNKNOWN.
     *
     * Leaving ends the membership record only. It does not clear markets
     * eligibility, and the tenant's gateway may let the identity join again.
     *
     * @return array{umid: string|null, alreadyLeft: bool}
     */
    public function leaveTenant(?string $tenantId = null): array
    {
        if ($tenantId !== null && preg_match('/^[0-9a-f]{64}\z/', $tenantId) !== 1) {
            throw new VarnirException(
                ErrorCode::Validation,
                'leaveTenant: tenantId must be the 64-character lowercase hex id of the tenant master stream.'
            );
        }
        if ($tenantId === $this->identity) {
            throw new VarnirException(ErrorCode::Validation, 'leaveTenant: tenantId names this identity, not a tenant master.');
        }
        if ($this->tenantsContract === '') {
            throw new VarnirException(
                ErrorCode::Validation,
                "leaveTenant needs the Varnir.Tenants contract id, which this client was not given. Pass tenantsContract to Client::create()."
            );
        }

        $tx = $this->buildTx($this->tenantsContract, 'leave', [
            // The only input: the contract refuses any other $i or $o, so
            // leaving locks this identity's stream and nothing shared.
            '$i' => ['owner' => ['$stream' => $this->identity]],
            // Read-only (never locked); only when the caller names the tenant.
            '$r' => $tenantId !== null ? ['tenant' => $tenantId] : \Activeledger\CanonicalJson::object(),
        ]);
        try {
            $response = $this->signAndSubmit($tx);
        } catch (VarnirException $e) {
            // Varnir.Tenants runLeave's exact words for "no record at all".
            if (preg_match('/holds no membership record: there is nothing to leave/', $e->getMessage()) === 1) {
                return ['umid' => null, 'alreadyLeft' => true];
            }
            // Leaving again after a leave that did land answers alreadyLeft.
            throw $e->repeatSafe(true);
        }
        if ($response['umid'] === '') {
            throw new VarnirException(ErrorCode::OutcomeUnknown, 'The ledger accepted the leave but returned no transaction id to track it by.');
        }

        return ['umid' => $response['umid'], 'alreadyLeft' => false];
    }
}
