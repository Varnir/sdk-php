<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;
use Activeledger\JsonObject;

/**
 * Tenant-tagged transfers (the sub-tenancy design
 * section 4.5) and the pure functions they need.
 *
 * The shard and fee functions mirror the `tenant-fee` block every fee-taking
 * contract carries; the ledger recomputes every one of them, so these exist to
 * build the exact transaction it expects and to refuse early with a clear
 * reason. Mirrors the TypeScript SDK's src/tenant-tag.ts (port spec:
 * the tenant-tag and node-reads port spec, section 4); where the two
 * disagree the TypeScript wins.
 *
 * buildMembershipTransfer builds a member's tagged transfer in `membership`
 * signing: the shard goes in `$o.tenant` unsigned, so no tenant-gateway
 * signature is needed. A `live` tenant signs every transfer with its tenant
 * key, which only its gateway holds: refused here (TENANT_NEEDS_GATEWAY).
 *
 * The master, parent and sender state are the decoded stream documents
 * (associative arrays), as a node read returns them.
 */
final class TenantTag
{
    /** Reserved (priority) shards start here, past every hashed range. */
    public const RESERVED_BASE = 256;
    /** The most reserved shards a tenant may have. */
    public const PRIORITY_SHARDS_MAX = 8;
    /** The shard-copy epoch Varnir.Tenants writes and trusts. */
    public const COPY_EPOCH = 1;
    /** How long before a copy's lease ends a builder goes back to the master read. */
    public const COPY_LEASE_MARGIN_MS = 15 * 60_000;

    private const MAX_SAFE = 9007199254740991;

    /** Which shard a sender uses: the first 8 hex chars of sha256(sender), mod the shard count. */
    public static function shardIndex(string $senderStreamId, int $shards): int
    {
        if ($shards < 1) {
            throw new \InvalidArgumentException('shards must be a positive whole number');
        }

        return ((int) hexdec(substr(hash('sha256', $senderStreamId), 0, 8))) % $shards;
    }

    /** The id of a tenant's shard stream: sha256(tenantId + "tenant.shard." + index). */
    public static function shardStreamId(string $tenantId, int $index): string
    {
        return hash('sha256', $tenantId . 'tenant.shard.' . $index);
    }

    /**
     * Which shard a sender uses under $feeConfig: its reserved shard when
     * `priority` names it, otherwise shardIndex.
     *
     * @param array<mixed>|null $feeConfig
     */
    public static function shardIndexFor(string $senderStreamId, ?array $feeConfig): int
    {
        $p = $feeConfig['priority'] ?? null;
        if (is_array($p) && array_key_exists($senderStreamId, $p)) {
            $i = self::asInt($p[$senderStreamId]);
            if ($i === null || $i < self::RESERVED_BASE || $i >= self::RESERVED_BASE + self::PRIORITY_SHARDS_MAX) {
                throw new \InvalidArgumentException("the tenant's priority shard map is malformed");
            }

            return $i;
        }
        $shards = self::asInt($feeConfig['shards'] ?? null);

        return self::shardIndex($senderStreamId, $shards ?? 0);
    }

    /**
     * Every shard index a tenant ever created, hashed then reserved.
     *
     * @param array<mixed>|null $master
     * @return list<int>
     */
    public static function allShardIndexes(?array $master): array
    {
        $n = self::asInt($master['shardsCreated'] ?? null);
        $r = self::asInt($master['reservedCreated'] ?? null);
        $n = $n !== null && $n > 0 ? $n : 0;
        $r = $r !== null && $r > 0 ? $r : 0;
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $i;
        }
        for ($k = 0; $k < $r; $k++) {
            $out[] = self::RESERVED_BASE + $k;
        }

        return $out;
    }

    /**
     * Whether the master records that EVERY shard holds its current copy of
     * the fee config, so a transfer can leave out `$r.tenant`.
     *
     * @param array<mixed>|null $master
     */
    public static function shardsSynced(?array $master, int $nowMs): bool
    {
        if (!is_array($master)) {
            return false;
        }
        $seq = self::asSafeInt($master['copySeq'] ?? null);
        $synced = $master['copySynced'] ?? null;
        if ($seq === null || $seq < 1 || !is_array($synced) || !array_is_list($synced)) {
            return false;
        }
        if (self::asInt($master['copyEpoch'] ?? null) !== self::COPY_EPOCH) {
            return false;
        }
        $until = self::asSafeInt($master['copyValidUntil'] ?? null);
        if ($until === null || $until <= $nowMs + self::COPY_LEASE_MARGIN_MS) {
            return false;
        }
        $held = array_map(static fn (mixed $v): ?int => self::asInt($v), array_values($synced));
        $all = self::allShardIndexes($master);

        foreach ($all as $index) {
            if (!in_array($index, $held, true)) {
                return false;
            }
        }

        return $all !== [];
    }

    /**
     * The fee for $amount under $op: bps of the amount rounded down, plus the
     * flat part ('0' with no rate). Whole-number strings, exact.
     *
     * @param array<mixed>|null $feeConfig
     */
    public static function quoteFee(?array $feeConfig, string $op, string $amount): string
    {
        if (preg_match('/^[0-9]{1,40}\z/', $amount) !== 1) {
            throw new \InvalidArgumentException('amount must be a whole-number string');
        }
        $rate = is_array($feeConfig['rates'] ?? null) ? ($feeConfig['rates'][$op] ?? null) : null;
        if (!self::truthy($rate)) {
            return '0';
        }
        $bps = self::wholeNumber(is_array($rate) ? ($rate['bps'] ?? null) : null, 'bps');
        $flat = self::wholeNumber(is_array($rate) ? ($rate['flat'] ?? null) : null, 'flat');

        return Integers::add(Integers::div(Integers::mul($amount, $bps), '10000'), $flat);
    }

    /** The hard maximum of a deposit fee's percentage part, 3% (DEPOSIT_FEE_BPS_MAX in Varnir.Tenants). */
    public const DEPOSIT_FEE_BPS_MAX = 300;

    /** Varnir's ceiling on a tenant it has set none for: 1%, no asset caps. */
    public const DEPOSIT_FEE_CEILING_DEFAULT = ['bps' => 100, 'assets' => []];

    /**
     * The tenant deposit fee on one credited amount under one rule (a fee
     * config's `depositFee` or a wallet's `depositFeeRule`), in the asset's
     * smallest unit: max(floor(amount x min(bps, 300) / 10000), min), plus the
     * activation when $first, never more than half the amount. A hex token in
     * $assetKey ("<network>:<token>") is looked up in lower case. No rule, a
     * bps that is not a whole number >= 0, no row (or a malformed row) for the
     * asset, or a zero amount: '0'. Mirrors Varnir.Deposit tdFee; for what a
     * deposit to a wallet is actually charged, use depositFeeCharged.
     *
     * @param array<mixed>|null $rule
     */
    public static function quoteDepositFee(?array $rule, string $assetKey, string $amount, bool $first): string
    {
        self::depositFeeAmount($amount);
        $bps = self::depositFeeBps($rule['bps'] ?? null);
        if ($bps === null) {
            return '0';
        }

        return self::depositFeeOn(min($bps, self::DEPOSIT_FEE_BPS_MAX), self::depositFeeRow($rule['assets'] ?? null, self::depositFeeKey($assetKey)), $amount, $first);
    }

    /**
     * What the ledger charges on one deposit of $amount in $assetKey to a
     * tenant deposit wallet, from the wallet's stream state (`tenant`,
     * `depositFeeRule`, `depositFeeActivated`), the tenant's current rule
     * (`feeConfig.depositFee`) and Varnir's ceiling (the master's
     * `depositFeeCeiling`; null is the 1% default, no asset caps). Mirrors
     * Varnir.Deposit tdRuleOf, tdAssetKey, tdRow, tdFee and tdTake: the
     * snapshot counts only on a wallet whose `tenant` is the snapshot's
     * `tenantId`; the activation only when the snapshot row has one and the
     * wallet has no `depositFeeActivated`; the fee is the lower of the
     * snapshot's and the current rule's clamped to the ceiling (a malformed
     * current row is no row). A second deposit to a new wallet in the same
     * ledger transaction pays no activation: pass the wallet with
     * `depositFeeActivated` set for it.
     *
     * @param array<mixed>|null $walletState
     * @param array<mixed>|null $current
     * @param array<mixed>|null $ceiling
     */
    public static function depositFeeCharged(?array $walletState, ?array $current, ?array $ceiling, string $assetKey, string $amount): string
    {
        self::depositFeeAmount($amount);
        $tenant = $walletState['tenant'] ?? null;
        if (!is_string($tenant) || preg_match('/^[0-9a-f]{64}\z/', $tenant) !== 1) {
            return '0';
        }
        $r = $walletState['depositFeeRule'] ?? null;
        if (!is_array($r) || ($r['tenantId'] ?? null) !== $tenant) {
            return '0';
        }
        $bps = self::depositFeeBps($r['bps'] ?? null);
        if ($bps === null || $bps > self::DEPOSIT_FEE_BPS_MAX || !self::isMap($r['assets'] ?? null)) {
            return '0';
        }
        $key = self::depositFeeKey($assetKey);
        $snapRow = self::depositFeeRow($r['assets'], $key);
        if ($snapRow === null || Integers::isZero($amount)) {
            return '0';
        }
        $first = !Integers::isZero($snapRow[1]) && !self::truthy($walletState['depositFeeActivated'] ?? null);
        $c = $ceiling ?? self::DEPOSIT_FEE_CEILING_DEFAULT;
        $lower = static fn (string $a, string $b): string => Integers::cmp($a, $b) < 0 ? $a : $b;
        $curFee = '0';
        $curBps = $current === null ? null : self::depositFeeBps($current['bps'] ?? null);
        $ceilBps = self::depositFeeBps($c['bps'] ?? null);
        if ($curBps !== null && $ceilBps !== null) {
            $curRow = self::depositFeeRow($current['assets'] ?? null, $key);
            $capRow = self::depositFeeRow($c['assets'] ?? null, $key) ?? ['0', '0'];
            if ($curRow !== null) {
                $curFee = self::depositFeeOn(min($curBps, $ceilBps, self::DEPOSIT_FEE_BPS_MAX), [$lower($curRow[0], $capRow[0]), $lower($curRow[1], $capRow[1])], $amount, $first);
            }
        }

        return $lower(self::depositFeeOn($bps, $snapRow, $amount, $first), $curFee);
    }

    /**
     * The `depositFeeRule` snapshot a tenant deposit wallet carries, read from
     * its stream state as {tenantId, version, bps, assets}, or null when it is
     * absent, not for the wallet's tenant (the wallet's `tenant` not a tenant
     * id, or not the rule's `tenantId`: the ledger charges nothing then), or
     * malformed: version not a whole number >= 0, bps not a whole number
     * 0..300, assets not an object, or a row's min or activation not a
     * whole-number string.
     *
     * @param array<mixed>|null $walletState
     * @return array{tenantId: string, version: int, bps: int, assets: array<string, array{min: string, activation: string}>}|null
     */
    public static function parseDepositFeeRule(?array $walletState): ?array
    {
        $r = $walletState['depositFeeRule'] ?? null;
        $tenant = $walletState['tenant'] ?? null;
        if (!self::isMap($r) || !is_string($tenant) || preg_match('/^[0-9a-f]{64}\z/', $tenant) !== 1 || ($r['tenantId'] ?? null) !== $tenant) {
            return null;
        }
        $version = self::asSafeInt($r['version'] ?? null);
        $bps = self::asInt($r['bps'] ?? null);
        if ($version === null || $version < 0 || $bps === null || $bps < 0 || $bps > self::DEPOSIT_FEE_BPS_MAX || !self::isMap($r['assets'] ?? null)) {
            return null;
        }
        $assets = [];
        foreach ($r['assets'] as $key => $row) {
            if (!self::isMap($row)) {
                return null;
            }
            $min = $row['min'] ?? null;
            $activation = $row['activation'] ?? null;
            if (!is_string($min) || preg_match('/^[0-9]{1,30}\z/', $min) !== 1 || !is_string($activation) || preg_match('/^[0-9]{1,30}\z/', $activation) !== 1) {
                return null;
            }
            $assets[(string) $key] = ['min' => $min, 'activation' => $activation];
        }

        return ['tenantId' => $r['tenantId'], 'version' => $version, 'bps' => $bps, 'assets' => $assets];
    }

    /** A decoded JSON object (an associative array, or an empty one), not a list. */
    private static function isMap(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    /** Refuses an amount that is not a whole-number string. */
    private static function depositFeeAmount(string $amount): void
    {
        if (preg_match('/^[0-9]{1,40}\z/', $amount) !== 1) {
            throw new \InvalidArgumentException('amount must be a whole-number string');
        }
    }

    /** `Number.isInteger(v) && v >= 0` as an int (a huge whole float is held at PHP_INT_MAX: only its order matters), else null. */
    private static function depositFeeBps(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v >= 0 ? $v : null;
        }
        if (is_float($v) && is_finite($v) && floor($v) === $v && $v >= 0) {
            return $v >= (float) PHP_INT_MAX ? PHP_INT_MAX : (int) $v;
        }

        return null;
    }

    /** The key a rule row is looked up under (Varnir.Deposit tdAssetKey): "<network>:<token>", a hex token in lower case, no token "#native". */
    private static function depositFeeKey(string $assetKey): string
    {
        $i = strpos($assetKey, ':');
        if ($i === false) {
            return $assetKey;
        }
        $token = substr($assetKey, $i + 1);
        if ($token === '') {
            $token = '#native';
        }

        return substr($assetKey, 0, $i) . ':' . (preg_match('/^(0x)?[0-9A-Fa-f]+\z/', $token) === 1 ? strtolower($token) : $token);
    }

    /**
     * A rule's row for $key as [min, activation], or null for none or a
     * malformed one: not an object, or min or activation missing, not a
     * string, or not 1 to 30 digits (Varnir.Deposit tdRow).
     *
     * @return array{0: string, 1: string}|null
     */
    private static function depositFeeRow(mixed $assets, string $key): ?array
    {
        $row = is_array($assets) ? ($assets[$key] ?? null) : null;
        if (!is_array($row)) {
            return null;
        }
        $min = $row['min'] ?? null;
        $activation = $row['activation'] ?? null;
        if (!is_string($min) || preg_match('/^[0-9]{1,30}\z/', $min) !== 1 || !is_string($activation) || preg_match('/^[0-9]{1,30}\z/', $activation) !== 1) {
            return null;
        }

        return [$min, $activation];
    }

    /**
     * The fee on $amount under $bps and a row (Varnir.Deposit tdFee).
     *
     * @param array{0: string, 1: string}|null $row
     */
    private static function depositFeeOn(int $bps, ?array $row, string $amount, bool $first): string
    {
        if ($row === null || Integers::isZero($amount)) {
            return '0';
        }
        $fee = Integers::div(Integers::mul($amount, (string) $bps), '10000');
        if (Integers::cmp($fee, $row[0]) < 0) {
            $fee = $row[0];
        }
        if ($first) {
            $fee = Integers::add($fee, $row[1]);
        }
        $half = Integers::div(Integers::mul($amount, '5000'), '10000');

        return Integers::cmp($fee, $half) < 0 ? $fee : $half;
    }

    /**
     * A parent's rates for $op adjusted for one partner: bps and flat each
     * scaled by (10000 + adjust) / 10000, rounded down, the factor never below
     * 0 and bps never above 10000.
     *
     * @param array<mixed>|null $rates
     * @return array{rates: array<string, array{bps: int, flat: string}>}
     */
    public static function adjustedBase(?array $rates, string $op, mixed $adjust): array
    {
        $adj = self::asInt($adjust);
        if ($adj === null || $adj < -10000 || $adj > 10000) {
            throw new \InvalidArgumentException("the partner's baseAdjustBps is malformed");
        }
        $rate = $rates[$op] ?? null;
        if (!self::truthy($rate)) {
            return ['rates' => []];
        }
        $factor = (string) max(0, 10000 + $adj);
        $bps = Integers::div(Integers::mul(self::wholeNumber(is_array($rate) ? ($rate['bps'] ?? null) : null, 'bps'), $factor), '10000');
        $flat = Integers::div(Integers::mul(self::wholeNumber(is_array($rate) ? ($rate['flat'] ?? null) : null, 'flat'), $factor), '10000');

        return ['rates' => [$op => ['bps' => Integers::cmp($bps, '10000') > 0 ? 10000 : (int) $bps, 'flat' => $flat]]];
    }

    /**
     * What a sender under a sub-tenant pays for $amount: `base` from the
     * parent's current rates adjusted by the sub's terms, `overlay` from the
     * sub's own rates, each rounded down on its own; `fee` is the two together.
     *
     * @param array<mixed> $sub
     * @param array<mixed> $parent
     * @return array{base: string, overlay: string, fee: string}
     */
    public static function quoteSplit(array $sub, array $parent, string $op, string $amount): array
    {
        $feeConfig = is_array($sub['feeConfig'] ?? null) ? $sub['feeConfig'] : [];
        $terms = is_array($feeConfig['terms'] ?? null) ? $feeConfig['terms'] : [];
        $parentRates = is_array($parent['feeConfig']['rates'] ?? null) ? $parent['feeConfig']['rates'] : null;
        $base = self::quoteFee(self::adjustedBase($parentRates, $op, $terms['baseAdjustBps'] ?? 0), $op, $amount);
        $overlay = self::quoteFee($feeConfig, $op, $amount);

        return ['base' => $base, 'overlay' => $overlay, 'fee' => Integers::add($base, $overlay)];
    }

    /**
     * How a tenant proves a sender belongs to it: absent is "live", as on the
     * ledger.
     *
     * @param array<mixed>|null $master
     */
    public static function signingMode(?array $master): string
    {
        $s = $master['signing'] ?? null;
        if ($s === null) {
            return 'live';
        }
        $mode = is_array($s) ? ($s['mode'] ?? null) : null;
        if ($mode !== 'live' && $mode !== 'membership') {
            throw new \InvalidArgumentException("the tenant's signing mode is malformed");
        }

        return $mode;
    }

    /**
     * The membership record's hash `join` writes for $senderId under $master:
     * sha256(tenantId|subId|senderId|"varnir.tenant.member"), where a sub names
     * its parent and itself and a tenant with no parent names itself and "".
     *
     * @param array<mixed>|null $master
     */
    public static function tenantMemberHash(?array $master, string $senderId): string
    {
        $sub = is_string($master['parentId'] ?? null);
        $tenantId = $sub ? $master['parentId'] : (string) ($master['tenantId'] ?? '');
        $subId = $sub ? (string) ($master['tenantId'] ?? '') : '';

        return hash('sha256', $tenantId . '|' . $subId . '|' . $senderId . '|varnir.tenant.member');
    }

    /**
     * Why $senderState holds no usable membership of $master at $at (ms), or
     * null. The same three checks as the ledger's tenantAssertMember, in its
     * order: the record, its lease, the tenant's `revokedBefore`.
     *
     * @param array<mixed> $master
     * @param array<mixed>|null $senderState
     */
    public static function membershipProblem(array $master, string $senderId, ?array $senderState, int $at): ?VarnirException
    {
        $tenant = (string) ($master['tenantId'] ?? '');
        $tm = $senderState['tm'] ?? null;
        if (!is_array($tm) || ($tm['h'] ?? null) !== self::tenantMemberHash($master, $senderId)) {
            return new VarnirException(
                ErrorCode::TenantNotMember,
                "This identity is not a member of tenant {$tenant}: join it first (through the tenant's own app or gateway)."
            );
        }
        // No membership lease (2026-11-30): tm.expires is not read.
        $revoked = self::asSafeInt($master['revokedBefore'] ?? null) ?? 0;
        $issued = self::asSafeInt($tm['issued'] ?? null);
        if ($issued === null || !($issued > $revoked)) {
            return new VarnirException(
                ErrorCode::TenantNotMember,
                "This identity's membership of tenant {$tenant} was revoked: join again."
            );
        }

        return null;
    }

    /**
     * The unsigned tagged transfer a member signs in `membership` signing,
     * shaped exactly as the tenant gateway's /v1/prepare builds it: the tag
     * `$i.owner.tenant = {id, version, [parentVersion,] maxFee}` with maxFee
     * the fee quoted now, the sender's shard as an unsigned `$o.tenant`,
     * `$r.tenant` (the master) unless every shard holds a current copy, and
     * `$r.parent` for a sub-tenant. Key order is part of the signed bytes.
     *
     * Throws VarnirException: TENANT_NEEDS_GATEWAY for a `live` tenant,
     * TENANT_NOT_MEMBER (no record, another hash, or revoked; no lease) when the sender's `tm`
     * record would be refused, NOT_FOUND / CONTRACT_REJECTED / VALIDATION for
     * the rest. Check order (the first failure wins) is the spec's.
     *
     * @param array<mixed> $master the tenant's master stream state
     * @param array<mixed>|null $parent the parent's master state, for a sub-tenant
     * @param array<mixed>|null $senderState the sender's own stream state (its `tm`)
     * @param array<string, mixed> $ownerExtra extra `$i.owner` fields, written after the tag
     * @param array<string, mixed> $toExtra extra `$o.to` fields, written after `$stream`
     */
    public static function buildMembershipTransfer(
        string $cryptoTransferId,
        string $namespace,
        string $from,
        string $to,
        string $network,
        string $token,
        string $amount,
        string $tenantId,
        array $master,
        ?array $parent,
        ?array $senderState,
        int $expire,
        int $nowMs,
        array $ownerExtra = [],
        array $toExtra = [],
    ): MembershipTransfer {
        $hex64 = static fn (string $v): bool => preg_match('/^[0-9a-f]{64}\z/', $v) === 1;
        $refuse = static fn (string $m): VarnirException => new VarnirException(ErrorCode::Validation, $m);

        if (!$hex64($tenantId)) {
            throw $refuse('tenant.id must be the 64-character hex id of a tenant master');
        }
        if (!$hex64($from) || !$hex64($to)) {
            throw $refuse('from and to must be 64-character hex identity ids');
        }
        if (preg_match('/^[0-9]{1,40}\z/', $amount) !== 1 || Integers::cmp($amount, '1') < 0) {
            throw $refuse('amount must be a positive whole-number string');
        }
        if (($master['kind'] ?? null) !== 'varnir.tenant' || ($master['tenantId'] ?? null) !== $tenantId) {
            throw new VarnirException(ErrorCode::NotFound, "{$tenantId} is not a tenant stream");
        }
        if (self::truthy($master['suspended'] ?? null)) {
            throw new VarnirException(ErrorCode::ContractRejected, 'This tenant is suspended: its tagged transfers are refused.');
        }
        $cfg = $master['feeConfig'] ?? null;
        if (!is_array($cfg) || self::asInt($cfg['version'] ?? null) === null || self::asInt($cfg['shards'] ?? null) === null) {
            throw $refuse('The tenant has no usable fee config.');
        }
        try {
            $mode = self::signingMode($master);
        } catch (\InvalidArgumentException $e) {
            throw $refuse($e->getMessage());
        }
        if ($mode !== 'membership') {
            throw new VarnirException(
                ErrorCode::TenantNeedsGateway,
                'This tenant signs every transfer (signing live): its tenant key must sign the shard, so send through the tenant gateway (/v1/prepare and /v1/submit).'
            );
        }

        $parentId = $master['parentId'] ?? null;
        $isSub = is_string($parentId);
        if ($parentId !== null && !$isSub) {
            throw $refuse("the tenant's parentId is malformed");
        }
        if ($isSub) {
            if (!is_array($parent) || ($parent['kind'] ?? null) !== 'varnir.tenant' || ($parent['tenantId'] ?? null) !== $parentId || !self::truthy($parent['feeConfig'] ?? null)) {
                throw new VarnirException(ErrorCode::NotFound, "The sub-tenant's parent master could not be read.");
            }
            if (($parent['parentId'] ?? null) !== null) {
                throw $refuse("A sub-tenant's parent cannot itself be a sub-tenant.");
            }
            if (($parent['suspended'] ?? null) !== false) {
                throw new VarnirException(ErrorCode::ContractRejected, "This sub-tenant's parent is suspended: its tagged transfers are refused.");
            }
            if (!is_array($parent['feeConfig']) || self::asInt($parent['feeConfig']['version'] ?? null) === null) {
                throw $refuse('The parent has no usable fee config.');
            }
        }

        // The ledger checks the lease at its own clock, at most at $expire:
        // refuse a lease that ends before then.
        $member = self::membershipProblem($master, $from, $senderState, max($nowMs, $expire));
        if ($member !== null) {
            throw $member;
        }

        try {
            $split = $isSub ? self::quoteSplit($master, $parent ?? [], 'transfer', $amount) : null;
            $fee = $split !== null ? $split['fee'] : self::quoteFee($cfg, 'transfer', $amount);
            $index = self::shardIndexFor($from, $cfg);
        } catch (\InvalidArgumentException $e) {
            throw $refuse($e->getMessage());
        } catch (VarnirException $e) {
            // Integers refuses a rate that is not a whole number.
            throw $refuse($e->getMessage());
        }
        $shardId = self::shardStreamId($tenantId, $index);

        $tag = CanonicalJson::object()
            ->set('id', $tenantId)
            ->set('version', self::asInt($cfg['version']));
        if ($isSub) {
            $tag->set('parentVersion', self::asInt($parent['feeConfig']['version'] ?? null));
        }
        $tag->set('maxFee', $fee);

        $owner = CanonicalJson::object()
            ->set('$stream', $from)
            ->set('network', $network)
            ->set('token', $token)
            ->set('amount', $amount)
            ->set('tenant', $tag);
        foreach ($ownerExtra as $k => $v) {
            $owner->set((string) $k, $v);
        }
        $toObject = CanonicalJson::object()->set('$stream', $to);
        foreach ($toExtra as $k => $v) {
            $toObject->set((string) $k, $v);
        }

        // Built in the gateway's key order, including where `$r` lands when it
        // is dropped and re-added for a synced sub-tenant (after `$expire`),
        // so the JSON the sender signs is the same bytes.
        $synced = self::shardsSynced($master, $nowMs);
        $tx = CanonicalJson::object()
            ->set('$contract', self::contractRef($cryptoTransferId))
            ->set('$namespace', $namespace)
            ->set('$entry', 'transfer')
            ->set('$i', CanonicalJson::object()->set('owner', $owner))
            ->set('$o', CanonicalJson::object()
                ->set('to', $toObject)
                ->set('tenant', CanonicalJson::object()->set('$stream', $shardId)));
        if (!$synced) {
            $r = CanonicalJson::object()->set('tenant', $tenantId);
            if ($isSub) {
                $r->set('parent', $parentId);
            }
            $tx->set('$r', $r);
        }
        $tx->set('$expire', $expire);
        if ($synced && $isSub) {
            $tx->set('$r', CanonicalJson::object()->set('parent', $parentId));
        }

        $total = Integers::add($amount, $fee);
        $quote = $split !== null
            ? ['fee' => $fee, 'total' => $total, 'base' => $split['base'], 'overlay' => $split['overlay']]
            : ['fee' => $fee, 'total' => $total];

        return new MembershipTransfer($tx, $shardId, $quote, $isSub ? $parentId : $tenantId);
    }

    // ---- tag-free tenancy fees, client side (plan
    // the tenancy-leave and tag-free-fees design B7;
    // review M3/M4/R2 in the backlog). Mirrors chain-client tenant-tag.ts. ----

    /** The ledger's refusals of a tagged transfer that mean tag-free fees are off: a self-added tag is then sent once more untagged. */
    public const SWITCH_OFF_TAG_REFUSALS = [
        'a shard named without a tenant id needs tag-free fees',
        'a tenant-tagged transfer cannot be held for co-signing yet',
        'a key with a spending policy cannot send a tenant-tagged transfer',
        'this tenant is out of credits',
    ];

    /** The untagged retry's refusal once tag-free fees are on: the first refusal is then the one thrown. */
    public const NAME_ITS_SHARD = 'belongs to a tenancy: name its shard';

    /** The tenancy the sender's own membership record names (`tm.m`, 64 lowercase hex), or null. */
    public static function membershipTenancyId(?array $senderState): ?string
    {
        $tm = $senderState['tm'] ?? null;
        $m = is_array($tm) ? ($tm['m'] ?? null) : null;
        return is_string($m) && preg_match('/^[0-9a-f]{64}\z/', $m) === 1 ? $m : null;
    }

    /**
     * The tenancy whose shard a send with no caller-named tenancy must name, or
     * null to send untagged as before. Mirrors Varnir.CryptoTransfer's
     * tenantOfIdentity: the record names `tm.m`; $master is the tenant master
     * there; `tm.h` hashes to it; `tm.issued` is after its `revokedBefore`;
     * `suspended` is exactly false; a sub's $parent is a tenant master at its
     * `parentId` that is not suspended; and it signs in `membership` mode.
     * Never names a tenancy the sender is not a member of.
     */
    public static function identityTenancy(string $senderId, ?array $senderState, ?array $master, ?array $parent): ?string
    {
        $m = self::membershipTenancyId($senderState);
        if ($m === null) {
            return null;
        }
        $tm = $senderState['tm'];
        if ($master === null || ($master['kind'] ?? null) !== 'varnir.tenant' || ($master['tenantId'] ?? null) !== $m) {
            return null;
        }
        if (($tm['h'] ?? null) !== self::tenantMemberHash($master, $senderId)) {
            return null;
        }
        $before = self::asSafeInt($master['revokedBefore'] ?? null) ?? 0;
        $issued = self::asSafeInt($tm['issued'] ?? null);
        if ($issued === null || !($issued > $before)) {
            return null;
        }
        if (($master['suspended'] ?? null) !== false) {
            return null;
        }
        if (array_key_exists('parentId', $master) && is_string($master['parentId'])) {
            if ($parent === null || ($parent['kind'] ?? null) !== 'varnir.tenant' || ($parent['tenantId'] ?? null) !== $master['parentId']) {
                return null;
            }
            if (($parent['suspended'] ?? null) !== false) {
                return null;
            }
        }
        try {
            if (self::signingMode($master) !== 'membership') {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }
        return $m;
    }

    /** Whether a ledger refusal is one of SWITCH_OFF_TAG_REFUSALS. */
    public static function isSwitchOffTagRefusal(string $message): bool
    {
        foreach (self::SWITCH_OFF_TAG_REFUSALS as $r) {
            if (str_contains($message, $r)) {
                return true;
            }
        }
        return false;
    }

    /** R2: the shard a confirm of a co-sign proposal must name as `$o.tenant` (its tenancy fee is held in escrow), or null. */
    public static function proposalEscrowShard(?array $proposalDoc): ?string
    {
        $e = $proposalDoc['tenantFee'] ?? null;
        if (!is_array($e) || ($e['state'] ?? null) !== 'held') {
            return null;
        }
        $shard = $e['shard'] ?? null;
        return is_string($shard) && preg_match('/^[0-9a-f]{64}\z/', $shard) === 1 ? $shard : null;
    }

    /**
     * The shape a member's self-tagged transfer is sent in (chain-client
     * feeBoundShape), from the gateway-shape $tx buildMembershipTransfer
     * returns, the fee quoted at build time and the caller's OPTIONAL cap
     * $maxFee (smallest unit; optional by Adam's decision of 2026-11-30, HIGHLY
     * RECOMMENDED: pass the fee the user was shown). The ledger: no cap, the
     * send processes (refused if the fee is above 3% of the amount, and refused right
     * after a fee rise until a cap is signed); fee <= cap, it processes; fee >
     * cap, it fails.
     *
     * - A cap: the tagged form, `maxFee` = the cap (`id` and `$r.tenant` kept).
     *   Below the quote, or not a whole-number string: VALIDATION, nothing signed.
     * - No cap: the tag-free form: no `id`, no `maxFee`, no `$r.tenant`
     *   (`parentVersion` and `$r.parent` kept for a sub).
     *
     * Returns a new object; $tx is not changed.
     */
    public static function feeBoundShape(\Activeledger\JsonObject $tx, string $quoteFee, ?string $maxFee): \Activeledger\JsonObject
    {
        $copy = static fn (\Activeledger\JsonObject $o, array $drop = []): \Activeledger\JsonObject
            => new \Activeledger\JsonObject(array_diff_key($o->entries(), array_flip($drop)));
        $inputs = $tx->get('$i');
        $owner = $inputs->get('owner');
        $tag = $owner->get('tenant');
        if ($maxFee !== null) {
            if (preg_match('/^[0-9]{1,40}\z/', $maxFee) !== 1) {
                throw new VarnirException(ErrorCode::Validation, "maxTenantFee must be a whole-number string in the asset's smallest unit");
            }
            if (self::bigGreater($quoteFee, $maxFee)) {
                throw new VarnirException(
                    ErrorCode::Validation,
                    "This identity's tenancy now charges a fee of {$quoteFee} on this transfer, above the {$maxFee} agreed. Nothing was signed; review the fee and send again."
                );
            }
            $newTag = $copy($tag)->set('maxFee', $maxFee);
        } else {
            $newTag = $copy($tag, ['id', 'maxFee']);
        }
        $out = new \Activeledger\JsonObject();
        foreach ($tx->entries() as $k => $v) {
            if ($k === '$i') {
                $out->set($k, $copy($inputs)->set('owner', $copy($owner)->set('tenant', $newTag)));
            } elseif ($k === '$r' && $maxFee === null) {
                $r = $copy($v, ['tenant']);
                if (!$r->isEmpty()) {
                    $out->set($k, $r);
                }
            } else {
                $out->set((string) $k, $v);
            }
        }
        return $out;
    }

    // ---- W2, the member-paid L1 withdrawal (plan
    // the tenancy-leave and tag-free-fees design B6;
    // the W2 port spec). Mirrors
    // chain-client quoteMemberFee / buildMemberWithdrawal. ----

    /**
     * The fee $op ('transfer' or 'withdrawal') carries for $amount under
     * $master (and $parent for a sub-tenancy): quoteSplit for a sub
     * (`{base, overlay, fee}`), `{fee}` otherwise. Throws what quoteFee and
     * quoteSplit throw for a fee config the quote cannot use.
     *
     * @param array<mixed> $master
     * @param array<mixed>|null $parent
     * @return array{fee: string, base?: string, overlay?: string}
     */
    public static function quoteMemberFee(array $master, ?array $parent, string $op, string $amount): array
    {
        if (is_string($master['parentId'] ?? null)) {
            return self::quoteSplit($master, $parent ?? [], $op, $amount);
        }

        return ['fee' => self::quoteFee(is_array($master['feeConfig'] ?? null) ? $master['feeConfig'] : null, $op, $amount)];
    }

    /**
     * W2: the member-paid L1 withdrawal. `$input['tx']` is the plain
     * withdrawal (`$entry` "sign", as Transactions::send builds it); it is not
     * changed. The copy returned names the member's shard UNSIGNED in
     * `$o.tenant` and the fee bound `$i.owner.tenant = {version,
     * [parentVersion,] [maxFee]}` (added last inside `$i.owner`): never an
     * `id` (that would be the tenant-paid kind) and never `$r.tenant` (the
     * ledger prices it from the shard's locked copy). A sub-tenancy adds
     * `parentVersion` and `$r.parent`. `$expire` stays last: key order is the
     * signed bytes.
     *
     * Input: tx (JsonObject), from, amount (raw whole-number string),
     * tenantId, master, parent (a sub's parent master, or null), senderState
     * (the sender's own stream), maxFee (optional cap, smallest unit).
     *
     * Returns `{tx, shardId, quote, entryLabel}`; quote is
     * quoteMemberFee(..., 'withdrawal', ...) plus `total` (amount + fee);
     * entryLabel is the tenant family root (the parent's id for a sub).
     *
     * Throws VarnirException, the first failure in the spec's order:
     * VALIDATION (a bad id or amount, an unusable fee config, a malformed
     * signing mode, a maxFee that is not a whole-number string or is below
     * the fee quoted now: nothing signed), NOT_FOUND (not a tenant master, or
     * a sub's parent unreadable), TENANT_NEEDS_GATEWAY (`live` signing),
     * TENANT_NOT_MEMBER.
     *
     * @param array{tx: JsonObject, from: string, amount: string, tenantId: string, master: array<mixed>, parent?: array<mixed>|null, senderState: array<mixed>|null, maxFee?: string|null} $input
     * @return array{tx: JsonObject, shardId: string, quote: array{fee: string, total: string, base?: string, overlay?: string}, entryLabel: string}
     */
    public static function buildMemberWithdrawal(array $input): array
    {
        $tx = $input['tx'];
        $from = $input['from'];
        $amount = $input['amount'];
        $tenantId = $input['tenantId'];
        $master = $input['master'];
        $parent = $input['parent'] ?? null;
        $maxFee = $input['maxFee'] ?? null;
        $refuse = static fn (string $m): VarnirException => new VarnirException(ErrorCode::Validation, $m);

        if (preg_match('/^[0-9a-f]{64}\z/', $tenantId) !== 1) {
            throw $refuse('the tenancy id must be the 64-character hex id of a tenant master');
        }
        if (preg_match('/^[0-9]{1,40}\z/', $amount) !== 1 || Integers::cmp($amount, '1') < 0) {
            throw $refuse('amount must be a positive whole-number string');
        }
        if (($master['kind'] ?? null) !== 'varnir.tenant' || ($master['tenantId'] ?? null) !== $tenantId) {
            throw new VarnirException(ErrorCode::NotFound, "{$tenantId} is not a tenant stream");
        }
        $cfg = $master['feeConfig'] ?? null;
        if (!is_array($cfg) || self::asInt($cfg['version'] ?? null) === null || self::asInt($cfg['shards'] ?? null) === null) {
            throw $refuse('The tenant has no usable fee config.');
        }
        try {
            $mode = self::signingMode($master);
        } catch (\InvalidArgumentException $e) {
            throw $refuse($e->getMessage());
        }
        if ($mode !== 'membership') {
            throw new VarnirException(
                ErrorCode::TenantNeedsGateway,
                'This tenant signs every operation (signing live): withdraw through the tenant gateway.'
            );
        }
        $parentId = $master['parentId'] ?? null;
        $isSub = is_string($parentId);
        if ($isSub && (
            !is_array($parent)
            || ($parent['kind'] ?? null) !== 'varnir.tenant'
            || ($parent['tenantId'] ?? null) !== $parentId
            || !self::truthy($parent['feeConfig'] ?? null)
            || !is_array($parent['feeConfig'])
            || self::asInt($parent['feeConfig']['version'] ?? null) === null
        )) {
            throw new VarnirException(ErrorCode::NotFound, "The sub-tenant's parent master could not be read.");
        }
        $problem = self::membershipProblem($master, $from, $input['senderState'] ?? null, (int) floor(microtime(true) * 1000));
        if ($problem !== null) {
            throw $problem;
        }
        try {
            $quote = self::quoteMemberFee($master, $parent, 'withdrawal', $amount);
            $index = self::shardIndexFor($from, $cfg);
        } catch (\InvalidArgumentException $e) {
            throw $refuse($e->getMessage());
        } catch (VarnirException $e) {
            // Integers refuses a rate that is not a whole number.
            throw $refuse($e->getMessage());
        }
        if ($maxFee !== null) {
            if (preg_match('/^[0-9]{1,40}\z/', $maxFee) !== 1) {
                throw $refuse("maxTenantFee must be a whole-number string in the asset's smallest unit");
            }
            if (self::bigGreater($quote['fee'], $maxFee)) {
                throw $refuse(
                    "This identity's tenancy now charges a fee of {$quote['fee']} on this withdrawal, above the {$maxFee} agreed. Nothing was signed; review the fee and send again."
                );
            }
        }
        $shardId = self::shardStreamId($tenantId, $index);

        $tag = CanonicalJson::object()->set('version', self::asInt($cfg['version']));
        if ($isSub) {
            $tag->set('parentVersion', self::asInt($parent['feeConfig']['version']));
        }
        if ($maxFee !== null) {
            $tag->set('maxFee', $maxFee);
        }

        // On a deep copy, with JavaScript's key semantics: a key set again
        // keeps its place, a new one goes last.
        $entries = self::copyJson($tx)->entries();
        $inputs = $entries['$i'];
        $inputs->get('owner')->set('tenant', $tag);
        $o = ($entries['$o'] ?? null) instanceof JsonObject ? $entries['$o'] : CanonicalJson::object();
        $entries['$o'] = $o->set('tenant', CanonicalJson::object()->set('$stream', $shardId));
        if (($entries['$r'] ?? null) instanceof JsonObject) {
            $entries['$r'] = new JsonObject(array_diff_key($entries['$r']->entries(), ['tenant' => true]));
        }
        if ($isSub) {
            $r = ($entries['$r'] ?? null) instanceof JsonObject ? $entries['$r'] : CanonicalJson::object();
            $entries['$r'] = $r->set('parent', $parentId);
        }
        // The reference stamps $expire at signing, after $o: keep it last.
        if (array_key_exists('$expire', $entries)) {
            $expire = $entries['$expire'];
            unset($entries['$expire']);
            $entries['$expire'] = $expire;
        }

        return [
            'tx' => new JsonObject($entries),
            'shardId' => $shardId,
            'quote' => $quote + ['total' => Integers::add($amount, $quote['fee'])],
            'entryLabel' => $isSub ? $parentId : $tenantId,
        ];
    }

    /** A deep copy of a decoded transaction: every JsonObject is a new one, so the input is never changed. */
    private static function copyJson(mixed $v): mixed
    {
        if ($v instanceof JsonObject) {
            return new JsonObject(array_map(self::copyJson(...), $v->entries()));
        }
        if (is_array($v)) {
            return array_map(self::copyJson(...), $v);
        }

        return $v;
    }

    /** a > b for whole-number strings. */
    private static function bigGreater(string $a, string $b): bool
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        return strlen($a) !== strlen($b) ? strlen($a) > strlen($b) : strcmp($a, $b) > 0;
    }

    /** A contract id as a transaction references it: left alone when it already carries a version. */
    private static function contractRef(string $id): string
    {
        return str_contains($id, '@') ? $id : $id . '@1';
    }

    /** JavaScript truthiness of a decoded JSON value. */
    private static function truthy(mixed $v): bool
    {
        return !($v === null || $v === false || $v === 0 || $v === 0.0 || $v === '');
    }

    /** A JSON number that is a whole number (JavaScript's Number.isInteger), else null. */
    private static function asInt(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= self::MAX_SAFE) {
            return (int) $v;
        }

        return null;
    }

    /** Number.isSafeInteger. */
    private static function asSafeInt(mixed $v): ?int
    {
        $i = self::asInt($v);

        return $i !== null && abs($i) <= self::MAX_SAFE ? $i : null;
    }

    /** A rate part as a whole-number string (BigInt(x) accepts a number or a digit string). */
    private static function wholeNumber(mixed $v, string $what): string
    {
        if (is_string($v) && preg_match('/^[0-9]+\z/', $v) === 1) {
            return $v;
        }
        $i = self::asInt($v);
        if ($i !== null && $i >= 0) {
            return (string) $i;
        }
        throw new \InvalidArgumentException("the tenant's {$what} rate is malformed");
    }
}
