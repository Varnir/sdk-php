<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Whether tag-free tenancy fees (`tenantFeeFromIdentity` on Varnir.CryptoTransfer) are on, read from the public
 * ledger nodes. Port of chain-client's `tag-free-switch.ts` (shared vectors `pay-invoice-mb.json` `switchReads`).
 *
 * The switch is contract data: each node serves `<CryptoTransfer id>:data` to `POST /a/stream`, the switch at
 * `data.tenantFeeFromIdentity`; the contract reads it as on only when `enabled` is exactly `true`. Contract data is
 * node-local and the ledger decides by majority, so this answers ON only when MORE THAN HALF of the configured nodes
 * each serve a document with `enabled === true`. Anything else is OFF: a node that does not answer, times out,
 * answers too much, serves no such document, or reads off; no nodes configured; a contract id that is not 64
 * lower-case hex. A node listed twice (the same URL) is asked and counted once.
 *
 * Never throws. Answers are cached per (contract id, node list) for CACHE_SECONDS, in memory only (this process);
 * a read no node answered is OFF, cached for FAILED_CACHE_SECONDS only. `$fresh` skips the cached answer and asks
 * the nodes now (a signer's last check before signing); it still fails closed and still stores what it read.
 */
final class TagFreeSwitch
{
    /** How long an answer (ON or OFF) is reused before the nodes are asked again. */
    public const CACHE_SECONDS = 120;
    /** How long a read that no node answered (OFF) is reused: short, so a recovered node set is read again soon. */
    public const FAILED_CACHE_SECONDS = 30;
    /** Per-node wait for the switch read; the nodes are asked at once, so this bounds the whole read. */
    public const TIMEOUT_SECONDS = 5;

    /** @var array<string, array{on: bool, until: float}> */
    private static array $cache = [];

    /** Forgets every cached answer (tests, or a caller that must read afresh). */
    public static function clearCache(): void
    {
        self::$cache = [];
    }

    /**
     * True only when more than half of `$nodes`' hosts serve `<$cryptoTransferId>:data` with
     * `tenantFeeFromIdentity.enabled === true` (see the class doc). Cached; never throws; fails closed (false).
     *
     * @param (callable(): float)|null $now seconds, for tests (default microtime)
     */
    public static function readOnFromNodes(Transport $nodes, string $cryptoTransferId, bool $fresh = false, ?callable $now = null): bool
    {
        try {
            // One vote per node: the same URL listed twice is asked once and counted once.
            $unique = array_values(array_unique($nodes->hosts()));
            if (preg_match('/^[0-9a-f]{64}\z/', $cryptoTransferId) !== 1 || $unique === []) {
                return false;
            }
            $clock = $now ?? static fn (): float => microtime(true);
            $key = $cryptoTransferId . '|' . implode(',', $unique);
            $hit = self::$cache[$key] ?? null;
            if (!$fresh && $hit !== null && $clock() < $hit['until']) {
                return $hit['on'];
            }
            $dataId = "{$cryptoTransferId}:data";
            $body = json_encode(['$streams' => [$dataId]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $replies = $nodes->withHosts($unique, self::TIMEOUT_SECONDS)->postStreamMany($unique, $body);
            $answered = 0;
            $votes = 0;
            foreach ($unique as $i => $_) {
                $on = self::readsOn($replies[$i] ?? null, $dataId);
                if ($on !== null) {
                    $answered++;
                    $votes += $on ? 1 : 0;
                }
            }
            $on = $votes * 2 > count($unique);
            // No node answered at all: OFF, remembered only briefly.
            self::$cache[$key] = ['on' => $on, 'until' => $clock() + ($answered === 0 ? self::FAILED_CACHE_SECONDS : self::CACHE_SECONDS)];

            return $on;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * One node's reply: whether it serves the `:data` document with the switch exactly on, or null when it gave
     * no answer (no reply, a non-2xx status, a body over 8 MB, not a JSON array).
     *
     * @param array{status: int, body: string}|null $reply
     */
    private static function readsOn(?array $reply, string $dataId): ?bool
    {
        if ($reply === null || $reply['status'] < 200 || $reply['status'] >= 300 || strlen($reply['body']) > Transport::MAX_STREAM_REPLY_BYTES) {
            return null;
        }
        try {
            $items = json_decode($reply['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($items) || !array_is_list($items)) {
            return null;
        }
        foreach ($items as $doc) {
            if (is_array($doc) && ($doc['_id'] ?? null) === $dataId) {
                $data = $doc['data'] ?? null;
                $switch = is_array($data) ? ($data['tenantFeeFromIdentity'] ?? null) : null;

                return is_array($switch) && ($switch['enabled'] ?? null) === true;
            }
        }

        return false;
    }
}
