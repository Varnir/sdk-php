<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;
use Activeledger\JsonObject;

/**
 * A resting order, signed off-ledger by its maker.
 *
 * The maker commits to giving `give` for `want` until it expires; a taker
 * fills it later while the maker is offline. Varnir.Swap verifies this
 * signature IN CONTRACT against the maker's own stream authorities, so a
 * matcher that carries the order can never alter the terms or steal from it.
 *
 * The order is held as an ordered JsonObject rather than as a PHP array
 * because the SIGNATURE IS OVER ITS EXACT BYTES. A rebuild that reorders the
 * fields produces a different message, and the contract's answer is a
 * signature failure that says nothing about ordering.
 */
final class SignedOrder
{
    public function __construct(
        /** Exactly as signed - maker, give, want, expire, salt, domain. */
        public readonly JsonObject $order,
        public readonly string $sig,
        /** hex sha256 of the order's canonical bytes - the contract's own marker key. */
        public readonly string $orderHash,
    ) {
    }

    /**
     * Rebuilds one from a decoded order-book row.
     *
     * KEEPS THE FIELD ORDER THE ROW ARRIVED IN. PHP arrays preserve insertion
     * order and json_decode fills them in document order, so the maker's own
     * bytes survive the round trip. Rebuilding field by field from a known
     * list would "correct" an order written in another order, and that
     * correction would invalidate the maker's signature.
     *
     * @param array<string, mixed> $row {order, sig, orderHash}
     */
    public static function fromArray(array $row): self
    {
        $order = $row['order'] ?? null;
        if (!is_array($order)) {
            throw new VarnirException(ErrorCode::Validation, 'an order-book row carries no order object');
        }

        return new self(
            Transactions::fromArray($order),
            (string) ($row['sig'] ?? ''),
            (string) ($row['orderHash'] ?? ''),
        );
    }

    public function maker(): string
    {
        return (string) $this->order->get('maker');
    }

    /** The asset and amount the maker is giving. @return array{network: string, token: string, amount: string} */
    public function give(): array
    {
        return self::leg($this->order->get('give'), 'give');
    }

    /** The asset and amount the maker wants back. @return array{network: string, token: string, amount: string} */
    public function want(): array
    {
        return self::leg($this->order->get('want'), 'want');
    }

    /**
     * The same order with a different maker.
     *
     * For building a counterparty's order in a test or an example. The
     * signature is NOT recomputed and no longer matches - which is correct
     * for those uses and useless for any other, so it says so here rather
     * than looking like a rekeying helper.
     */
    public function withMaker(string $maker): self
    {
        $order = CanonicalJson::object();
        foreach ($this->order->entries() as $key => $value) {
            $order->set((string) $key, $key === 'maker' ? $maker : $value);
        }

        return new self($order, $this->sig, $this->orderHash);
    }

    /** @return array{network: string, token: string, amount: string} */
    private static function leg(mixed $leg, string $which): array
    {
        if (!$leg instanceof JsonObject) {
            throw new VarnirException(ErrorCode::Validation, "an order is missing its {$which} leg");
        }

        return [
            'network' => (string) $leg->get('network'),
            'token' => (string) $leg->get('token'),
            'amount' => (string) $leg->get('amount'),
        ];
    }
}
