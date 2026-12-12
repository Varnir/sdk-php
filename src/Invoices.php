<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;
use Activeledger\JsonObject;

/**
 * Invoices on the ledger: the pure helpers (`Varnir.Invoices`).
 *
 * Ported from the TypeScript SDK's `src/invoices.ts`; the shared vectors
 * (`tests/vectors/invoices.json`, generated from that file) pin every answer
 * here, so the other language ports can be checked against the same bytes.
 *
 * The ledger (`Varnir.Invoices`) is the authority. These mirror it so a
 * client can build the unsigned `create` / `cancel`, name the invoice's id and
 * see a clash before anything is signed.
 *
 * What the ledger holds for an invoice is exactly `network`, `token`,
 * `amount` and `expires` (plus the wallet it is paid to and its creator). The
 * name, description, reference and webhook URL are NOT on the ledger: they are
 * the scanner's display copy (`POST /api/invoices` with `ledgerInvoiceId`).
 *
 * KEY ORDER IS THE CONTRACT: `$namespace` first, `$expire` last, as the
 * TypeScript builder writes them (this is not the order of the PHP builders in
 * Transactions, which write `$contract` first). Amounts are decimal STRINGS
 * throughout (up to 30 digits, 2^128 appears in the vectors); PHP integers are
 * 64-bit, so the arithmetic here is Integers', never a float.
 */
final class Invoices
{
    /** The testnet's Varnir.Invoices id: the only one single-node invoice reads are allowed for by default. */
    public const TESTNET_CONTRACT = '6957783681f591c5c85421bc778c483d9ffbdfb6cd4e8150adf3f61a0606a32e';

    /**
     * How long an invoice stays open when the caller names no expiry. The ledger
     * allows at most 30 days (INVOICE_EXPIRY_MAX_MS, on the CONSENSUS clock), so
     * the default leaves an hour for this machine's clock to be ahead.
     */
    public const DEFAULT_TTL_MS = 30 * 86_400_000 - 3_600_000;

    /** The longest an invoice amount may be (Varnir.Invoices INVOICE_AMOUNT). */
    public const MAX_AMOUNT_DIGITS = 30;

    /** The ledger's three-minute transaction lifetime, in ms. */
    public const TX_TTL_MS = 180_000;

    /**
     * How long after a retry token's `$expire` a transaction that a node accepted may still commit: the node's
     * contract run timeout (20 minutes) plus 5 minutes (the servers' environment variables
     * GAS_MOVE_UNCONFIRMED_SUBMIT_MS, the memory-tuning notes). Only after this and a clock-skew margin is
     * a miss "no OPEN invoice exists under this token" final (the open-invoice index cannot show one since paid, cancelled or expired).
     */
    public const LATE_COMMIT_WINDOW_MS = 25 * 60 * 1000;
    public const CLOCK_SKEW_MARGIN_MS = 60 * 1000;

    /** The longest a retry token may lie ahead (it is the transaction's own expiry). */
    public const MAX_TOKEN_AHEAD_MS = 30 * 60 * 1000;

    /**
     * The most a followed next-free amount may lie above the asked one: the contract's open-entry bound
     * (INVOICE_LIMIT_OPEN_BOUND = 50), since the amounts taken above it are open entries of the wallet.
     */
    public const NEXT_FREE_MAX_STEPS = 50;

    /**
     * Varnir.Invoices' own refusals of THIS wallet (walletRefusal): another wallet of the account may do.
     */
    public const WALLET_REFUSAL = '/Invoices - (the wallet (is not a deposit wallet|is a signing record|was replaced|cannot take an invoice)'
        . '|\$o\.wallet is not a wallet|Bitcoin invoices are not paid)/';

    /**
     * The scanner's refusals that only mean "not yet": it cannot see the new invoice on its node, the ledger
     * could not be read just then, a just-claimed wallet is not in its wallet table yet, or the creating
     * transaction is not in its ledger read yet.
     */
    public const REGISTER_LAG = "/may not have reached every node|could not be read just now|No such invoice on the ledger"
        . "|is not one of this identity's wallets here|created that stream is not on the ledger/i";

    private const HEX = '/^(0x)?[0-9A-Fa-f]+\z/';

    /** The contracts' `canonicalNetwork`: lower case, the Tron spellings folded. */
    public static function canonicalNetwork(string $network): string
    {
        $n = strtolower($network);

        return match ($n) {
            'trx-nile' => 'niles',
            'trx-shasta' => 'shasta',
            default => $n,
        };
    }

    /** A token as invoices key it: a hex address in lower case (the `0x` kept), anything else as given. */
    public static function token(?string $token): string
    {
        $t = ($token === null || $token === '') ? '#native' : $token;

        return preg_match(self::HEX, $t) === 1 ? strtolower($t) : $t;
    }

    /** `"<canonical network>:<token>:<amount>"`, a hex token lower case without its `0x`. */
    public static function indexKey(string $network, ?string $token, string $amount): string
    {
        $t = self::token($token);
        if (preg_match(self::HEX, $t) === 1 && str_starts_with($t, '0x')) {
            $t = substr($t, 2);
        }

        return self::canonicalNetwork($network) . ':' . $t . ':' . $amount;
    }

    /** The ledger id of the invoice a `create` makes: `sha256(umid . "invoice")`, hex. */
    public static function idOf(string $umid): string
    {
        return hash('sha256', $umid . 'invoice');
    }

    /**
     * The wallet's open invoices as `['key' =>, 'invoiceId' =>, 'expires' =>]`, sorted by key: unexpired
     * entries, and entries a held ledger payment reserves (`reserved: <l2.hold id>`, payinvoice) also past
     * their expiry. A reserved entry also carries `'reserved' =>`.
     *
     * @return list<array{key: string, invoiceId: string, expires: int, reserved?: string}>
     */
    public static function openOf(mixed $wallet, int $now): array
    {
        $idx = is_array($wallet) ? ($wallet['openInvoices'] ?? null) : null;
        if (!is_array($idx)) {
            return [];
        }
        $keys = array_map('strval', array_keys($idx));
        sort($keys, SORT_STRING);
        $out = [];
        foreach ($keys as $key) {
            $e = $idx[$key] ?? null;
            if (self::isOpenEntry($e, $now)) {
                $item = ['key' => $key, 'invoiceId' => $e['invoiceId'], 'expires' => $e['expires']];
                if (is_string($e['reserved'] ?? null)) {
                    $item['reserved'] = $e['reserved'];
                }
                $out[] = $item;
            }
        }

        return $out;
    }

    /** Varnir.Invoices openIndexOf's keep rule for one index entry: unexpired, or reserved by a held ledger payment. */
    private static function isOpenEntry(mixed $e, int $now): bool
    {
        return is_array($e)
            && is_string($e['invoiceId'] ?? null)
            && is_int($e['expires'] ?? null)
            && ($e['expires'] > $now || array_key_exists('reserved', $e));
    }

    /**
     * Null when `$amount` is free on the wallet for this asset, else the next free
     * amount: the amount plus one smallest unit, then plus two, ... (the one the
     * ledger's clash refusal names). Expired entries do not count, unless a held ledger payment reserves
     * them: a reserved entry stays taken past its expiry, as Varnir.Invoices `openIndexOf` keeps it.
     */
    public static function nextFreeAmount(mixed $wallet, string $network, ?string $token, string $amount, int $now): ?string
    {
        $idx = is_array($wallet) ? ($wallet['openInvoices'] ?? null) : null;
        if (!is_array($idx)) {
            $idx = [];
        }
        $taken = static function (string $a) use ($idx, $network, $token, $now): bool {
            return self::isOpenEntry($idx[self::indexKey($network, $token, $a)] ?? null, $now);
        };
        if (!$taken($amount)) {
            return null;
        }
        $next = Integers::add($amount, '1');
        while ($taken($next)) {
            $next = Integers::add($next, '1');
        }

        return $next;
    }

    /** The next free amount a `INVOICE_AMOUNT_TAKEN <n>` refusal names, else null. NEVER followed by the client. */
    public static function parseAmountTaken(string $message): ?string
    {
        return preg_match('/INVOICE_AMOUNT_TAKEN ([1-9][0-9]{0,29})\b/', $message, $m) === 1 ? $m[1] : null;
    }

    /**
     * The unsigned `Varnir.Invoices` `create`: `$namespace, $contract, $entry,
     * $i{owner{$stream, invoice{network, token, amount, expires}[, tenant]}[, tenant]},
     * $o{wallet{$stream}[, tenant]}, $expire`. `$expires` is the invoice's own expiry
     * (ms); `$expire` is the transaction's. `$network` is the ledger code (`TRX-NILE`),
     * `$amount` raw units.
     *
     * `$tenant` (a tenancy invoice): `['id', 'version', 'shardId', 'fees' =>
     * ['service' => terms, 'deposit' => terms|null], 'memberSigned' => bool]`, terms
     * being `['bps', 'min', 'flat']`. The tag `owner.tenant = {id, version, maxFee: "0",
     * invoiceFee}`; the shard is a signed `$i.tenant` (the tenancy's gateway signs it)
     * unless `memberSigned`: then an unsigned `$o.tenant`, which the ledger takes only
     * from a tenancy whose current invoice fee rule has `memberSigned: true`. A
     * member-signed create needs `$expire` within the next hour. createInvoice appends
     * `$r.tenant` after `$expire`.
     *
     * @param array<string, mixed>|null $tenant
     */
    public static function createTx(
        string $contract,
        string $creator,
        string $wallet,
        string $network,
        string $token,
        string $amount,
        int $expires,
        string $namespace,
        int $expire,
        ?array $tenant = null,
    ): JsonObject {
        $owner = CanonicalJson::object()
            ->set('$stream', $creator)
            ->set('invoice', CanonicalJson::object()
                ->set('network', $network)
                ->set('token', $token)
                ->set('amount', $amount)
                ->set('expires', $expires));
        $i = CanonicalJson::object()->set('owner', $owner);
        $o = CanonicalJson::object()->set('wallet', CanonicalJson::object()->set('$stream', $wallet));
        if ($tenant !== null) {
            $fees = $tenant['fees'];
            $owner->set('tenant', CanonicalJson::object()
                ->set('id', (string) $tenant['id'])
                ->set('version', (int) $tenant['version'])
                ->set('maxFee', '0')
                ->set('invoiceFee', CanonicalJson::object()
                    ->set('service', self::termsObject($fees['service']))
                    ->set('deposit', $fees['deposit'] === null ? null : self::termsObject($fees['deposit']))));
            $shard = CanonicalJson::object()->set('$stream', (string) $tenant['shardId']);
            if (($tenant['memberSigned'] ?? false) === true) {
                $o->set('tenant', $shard);
            } else {
                $i->set('tenant', $shard);
            }
        }

        return CanonicalJson::object()
            ->set('$namespace', $namespace)
            ->set('$contract', self::contractRef($contract))
            ->set('$entry', 'create')
            ->set('$i', $i)
            ->set('$o', $o)
            ->set('$expire', $expire);
    }

    /** @param array<string, mixed> $t */
    private static function termsObject(array $t): JsonObject
    {
        return CanonicalJson::object()->set('bps', (int) $t['bps'])->set('min', (string) $t['min'])->set('flat', (string) $t['flat']);
    }

    /** Varnir.Invoices' default ceilings when Varnir has set none: 1.2% service, 1% deposit, no asset caps. */
    private const DEFAULT_CEILING = ['service' => ['bps' => 120, 'assets' => []], 'deposit' => ['bps' => 100, 'assets' => []]];

    /**
     * The fees a tenancy invoice snapshots now (Varnir.Invoices tenancyTerms): the
     * tenancy's `invoiceFee` at fee config `$version` (the master's current or previous
     * config) for `network:token` (the wallet's ledger network code), clamped to Varnir's
     * `invoiceFeeCeiling`. Throws \InvalidArgumentException with the ledger's reason when
     * the tenancy has no invoice fee, does not invoice this asset, or would charge a
     * service fee of 0. Port of invoices.ts invoiceTermsFor; the shared vectors
     * (invoices-followups.json `invoiceTerms`) pin it.
     *
     * @return array{service: array{bps: int, min: string, flat: string}, deposit: array{bps: int, min: string, flat: string}|null}
     */
    public static function termsFor(mixed $master, int $version, string $network, ?string $token): array
    {
        if (!self::isObj($master)) {
            throw new \InvalidArgumentException('the tenancy could not be read');
        }
        $fc = null;
        foreach (['feeConfig', 'previousFeeConfig'] as $field) {
            $c = $master[$field] ?? null;
            if (self::isObj($c) && ($c['version'] ?? null) === $version) {
                $fc = $c;
                break;
            }
        }
        $rule = $fc !== null ? ($fc['invoiceFee'] ?? null) : null;
        if (!self::isObj($rule) || !self::isObj($rule['service'] ?? null)) {
            throw new \InvalidArgumentException('this tenancy has set no invoice fee: its members cannot create invoices until it does');
        }
        $ceiling = $master['invoiceFeeCeiling'] ?? self::DEFAULT_CEILING;
        $assetKey = $network . ':' . self::token($token);
        $service = self::clampTerms($rule['service'], is_array($ceiling) ? ($ceiling['service'] ?? null) : null, $assetKey);
        if ($service === null) {
            throw new \InvalidArgumentException("this tenancy does not invoice {$assetKey}");
        }
        if ($service['min'] === '0') {
            throw new \InvalidArgumentException(
                "Varnir's ceiling for this tenancy allows no service fee minimum on {$assetKey}: no invoice in it until Varnir lists it"
            );
        }
        $deposit = ($rule['deposit'] ?? null) === null
            ? null
            : self::clampTerms($rule['deposit'], is_array($ceiling) ? ($ceiling['deposit'] ?? null) : null, $assetKey);
        if ($deposit !== null && $deposit['bps'] === 0 && $deposit['min'] === '0' && $deposit['flat'] === '0') {
            $deposit = null;
        }

        return ['service' => $service, 'deposit' => $deposit];
    }

    /** @return array{bps: int, min: string, flat: string}|null */
    private static function clampTerms(mixed $part, mixed $cap, string $assetKey): ?array
    {
        $bps = is_array($part) ? ($part['bps'] ?? null) : null;
        if (!self::isObj($part) || !is_int($bps) || $bps < 0 || $bps > 300 || !self::isObj($part['assets'] ?? null)) {
            throw new \InvalidArgumentException("the tenancy's invoice fee is malformed");
        }
        $row = $part['assets'][$assetKey] ?? null;
        if ($row === null) {
            return null;
        }
        $min = self::isObj($row) ? self::digits($row['min'] ?? null) : null;
        $flat = self::isObj($row) ? self::digits($row['flat'] ?? null) : null;
        if ($min === null || $flat === null) {
            throw new \InvalidArgumentException("the tenancy's invoice fee is malformed");
        }
        $c = self::isObj($cap) && self::isObj($cap['assets'] ?? null) ? ($cap['assets'][$assetKey] ?? null) : null;
        $capOf = static fn (string $f): string => self::isObj($c) ? (self::digits($c[$f] ?? null) ?? '0') : '0';
        $capBps = self::isObj($cap) && is_int($cap['bps'] ?? null) ? $cap['bps'] : 0;
        $lower = static fn (string $a, string $b): string => ltrim(Integers::cmp($a, $b) <= 0 ? $a : $b, '0') ?: '0';

        return ['bps' => min($bps, $capBps), 'min' => $lower($min, $capOf('min')), 'flat' => $lower($flat, $capOf('flat'))];
    }

    /** A JSON object as decoded (an empty `{}` decodes to `[]`, so that counts too). */
    private static function isObj(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    /** 1 to 30 decimal digits (a string, or a whole number as the reference's regex test reads one), else null. */
    private static function digits(mixed $v): ?string
    {
        $s = is_string($v) ? $v : (is_int($v) ? (string) $v : null);

        return $s !== null && preg_match('/^[0-9]{1,30}\z/', $s) === 1 ? $s : null;
    }

    /**
     * Rough US$1 of each native coin, in whole units, by the registry's `nativeSymbol`
     * (@varnir/network-codes deposit-minimum.ts NATIVE_DEPOSIT_MINIMUMS, owner ruling
     * 2026-11-10).
     */
    public const NATIVE_DEPOSIT_MINIMUMS = ['ETH' => '0.0003', 'BNB' => '0.0015', 'TRX' => '3', 'POL' => '4'];

    /**
     * Testnet native minimums, in whole units, by the registry's CANONICAL code (never
     * by symbol: Sepolia ETH and mainnet ETH share one); used only for a network the
     * registry marks `environment: 'testnet'` (deposit-minimum.ts
     * TESTNET_NATIVE_DEPOSIT_MINIMUMS, owner ruling 2026-11-23).
     */
    public const TESTNET_NATIVE_DEPOSIT_MINIMUMS = [
        'sep' => '0.00001', 'base-sepolia' => '0.00001', 'arb-sepolia' => '0.00001', 'tbnb' => '0.0001',
        'niles' => '0.1', 'shasta' => '0.1', 'polygon-amoy' => '0.01',
    ];

    /** Dollar stablecoins, by upper-case registry symbol: their minimum is one whole unit at the token's own decimals. */
    public const DEPOSIT_MINIMUM_STABLECOINS = ['USDT', 'TETHER', 'USDC', 'VUSDC'];

    /**
     * Why an invoice of `$amountRaw` cannot be paid on this chain, or null: an invoice is
     * paid by ONE deposit of the exact amount, and l1-relay and minigate drop a deposit
     * below its asset's deposit minimum, so the ledger would hold an invoice nobody can
     * pay (its `create` does not check it). The published defaults only: a gateway
     * override (DEPOSIT_MINIMUMS) is server config this client cannot see. Bitcoin,
     * Solana and a token with no known value have no minimum. `$label` is the network's
     * registry label, `$symbol` the registry's (native: the chain's native symbol).
     * Port of ledger-invoices.ts ledgerInvoiceMinimumProblem; the shared vectors
     * (invoices-followups.json `depositMinimums`) pin it.
     */
    public static function depositMinimumProblem(
        string $ledgerCode,
        string $label,
        string $tokenKey,
        string $symbol,
        int $decimals,
        string $amountRaw,
    ): ?string {
        $facts = Networks::registryEntry($ledgerCode);
        if ($facts === null || !in_array($facts['family'] ?? null, ['evm', 'tron'], true)) {
            return null;
        }
        if ($tokenKey === '#native') {
            $decimals = (int) $facts['nativeDecimals'];
            $testnet = ($facts['environment'] ?? null) === 'testnet'
                ? (self::TESTNET_NATIVE_DEPOSIT_MINIMUMS[(string) $facts['canonical']] ?? null)
                : null;
            $whole = $testnet ?? (self::NATIVE_DEPOSIT_MINIMUMS[strtoupper((string) $facts['nativeSymbol'])] ?? null);
        } else {
            $whole = in_array(strtoupper(trim($symbol)), self::DEPOSIT_MINIMUM_STABLECOINS, true) ? '1' : null;
        }
        $raw = $whole !== null ? self::wholeToRaw($whole, $decimals) : null;
        if ($raw === null || Integers::cmp($amountRaw, $raw) >= 0) {
            return null;
        }

        return "The minimum payment on {$label} is {$whole} {$symbol}. Smaller deposits are not registered, so this "
            . 'invoice could never be paid. Nothing was signed.';
    }

    /** A whole-unit decimal string as raw smallest units, exactly; null when finer than `$decimals`. */
    private static function wholeToRaw(string $whole, int $decimals): ?string
    {
        if (preg_match('/^(\d+)(?:\.(\d+))?\z/', $whole, $m) !== 1 || $decimals < 0) {
            return null;
        }
        $frac = $m[2] ?? '';
        if (strlen($frac) > $decimals) {
            return null;
        }

        return ltrim($m[1] . str_pad($frac, $decimals, '0'), '0') ?: '0';
    }

    /**
     * The umids a signed entry can have on the ledger (Activeledger TransactionId.of):
     * at network build 51103 or more sha256 of the serialised `$tx`, below it sha256 of
     * the whole entry as sent (`$sigs` included). Both are tried: the client does not
     * know the nodes' build. `$entry` is the envelope exactly as submitted: these are the
     * bytes the node hashed.
     *
     * @return array{0: string, 1: string}
     */
    public static function entryUmidCandidates(JsonObject $entry): array
    {
        return [hash('sha256', CanonicalJson::encode($entry->get('$tx'))), hash('sha256', CanonicalJson::encode($entry))];
    }

    /** The unsigned `cancel`: the creator closes its open invoice and frees the amount. */
    public static function cancelTx(
        string $contract,
        string $creator,
        string $invoice,
        string $wallet,
        string $namespace,
        int $expire,
    ): JsonObject {
        return CanonicalJson::object()
            ->set('$namespace', $namespace)
            ->set('$contract', self::contractRef($contract))
            ->set('$entry', 'cancel')
            ->set('$i', CanonicalJson::object()->set('owner', CanonicalJson::object()->set('$stream', $creator)))
            ->set('$o', CanonicalJson::object()
                ->set('invoice', CanonicalJson::object()->set('$stream', $invoice))
                ->set('wallet', CanonicalJson::object()->set('$stream', $wallet)))
            ->set('$expire', $expire);
    }

    /**
     * The unsigned `payinvoice` (Varnir.CryptoTransfer) of a payer who is no tenancy member: the payer's
     * exact amount, network and token, `ref` = the invoice id, and the invoice, its wallet and its creator
     * as outputs. A tenancy invoice also names the creator's shard, `$invoiceTenant`, last in `$o`. Key
     * order is the TypeScript builder's (shared vectors pay-invoice.json, pay-invoice-tenancy.json).
     */
    public static function payTx(
        string $contract,
        string $payer,
        string $invoice,
        string $wallet,
        string $creator,
        string $network,
        string $token,
        string $amount,
        string $namespace,
        int $expire,
        ?string $invoiceTenant = null,
    ): JsonObject {
        $o = CanonicalJson::object()
            ->set('invoice', CanonicalJson::object()->set('$stream', $invoice))
            ->set('wallet', CanonicalJson::object()->set('$stream', $wallet))
            ->set('to', CanonicalJson::object()->set('$stream', $creator));
        if ($invoiceTenant !== null && $invoiceTenant !== '') {
            $o->set('invoiceTenant', CanonicalJson::object()->set('$stream', $invoiceTenant));
        }

        return CanonicalJson::object()
            ->set('$namespace', $namespace)
            ->set('$contract', self::contractRef($contract))
            ->set('$entry', 'payinvoice')
            ->set('$i', CanonicalJson::object()->set('owner', CanonicalJson::object()
                ->set('$stream', $payer)
                ->set('network', $network)
                ->set('token', $token)
                ->set('amount', $amount)
                ->set('invoiceId', $invoice)
                ->set('ref', $invoice)))
            ->set('$o', $o)
            ->set('$expire', $expire);
    }

    /**
     * The `payinvoice` a tenancy MEMBER signs: its tagged transfer (TenantTag::buildMembershipTransfer: the tag
     * with maxFee, its own shard as `$o.tenant`, `$r` as needed) to the invoice's creator with `invoiceId` and
     * `ref` on `$i.owner`, `$entry: payinvoice`, and the invoice, its wallet and (a tenancy invoice) the
     * creator's shard as `$o.invoiceTenant`. The payer is debited the amount plus `quote['fee']` (its own
     * tenancy's transfer fee, `t`). Port of buildMemberPayInvoice (vectors pay-invoice-tenancy.json `builds`).
     *
     * @param array<mixed> $master the payer's tenancy master
     * @param array<mixed>|null $parent the parent master, for a sub-tenancy
     * @param array<mixed>|null $payerState the payer's own stream state (its `tm`)
     */
    public static function memberPayTx(
        string $contract,
        string $payer,
        string $invoice,
        string $wallet,
        string $creator,
        string $network,
        string $token,
        string $amount,
        string $namespace,
        string $tenantId,
        array $master,
        ?array $parent,
        ?array $payerState,
        int $expire,
        int $nowMs,
        ?string $invoiceTenant = null,
    ): MembershipTransfer {
        $built = TenantTag::buildMembershipTransfer(
            $contract,
            $namespace,
            $payer,
            $creator,
            $network,
            $token,
            $amount,
            $tenantId,
            $master,
            $parent,
            $payerState,
            $expire,
            $nowMs,
            ['invoiceId' => $invoice, 'ref' => $invoice],
        );
        // The same key order, with `$entry` replaced in place and `$o` extended.
        $tx = CanonicalJson::object();
        foreach ($built->tx->entries() as $k => $v) {
            if ($k === '$entry') {
                $v = 'payinvoice';
            } elseif ($k === '$o') {
                $o = CanonicalJson::object();
                foreach ($v->entries() as $ok => $ov) {
                    $o->set((string) $ok, $ov);
                }
                $o->set('invoice', CanonicalJson::object()->set('$stream', $invoice));
                $o->set('wallet', CanonicalJson::object()->set('$stream', $wallet));
                if ($invoiceTenant !== null && $invoiceTenant !== '') {
                    $o->set('invoiceTenant', CanonicalJson::object()->set('$stream', $invoiceTenant));
                }
                $v = $o;
            }
            $tx->set((string) $k, $v);
        }

        return new MembershipTransfer($tx, $built->shardId, $built->quote, $built->entryLabel);
    }

    /**
     * Pre-sign checks of paying an invoice that depend only on the invoice document (vectors
     * pay-invoice.json, checks 1-7; the first hit wins). With `$tenancy` true a tenancy invoice is not
     * refused (vectors pay-invoice-tenancy.json `docChecks`); the fields then carry `kind` ('hub', 'tenancy',
     * 'malformed'), `tenantId` and `fees` ('tenancy' only, else null). Without it a tenancy invoice (any
     * `tenantId` but null or absent) is refused, as before.
     *
     * @param array<string, mixed> $doc
     * @return array{error: array{code: string, message: string}}|array{fields: array{wallet: string, creator: string, network: string, token: string, amount: string, key: mixed, kind: string, tenantId: ?string, fees: mixed}}
     */
    public static function payDocProblem(string $invoiceId, string $payer, array $doc, int $now, bool $tenancy = false): array
    {
        $refuse = static fn (string $code, string $message): array => ['error' => ['code' => $code, 'message' => $message]];
        if (($doc['kind'] ?? null) !== 'varnir.invoice') {
            return $refuse('NOT_FOUND', "{$invoiceId} is not an invoice.");
        }
        if (($doc['creator'] ?? null) === $payer) {
            return $refuse('VALIDATION', 'an invoice cannot be paid by its own creator.');
        }
        if (($doc['state'] ?? null) !== 'open') {
            return $refuse('ALREADY_SETTLED', 'this invoice is ' . self::jsText($doc, 'state') . ', not open.');
        }
        $expires = $doc['expires'] ?? null;
        if ((!is_int($expires) && !is_float($expires)) || $expires <= $now) {
            return $refuse('ALREADY_SETTLED', 'this invoice has expired.');
        }
        $kind = ($doc['tenantId'] ?? null) === null ? 'hub' : InvoiceTenancy::tenancyOf($doc);
        if ($kind !== 'hub' && !$tenancy) {
            return $refuse('VALIDATION', 'this invoice belongs to a tenancy: paying it from a balance is not supported yet, pay its address on L1. Nothing was signed.');
        }
        $wallet = $doc['wallet'] ?? null;
        $creator = $doc['creator'] ?? null;
        $network = $doc['network'] ?? null;
        $token = $doc['token'] ?? null;
        $amount = $doc['amount'] ?? null;
        if (!is_string($wallet) || preg_match('/^[0-9a-f]{64}\z/', $wallet) !== 1 || !is_string($creator) || preg_match('/^[0-9a-f]{64}\z/', $creator) !== 1) {
            return $refuse('VALIDATION', 'the invoice names no wallet or creator.');
        }
        if (!is_string($network) || !is_string($token) || !is_string($amount) || preg_match('/^[1-9][0-9]*\z/', $amount) !== 1) {
            return $refuse('VALIDATION', 'the invoice has no readable asset or amount.');
        }

        $isTenancy = $kind === 'tenancy';

        return ['fields' => [
            'wallet' => $wallet,
            'creator' => $creator,
            'network' => $network,
            'token' => $token,
            'amount' => $amount,
            'key' => $doc['key'] ?? null,
            'kind' => $kind,
            'tenantId' => $isTenancy ? $doc['tenantId'] : null,
            'fees' => $isTenancy ? $doc['fees'] : null,
        ]];
    }

    /**
     * The wallet-index and balance checks (vectors checks 8-10), after payDocProblem: a refusal
     * `{code, message}` or null. `$walletDoc` / `$payerDoc` are null when unreadable. `$payerFee` is the
     * payer's own tenancy fee `t` (a member payer's tag), taken on top of the amount: the balance must
     * cover both.
     *
     * @param array{network: string, token: string, amount: string, key: mixed} $fields
     * @param array<string, mixed>|null $walletDoc
     * @param array<string, mixed>|null $payerDoc
     * @return array{code: string, message: string}|null
     */
    public static function payFundsProblem(string $invoiceId, array $fields, ?array $walletDoc, ?array $payerDoc, string $payerFee = '0'): ?array
    {
        $open = is_array($walletDoc) && is_array($walletDoc['openInvoices'] ?? null) ? $walletDoc['openInvoices'] : null;
        $entry = $open !== null && is_string($fields['key']) ? ($open[$fields['key']] ?? null) : null;
        if (!is_array($entry) || ($entry['invoiceId'] ?? null) !== $invoiceId) {
            return ['code' => 'ALREADY_SETTLED', 'message' => "the merchant's wallet no longer lists this invoice as open."];
        }
        if (array_key_exists('reserved', $entry)) {
            return ['code' => 'VALIDATION', 'message' => 'a payment of this invoice is already held; it is paid or returned when that hold ends.'];
        }
        $layer2 = is_array($payerDoc) && is_array($payerDoc['layer2'] ?? null) ? ($payerDoc['layer2'][$fields['network']] ?? null) : null;
        $slot = is_array($layer2) ? ($layer2[$fields['token']] ?? null) : null;
        $text = is_array($slot) ? ($slot['balance'] ?? null) : '0';
        $balance = is_string($text) && preg_match('/^[0-9]+\z/', $text) === 1 ? $text : '0';
        if (Integers::cmp($balance, $fields['amount']) < 0) {
            return ['code' => 'INSUFFICIENT_BALANCE', 'message' => 'the balance is below the invoice amount (a payment is never split between the balance and L1). Nothing was signed.'];
        }
        if (Integers::cmp($balance, Integers::add($fields['amount'], $payerFee)) < 0) {
            return ['code' => 'INSUFFICIENT_BALANCE', 'message' => "the balance is below the invoice amount plus this identity's tenancy fee of {$payerFee} (a payment is never split between the balance and L1). Nothing was signed."];
        }

        return null;
    }

    private const MAX_SAFE = 9007199254740991;

    /**
     * The payer's membership record (`tm`), or null. No lease (2026-11-30): any record counts, as the ledger counts
     * it; `tm.expires` is not read. `$at` is kept for callers. @return array<string, mixed>|null
     */
    private static function liveRecord(?array $payerDoc, int $at): ?array
    {
        $tm = $payerDoc['tm'] ?? null;

        return self::isObj($tm) ? $tm : null;
    }

    private static function safeInt(mixed $v): bool
    {
        return is_int($v) && abs($v) <= self::MAX_SAFE;
    }

    private static function suspendedMessage(string $tenantId): string
    {
        return "This identity's tenancy {$tenantId} is suspended, so a payment tagged with it is refused (revoked or suspended): leave the tenancy, or pay the invoice's address on L1. Nothing was signed.";
    }

    /**
     * Whether the payer pays as a tenancy member, from the payer's own document (decisions Q1, Q2 of
     * the tenancy invoice-payment decisions): a member's payment always carries its tenancy's
     * tag. `$at` is the latest time the payment can reach the ledger: max(now, $expire). `$named` is the
     * caller's `tenant.id`, taken as given.
     *
     * Returns `['tenantId' => ?string, 'named' => bool]` (tenantId null: pays untagged), `['lookup' => id]`
     * (read that master with agreed reads and call again with `$recordMasterGiven` true and the master, or
     * null when the nodes agree it is absent) or `['error' => ['code', 'message']]` (vectors
     * pay-invoice-tenancy.json `payerTenancy`).
     *
     * @param array<string, mixed> $invoice
     * @param array<string, mixed>|null $payerDoc
     * @param array<string, mixed>|null $recordMaster
     * @return array<string, mixed>
     */
    public static function payPayerTenancy(array $invoice, string $payer, ?array $payerDoc, int $at, ?string $named = null, bool $recordMasterGiven = false, ?array $recordMaster = null): array
    {
        $refuse = static fn (string $code, string $message): array => ['error' => ['code' => $code, 'message' => $message]];
        if ($named !== null) {
            return ['tenantId' => $named, 'named' => true];
        }
        $tm = self::liveRecord($payerDoc, $at);
        if ($tm === null) {
            return ['tenantId' => null, 'named' => false];
        }
        $ownId = $invoice['tenantId'] ?? null;
        $own = is_string($ownId) && preg_match('/^[0-9a-f]{64}\z/', $ownId) === 1 ? $ownId : null;
        if ($own !== null && ($tm['h'] ?? null) === TenantTag::tenantMemberHash(['tenantId' => $own], $payer)) {
            return ['tenantId' => $own, 'named' => false];
        }
        $m = TenantMembership::masterOf($tm);
        if ($m === null) {
            return $refuse('VALIDATION', "This identity belongs to a tenancy that its membership record does not name, and a member's payment carries its tenancy's tag: pass tenant: {id} naming that tenancy. Nothing was signed.");
        }
        if (!$recordMasterGiven) {
            return ['lookup' => $m];
        }
        if ($recordMaster === null || ($recordMaster['kind'] ?? null) !== 'varnir.tenant' || ($recordMaster['tenantId'] ?? null) !== $m) {
            return ['tenantId' => null, 'named' => false];
        }
        if (($tm['h'] ?? null) !== TenantTag::tenantMemberHash($recordMaster, $payer)) {
            return $refuse(
                'VALIDATION',
                $m === $own
                    ? "This identity's membership record names this invoice's tenancy but does not match it (it may be out of date): join the tenancy again, or pay the invoice's address on L1. Nothing was signed."
                    : "This identity's membership record names tenancy {$m} but does not match it (it may be out of date): join the tenancy again, or pay the invoice's address on L1. Nothing was signed.",
            );
        }
        $revokedBefore = self::safeInt($recordMaster['revokedBefore'] ?? null) ? $recordMaster['revokedBefore'] : 0;
        $issued = $tm['issued'] ?? null;
        if (!(self::safeInt($issued) && $issued > $revokedBefore)) {
            return ['tenantId' => null, 'named' => false];
        }
        if (self::jsTruthy($recordMaster['suspended'] ?? null)) {
            return $refuse('CONTRACT_REJECTED', self::suspendedMessage($m));
        }
        $parent = $recordMaster['parentId'] ?? null;

        return $refuse(
            'VALIDATION',
            "This identity belongs to tenancy {$m}" . (is_string($parent) ? " (a sub-tenancy of {$parent})" : '')
            . ", not the invoice's, and a member's payment carries its own tenancy's tag: pass tenant: {id: '{$m}'} to pay as its member. Nothing was signed.",
        );
    }

    /**
     * The refusal for a caller that cannot name a tenancy or show a member's fee (`payInvoice(asMember:
     * 'refuse')`), or null: a payer with a live membership record (`tm`, unexpired at `$at`). Read from the
     * payer's own document only.
     *
     * @param array<string, mixed>|null $payerDoc
     * @return array{code: string, message: string}|null
     */
    public static function payMemberHereProblem(?array $payerDoc, int $at): ?array
    {
        $tm = self::liveRecord($payerDoc, $at);
        if ($tm === null) {
            return null;
        }
        $m = TenantMembership::masterOf($tm);

        return [
            'code' => 'VALIDATION',
            'message' => 'This identity belongs to ' . ($m !== null ? "tenancy {$m}" : 'a tenancy')
                . "; paying invoices from the balance as a tenancy member is not available here yet. Pay the invoice's address on L1. Nothing was signed.",
        ];
    }

    /**
     * The key and approval refusals of paying an invoice (decision Q4), or null: a payment that names a
     * tenancy (a tenancy invoice, or a member payer's tag) is never raised for a co-signer's or the
     * treasury's approval, so it is refused before signing when it would be. `$key` is the signing key's
     * `['stake', 'hash', 'policy']` (null: not among the identity's keys, the retryable NODE_UNREACHABLE).
     * Its policy is read where the contract reads it, `payerDoc.restrictions[hash].policy`, else
     * `$key['policy']`. A key with a policy cannot send a tagged payment at all.
     *
     * `$tagFreeOn` (M-B, the held-fee decision for policy members; chain-client's `o.tagFreeOn`):
     * with tag-free tenancy fees on, the ledger takes a member's TAGGED payment from a key with a spending policy
     * (the policy measures amount plus fee) and raises one that needs approval with the payer's tenancy fee held in
     * escrow on the proposal, so neither is refused here. Off (the default, and whenever the switch could not be
     * read), both are refused as before. An untagged payment of a tenancy invoice is refused either way.
     *
     * @param array<string, mixed>|null $payerDoc
     * @param array{stake: int, hash?: string, policy?: mixed}|null $key
     * @param array{network: string, token: string, amount: string} $give
     * @return array{code: string, message: string}|null
     */
    public static function payApprovalProblem(?array $payerDoc, ?array $key, array $give, bool $tagged, bool $tenancyInvoice, bool $tagFreeOn = false): ?array
    {
        if (!$tagged && !$tenancyInvoice) {
            return null;
        }
        if ($key === null) {
            return ['code' => 'NODE_UNREACHABLE', 'message' => "this client's key was not found among the identity's ledger keys, so whether the payment needs approval is unknown. Nothing was signed. Try again."];
        }
        $restrictions = is_array($payerDoc['restrictions'] ?? null) ? $payerDoc['restrictions'] : [];
        $hash = $key['hash'] ?? null;
        $entry = is_string($hash) && self::isObj($restrictions[$hash] ?? null) ? $restrictions[$hash] : null;
        $policy = $entry !== null && self::jsTruthy($entry['policy'] ?? null) ? $entry['policy'] : (self::jsTruthy($key['policy'] ?? null) ? $key['policy'] : null);
        $held = $tagged && $tagFreeOn;
        if ($tagged && $policy !== null && !$held) {
            return ['code' => 'VALIDATION', 'message' => "a key with a spending policy cannot send a payment tagged with its tenancy (the ledger refuses it): pay with the identity's owner key, or pay the invoice's address on L1. Nothing was signed."];
        }
        if (!$held && OrderProposals::needsApproval($payerDoc, ['stake' => $key['stake'], 'policy' => is_array($policy) ? $policy : null], $give)) {
            $what = $tenancyInvoice ? 'a tenancy invoice' : "the payer's tenancy tag";

            return ['code' => 'VALIDATION', 'message' => "this payment needs a co-signer's or the treasury's approval, and a payment that names a tenancy ({$what}) cannot be raised for approval: pay with the identity's owner key, or pay the invoice's address on L1. Nothing was signed."];
        }

        return null;
    }

    /** JS truthiness of a decoded JSON value (an empty object or array is truthy, "0" is truthy). */
    private static function jsTruthy(mixed $v): bool
    {
        return !($v === null || $v === false || $v === 0 || $v === 0.0 || $v === '');
    }

    /**
     * What a payment of `$gross` (raw units) pays (Varnir.Deposit tiFeesOf on the snapshot): each fee is bps
     * of the gross rounded down, at least its minimum, plus its flat part; together at most half the gross,
     * the service fee first. A hub invoice (`$fees` null) takes nothing. The ledger also clamps to the
     * tenancy's current rule and Varnir's current ceiling at the payment, so it can only cost less.
     *
     * @param array<string, mixed>|null $fees
     * @return array{gross: string, serviceFee: string, depositFee: string, merchantReceives: string}
     */
    public static function quote(?array $fees, string $gross): array
    {
        if (preg_match('/^[0-9]{1,40}\z/', $gross) !== 1) {
            throw new \InvalidArgumentException('gross must be a whole-number string');
        }
        $half = Integers::div($gross, '2');
        $service = $fees !== null ? self::lowerOf(self::feeOf($fees['service'] ?? null, $gross), $half) : '0';
        $deposit = $fees !== null ? self::lowerOf(self::feeOf($fees['deposit'] ?? null, $gross), Integers::sub($half, $service)) : '0';

        return [
            'gross' => $gross,
            'serviceFee' => $service,
            'depositFee' => $deposit,
            'merchantReceives' => Integers::sub(Integers::sub($gross, $service), $deposit),
        ];
    }

    private static function lowerOf(string $a, string $b): string
    {
        return Integers::cmp($a, $b) <= 0 ? $a : $b;
    }

    private static function feeOf(mixed $t, string $a): string
    {
        $min = self::isObj($t) ? self::digits($t['min'] ?? null) : null;
        $flat = self::isObj($t) ? self::digits($t['flat'] ?? null) : null;
        if (!self::isObj($t) || !is_int($t['bps'] ?? null) || $min === null || $flat === null) {
            return '0';
        }
        $base = Integers::div(Integers::mul($a, (string) $t['bps']), '10000');
        if (Integers::cmp($base, $min) < 0) {
            $base = $min;
        }

        return Integers::add($base, $flat);
    }

    /** `String(doc[key])` as the reference's message renders it. @param array<string, mixed> $doc */
    private static function jsText(array $doc, string $key): string
    {
        if (!array_key_exists($key, $doc)) {
            return 'undefined';
        }
        $v = $doc[$key];

        return match (true) {
            $v === null => 'null',
            is_bool($v) => $v ? 'true' : 'false',
            is_scalar($v) => (string) $v,
            default => 'not open',
        };
    }

    private static function contractRef(string $id): string
    {
        return str_contains($id, '@') ? $id : $id . '@1';
    }
}
