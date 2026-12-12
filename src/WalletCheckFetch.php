<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;

/**
 * The wallet-check chain reader: reads a TRON address's recent history from
 * TronGrid, from this host's own IP, keyless, and builds the upload
 * `POST /api/check` takes (the check-wallet design
 * 3, 5.1, 15).
 *
 * A copy of the reference's reader (the TypeScript SDK's src/wallet-check-fetch.ts),
 * kept equivalent in what it uploads: the backend validates the upload
 * strictly and spot-checks it against the chain, so the readers must agree.
 * NOT PINNED by any vector: the transcription is from the reference.
 *
 * TronGrid's keyless limit holds about one request a second per IP, then a
 * 2-second suspension (and 403s when hammered), so every request goes through
 * one pacer that never starts more than `maxRps` requests in any second, and
 * 429/403/5xx answers back off and retry.
 *
 * Token names and symbols are dropped here and never uploaded (they are a
 * prompt-injection channel). A hard time budget (20 s Basic, 60 s Deep)
 * returns whatever was read, flagged `partial: true`.
 *
 * The fetch, the clock and the sleep are injectable. A fetch is
 * `fn (string $url): ?array{ok: bool, status: int, json: mixed}`; null is a
 * network error.
 */
final class WalletCheckFetch
{
    public const USDT = ['tron' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 'tron-nile' => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf'];
    public const TRONGRID_BASE = ['tron' => 'https://api.trongrid.io', 'tron-nile' => 'https://nile.trongrid.io'];

    private const DAY = 86_400_000;
    /** The engine's score window (30 days) and how many of its top counterparties are read on both depths. */
    private const SCORE_WINDOW_MS = 30 * self::DAY;
    private const SCORE_COUNTERPARTIES = 5;
    private const BASE58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    /** @return array<string, mixed> */
    public static function defaultOptions(): array
    {
        return [
            // Hard cap: never more than this many request starts in any second.
            'maxRps' => 3,
            // The pace the read starts at (never above maxRps), and the floor it falls to after rate-limit answers.
            'startRps' => 1,
            'minRps' => 1,
            // Extra spacing on top of the 1 s window, for network jitter.
            'rpsMarginMs' => 50,
            'budgetMs' => ['basic' => 20_000, 'deep' => 60_000],
            'windowDays' => ['basic' => 30, 'deep' => 90],
            'pages' => ['basic' => ['transfers' => 10, 'txs' => 3], 'deep' => ['transfers' => 100, 'txs' => 20]],
            'pageSize' => 200,
            'maxRetries' => 3,
            // TronGrid suspends for 2 s; a retry at exactly 2 s was still refused live.
            'backoffMs' => 2_500,
            // Counterparty accounts read, by depth (the 30-day top 5 are always included).
            'counterparties' => ['basic' => 5, 'deep' => 20],
            'sliceCounterparties' => self::SCORE_COUNTERPARTIES,
        ];
    }

    // ---- addresses ----------------------------------------------------------

    /** True for a well-formed TRON base58check address (`T...`, 34 characters, version byte 0x41, valid checksum). */
    public static function isTronAddress(mixed $address): bool
    {
        if (!is_string($address) || strlen($address) !== 34 || $address[0] !== 'T') {
            return false;
        }
        try {
            $payload = Bitcoin::base58checkDecode($address);
        } catch (VarnirException) {
            return false;
        }

        return count($payload) === 21 && $payload[0] === 0x41;
    }

    /** "41..." hex (42 chars) to base58check. */
    public static function tronHexToBase58(string $hex): string
    {
        if (preg_match('/^41[0-9a-fA-F]{40}\z/', $hex) !== 1) {
            throw new \InvalidArgumentException('not a TRON hex address');
        }
        $payload = (string) hex2bin(strtolower($hex));
        $data = $payload . substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);

        $digits = array_values(unpack('C*', $data));
        $zeros = 0;
        while ($zeros < count($digits) && $digits[$zeros] === 0) {
            $zeros++;
        }
        $out = '';
        $number = $digits;
        while ($number !== []) {
            $remainder = 0;
            $next = [];
            foreach ($number as $byte) {
                $acc = $remainder * 256 + $byte;
                $quotient = intdiv($acc, 58);
                $remainder = $acc % 58;
                if ($next !== [] || $quotient > 0) {
                    $next[] = $quotient;
                }
            }
            $out = self::BASE58[$remainder] . $out;
            $number = $next;
        }

        return str_repeat('1', $zeros) . $out;
    }

    /**
     * True when the account has more than one key on its owner or any active
     * permission (the Deep dive signer add-on applies).
     *
     * @param array<string, mixed> $account
     */
    public static function isMultiKeyAccount(array $account): bool
    {
        if (count($account['owner']['keys'] ?? []) > 1) {
            return true;
        }
        foreach ($account['active'] ?? [] as $permission) {
            if (count($permission['keys'] ?? []) > 1) {
                return true;
            }
        }

        return false;
    }

    private static function toTron(mixed $v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        if (self::isTronAddress($v)) {
            return $v;
        }
        if (preg_match('/^41[0-9a-fA-F]{40}\z/', $v) === 1) {
            return self::tronHexToBase58($v);
        }

        return null;
    }

    private static function digits(mixed $v): ?string
    {
        if (is_int($v) && $v >= 0) {
            return (string) $v;
        }
        if (is_float($v) && is_finite($v) && floor($v) === $v && $v >= 0 && $v <= 9007199254740991) {
            return (string) (int) $v;
        }
        if (is_string($v) && preg_match('/^(0|[1-9][0-9]{0,39})\z/', $v) === 1) {
            return $v;
        }

        return null;
    }

    private static function isSafeInt(mixed $v): bool
    {
        return (is_int($v) || (is_float($v) && is_finite($v) && floor($v) === $v)) && abs($v) <= 9007199254740991;
    }

    private static function isObj(mixed $v): bool
    {
        return WalletCheck::isObj($v);
    }

    // ---- the reader ---------------------------------------------------------

    /**
     * Reads `$address`'s history for a `$depth` check and returns the upload.
     * Throws only when the account itself cannot be read.
     *
     * @param callable(string): (array{ok: bool, status: int, json: mixed}|null) $fetch
     * @param callable(): int $now milliseconds
     * @param callable(int): void $sleep milliseconds
     * @param callable(array{phase: string, requests: int, page: int}): void|null $onProgress
     * @param callable(): void|null $checkAbort throws to cancel
     * @param array<string, mixed> $options overrides for defaultOptions()
     * @return array<string, mixed> the upload `POST /api/check` validates
     */
    public static function read(
        string $address,
        string $depth,
        callable $fetch,
        callable $now,
        callable $sleep,
        string $chain = 'tron',
        array $options = [],
        ?callable $onProgress = null,
        ?callable $checkAbort = null,
    ): array {
        if (!self::isTronAddress($address)) {
            throw new \RuntimeException('Not a TRON address.');
        }
        $opt = array_replace(self::defaultOptions(), $options);
        $base = self::TRONGRID_BASE[$chain];
        $usdt = self::USDT[$chain];
        $started = $now();
        $deadline = $started + $opt['budgetMs'][$depth];
        $to = $started;
        $from = $to - $opt['windowDays'][$depth] * self::DAY;
        $starts = [];
        $requests = 0;
        // Starts at startRps and halves on each 429/403, down to minRps. A 429
        // costs 2.5 s or more, so starting slow is faster.
        $rate = min($opt['startRps'], $opt['maxRps']);
        $partial = false;
        $truncated = false;
        $abort = $checkAbort ?? static function (): void {
        };

        // Waits until a request may start without breaking maxRps, within the budget.
        $pace = static function () use (&$starts, &$rate, $opt, $now, $sleep, $deadline, $abort): void {
            for (;;) {
                $abort();
                $t = $now();
                if ($t >= $deadline) {
                    throw new WalletCheckOutOfTime();
                }
                // Two rules: never maxRps starts in any (1 s + margin) window,
                // and an even gap between starts (bursting tripped the keyless
                // limiter live).
                $recent = array_values(array_filter($starts, static fn (int $s): bool => $s > $t - 1000 - $opt['rpsMarginMs']));
                $last = $starts === [] ? null : $starts[count($starts) - 1];
                $gap = 1000 / $rate + $opt['rpsMarginMs'];
                $waitWindow = count($recent) < $opt['maxRps'] ? 0 : $recent[count($recent) - $opt['maxRps']] + 1000 + $opt['rpsMarginMs'] - $t;
                $waitGap = $last === null ? 0 : $last + $gap - $t;
                $wait = max($waitWindow, $waitGap);
                if ($wait <= 0) {
                    $starts[] = $t;

                    return;
                }
                if ($t + $wait >= $deadline) {
                    throw new WalletCheckOutOfTime();
                }
                $sleep(max(1, (int) ceil($wait)));
            }
        };

        // One GET with pacing and back-off. Null on a non-retryable failure.
        $get = static function (string $url, string $phase, int $page) use (&$requests, &$rate, $pace, $fetch, $opt, $now, $sleep, $deadline, $abort, $onProgress): ?array {
            for ($attempt = 0;; $attempt++) {
                $pace();
                $status = 0;
                $body = null;
                $res = $fetch($url);
                if ($res !== null) {
                    $status = $res['status'];
                    if ($res['ok']) {
                        $body = $res['json'];
                    }
                }
                $requests++;
                if ($onProgress !== null) {
                    $onProgress(['phase' => $phase, 'requests' => $requests, 'page' => $page]);
                }
                $abort();
                if ($status >= 200 && $status < 300) {
                    return self::isObj($body) ? $body : null;
                }
                if ($status === 429 || $status === 403) {
                    $rate = max($opt['minRps'], $rate / 2);
                }
                $retryable = $status === 0 || $status === 429 || $status === 403 || $status >= 500;
                if (!$retryable || $attempt >= $opt['maxRetries']) {
                    return null;
                }
                $wait = $opt['backoffMs'] * (2 ** $attempt);
                if ($now() + $wait >= $deadline) {
                    throw new WalletCheckOutOfTime();
                }
                $sleep((int) $wait);
            }
        };

        $sameHost = static function (mixed $next) use ($base): bool {
            if (!is_string($next)) {
                return false;
            }
            $a = parse_url($next);
            $b = parse_url($base);

            return is_array($a) && is_array($b)
                && ($a['scheme'] ?? '') === ($b['scheme'] ?? '')
                && ($a['host'] ?? '') === ($b['host'] ?? '')
                && ($a['port'] ?? null) === ($b['port'] ?? null);
        };

        // 1. The account. Without it nothing can be said, so failure is an error.
        try {
            $accountBody = $get("{$base}/v1/accounts/{$address}", 'account', 1);
        } catch (WalletCheckOutOfTime) {
            throw new \RuntimeException("Couldn't read the account in time.");
        }
        if ($accountBody === null || !WalletCheck::isArr($accountBody['data'] ?? null)) {
            throw new \RuntimeException("Couldn't read the account from TronGrid.");
        }
        $account = self::normaliseAccount($accountBody['data'][0] ?? null, $address, $usdt);

        $transfers = [];
        $outgoing = [];
        $counterparties = [];

        try {
            // 2. USDT transfers in the window, newest first.
            $url = "{$base}/v1/accounts/{$address}/transactions/trc20?limit={$opt['pageSize']}&contract_address={$usdt}&min_timestamp={$from}";
            $seen = [];
            for ($page = 1; $url !== null; $page++) {
                if ($page > $opt['pages'][$depth]['transfers']) {
                    $truncated = true;
                    break;
                }
                $body = $get($url, 'transfers', $page);
                if ($body === null || !WalletCheck::isArr($body['data'] ?? null)) {
                    $partial = true;
                    break;
                }
                foreach ($body['data'] as $row) {
                    $t = self::normaliseTransfer($row, $address, $from, $to);
                    if ($t === null) {
                        continue;
                    }
                    $key = "{$t['txid']}|{$t['token']}|{$t['from']}|{$t['to']}|{$t['amount']}";
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $transfers[] = $t;
                }
                $next = self::isObj($body['meta'] ?? null) && self::isObj($body['meta']['links'] ?? null) ? ($body['meta']['links']['next'] ?? null) : null;
                if (!(self::isObj($body['meta'] ?? null) && self::isObj($body['meta']['links'] ?? null) && array_key_exists('next', $body['meta']['links']))) {
                    $url = null;
                } elseif ($sameHost($next)) {
                    $url = $next;
                } else {
                    $partial = true;
                    $url = null;
                }
            }

            // 3. Lifetime fact: the newest USDT transfer before the window.
            $before = $get(
                "{$base}/v1/accounts/{$address}/transactions/trc20?limit=1&contract_address={$usdt}&max_timestamp=" . ($from - 1),
                'before-window',
                1,
            );
            if ($before !== null && WalletCheck::isArr($before['data'] ?? null)) {
                $ts = self::isObj($before['data'][0] ?? null) ? ($before['data'][0]['block_timestamp'] ?? null) : null;
                $account['last_before_window'] = self::isSafeInt($ts) && $ts < $from ? (int) $ts : null;
            } else {
                $partial = true;
            }

            // 4. Native transactions sent by the address.
            $url = "{$base}/v1/accounts/{$address}/transactions?only_from=true&limit={$opt['pageSize']}&min_timestamp={$from}";
            $seenTx = [];
            for ($page = 1; $url !== null; $page++) {
                if ($page > $opt['pages'][$depth]['txs']) {
                    $truncated = true;
                    break;
                }
                $body = $get($url, 'txs', $page);
                if ($body === null || !WalletCheck::isArr($body['data'] ?? null)) {
                    $partial = true;
                    break;
                }
                foreach ($body['data'] as $row) {
                    $t = self::normaliseTx($row, $address, $from, $to);
                    if ($t === null || isset($seenTx[$t['txid']])) {
                        continue;
                    }
                    $seenTx[$t['txid']] = true;
                    $outgoing[] = $t;
                }
                $linked = self::isObj($body['meta'] ?? null) && self::isObj($body['meta']['links'] ?? null) && array_key_exists('next', $body['meta']['links']);
                $next = $linked ? $body['meta']['links']['next'] : null;
                if (!$linked) {
                    $url = null;
                } elseif ($sameHost($next)) {
                    $url = $next;
                } else {
                    $partial = true;
                    $url = null;
                }
            }

            // 5. One level of counterparty accounts.
            usort($transfers, static fn (array $a, array $b): int => $b['ts'] <=> $a['ts']);
            foreach (self::pickCounterparties($transfers, $address, $to, $depth, $opt) as $cp) {
                $body = $get("{$base}/v1/accounts/{$cp}", 'counterparties', 1);
                if ($body === null || !WalletCheck::isArr($body['data'] ?? null)) {
                    $partial = true;
                    continue;
                }
                $a = $body['data'][0] ?? null;
                $ct = self::isObj($a) ? ($a['create_time'] ?? null) : null;
                $counterparties[$cp] = [
                    'activated' => self::isObj($a),
                    'create_time' => self::isSafeInt($ct) && $ct > 0 && $ct <= $to ? (int) $ct : null,
                ];
            }
        } catch (WalletCheckOutOfTime) {
            $partial = true;
        }

        usort($transfers, static fn (array $a, array $b): int => $b['ts'] <=> $a['ts']);
        usort($outgoing, static fn (array $a, array $b): int => $b['ts'] <=> $a['ts']);

        return [
            'v' => 1,
            'chain' => $chain,
            'address' => $address,
            'depth' => $depth,
            'fetched_at' => $now(),
            'window' => ['from' => $from, 'to' => $to],
            'account' => $account,
            'transfers' => $transfers,
            'outgoing_txs' => $outgoing,
            // An object even when empty: the backend validates the upload's shape.
            'counterparties' => $counterparties === [] ? CanonicalJson::object() : $counterparties,
            'truncated' => $truncated,
            'partial' => $partial,
        ];
    }

    /**
     * The engine's top-N counterparties by transfer count, ties by address.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function topCounterparties(array $rows, string $address, int $n): array
    {
        $counts = [];
        foreach ($rows as $t) {
            $cp = $t['from'] === $address ? $t['to'] : $t['from'];
            if ($cp === $address) {
                continue;
            }
            $counts[$cp] = ($counts[$cp] ?? 0) + 1;
        }
        $entries = [];
        foreach ($counts as $cp => $count) {
            $entries[] = [(string) $cp, $count];
        }
        usort($entries, static fn (array $a, array $b): int => $b[1] <=> $a[1] ?: strcmp($a[0], $b[0]));

        return array_map(static fn (array $e): string => $e[0], array_slice($entries, 0, $n));
    }

    /**
     * The top counterparties by transfer count: the 30-day slice's top N on
     * both depths (so the score's fresh-counterparty input matches), then
     * Deep's top N over the whole window. Ties break by address, so the order
     * is stable.
     *
     * @param list<array<string, mixed>> $transfers
     * @param array<string, mixed> $opt
     * @return list<string>
     */
    private static function pickCounterparties(array $transfers, string $address, int $to, string $depth, array $opt): array
    {
        $sliceFrom = $to - self::SCORE_WINDOW_MS;
        $out = self::topCounterparties(
            array_values(array_filter($transfers, static fn (array $t): bool => $t['ts'] >= $sliceFrom)),
            $address,
            $opt['sliceCounterparties'],
        );
        if ($depth === 'deep') {
            foreach (self::topCounterparties($transfers, $address, $opt['counterparties']['deep']) as $cp) {
                if (!in_array($cp, $out, true)) {
                    $out[] = $cp;
                }
            }
        }

        return array_slice($out, 0, max($opt['sliceCounterparties'], $opt['counterparties'][$depth]));
    }

    /** @return array<string, mixed>|null */
    private static function normalisePermission(mixed $v, int $id): ?array
    {
        if (!self::isObj($v) || !WalletCheck::isArr($v['keys'] ?? null)) {
            return null;
        }
        $keys = [];
        foreach ($v['keys'] as $k) {
            if (!self::isObj($k)) {
                continue;
            }
            $address = self::toTron($k['address'] ?? null);
            $weight = $k['weight'] ?? null;
            if ($address !== null && self::isSafeInt($weight) && $weight >= 1) {
                $keys[] = ['address' => $address, 'weight' => (int) $weight];
            }
        }
        $threshold = self::isSafeInt($v['threshold'] ?? null) && $v['threshold'] >= 1 ? (int) $v['threshold'] : 1;
        $pid = self::isSafeInt($v['id'] ?? null) ? (int) $v['id'] : $id;

        return $keys !== [] ? ['id' => $pid, 'threshold' => $threshold, 'keys' => array_slice($keys, 0, 5)] : null;
    }

    /** @return array<string, mixed> */
    private static function normaliseAccount(mixed $a, string $address, string $usdt): array
    {
        if (!self::isObj($a) || $a === []) {
            return ['activated' => false, 'create_time' => null, 'balance_sun' => '0', 'usdt_balance' => '0', 'owner' => null, 'active' => [], 'last_before_window' => null];
        }
        $self = ['id' => 0, 'threshold' => 1, 'keys' => [['address' => $address, 'weight' => 1]]];
        $owner = self::normalisePermission($a['owner_permission'] ?? null, 0) ?? $self;
        $active = [];
        if (WalletCheck::isArr($a['active_permission'] ?? null)) {
            foreach ($a['active_permission'] as $i => $p) {
                $normalised = self::normalisePermission($p, 2 + $i);
                if ($normalised !== null) {
                    $active[] = $normalised;
                }
            }
            $active = array_slice($active, 0, 8);
        }
        $usdtBalance = '0';
        if (WalletCheck::isArr($a['trc20'] ?? null)) {
            foreach ($a['trc20'] as $entry) {
                if (self::isObj($entry) && array_key_exists($usdt, $entry)) {
                    $usdtBalance = self::digits($entry[$usdt]) ?? '0';
                }
            }
        }
        $ct = $a['create_time'] ?? null;

        return [
            'activated' => true,
            'create_time' => self::isSafeInt($ct) && $ct > 0 ? (int) $ct : null,
            'balance_sun' => self::digits($a['balance'] ?? null) ?? '0',
            'usdt_balance' => $usdtBalance,
            'owner' => $owner,
            'active' => $active !== [] ? $active : [['id' => 2] + $self],
            'last_before_window' => null,
        ];
    }

    /** @return array{txid: string, ts: int, token: string, from: string, to: string, amount: string}|null */
    private static function normaliseTransfer(mixed $row, string $address, int $from, int $to): ?array
    {
        if (!self::isObj($row) || ($row['type'] ?? null) !== 'Transfer') {
            return null;
        }
        $txid = is_string($row['transaction_id'] ?? null) ? strtolower($row['transaction_id']) : '';
        $ts = $row['block_timestamp'] ?? null;
        $token = self::isObj($row['token_info'] ?? null) ? self::toTron($row['token_info']['address'] ?? null) : null;
        $f = self::toTron($row['from'] ?? null);
        $t = self::toTron($row['to'] ?? null);
        $amount = self::digits($row['value'] ?? null);
        if (preg_match('/^[0-9a-f]{64}\z/', $txid) !== 1 || !self::isSafeInt($ts) || $ts < $from || $ts > $to) {
            return null;
        }
        if ($token === null || $f === null || $t === null || $amount === null || ($f !== $address && $t !== $address)) {
            return null;
        }

        return ['txid' => $txid, 'ts' => (int) $ts, 'token' => $token, 'from' => $f, 'to' => $t, 'amount' => $amount];
    }

    /** @return array<string, mixed>|null */
    private static function normaliseTx(mixed $row, string $address, int $from, int $to): ?array
    {
        if (!self::isObj($row) || !self::isObj($row['raw_data'] ?? null) || !WalletCheck::isArr($row['raw_data']['contract'] ?? null)) {
            return null;
        }
        $c = $row['raw_data']['contract'][0] ?? null;
        if (!self::isObj($c) || !is_string($c['type'] ?? null) || preg_match('/^[A-Za-z]{1,64}\z/', $c['type']) !== 1) {
            return null;
        }
        $value = self::isObj($c['parameter'] ?? null) && self::isObj($c['parameter']['value'] ?? null) ? $c['parameter']['value'] : [];
        $txid = is_string($row['txID'] ?? null) ? strtolower($row['txID']) : '';
        $ts = $row['block_timestamp'] ?? null;
        if (preg_match('/^[0-9a-f]{64}\z/', $txid) !== 1 || !self::isSafeInt($ts) || $ts < $from || $ts > $to) {
            return null;
        }
        if (self::toTron($value['owner_address'] ?? null) !== $address) {
            return null;
        }
        $dest = $c['type'] === 'TransferContract'
            ? self::toTron($value['to_address'] ?? null)
            : ($c['type'] === 'TriggerSmartContract' ? self::toTron($value['contract_address'] ?? null) : null);
        $signatures = [];
        if (WalletCheck::isArr($row['signature'] ?? null)) {
            foreach ($row['signature'] as $s) {
                if (is_string($s) && preg_match('/^[0-9a-fA-F]{130}\z/', $s) === 1) {
                    $signatures[] = strtolower($s);
                }
            }
            $signatures = array_slice($signatures, 0, 5);
        }
        $ret = WalletCheck::isArr($row['ret'] ?? null) && self::isObj($row['ret'][0] ?? null) ? ($row['ret'][0]['contractRet'] ?? null) : null;

        return [
            'txid' => $txid,
            'ts' => (int) $ts,
            'type' => $c['type'],
            'from' => $address,
            'to' => $dest,
            'amount_sun' => $c['type'] === 'TransferContract' ? self::digits($value['amount'] ?? null) : null,
            'ok' => $ret === 'SUCCESS',
            'signatures' => $signatures,
        ];
    }
}
