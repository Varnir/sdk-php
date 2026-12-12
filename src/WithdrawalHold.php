<?php

declare(strict_types=1);

namespace Varnir;

/**
 * The new-recipient withdrawal hold (the new-recipient hold design): the
 * pure parsing and key rules behind TransferHold. No I/O here - Client does
 * the reads and writes and calls into this.
 *
 * Every shape is the one Varnir.CryptoTransfer writes: the `hold` block on an
 * `l1.presign` or `l2.hold` stream, what `returnToRemote` carries, and the
 * identity's `withdrawHold` setting. The contract is inert until its kill
 * switch is turned on; until then nothing on the ledger carries a `hold`, so
 * every parser here answers null and no caller's behaviour changes.
 *
 * Ported from the TypeScript SDK's src/withdrawal-hold.ts and pinned by the
 * `withdrawalHold` section of tests/vectors/core.json.
 */
final class WithdrawalHold
{
    /** Hold length: the contract's HOLDMS. */
    public const HOLD_MS = 24 * 60 * 60 * 1000;

    /** How long turning the protection off takes: the contract's HOLDDISABLEDELAYMS. */
    public const DISABLE_DELAY_MS = 24 * 60 * 60 * 1000;

    /** Wrong speed-up codes before speed-up locks: the contract's HOLDMAXATTEMPTS. */
    public const MAX_ATTEMPTS = 5;

    /** Items per `holdlearn` transaction: the contract's HOLDLEARNMAX, counting `$r.sign<N>` streams and `umids` together. */
    public const LEARN_BATCH = 20;

    /**
     * The speed-up code's shape: 16 characters from Varnir.Recovery's
     * alphabet (no 0/1/I/L/O) - the contract's HOLDCODE_PATTERN.
     */
    public const CODE_PATTERN = '/^[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{16}$/D';

    /** Upper-cased, spaces and dashes removed - the same normalisation Varnir.Recovery applies to a guardian code. */
    public static function normaliseCode(string $code): string
    {
        return (string) preg_replace('/[\s-]/', '', strtoupper($code));
    }

    /** Whether a code could possibly be right, after normalising. One that fails this is never sent, so it never costs an attempt. */
    public static function isPlausibleCode(string $code): bool
    {
        return preg_match(self::CODE_PATTERN, self::normaliseCode($code)) === 1;
    }

    /**
     * The network half of a known-recipient key: Varnir.CryptoTransfer's own
     * `canonicalNetwork()`, copied (TRX-NILE and niles are one network).
     */
    public static function keyNetwork(string $network): string
    {
        $lower = strtolower($network);

        return match ($lower) {
            'trx-nile', 'niles' => 'niles',
            'trx-shasta', 'shasta' => 'shasta',
            default => $lower,
        };
    }

    /**
     * The `withdrawHold.known` key for an L1 address: `<network>:<address>`,
     * with an EVM address lower-cased and anything else (Tron, Solana base58)
     * kept exactly - the contract's holdL1Key (the address is trimmed first).
     */
    public static function key(string $network, string $address): string
    {
        $trimmed = trim($address);
        $addr = preg_match('/^0x[0-9a-fA-F]{40}$/D', $trimmed) === 1 ? strtolower($trimmed) : $trimmed;

        return self::keyNetwork($network) . ':' . $addr;
    }

    /** The `withdrawHold.known` key for a Varnir identity paid on the ledger - the contract's holdLedgerKey. */
    public static function ledgerKey(string $identity): string
    {
        return 'ledger:' . strtolower($identity);
    }

    /** An ISO-ish instant as milliseconds since the epoch, or null when it is not a date. */
    public static function parseInstant(mixed $value): ?int
    {
        if (!is_string($value) || $value === '' || preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }
        try {
            $at = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }

        return $at->getTimestamp() * 1000 + intdiv((int) $at->format('u'), 1000);
    }

    private static function isoOrNull(mixed $value): ?string
    {
        return self::parseInstant($value) === null ? null : (string) $value;
    }

    /** An instant as JavaScript's toISOString writes it: `2099-01-01T00:00:00.000Z`. */
    public static function isoFromMs(int $ms): string
    {
        return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000);
    }

    /** Milliseconds since the epoch now. */
    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /**
     * Reads a raw `hold` block into a TransferHold, or null when it is not one.
     *
     * Fails safe: an unknown `state` reads as `held`, never as released, so a
     * shape change can only make a payment look less settled than it is.
     *
     * @param array{id?: string|null, kind?: string|null} $fallback
     */
    public static function parse(mixed $raw, array $fallback = [], ?int $nowMs = null): ?TransferHold
    {
        if (!is_array($raw) || array_is_list($raw)) {
            return null;
        }
        $now = $nowMs ?? self::nowMs();
        $until = self::isoOrNull($raw['until'] ?? null);
        if ($until === null) {
            return null;
        }
        $id = is_string($raw['id'] ?? null) && $raw['id'] !== ''
            ? $raw['id']
            : (is_string($raw['stream'] ?? null) && $raw['stream'] !== '' ? $raw['stream'] : ($fallback['id'] ?? null));
        if (!is_string($id) || $id === '') {
            return null;
        }

        $state = match ($raw['state'] ?? null) {
            'cancelled' => TransferHold::STATE_CANCELLED,
            'released-early' => TransferHold::STATE_RELEASED_EARLY,
            'released' => TransferHold::STATE_RELEASED,
            // "released" is implicit on the ledger: the state stays "held"
            // and the consensus clock passing `until` is what lets the
            // release through.
            default => (self::parseInstant($until) ?? 0) <= $now ? TransferHold::STATE_RELEASED : TransferHold::STATE_HELD,
        };

        $notify = is_array($raw['notify'] ?? null) ? $raw['notify'] : null;
        $emailed = $notify !== null && is_string($notify['sentAt'] ?? null) && $notify['sentAt'] !== '' ? true : null;

        $failed = is_int($raw['failedAttempts'] ?? null) || is_float($raw['failedAttempts'] ?? null)
            ? (float) $raw['failedAttempts']
            : 0.0;
        $kind = ($raw['kind'] ?? null) === 'l1' || ($raw['kind'] ?? null) === 'l2'
            ? $raw['kind']
            : ($fallback['kind'] ?? 'l1');

        return new TransferHold(
            $id,
            $until,
            $state,
            $emailed,
            $kind,
            max(0, self::MAX_ATTEMPTS - max(0, (int) floor($failed))),
        );
    }

    /**
     * Which kind of hold a stream document is: an `l1.presign` carries the
     * withdrawal's `toAddress`/`wallet`; an `l2.hold` carries neither. The
     * contract also writes `hold.kind`, which parse() prefers over this.
     *
     * @param array<mixed> $doc
     */
    public static function kindOfDoc(array $doc): string
    {
        return is_string($doc['toAddress'] ?? null) || is_string($doc['wallet'] ?? null) || is_string($doc['preSignedStream'] ?? null)
            ? 'l1'
            : 'l2';
    }

    /**
     * The invoice wallet a held ledger payment of an invoice reserves, or null
     * for any other hold. A held `payinvoice` (Varnir.CryptoTransfer) records
     * `invoice: {id, wallet, key, tenantId}` on its `l2.hold` stream, and the
     * contract refuses a cancel or release of that hold unless it names this
     * wallet as `$o.wallet`. Ported from `heldInvoiceWallet` in withdrawal-hold.ts.
     */
    public static function heldInvoiceWallet(mixed $doc): ?string
    {
        if (!is_array($doc) || !is_array($doc['invoice'] ?? null)) {
            return null;
        }
        $wallet = $doc['invoice']['wallet'] ?? null;

        return is_string($wallet) && $wallet !== '' ? $wallet : null;
    }

    /**
     * The hold a transaction's `$responses` report, if any.
     *
     * What the contract returns: a held withdrawal's `{hex, layer2, hold}`, a
     * held transfer's `[{id, partitions}, {id: holdId, hold}]`, and `{hold}`
     * from holdrelease (a wrong code too, with its failedAttempts) and
     * holdcancel. So this looks one level into each response, and into
     * arrays, for an object with a `hold` block.
     */
    public static function fromResponses(mixed $responses, string $kind, ?int $nowMs = null): ?TransferHold
    {
        if (!is_array($responses) || !array_is_list($responses)) {
            return null;
        }
        $visit = static function (mixed $value, int $depth) use (&$visit, $kind, $nowMs): ?TransferHold {
            if (!is_array($value) || $depth > 2) {
                return null;
            }
            if (array_is_list($value)) {
                foreach ($value as $item) {
                    $found = $visit($item, $depth + 1);
                    if ($found !== null) {
                        return $found;
                    }
                }

                return null;
            }
            if (is_array($value['hold'] ?? null)) {
                $parsed = self::parse(
                    $value['hold'],
                    ['id' => is_string($value['id'] ?? null) ? $value['id'] : null, 'kind' => $kind],
                    $nowMs,
                );
                if ($parsed !== null) {
                    return $parsed;
                }
            }

            return null;
        };
        foreach ($responses as $response) {
            $found = $visit($response, 0);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Reads `withdrawHold` off an identity stream document.
     *
     * A turn-off is written as `{enabled: false, disableAt}` and applies only
     * from `disableAt`: still in the future -> on now, off from then; passed,
     * or `enabled: false` with no `disableAt` -> off. Turning it on writes
     * `{enabled: true}` and drops `disableAt`. Off until turned on: an absent
     * block, or one without `enabled: true` (holdlearn alone writes one),
     * reads as off.
     */
    public static function readSetting(mixed $stream, ?int $nowMs = null): WithdrawalHoldSetting
    {
        $now = $nowMs ?? self::nowMs();
        $block = is_array($stream) && is_array($stream['withdrawHold'] ?? null) ? $stream['withdrawHold'] : null;
        $known = [];
        $knownMap = is_array($block['known'] ?? null) ? $block['known'] : [];
        foreach ($knownMap as $key => $entry) {
            $until = is_array($entry) ? self::isoOrNull($entry['until'] ?? null) : null;
            // A pending entry becomes known only once its own hold has run out.
            if ($until === null || (self::parseInstant($until) ?? 0) <= $now) {
                $known[] = (string) $key;
            }
        }
        if ($block === null) {
            return new WithdrawalHoldSetting(false, null, false, $known);
        }
        $disableAt = self::isoOrNull($block['disableAt'] ?? null);
        if ($disableAt !== null) {
            $pending = (self::parseInstant($disableAt) ?? 0) > $now;

            return new WithdrawalHoldSetting($pending, $pending ? $disableAt : null, true, $known);
        }

        return new WithdrawalHoldSetting(($block['enabled'] ?? null) === true, null, true, $known);
    }

    /** holdconfig's `returnToRemote` - `{withdrawHold: {enabled, disableAt?}, effectiveAt}`. Null when absent. */
    public static function disableAtFromResponses(mixed $responses): ?string
    {
        if (!is_array($responses) || !array_is_list($responses)) {
            return null;
        }
        foreach ($responses as $response) {
            if (!is_array($response)) {
                continue;
            }
            $value = $response['effectiveAt'] ?? (is_array($response['withdrawHold'] ?? null) ? ($response['withdrawHold']['disableAt'] ?? null) : null);
            if (is_string($value) && self::parseInstant($value) !== null) {
                return $value;
            }
        }

        return null;
    }

    /** holdlearn's `returnToRemote` - an `{added: n}` object among `$responses`. Null when absent. */
    public static function addedFromResponses(mixed $responses): ?int
    {
        if (!is_array($responses) || !array_is_list($responses)) {
            return null;
        }
        foreach ($responses as $response) {
            if (is_array($response) && (is_int($response['added'] ?? null) || is_float($response['added'] ?? null))) {
                return (int) $response['added'];
            }
        }

        return null;
    }
}
