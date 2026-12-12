<?php

declare(strict_types=1);

namespace Varnir;

final class Networks
{
    /**
     * The network registry, copied in from @varnir/network-codes by
     * copy-vectors.sh (the same bytes as
     * tests/vectors/networks.json; a test checks they
     * have not drifted).
     */
    public const NETWORKS_JSON_PATH = __DIR__ . '/networks.json';

    /**
     * The chain table from a networks.json document: every enabled testnet
     * entry with a pregen pool (generate.ts's rule), keyed by alias, in registry order - the same rule as the
     * TypeScript reference.
     *
     * @return array<string, Chain>
     */
    public static function chainsFromRegistry(string $json): array
    {
        $doc = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $chains = [];
        foreach ($doc['networks'] as $n) {
            if (($n['enabled'] ?? false) !== true || !isset($n['pool']['symbol']) || ($n['environment'] ?? '') !== 'testnet') {
                continue;
            }
            $chains[$n['canonical']] = new Chain(
                $n['canonical'],
                $n['ledger'],
                $n['pool']['symbol'],
                (int) $n['nativeDecimals'],
                $n['nativeSymbol'],
                $n['nativeGasReserve'],
            );
        }

        return $chains;
    }

    /**
     * Read from the embedded network registry rather than written out by
     * hand, and gated by the shared golden vectors - which is what stops this
     * drifting into a fifth spelling of the same table.
     *
     * @return array<string, Chain>
     */
    private static function chains(): array
    {
        static $chains = null;
        $chains ??= self::chainsFromRegistry((string) file_get_contents(self::NETWORKS_JSON_PATH));

        return $chains;
    }

    /**
     * ANY registry network, enabled or not, by canonical code, ledger code or
     * alias (case-insensitive): its decoded entry, or null when not carried.
     *
     * @return array<string, mixed>|null
     */
    public static function registryEntry(string $nameOrCode): ?array
    {
        $want = strtolower(trim($nameOrCode));
        $doc = json_decode((string) file_get_contents(self::NETWORKS_JSON_PATH), true, 512, JSON_THROW_ON_ERROR);
        foreach ($doc['networks'] as $n) {
            foreach ([$n['canonical'], $n['ledger'], ...($n['aliases'] ?? [])] as $name) {
                if (strtolower((string) $name) === $want) {
                    return $n;
                }
            }
        }

        return null;
    }

    /**
     * The family of ANY registry network, enabled or not: 'evm', 'tron',
     * 'solana' or 'bitcoin'; null for a code the registry does not carry.
     * Unlike chainConfig() it reads the whole registry, so a disabled network
     * such as 'btc-testnet4' still answers.
     */
    public static function family(string $nameOrCode): ?string
    {
        return self::registryEntry($nameOrCode)['family'] ?? null;
    }

    /** Resolves an alias or a ledger code, either case. */
    public static function chainConfig(string $nameOrCode): ?Chain
    {
        $key = strtolower(trim($nameOrCode));
        $chains = self::chains();
        if (isset($chains[$key])) {
            return $chains[$key];
        }
        foreach ($chains as $chain) {
            if (strtolower($chain->ledgerCode) === $key) {
                return $chain;
            }
        }

        return null;
    }

    /**
     * Maps an alias or a ledger code to the ledger's own spelling.
     *
     * An unknown value is UPPER-CASED and returned rather than rejected. That
     * matches every other Varnir SDK: a network the table has not learned yet
     * should reach the ledger and be refused there, by the component that
     * actually knows what exists, rather than blocked here by a stale table.
     */
    public static function toLedgerCode(string $nameOrCode): string
    {
        return self::chainConfig($nameOrCode)?->ledgerCode
            ?? strtoupper(trim($nameOrCode));
    }

    /**
     * Whether the network's chain family has Advanced (MPC) wallets at all,
     * in any environment. Solana has none; an unknown network is refused.
     * The rule is data in @varnir/plan-limits (ADVANCED_FAMILIES).
     */
    public static function advancedSupportedOn(string $networkCode): bool
    {
        return in_array(self::family($networkCode), ['evm', 'tron', 'bitcoin'], true);
    }

    /**
     * Whether Advanced (MPC) wallets are offered on `$networkCode` in
     * `$environment` ('testnet' or 'production'): the environment's
     * MPC_ENABLED switch (on for testnet, off for production until the MPC
     * replacement ships) and the family's entry. A network the registry
     * does not know is refused.
     */
    public static function advancedOfferedOn(string $networkCode, string $environment): bool
    {
        return $environment === 'testnet' && self::advancedSupportedOn($networkCode);
    }
}
