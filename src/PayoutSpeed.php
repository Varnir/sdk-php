<?php

declare(strict_types=1);

namespace Varnir;

/**
 * How quickly an L1 withdrawal should go out - Client::send()'s `$speed`.
 * The reference client's PayoutSpeed / PAYOUT_SPEEDS; PayoutSpeed::cases()
 * lists them in the order a picker should show them (slowest and cheapest
 * first).
 *
 * Payout speeds are not built on the network yet: every withdrawal still
 * goes out immediately and is charged at the Standard rate. The choice is
 * recorded for when batching ships - see SendResult::$speed and
 * SendResult::$speedRecorded for what a result says about it.
 */
enum PayoutSpeed: string
{
    /** Out within 24 hours. What an L1 withdrawal gets when send() is given no speed. */
    case Economy = 'economy';

    /** Out within an hour. */
    case Standard = 'standard';

    /** Out straight away, on its own. */
    case Instant = 'instant';

    /** The speed an L1 withdrawal reports when the caller did not choose one. */
    public const DEFAULT = self::Economy;
}
