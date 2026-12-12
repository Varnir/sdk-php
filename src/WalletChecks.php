<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;

/**
 * Wallet check ("Check this wallet"): checkWallet and its companions.
 *
 * Composed into Client. Docs: https://docs.varnir.site/sdk/wallet-check. The flow is
 * the reference's `runWalletCheck`:
 *
 *   validate -> quote (owner-signed GET /api/check/quote) -> maxPrice guard ->
 *   read the chain here, from this host's IP (WalletCheckFetch; the signed
 *   /api/check/chain proxy when TronGrid rate-limits) -> Deep: quote again at
 *   the size the read found -> maxPrice guard -> sign and submit the
 *   Varnir.Plans holdService hold with the identity's own key (skipped while
 *   the check is free) -> POST /api/check -> the result.
 *
 * Every request is signed with the OWNER's onboarding key, never an attached
 * API key (checks are owner-only, spec 11); the signed route tag is
 * "<METHOD> <path with query>".
 *
 * The ref is the idempotency key. The quote issues it; the hold and the run
 * both carry it. The ledger treats the same hold for the same ref as a no-op,
 * and the backend answers a repeat of a ref with the stored result, never a
 * second charge. So a call that failed after the quote is retried by passing
 * its `ref` back: `checkWallet($address, ref: $e->ref)`.
 */
trait WalletChecks
{
    /** How long checkWallet waits between "hold placed" and "the backend sees it" retries (tests shorten it, by reflection). */
    private static int $walletCheckRetryDelayMs = 1500;

    /** Refuses before anything is sent when this client has no Plans ids to sign a hold against. */
    private function requirePlans(): void
    {
        if (!WalletCheck::plansConfigured($this->plansContract, $this->plansConfig)) {
            throw new WalletCheckException(
                ErrorCode::CheckNotEnabled,
                'Wallet checks are not set up for this network: plansContract and plansConfig (Varnir.Plans and its config stream) '
                . 'are needed. Pass them to Client::create().',
            );
        }
    }

    /**
     * One call to the check API, signed with the identity's own key. A
     * network failure becomes CHECK_UNAVAILABLE carrying `ref`.
     *
     * @return array{status: int, body: mixed, retryAfterMs: int|null}
     */
    private function checkApi(string $method, string $path, ?string $body = null, ?string $ref = null): array
    {
        $api = $this->requireApi('a wallet check');
        $result = $api->signedChecked(
            $method,
            $path,
            "{$method} {$path}",
            $body,
            Signing::publicKeyFor($this->privateKey),
            $this->privateKey,
        );
        if ($result === null) {
            throw new WalletCheckException(
                ErrorCode::CheckUnavailable,
                "Couldn't reach the check service: {$method} {$path} did not answer",
                ['serverCode' => 'network', 'ref' => $ref, 'retry' => WalletCheckException::RETRY_SAME_REF]
            );
        }

        return $result;
    }

    /**
     * The price of a check and its ref, without reading the chain or holding
     * anything. Owner-signed, so it says whether the check would be free.
     *
     * @param 'basic'|'deep' $depth
     * @param 'small'|'medium'|'large' $size Deep only; default small
     * @param bool $multisig Deep only: the signer-recovery add-on (multi-key accounts)
     * @param bool $premium Deep only: the premium-model add-on
     * @return array<string, mixed> a WalletCheckQuote
     */
    public function quoteWalletCheck(string $depth = 'basic', string $size = 'small', bool $multisig = false, bool $premium = false): array
    {
        $asked = ['depth' => $depth, 'size' => $size, 'multisig' => $multisig, 'premium' => $premium];
        if (!in_array($depth, WalletCheck::DEPTHS, true)) {
            throw new VarnirException(ErrorCode::Validation, "depth must be 'basic' or 'deep'.");
        }
        if (!in_array($size, WalletCheck::SIZES, true)) {
            throw new VarnirException(ErrorCode::Validation, "size must be 'small', 'medium' or 'large'.");
        }
        if ($depth === 'basic' && ($multisig || $premium || $size !== 'small')) {
            throw new VarnirException(ErrorCode::Validation, 'Size, signer recovery and the premium model are Deep dive options.');
        }
        $query = "depth={$depth}";
        if ($depth === 'deep') {
            $query .= "&size={$size}&multisig=" . ($multisig ? '1' : '0') . '&premium=' . ($premium ? '1' : '0');
        }
        $query .= '&identity=' . rawurlencode($this->identity);
        $answer = $this->checkApi('GET', "/api/check/quote?{$query}");
        if ($answer['status'] !== 200) {
            throw WalletCheck::failure($answer['status'], $answer['body'], null, $answer['retryAfterMs']);
        }

        return WalletCheck::parseQuote($answer['body'], $asked);
    }

    /**
     * "My checks", newest first, without report bodies. Page with
     * `nextCursor`.
     *
     * @return array{items: list<array<string, mixed>>, nextCursor: string|null} a WalletCheckPage
     */
    public function listWalletChecks(int $limit = 20, ?string $cursor = null): array
    {
        if ($limit < 1 || $limit > 50) {
            throw new VarnirException(ErrorCode::Validation, 'listWalletChecks: limit must be 1 to 50.');
        }
        if ($cursor !== null && preg_match(WalletCheck::CURSOR, $cursor) !== 1) {
            throw new VarnirException(ErrorCode::Validation, 'listWalletChecks: cursor must be a nextCursor from an earlier page.');
        }
        $query = 'identity=' . rawurlencode($this->identity) . "&limit={$limit}";
        if ($cursor !== null) {
            $query .= '&cursor=' . rawurlencode($cursor);
        }
        $answer = $this->checkApi('GET', "/api/check/reports?{$query}");
        if ($answer['status'] !== 200) {
            throw WalletCheck::failure($answer['status'], $answer['body'], null, $answer['retryAfterMs']);
        }

        return WalletCheck::parsePage($answer['body'], $limit);
    }

    private static function requireCheckId(string $id, string $method): void
    {
        if (preg_match('/^[0-9a-f]{32}\z/', $id) !== 1) {
            throw new VarnirException(ErrorCode::Validation, "{$method}: id must be a check id (32 hex).");
        }
    }

    /**
     * One of this identity's checks with its report, or null when there is
     * none (another identity's check is null too).
     *
     * @return array<string, mixed>|null a WalletCheckResult
     */
    public function getWalletCheck(string $id): ?array
    {
        self::requireCheckId($id, 'getWalletCheck');
        $answer = $this->checkApi('GET', "/api/check/report/{$id}?identity=" . rawurlencode($this->identity));
        if ($answer['status'] === 404) {
            return null;
        }
        if ($answer['status'] !== 200) {
            throw WalletCheck::failure($answer['status'], $answer['body'], null, $answer['retryAfterMs']);
        }
        $result = WalletCheck::parseResult($answer['body'], ['owner' => true]);
        if ($result['id'] !== $id) {
            throw WalletCheck::malformed('the check');
        }

        return $result;
    }

    /**
     * Turns a check's share link on (a new link replaces the old). The token
     * is returned once. Only verified, complete reports can be shared.
     *
     * @return array{id: string, token: string, url: string, sharedAt: int} a WalletCheckShare
     */
    public function shareWalletCheck(string $id): array
    {
        self::requireCheckId($id, 'shareWalletCheck');
        $answer = $this->checkApi(
            'POST',
            "/api/check/report/{$id}/share",
            CanonicalJson::encode(CanonicalJson::object()->set('owner', $this->identity)),
        );
        if ($answer['status'] !== 200) {
            throw WalletCheck::failure($answer['status'], $answer['body'], null, $answer['retryAfterMs']);
        }

        return WalletCheck::parseShare($answer['body'], $id);
    }

    /** Turns a check's share link off. */
    public function revokeWalletCheckShare(string $id): void
    {
        self::requireCheckId($id, 'revokeWalletCheckShare');
        $answer = $this->checkApi('DELETE', "/api/check/report/{$id}/share?identity=" . rawurlencode($this->identity));
        if ($answer['status'] !== 200) {
            throw WalletCheck::failure($answer['status'], $answer['body'], null, $answer['retryAfterMs']);
        }
        if (!WalletCheck::isObj($answer['body']) || ($answer['body']['id'] ?? null) !== $id || ($answer['body']['shared'] ?? null) !== false) {
            throw WalletCheck::malformed('the share change');
        }
    }

    /**
     * Checks a TRON wallet before you pay it: reads its recent history from
     * this host (TronGrid, keyless, paced; the scanner's signed proxy when
     * TronGrid rate-limits), pays for the check with a Varnir.Plans credit
     * hold signed by this identity's own key, and returns the report the
     * backend writes, with its Safety Score.
     *
     * Steps: validate the address (base58check), quote, refuse if above
     * `maxPrice`, read the chain, (Deep) re-quote at the size found, refuse if
     * above `maxPrice`, sign and submit the hold (not for a free check),
     * `POST /api/check`, the result. Nothing is charged unless the report is
     * stored; a failed check releases its hold.
     *
     * IDEMPOTENT BY `ref`. Every error after the quote carries `->ref`;
     * `checkWallet($address, ref: $e->ref)` resumes that same check and never
     * charges twice.
     *
     * Errors: WalletCheckException with CHECK_NOT_ENABLED, INSUFFICIENT_CREDITS,
     * QUOTE_EXPIRED, HOLD_REJECTED, PRICE_TOO_HIGH, UPLOAD_REJECTED,
     * RATE_LIMITED, CHARGE_PENDING (carries `id` and `result`) or
     * CHECK_UNAVAILABLE, each with `retry` guidance; VALIDATION for bad
     * options, before anything is sent. A cancelled check throws
     * WalletCheckCancelled (with `ref` once quoted).
     *
     * The Safety Score is an internal indicator, not a regulated risk rating
     * or financial advice; show `$result['disclaimer']` with it.
     *
     * NOT PINNED past its quote: requests.json records only the first
     * request. The rest (the TronGrid read and its proxy fallback, the Deep
     * re-quote, the hold, POST /api/check and the 409 hold_missing retries)
     * is transcribed from the reference.
     *
     * @param 'tron'|'tron-nile' $chain
     * @param 'basic'|'deep'|null $depth default basic (30 days); deep reads 90 days and needs a paid plan
     * @param bool|null $premium Deep only: write the report with the premium model (an add-on price)
     * @param bool|null $refresh skip any stored result and write a new report
     * @param int|null $maxPrice the most credits this check may cost
     * @param string|null $ref the idempotency key of an earlier attempt
     * @param callable(array<string, mixed>): void|null $onProgress called with `['stage' => 'quote'|'read'|'hold'|'check', ...]`
     * @param callable(): bool|null $isCancelled polled where the reference checks its AbortSignal; true cancels
     * @param callable(string): (array{ok: bool, status: int, json: mixed}|null)|null $fetch replaces the TronGrid GET
     * @param array<string, mixed> $fetchOptions pacing and page caps for the chain read (WalletCheckFetch::defaultOptions)
     * @return array<string, mixed> a WalletCheckResult
     */
    public function checkWallet(
        string $address,
        string $chain = 'tron',
        ?string $depth = null,
        ?bool $premium = null,
        ?bool $refresh = null,
        ?int $maxPrice = null,
        ?string $ref = null,
        ?callable $onProgress = null,
        ?callable $isCancelled = null,
        ?callable $fetch = null,
        array $fetchOptions = [],
    ): array {
        $cancelled = static fn (): bool => $isCancelled !== null && $isCancelled() === true;
        if ($cancelled()) {
            throw new WalletCheckCancelled();
        }
        $this->requirePlans();

        $fail = static function (string $m): never {
            throw new VarnirException(ErrorCode::Validation, "checkWallet: {$m}");
        };
        if (!WalletCheckFetch::isTronAddress($address)) {
            $fail('address must be a TRON address (base58check, starts with T).');
        }
        if (!in_array($chain, WalletCheck::CHAINS, true)) {
            $fail("chain must be 'tron' or 'tron-nile'.");
        }
        if ($depth !== null && !in_array($depth, WalletCheck::DEPTHS, true)) {
            $fail("depth must be 'basic' or 'deep'.");
        }
        if ($maxPrice !== null && $maxPrice < 1) {
            $fail('maxPrice must be a whole number of credits, 1 or more.');
        }
        $fromRef = null;
        if ($ref !== null) {
            $fromRef = WalletCheck::parseRef($ref);
            if ($fromRef === null) {
                $fail('ref must be the ref of an earlier check (err.ref or result.ref).');
            }
            if ($depth !== null && $fromRef['depth'] !== $depth) {
                $fail("ref was quoted for a {$fromRef['depth']} check, not {$depth}.");
            }
            if ($premium !== null && $fromRef['premium'] !== $premium) {
                $fail('ref was quoted with a different premium option.');
            }
        }
        if ($premium === true && ($depth ?? 'basic') !== 'deep') {
            $fail('premium is a Deep dive option.');
        }

        $depth = $fromRef['depth'] ?? $depth ?? 'basic';
        $premium = $fromRef['premium'] ?? $premium ?? false;
        $progress = static function (array $p) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($p);
            }
        };
        $checkAbort = static function (?string $at = null) use ($cancelled): void {
            if ($cancelled()) {
                throw new WalletCheckCancelled($at);
            }
        };
        $guard = static function (int $price, ?string $at = null) use ($maxPrice): void {
            if ($maxPrice !== null && $price > $maxPrice) {
                throw new WalletCheckException(
                    ErrorCode::PriceTooHigh,
                    "This check costs {$price} credits, above your maxPrice of {$maxPrice}. Nothing was charged.",
                    ['retry' => WalletCheckException::RETRY_NEVER, 'ref' => $at, 'price' => $price, 'maxPrice' => $maxPrice]
                );
            }
        };
        $checkAbort();

        // 1. Quote. A retry prices its own ref's request; a new Deep dive
        //    guesses small and single-key first, so an obviously-too-
        //    expensive check is refused before the chain is read.
        $progress(['stage' => 'quote']);
        $first = $fromRef !== null
            ? ['depth' => $fromRef['depth'], 'size' => $fromRef['size'], 'multisig' => $fromRef['multisig'], 'premium' => $fromRef['premium']]
            : ['depth' => $depth, 'size' => 'small', 'multisig' => false, 'premium' => $premium];
        $quote = $this->quoteWalletCheck($first['depth'], $first['size'], $first['multisig'], $first['premium']);
        if ($fromRef === null && $quote['freeEligible'] !== true) {
            $guard($quote['price']);
        }
        $checkAbort();

        // 2. Read the chain from this host.
        $api = $this->requireApi('a wallet check');
        $direct = $fetch ?? static function (string $url) use ($api): ?array {
            $res = $api->getAbsolute($url);
            if ($res === null) {
                return null;
            }

            return ['ok' => $res['status'] >= 200 && $res['status'] < 300, 'status' => $res['status'], 'json' => json_decode($res['body'], true)];
        };
        try {
            $upload = WalletCheckFetch::read(
                $address,
                $depth,
                $this->withProxyFallback($direct, $chain),
                static fn (): int => WithdrawalHold::nowMs(),
                static function (int $ms): void {
                    usleep($ms * 1000);
                },
                $chain,
                $fetchOptions,
                static function (array $p) use ($progress): void {
                    $progress(['stage' => 'read'] + $p);
                },
                static function () use ($cancelled): void {
                    if ($cancelled()) {
                        throw new WalletCheckCancelled();
                    }
                },
            );
        } catch (WalletCheckCancelled) {
            throw new WalletCheckCancelled($ref);
        } catch (\Throwable $e) {
            throw new WalletCheckException(
                ErrorCode::CheckUnavailable,
                $e->getMessage() !== '' ? $e->getMessage() : "Couldn't read the chain.",
                ['serverCode' => 'chain_read', 'ref' => $ref, 'retry' => WalletCheckException::RETRY_SAME_REF]
            );
        }
        $checkAbort($ref);

        // 3. A new Deep dive is priced by what the read found.
        if ($fromRef === null && $depth === 'deep') {
            $size = WalletCheck::sizeOf($upload);
            $multisig = WalletCheckFetch::isMultiKeyAccount($upload['account']);
            if ($size !== $quote['size'] || $multisig !== $quote['multisig']) {
                $quote = $this->quoteWalletCheck($depth, $size, $multisig, $premium);
            }
        }
        $useRef = $ref ?? $quote['ref'];
        $notAfter = $fromRef['notAfter'] ?? $quote['notAfter'];

        $held = false;
        $hold = function () use (&$held, &$quote, $useRef, $notAfter, $guard, $checkAbort, $progress, $fromRef): void {
            $guard($quote['price'], $useRef);
            $checkAbort($useRef);
            $progress(['stage' => 'hold', 'ref' => $useRef, 'credits' => $quote['price']]);
            try {
                $this->submitCheckHold(['service' => 'check', 'priceKeys' => $quote['priceKeys'], 'credits' => $quote['price'], 'ref' => $useRef, 'notAfter' => $notAfter]);
            } catch (\Throwable $e) {
                $mapped = WalletCheck::holdFailure($e, $useRef);
                // A retry whose ref was already captured or released: the
                // run's stored answer (or its refusal) is the backend's to give.
                if (!($fromRef !== null && $e instanceof VarnirException && preg_match('/was already settled/i', $e->getMessage()) === 1)) {
                    throw $mapped;
                }
            }
            $held = true;
        };

        // 4. The hold (skipped while free; a retry posts first and holds only if it must).
        if ($fromRef === null && $quote['freeEligible'] !== true) {
            $hold();
        }

        // 5. Run. A missing hold is placed once; a just-placed hold may take a
        //    moment to be visible to the backend's ledger read.
        $body = CanonicalJson::object()
            ->set('owner', $this->identity)
            ->set('depth', $depth)
            ->set('ref', $useRef)
            ->set('upload', Transactions::deep($upload));
        if ($refresh !== null) {
            $body->set('refresh', $refresh);
        }
        $bodyText = CanonicalJson::encode($body);
        for ($attempt = 0;; $attempt++) {
            $checkAbort($useRef);
            $progress(['stage' => 'check', 'ref' => $useRef]);
            $answer = $this->checkApi('POST', '/api/check', $bodyText, $useRef);
            if ($answer['status'] === 200 || $answer['status'] === 202) {
                $result = WalletCheck::parseResult($answer['body'], ['address' => $address, 'ref' => $useRef]);
                if ($answer['status'] === 202 || $result['chargePending']) {
                    throw new WalletCheckException(
                        ErrorCode::ChargePending,
                        "The check {$result['id']} is done, but the charge is still being taken. Retry with the same ref.",
                        ['retry' => WalletCheckException::RETRY_SAME_REF, 'status' => $answer['status'], 'ref' => $useRef, 'id' => $result['id'], 'result' => $result]
                    );
                }

                return $result;
            }
            $missing = $answer['status'] === 409 && WalletCheck::isObj($answer['body']) && ($answer['body']['error'] ?? null) === 'hold_missing';
            if ($missing && !$held) {
                $hold();
                continue;
            }
            if ($missing && $attempt < 3) {
                usleep(self::$walletCheckRetryDelayMs * ($attempt + 1) * 1000);
                continue;
            }
            throw WalletCheck::failure($answer['status'], $answer['body'], $useRef, $answer['retryAfterMs']);
        }
    }

    /**
     * Signs and submits the Varnir.Plans `holdService` hold with the owner
     * key: exactly what Varnir.Plans runHoldService reads off `$i.owner`.
     *
     * @param array{service: string, priceKeys: list<string>, credits: int, ref: string, notAfter: int} $owner
     */
    private function submitCheckHold(array $owner): void
    {
        $tx = CanonicalJson::object()
            ->set('$contract', self::contractRef($this->plansContract))
            ->set('$namespace', $this->namespace)
            ->set('$entry', 'holdService')
            ->set('$i', Transactions::deep(['owner' => ['$stream' => $this->identity] + $owner]))
            ->set('$o', CanonicalJson::object())
            ->set('$r', CanonicalJson::object()->set('config', $this->plansConfig))
            ->set('$expire', $this->expire());
        $this->submitTx($tx, 'credit hold');
    }

    /**
     * Wraps the TronGrid fetch: on a 429/403 or a network error from
     * TronGrid, this and every later read go through the backend's signed
     * proxy (GET /api/check/chain/...), whose next-page links are turned back
     * into TronGrid ones so the reader's same-host rule still holds.
     *
     * @param callable(string): (array{ok: bool, status: int, json: mixed}|null) $direct
     * @return callable(string): (array{ok: bool, status: int, json: mixed}|null)
     */
    private function withProxyFallback(callable $direct, string $chain): callable
    {
        $base = WalletCheckFetch::TRONGRID_BASE[$chain];
        $viaProxy = false;
        $api = $this->requireApi('a wallet check');
        $publicKey = Signing::publicKeyFor($this->privateKey);
        $identity = $this->identity;
        $privateKey = $this->privateKey;
        $proxy = static function (string $url) use ($api, $base, $chain, $identity, $publicKey, $privateKey): ?array {
            $parts = parse_url($url);
            $path = ($parts['path'] ?? '/');
            $query = ($parts['query'] ?? '');
            $query .= ($query === '' ? '' : '&') . 'identity=' . rawurlencode($identity);
            if ($chain !== 'tron') {
                $query .= '&chain=' . rawurlencode($chain);
            }
            // Signed over this read's own path and query, like every check route.
            $full = "/api/check/chain{$path}?{$query}";
            $res = $api->signedChecked('GET', $full, "GET {$full}", null, $publicKey, $privateKey);
            if ($res === null) {
                return null;
            }
            if ($res['status'] < 200 || $res['status'] >= 300) {
                return ['ok' => false, 'status' => $res['status'], 'json' => null];
            }
            $body = $res['body'];
            if (WalletCheck::isObj($body) && WalletCheck::isObj($body['meta'] ?? null) && WalletCheck::isObj($body['meta']['links'] ?? null)
                && is_string($body['meta']['links']['next'] ?? null)) {
                $n = parse_url($body['meta']['links']['next']);
                $prefix = '/api/check/chain/';
                if (is_array($n) && str_starts_with($n['path'] ?? '', $prefix)) {
                    parse_str($n['query'] ?? '', $params);
                    unset($params['chain'], $params['identity']);
                    $rest = substr($n['path'], strlen($prefix));
                    $body['meta']['links']['next'] = "{$base}/{$rest}" . ($params === [] ? '' : '?' . http_build_query($params));
                } else {
                    unset($body['meta']['links']['next']);
                }
            }

            return ['ok' => true, 'status' => $res['status'], 'json' => $body];
        };

        return static function (string $url) use ($direct, $proxy, &$viaProxy): ?array {
            if (!$viaProxy) {
                $res = $direct($url);
                if ($res !== null && $res['status'] !== 429 && $res['status'] !== 403) {
                    return $res;
                }
                $viaProxy = true;
            }

            return $proxy($url);
        };
    }
}
