<?php

declare(strict_types=1);

namespace Varnir;

/**
 * One token this network credits, from the on-ledger registry.
 *
 * The registry is the only correct source for a token's scale. Before it
 * existed, four hardcoded maps disagreed about the key and decimals came
 * from a symbol table - so an address-keyed balance matched nothing.
 */
final class VarnirToken
{
    public function __construct(
        /** The ledger's own network code, e.g. 'TRX-NILE'. */
        public readonly string $network,
        /** The token's L1 contract address, as the registry stores it. */
        public readonly string $address,
        public readonly string $symbol,
        public readonly int $decimals,
        /** Whether an L2 transfer of this token carries a fee. */
        public readonly bool $chargeable,
        public readonly bool $enabled,
        /**
         * False when the registry entry names no whole-number `decimals`: `decimals` is then
         * 0 only as a placeholder, and an amount must never be scaled by it.
         */
        public readonly bool $decimalsKnown = true,
    ) {
    }

    /**
     * @param array<string, mixed> $meta one registry entry
     */
    public static function fromRegistry(string $network, string $address, array $meta): self
    {
        return new self(
            $network,
            $address,
            is_string($meta['symbol'] ?? null) && $meta['symbol'] !== '' ? $meta['symbol'] : $address,
            is_int($meta['decimals'] ?? null) ? $meta['decimals'] : 0,
            ($meta['chargeable'] ?? false) === true,
            // Absent means ENABLED. Entries written before the field existed
            // are live tokens, and defaulting them off would stop crediting
            // deposits that are already arriving.
            ($meta['enabled'] ?? null) !== false,
            is_int($meta['decimals'] ?? null),
        );
    }

    /**
     * Compares two token addresses the way a caller gets them: from chain
     * data, in every spelling. Case-insensitive, and tolerant of the 0x and
     * Tron 41 prefixes.
     */
    public static function normaliseAddress(string $address): string
    {
        $value = strtolower(trim($address));
        if (str_starts_with($value, '0x')) {
            return substr($value, 2);
        }
        if (str_starts_with($value, '41') && strlen($value) === 42) {
            return substr($value, 2);
        }

        return $value;
    }
}
