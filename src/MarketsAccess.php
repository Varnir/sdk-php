<?php

declare(strict_types=1);

namespace Varnir;

/**
 * The text a user signs (as a Varnir signed message, see SignedMessage) to
 * join an operator's prediction markets, or to leave them. One definition for
 * the tenant gateway (which rebuilds and checks it) and the scanner (which
 * signs it).
 *
 * It starts with a fixed tag line so a wallet can recognise such a request
 * and show it plainly before signing. The tenant id binds it to one operator;
 * the nonce and time make it a one-time request. A join can never be replayed
 * as a leave, nor the other way round: the texts differ.
 *
 * Ported from the TypeScript SDK's src/markets-access-message.ts.
 */
final class MarketsAccess
{
    public const JOIN_PREFIX = "Markets access: join\n";
    public const LEAVE_PREFIX = "Markets access: leave\n";

    /** An operator name as a brand may spell it (Varnir.Tenants brand.name): 1 to 32 letters, digits, spaces or . & ' - */
    public const OPERATOR_NAME = "/^[A-Za-z0-9 .&'-]{1,32}\$/D";

    /**
     * @param array{operator: string, tenant: string, identity: string, nonce: string, at: int} $fields
     * @param 'join'|'leave' $action
     */
    public static function message(array $fields, string $action = 'join'): string
    {
        $words = $action === 'leave'
            ? self::LEAVE_PREFIX . "Leave {$fields['operator']} markets: stop showing my activity on its scanner."
            : self::JOIN_PREFIX . "Join {$fields['operator']} markets and show my activity on its scanner.";

        return "{$words}\ntenant: {$fields['tenant']}\nidentity: {$fields['identity']}\nnonce: {$fields['nonce']}\ntime: {$fields['at']}";
    }
}
