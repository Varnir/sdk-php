<?php

declare(strict_types=1);

namespace Varnir;

/**
 * The tenancy side of paying a ledger invoice (Varnir.CryptoTransfer `payinvoice`): which invoices name a
 * shard, which shard is the creator's, and whether the tenancy can price the payment now. Pure apart from
 * the `$readStream` callback, which the caller backs with agreed ledger node reads.
 *
 * Ported from the TypeScript SDK's src/invoice-tenancy.ts; the shared vectors pay-invoice-tenancy.json
 * (`creatorShard`, `unpriceable`) pin every answer.
 */
final class InvoiceTenancy
{
    private const MAX_SAFE = 9007199254740991;

    /**
     * 'hub' (tenantId null: must NOT be named), 'malformed' (paid fee-free, left unnamed) or 'tenancy'
     * (must name the creator's shard).
     *
     * @param array<string, mixed> $inv
     */
    public static function tenancyOf(array $inv): string
    {
        $tenantId = $inv['tenantId'] ?? null;
        if (array_key_exists('tenantId', $inv) && $tenantId === null) {
            return 'hub';
        }
        $fees = $inv['fees'] ?? null;
        if (
            !is_string($tenantId) || preg_match('/^[0-9a-f]{64}\z/', $tenantId) !== 1
            || !self::isObj($fees) || !self::isObj($fees['service'] ?? null)
        ) {
            return 'malformed';
        }

        return 'tenancy';
    }

    /**
     * The creator's shard of the invoice's tenancy, as the contract proves it: `['id' => shard stream id,
     * 'state' => its document]`. Starts from the master's fee config, then follows the shard's own copy
     * (during a reshard the copy may still place the creator elsewhere). The contract never reads the
     * master, so when the master cannot be read, cannot place the creator, or points at a shard the node
     * does not have yet, it starts again from shard 0's copy.
     *
     * @param callable(string): mixed $readStream the stream document, or null when there is none
     * @return array{id: string, state: mixed}
     * @throws \RuntimeException with the reason when no shard can be worked out
     */
    public static function creatorShard(string $tenantId, string $creator, callable $readStream): array
    {
        try {
            $master = $readStream($tenantId);
            if (!is_array($master) || ($master['kind'] ?? null) !== 'varnir.tenant' || ($master['tenantId'] ?? null) !== $tenantId) {
                throw new \RuntimeException('not the tenant master');
            }
            $cfg = $master['feeConfig'] ?? null;

            return self::followCopies($tenantId, $creator, TenantTag::shardIndexFor($creator, is_array($cfg) ? $cfg : null), $readStream);
        } catch (\Throwable $e) {
            $first = $e;
        }
        try {
            $s0 = $readStream(TenantTag::shardStreamId($tenantId, 0));
            $fc = self::isShardOf($s0, $tenantId, 0) ? self::copyFeeConfig($s0, $tenantId) : null;
            if ($fc === null) {
                throw $first;
            }
            $start = TenantTag::shardIndexFor($creator, $fc);
        } catch (\Throwable) {
            throw $first instanceof \RuntimeException ? $first : new \RuntimeException($first->getMessage(), 0, $first);
        }

        return self::followCopies($tenantId, $creator, $start, $readStream);
    }

    /**
     * Why the contract would refuse a payment of an open invoice priced from shard state `$st` as "retry
     * later", or null. Mirrors ledgerInvoiceFeeContext: the copy must be usable (epoch, validUntil, shape),
     * and unless the tenancy is off (suspended, a sub-tenant) it needs an invoice.service credit price of
     * 1 to 1,000,000.
     */
    public static function unpriceable(mixed $st, string $tenantId, int $nowMs): ?string
    {
        $copy = is_array($st) ? ($st['copy'] ?? null) : null;
        if (!is_array($copy)) {
            return 'the shard holds no fee config copy yet';
        }
        if (($copy['epoch'] ?? null) !== TenantTag::COPY_EPOCH) {
            return "the shard's fee config copy is from another contract epoch";
        }
        $validUntil = $copy['validUntil'] ?? null;
        if (!is_int($validUntil) || abs($validUntil) > self::MAX_SAFE || !($nowMs <= $validUntil)) {
            return "the shard's fee config copy has lapsed";
        }
        $fc = $copy['feeConfig'] ?? null;
        $seq = $copy['seq'] ?? null;
        if (
            ($copy['tenantId'] ?? null) !== $tenantId || !is_int($seq) || abs($seq) > self::MAX_SAFE
            || !is_array($fc) || !is_int($fc['version'] ?? null)
        ) {
            return "the shard's fee config copy is malformed";
        }
        if (($copy['suspended'] ?? null) !== false || is_string($copy['parentId'] ?? null)) {
            return null;
        }
        $prices = is_array($copy['creditPrices'] ?? null) ? $copy['creditPrices'] : [];
        $price = $prices['invoice.service'] ?? null;
        if (!is_int($price) || $price < 1 || $price > 1000000) {
            return 'the tenancy has no invoice.service credit price';
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private static function copyFeeConfig(mixed $st, string $tenantId): ?array
    {
        $copy = is_array($st) ? ($st['copy'] ?? null) : null;
        if (is_array($copy) && ($copy['tenantId'] ?? null) === $tenantId) {
            $fc = $copy['feeConfig'] ?? null;

            return is_array($fc) ? $fc : null;
        }

        return null;
    }

    private static function isShardOf(mixed $st, string $tenantId, int $index): bool
    {
        return is_array($st) && ($st['kind'] ?? null) === 'varnir.tenant.shard' && ($st['tenantId'] ?? null) === $tenantId
            && ($st['index'] ?? null) === $index;
    }

    /**
     * From shard `$index`, follows the shards' own copies until one places the creator on itself.
     *
     * @return array{id: string, state: mixed}
     */
    private static function followCopies(string $tenantId, string $creator, int $index, callable $readStream): array
    {
        $tried = [];
        while (true) {
            $tried[] = $index;
            $id = TenantTag::shardStreamId($tenantId, $index);
            $st = $readStream($id);
            if (!self::isShardOf($st, $tenantId, $index)) {
                throw new \RuntimeException('the creator shard is not a shard of the tenancy');
            }
            $fc = self::copyFeeConfig($st, $tenantId);
            if ($fc === null) {
                return ['id' => $id, 'state' => $st];
            }
            try {
                $next = TenantTag::shardIndexFor($creator, $fc);
            } catch (\Throwable) {
                // The copy cannot place anyone: the contract reads it as malformed and pays fee-free.
                return ['id' => $id, 'state' => $st];
            }
            if ($next === $index) {
                return ['id' => $id, 'state' => $st];
            }
            if (in_array($next, $tried, true) || count($tried) >= 3) {
                throw new \RuntimeException("the tenancy's shard copies disagree on the creator's shard");
            }
            $index = $next;
        }
    }

    /** A JSON object as decoded (an empty `{}` decodes to `[]`, so that counts too). */
    private static function isObj(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }
}
