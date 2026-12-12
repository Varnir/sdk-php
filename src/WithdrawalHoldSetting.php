<?php

declare(strict_types=1);

namespace Varnir;

/**
 * An identity's new-recipient protection setting, as read off its stream
 * (`withdrawHold`). See Client::getWithdrawalHoldSetting.
 */
final class WithdrawalHoldSetting
{
    public function __construct(
        /** Whether new recipients are held right now. */
        public readonly bool $enabled,
        /** When a turn-off takes effect, while it is still pending (in the future); else null. */
        public readonly ?string $disableAt,
        /** Whether the identity has ever written a setting. False means the default applies: off until the owner turns it on. */
        public readonly bool $configured,
        /**
         * The known-recipient keys (WithdrawalHold::key / ledgerKey) that are
         * settled - not a pending entry still inside its own hold.
         *
         * @var list<string>
         */
        public readonly array $known,
    ) {
    }

    /** @return array{enabled: bool, disableAt: string|null, configured: bool, known: list<string>} */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'disableAt' => $this->disableAt,
            'configured' => $this->configured,
            'known' => $this->known,
        ];
    }
}
