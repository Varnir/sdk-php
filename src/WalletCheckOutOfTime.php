<?php

declare(strict_types=1);

namespace Varnir;

use RuntimeException;

/**
 * The wallet-check chain read ran out of its time budget. Internal: the
 * reader returns what it has, flagged `partial`.
 *
 * @internal
 */
final class WalletCheckOutOfTime extends RuntimeException
{
}
