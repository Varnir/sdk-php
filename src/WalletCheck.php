<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Wallet check ("Check this wallet"): strict parsing of every answer, the
 * ref, and how each refusal maps to an error.
 *
 * Spec: the check-wallet design (3, 9.4, 11).
 * The backend contract is the scanner's app/api/check/** and the wire
 * contract is documented in https://docs.varnir.site/sdk/wallet-check. Ported from
 * the TypeScript SDK's src/wallet-check.ts; the flow itself is the
 * WalletChecks trait.
 *
 * The score is never computed here. The backend computes it; the SDK checks
 * only that the answer agrees with itself and carries it. A malformed answer
 * is CHECK_UNAVAILABLE with serverCode `malformed_response`.
 *
 * Shapes are PHP arrays with the reference's field names (a WalletCheckQuote
 * is `depth, size, multisig, premium, service, priceKeys, breakdown, price,
 * cap, ref, notAfter, holdMs, freeEligible, freeReason, freeNextAt,
 * disclaimer`, and so on - see wallet-check.md).
 */
final class WalletCheck
{
    public const CHAINS = ['tron', 'tron-nile'];
    public const DEPTHS = ['basic', 'deep'];
    public const SIZES = ['small', 'medium', 'large'];

    /** The ref format the backend issues (the scanner's check-api/ref.ts). */
    public const REF = '/^c1\.([bd])([sml])([01])([01])\.([0-9a-z]{1,11})\.([A-Za-z0-9_-]{22})\.([A-Za-z0-9_-]{22})\z/';
    public const CURSOR = '/^[0-9]{1,16}\.[0-9a-f]{32}\z/';
    private const PRICE_KEY = '/^check\.[a-z0-9.]{1,40}\z/';
    private const MAX_SAFE = 9007199254740991;

    /**
     * Shown under every score and in every answer, verbatim (spec 12.2). The
     * backend sends it on each result; this copy is for display before a
     * result exists.
     */
    public const DISCLAIMER =
        'The Safety Score is an internal indicator, not a regulated risk rating or financial advice. '
        . 'It is worked out automatically from public blockchain data that your device read, and it can be '
        . 'incomplete or wrong. Check for yourself before you send money.';

    // ---- small predicates ---------------------------------------------------

    public static function isObj(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    public static function isArr(mixed $v): bool
    {
        return is_array($v) && array_is_list($v);
    }

    private static function isCount(mixed $v): bool
    {
        if (is_int($v)) {
            return $v >= 0 && $v <= self::MAX_SAFE;
        }

        return is_float($v) && is_finite($v) && floor($v) === $v && $v >= 0 && $v <= self::MAX_SAFE;
    }

    private static function isMs(mixed $v): bool
    {
        return self::isCount($v) && $v > 0;
    }

    private static function isStr(mixed $v, int $max = 2000): bool
    {
        return is_string($v) && mb_strlen($v) <= $max;
    }

    private static function isScore(mixed $v): bool
    {
        return (is_int($v) || (is_float($v) && floor($v) === $v)) && $v >= 0 && $v <= 100;
    }

    private static function isBand(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[a-z][a-z-]{0,31}\z/', $v) === 1;
    }

    private static function nullOr(mixed $v, callable $test): bool
    {
        return $v === null || $test($v);
    }

    /** Numbers compare by value, as JavaScript's !== does; everything else strictly. */
    private static function same(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }

        return $a === $b;
    }

    // ---- errors -------------------------------------------------------------

    public static function malformed(string $what, ?string $ref = null): WalletCheckException
    {
        return new WalletCheckException(
            ErrorCode::CheckUnavailable,
            "The server answered {$what} in an unexpected shape.",
            ['serverCode' => 'malformed_response', 'ref' => $ref, 'retry' => WalletCheckException::RETRY_SAME_REF]
        );
    }

    /**
     * The typed error for a backend refusal.
     *
     * @return VarnirException a WalletCheckException, or a plain VarnirException
     *         (VALIDATION, NOT_OWNER, NOT_FOUND) for a refusal that is the caller's
     */
    public static function failure(int $status, mixed $body, ?string $ref = null, ?int $retryAfterMs = null): VarnirException
    {
        $b = self::isObj($body) ? $body : [];
        $code = is_string($b['error'] ?? null) ? $b['error'] : 'unknown';
        $message = is_string($b['message'] ?? null) ? $b['message'] : (is_string($b['error'] ?? null) ? $b['error'] : "The check service answered HTTP {$status}.");
        $d = ['status' => $status, 'serverCode' => $code, 'ref' => $ref];
        $with = static fn (string $retry, array $more = []): array => $d + ['retry' => $retry] + $more;

        if ($status === 429) {
            return new WalletCheckException(
                ErrorCode::RateLimited,
                $message,
                $with($ref !== null ? WalletCheckException::RETRY_SAME_REF : WalletCheckException::RETRY_LATER, ['retryAfterMs' => $retryAfterMs])
            );
        }
        switch ($code) {
            case 'paused':
                return new WalletCheckException(ErrorCode::CheckNotEnabled, $message, $with(WalletCheckException::RETRY_LATER));
            case 'not_enabled':
            case 'not_allowed':
            case 'plan_not_allowed':
                return new WalletCheckException(ErrorCode::CheckNotEnabled, $message, $with(WalletCheckException::RETRY_NEVER));
            case 'busy':
                return new WalletCheckException(ErrorCode::CheckUnavailable, $message, $with(WalletCheckException::RETRY_LATER));
            case 'quote_expired':
            case 'hold_expired':
            case 'hold_settled':
            case 'ref_used':
            case 'bad_ref':
                return new WalletCheckException(ErrorCode::QuoteExpired, $message, $with(WalletCheckException::RETRY_NEW_QUOTE));
            case 'hold_missing':
                return new WalletCheckException(ErrorCode::HoldRejected, $message, $with(WalletCheckException::RETRY_SAME_REF));
            case 'hold_mismatch':
            case 'payment_failed':
                return new WalletCheckException(ErrorCode::HoldRejected, $message, $with(WalletCheckException::RETRY_NEW_QUOTE));
            case 'invalid_upload':
            case 'data_mismatch':
            case 'too_large':
                $list = self::isArr($b['reasons'] ?? null) ? $b['reasons'] : (self::isArr($b['errors'] ?? null) ? $b['errors'] : []);
                $reasons = array_slice(array_values(array_filter($list, 'is_string')), 0, 10);

                return new WalletCheckException(ErrorCode::UploadRejected, $message, $with(WalletCheckException::RETRY_NEW_QUOTE, ['reasons' => $reasons]));
            case 'in_progress':
                return new WalletCheckException(ErrorCode::CheckUnavailable, $message, $with(WalletCheckException::RETRY_SAME_REF));
        }
        if ($status === 400 || $code === 'bad_price') {
            return new VarnirException(ErrorCode::Validation, $message);
        }
        if ($status === 401) {
            return new VarnirException(ErrorCode::NotOwner, $message);
        }
        if ($status === 404) {
            return new VarnirException(ErrorCode::NotFound, $message);
        }
        if ($status === 409 && $code === 'not_shareable') {
            return new VarnirException(ErrorCode::Validation, $message);
        }

        return new WalletCheckException(ErrorCode::CheckUnavailable, $message, $with(WalletCheckException::RETRY_SAME_REF));
    }

    /** The typed error for a Varnir.Plans holdService refusal (or a ledger outage). */
    public static function holdFailure(\Throwable $e, string $ref): \Throwable
    {
        if (!$e instanceof VarnirException) {
            return $e;
        }
        if ($e->errorCode === ErrorCode::NodeUnreachable) {
            // The hold may or may not have landed; the same ref is a no-op if it did.
            return new WalletCheckException(
                ErrorCode::CheckUnavailable,
                $e->getMessage(),
                ['serverCode' => 'ledger', 'ref' => $ref, 'retry' => WalletCheckException::RETRY_SAME_REF]
            );
        }
        $m = strtolower($e->getMessage());
        $d = ['serverCode' => 'ledger', 'ref' => $ref];
        if (str_contains($m, 'not enough credits')) {
            return new WalletCheckException(ErrorCode::InsufficientCredits, $e->getMessage(), $d);
        }
        if (str_contains($m, 'is switched off') || str_contains($m, 'is not open to the')) {
            return new WalletCheckException(ErrorCode::CheckNotEnabled, $e->getMessage(), $d);
        }
        if (str_contains($m, 'hold request expired') || str_contains($m, 'too far ahead') || str_contains($m, 'do not match the current price')) {
            return new WalletCheckException(ErrorCode::QuoteExpired, $e->getMessage(), $d + ['retry' => WalletCheckException::RETRY_NEW_QUOTE]);
        }
        if (str_contains($m, 'holds may be open at once')) {
            return new WalletCheckException(ErrorCode::RateLimited, $e->getMessage(), $d + ['retry' => WalletCheckException::RETRY_LATER]);
        }

        return new WalletCheckException(ErrorCode::HoldRejected, $e->getMessage(), $d + ['retry' => WalletCheckException::RETRY_NEW_QUOTE]);
    }

    // ---- the ref ------------------------------------------------------------

    /**
     * What a backend-issued ref prices, read from its public part
     * (`c1.<code>.<notAfter base36>.<nonce>.<mac>`), or null.
     *
     * @return array{depth: string, size: string, multisig: bool, premium: bool, notAfter: int}|null
     */
    public static function parseRef(string $ref): ?array
    {
        if (preg_match(self::REF, $ref, $m) !== 1) {
            return null;
        }
        $notAfter = 0;
        foreach (str_split($m[5]) as $digit) {
            $notAfter = $notAfter * 36 + (int) base_convert($digit, 36, 10);
        }
        if ($notAfter > self::MAX_SAFE) {
            return null;
        }

        return [
            'depth' => $m[1] === 'b' ? 'basic' : 'deep',
            'size' => ['s' => 'small', 'm' => 'medium', 'l' => 'large'][$m[2]],
            'multisig' => $m[3] === '1',
            'premium' => $m[4] === '1',
            'notAfter' => $notAfter,
        ];
    }

    /**
     * A Deep dive's price size for the transfers the read found (decision D1:
     * up to 1k small, up to 5k medium, else large).
     *
     * @param array<string, mixed> $upload
     */
    public static function sizeOf(array $upload): string
    {
        $n = count($upload['transfers'] ?? []);

        return $n <= 1000 ? 'small' : ($n <= 5000 ? 'medium' : 'large');
    }

    /** Whether `plans` and `plansConfig` are both set (64 hex): checks can sign their hold on this network. */
    public static function plansConfigured(string $plans, string $plansConfig): bool
    {
        return preg_match('/^[0-9a-f]{64}\z/i', $plans) === 1 && preg_match('/^[0-9a-f]{64}\z/i', $plansConfig) === 1;
    }

    // ---- strict parsing -----------------------------------------------------

    /**
     * @param array{depth: string, size: string, multisig: bool, premium: bool} $asked
     * @return array<string, mixed> a WalletCheckQuote
     */
    public static function parseQuote(mixed $b, array $asked): array
    {
        if (!self::isObj($b)) {
            throw self::malformed('the quote');
        }
        $keys = $b['priceKeys'] ?? null;
        $breakdown = $b['breakdown'] ?? null;
        $ok = ($b['depth'] ?? null) === $asked['depth']
            && ($b['size'] ?? null) === $asked['size']
            && ($b['multisig'] ?? null) === $asked['multisig']
            && ($b['premium'] ?? null) === $asked['premium']
            && ($b['service'] ?? null) === 'check'
            && self::isArr($keys) && count($keys) >= 1 && count($keys) <= 8
            && count(array_filter($keys, static fn (mixed $k): bool => is_string($k) && preg_match(self::PRICE_KEY, $k) === 1)) === count($keys)
            && self::isArr($breakdown) && count($breakdown) === count($keys);
        if (!$ok) {
            throw self::malformed('the quote');
        }
        $sum = 0;
        foreach ($breakdown as $i => $x) {
            if (!self::isObj($x) || ($x['key'] ?? null) !== $keys[$i] || !self::isCount($x['credits'] ?? null)) {
                throw self::malformed('the quote');
            }
            $sum += $x['credits'];
        }
        $price = $b['price'] ?? null;
        $cap = $b['cap'] ?? null;
        $ok = self::isCount($price) && $price >= 1 && $sum == $price
            && self::isCount($cap) && $price <= $cap
            && is_string($b['ref'] ?? null) && preg_match(self::REF, $b['ref']) === 1
            && self::isMs($b['notAfter'] ?? null) && self::isMs($b['holdMs'] ?? null)
            && self::nullOr($b['freeEligible'] ?? null, 'is_bool')
            && self::nullOr($b['freeReason'] ?? null, static fn (mixed $v): bool => self::isStr($v, 32))
            && self::nullOr($b['freeNextAt'] ?? null, static fn (mixed $v): bool => self::isMs($v))
            && self::isStr($b['disclaimer'] ?? null) && $b['disclaimer'] !== '';
        if (!$ok) {
            throw self::malformed('the quote');
        }
        $ref = self::parseRef($b['ref']);
        // The ref must price what the quote says it prices.
        if ($ref === null || $ref['depth'] !== $asked['depth'] || $ref['size'] !== $asked['size']
            || $ref['multisig'] !== $asked['multisig'] || $ref['premium'] !== $asked['premium']) {
            throw self::malformed('the quote');
        }
        if ($asked['depth'] === 'basic' && $keys !== ['check.basic']) {
            throw self::malformed('the quote');
        }
        if ($asked['depth'] === 'deep' && $keys[0] !== 'check.deep.' . $asked['size'][0]) {
            throw self::malformed('the quote');
        }

        return [
            'depth' => $asked['depth'],
            'size' => $asked['size'],
            'multisig' => $asked['multisig'],
            'premium' => $asked['premium'],
            'service' => 'check',
            'priceKeys' => array_values($keys),
            'breakdown' => array_map(static fn (array $x): array => ['key' => $x['key'], 'credits' => $x['credits']], $breakdown),
            'price' => $price,
            'cap' => $cap,
            'ref' => $b['ref'],
            'notAfter' => $b['notAfter'],
            'holdMs' => $b['holdMs'],
            'freeEligible' => $b['freeEligible'],
            'freeReason' => $b['freeReason'],
            'freeNextAt' => $b['freeNextAt'],
            'disclaimer' => $b['disclaimer'],
        ];
    }

    private static function isReport(mixed $r): bool
    {
        if (!self::isObj($r)) {
            return false;
        }
        $s = $r['score'] ?? null;
        $w = $r['writer'] ?? null;
        $v = $r['verification'] ?? null;

        return ($r['v'] ?? null) === 1
            && in_array($r['chain'] ?? null, self::CHAINS, true)
            && WalletCheckFetch::isTronAddress($r['address'] ?? null)
            && in_array($r['depth'] ?? null, self::DEPTHS, true)
            && self::isMs($r['generatedAt'] ?? null)
            && self::isCount($r['engineVersion'] ?? null)
            && self::isObj($s)
            && self::nullOr($s['value'] ?? null, static fn (mixed $x): bool => self::isScore($x))
            && (($s['band'] ?? null) === null || (self::isObj($s['band']) && self::isBand($s['band']['id'] ?? null)))
            && self::isArr($s['signals'] ?? null)
            && self::isArr($s['top3'] ?? null)
            && self::isObj($w)
            && self::isObj($w['walletType'] ?? null)
            && self::isStr($w['headline'] ?? null, 400)
            && self::isArr($w['facts'] ?? null)
            && self::isArr($w['patterns'] ?? null)
            && self::isArr($w['changes'] ?? null)
            && self::isArr($w['caveats'] ?? null)
            && self::isObj($v)
            && self::isCount($v['spotChecks'] ?? null)
            && self::isCount($v['passed'] ?? null)
            && is_bool($v['verified'] ?? null)
            && self::isStr($r['disclaimer'] ?? null)
            && $r['disclaimer'] !== '';
    }

    /**
     * Parses a check answer (POST /api/check, GET /api/check/report/:id).
     * `$expect['address']` pins which address the report must be about.
     *
     * @param array{address?: string, ref?: string, owner?: bool} $expect
     * @return array<string, mixed> a WalletCheckResult
     */
    public static function parseResult(mixed $b, array $expect = []): array
    {
        $bad = static fn (): WalletCheckException => self::malformed('the check', $expect['ref'] ?? null);
        if (!self::isObj($b)) {
            throw $bad();
        }
        $owner = ($expect['owner'] ?? false) === true;
        $ok = is_string($b['id'] ?? null) && preg_match('/^[0-9a-f]{32}\z/', $b['id']) === 1
            && self::isReport($b['report'] ?? null)
            && self::nullOr($b['score'] ?? null, static fn (mixed $x): bool => self::isScore($x))
            && self::nullOr($b['band'] ?? null, static fn (mixed $x): bool => self::isBand($x))
            && is_bool($b['cached'] ?? null)
            && is_bool($b['older'] ?? null)
            && self::nullOr($b['checkedAt'] ?? null, static fn (mixed $x): bool => self::isMs($x))
            && in_array($b['depth'] ?? null, self::DEPTHS, true)
            && in_array($b['requestedDepth'] ?? null, self::DEPTHS, true)
            && self::isCount($b['price'] ?? null)
            && is_bool($b['charged'] ?? null)
            && is_bool($b['free'] ?? null)
            && is_bool($b['chargePending'] ?? null)
            && is_bool($b['verified'] ?? null)
            && (!array_key_exists('verificationNote', $b) || self::isStr($b['verificationNote'], 400))
            && array_key_exists('share', $b) && $b['share'] === null
            && self::isStr($b['disclaimer'] ?? null) && $b['disclaimer'] !== ''
            && (!$owner || is_bool($b['shared'] ?? null));
        if (!$ok) {
            throw $bad();
        }
        $report = $b['report'];
        // The answer must agree with itself: the score and band the backend
        // put in the report are the ones it serves, and the report is about
        // this address.
        $reportBand = self::isObj($report['score']['band'] ?? null) ? ($report['score']['band']['id'] ?? null) : null;
        if (!self::same($report['score']['value'] ?? null, $b['score']) || $reportBand !== $b['band'] || $report['depth'] !== $b['depth']) {
            throw $bad();
        }
        if (isset($expect['address']) && $expect['address'] !== '' && $report['address'] !== $expect['address']) {
            throw $bad();
        }
        if (($b['free'] && $b['price'] != 0) || ($b['charged'] && $b['free'])) {
            throw $bad();
        }

        $result = [
            'id' => $b['id'],
            'report' => $report,
            'score' => $b['score'],
            'band' => $b['band'],
            'cached' => $b['cached'],
            'older' => $b['older'],
            'checkedAt' => $b['checkedAt'],
            'depth' => $b['depth'],
            'requestedDepth' => $b['requestedDepth'],
            'price' => $b['price'],
            'charged' => $b['charged'],
            'free' => $b['free'],
            'chargePending' => $b['chargePending'],
            'verified' => $b['verified'],
        ];
        if (is_string($b['verificationNote'] ?? null)) {
            $result['verificationNote'] = $b['verificationNote'];
        }
        $result['share'] = null;
        $result['disclaimer'] = $b['disclaimer'];
        if (isset($expect['ref']) && $expect['ref'] !== '') {
            $result['ref'] = $expect['ref'];
        }
        if ($owner) {
            $result['shared'] = $b['shared'];
        }

        return $result;
    }

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null} a WalletCheckPage */
    public static function parsePage(mixed $body, int $limit): array
    {
        if (!self::isObj($body) || !self::isArr($body['items'] ?? null) || count($body['items']) > $limit) {
            throw self::malformed('the list');
        }
        $next = $body['nextCursor'] ?? null;
        if (!($next === null || (is_string($next) && preg_match(self::CURSOR, $next) === 1))) {
            throw self::malformed('the list');
        }
        $items = [];
        foreach ($body['items'] as $it) {
            $ok = self::isObj($it)
                && is_string($it['id'] ?? null) && preg_match('/^[0-9a-f]{32}\z/', $it['id']) === 1
                && in_array($it['chain'] ?? null, self::CHAINS, true)
                && WalletCheckFetch::isTronAddress($it['address'] ?? null)
                && in_array($it['depth'] ?? null, self::DEPTHS, true)
                && in_array($it['requestedDepth'] ?? null, self::DEPTHS, true)
                && self::nullOr($it['score'] ?? null, static fn (mixed $x): bool => self::isScore($x))
                && self::nullOr($it['band'] ?? null, static fn (mixed $x): bool => self::isBand($x))
                && self::isCount($it['credits'] ?? null)
                && is_bool($it['free'] ?? null)
                && is_bool($it['cached'] ?? null)
                && is_bool($it['shared'] ?? null)
                && in_array($it['status'] ?? null, ['charged', 'free', 'charge_pending'], true)
                && self::nullOr($it['checkedAt'] ?? null, static fn (mixed $x): bool => self::isMs($x))
                && self::isMs($it['createdAt'] ?? null);
            if (!$ok) {
                throw self::malformed('the list');
            }
            $items[] = [
                'id' => $it['id'],
                'chain' => $it['chain'],
                'address' => $it['address'],
                'depth' => $it['depth'],
                'requestedDepth' => $it['requestedDepth'],
                'score' => $it['score'],
                'band' => $it['band'],
                'credits' => $it['credits'],
                'free' => $it['free'],
                'cached' => $it['cached'],
                'shared' => $it['shared'],
                'status' => $it['status'],
                'checkedAt' => $it['checkedAt'],
                'createdAt' => $it['createdAt'],
            ];
        }

        return ['items' => $items, 'nextCursor' => $next];
    }

    /** @return array{id: string, token: string, url: string, sharedAt: int} a WalletCheckShare */
    public static function parseShare(mixed $body, string $id): array
    {
        $ok = self::isObj($body)
            && ($body['id'] ?? null) === $id
            && is_string($body['token'] ?? null) && preg_match('/^[A-Za-z0-9_-]{43}\z/', $body['token']) === 1
            && self::isStr($body['url'] ?? null, 512) && preg_match('#^https?://#', $body['url']) === 1
            && self::isMs($body['sharedAt'] ?? null);
        if (!$ok) {
            throw self::malformed('the share link');
        }

        return ['id' => $id, 'token' => $body['token'], 'url' => $body['url'], 'sharedAt' => $body['sharedAt']];
    }
}
