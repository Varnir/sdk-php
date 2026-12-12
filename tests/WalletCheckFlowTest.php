<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\Bitcoin;
use Varnir\Client;
use Varnir\ErrorCode;
use Varnir\VarnirException;
use Varnir\WalletCheck;
use Varnir\WalletCheckCancelled;
use Varnir\WalletCheckException;
use Varnir\WalletCheckFetch;

/**
 * The wallet-check flow past its quote, which requests.json cannot see (it
 * records only the first request): the TronGrid read and its proxy fallback,
 * the Deep re-quote, the credit hold, `POST /api/check`, the 409 hold_missing
 * retries, the maxPrice guard and cancellation. NOT PINNED by any vector;
 * transcribed from the TypeScript SDK's src/wallet-check*.ts.
 */
final class WalletCheckFlowTest extends TestCase
{
    private const IDENTITY = '3518a21e0e856e212dd79ab6e381d598388794c9b76f05258845fd2f07b4d256';
    private const PRIVATE_KEY = '0xe01fea8a48e2854fdd0255c12b1d704967d9401f11c3f4980006ced8977574dc';
    private const ADDRESS = 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH';
    private const OTHER_ADDRESS = 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7';
    private const PLANS = '76f193e869e21934868647c20411a7bf168eda74da82e4635e677e479ec35420';
    private const PLANS_CONFIG = '838429b38548b2847e0cc8e2f574c7cff0ef3af065e9289dc928851384dc08ab';
    private const CHECK_ID = '0123456789abcdef0123456789abcdef';
    private const UMID = 'abababababababababababababababababababababababababababababababab';
    /** Fast enough that the pacer never really waits. */
    private const FAST = ['maxRps' => 1000, 'startRps' => 1000, 'minRps' => 1000, 'rpsMarginMs' => 0];

    private function client(ScriptedHttp $http, bool $plans = true): Client
    {
        return Client::create(
            identity: self::IDENTITY,
            privateKey: self::PRIVATE_KEY,
            nodes: ['https://node.test'],
            transferContract: str_repeat('a', 64),
            gateways: ['https://gate.test'],
            apiBaseUrl: 'https://api.test',
            http: $http,
            plansContract: $plans ? self::PLANS : '',
            plansConfig: $plans ? self::PLANS_CONFIG : '',
        );
    }

    private static function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    private static function quote(int $price = 20, bool $free = false, string $depth = 'basic'): array
    {
        $deep = $depth === 'deep';

        return [
            'depth' => $depth, 'size' => 'small', 'multisig' => false, 'premium' => false, 'service' => 'check',
            'priceKeys' => [$deep ? 'check.deep.s' : 'check.basic'], 'breakdown' => [['key' => $deep ? 'check.deep.s' : 'check.basic', 'credits' => $price]],
            'price' => $price, 'cap' => 1000,
            'ref' => 'c1.' . ($deep ? 'd' : 'b') . 's00.1fy5dzpc0.' . str_repeat('A', 22) . '.' . str_repeat('B', 22),
            'notAfter' => 4070908800000, 'holdMs' => 900000, 'freeEligible' => $free, 'freeReason' => $free ? null : 'used', 'freeNextAt' => null,
            'disclaimer' => 'An internal indicator, not advice.',
        ];
    }

    private static function resultBody(array $over = []): array
    {
        return $over + [
            'id' => self::CHECK_ID,
            'report' => [
                'v' => 1, 'chain' => 'tron', 'address' => self::ADDRESS, 'depth' => 'basic', 'generatedAt' => 1577836800000, 'engineVersion' => 1,
                'score' => ['value' => 72, 'band' => ['id' => 'low', 'min' => 60, 'label' => 'Low'], 'signals' => [], 'top3' => [], 'confidence' => 'high', 'notEnoughHistory' => false, 'scoringVersion' => 1],
                'adjustment' => null,
                'writer' => ['walletType' => ['kind' => 'personal', 'confidence' => 'high', 'why' => 'x'], 'headline' => 'h', 'facts' => [], 'patterns' => [], 'changes' => [], 'caveats' => []],
                'verification' => ['spotChecks' => 3, 'passed' => 3, 'verified' => true],
                'disclaimer' => 'd',
            ],
            'score' => 72, 'band' => 'low', 'cached' => false, 'older' => false, 'checkedAt' => 1577836800000, 'depth' => 'basic', 'requestedDepth' => 'basic',
            'price' => 20, 'charged' => true, 'free' => false, 'chargePending' => false, 'verified' => true, 'share' => null, 'disclaimer' => 'd',
        ];
    }

    /** A TronGrid that answers a quiet account with one USDT transfer in the window. */
    private function tronGrid(array &$seen): callable
    {
        return function (string $url) use (&$seen): ?array {
            $seen[] = $url;
            if (str_contains($url, '/transactions/trc20') && str_contains($url, 'max_timestamp')) {
                return ['ok' => true, 'status' => 200, 'json' => ['data' => []]];
            }
            if (str_contains($url, '/transactions/trc20')) {
                $row = [
                    'type' => 'Transfer', 'transaction_id' => str_repeat('ab', 32), 'block_timestamp' => (int) (microtime(true) * 1000) - 60_000,
                    'token_info' => ['address' => WalletCheckFetch::USDT['tron']], 'from' => self::OTHER_ADDRESS, 'to' => self::ADDRESS, 'value' => '5000000',
                ];

                return ['ok' => true, 'status' => 200, 'json' => ['data' => [$row], 'meta' => []]];
            }
            if (str_contains($url, '/transactions')) {
                return ['ok' => true, 'status' => 200, 'json' => ['data' => []]];
            }

            return ['ok' => true, 'status' => 200, 'json' => ['data' => [['create_time' => 1600000000000, 'balance' => 7, 'trc20' => [[WalletCheckFetch::USDT['tron'] => '5000000']]]]]];
        };
    }

    private function quotePath(string $depth = 'basic'): string
    {
        return "/api/check/quote?depth={$depth}&identity=" . self::IDENTITY;
    }

    public function testACheckQuotesReadsTheChainPlacesTheHoldAndRunsUnderOneRef(): void
    {
        $quote = self::quote();
        $http = new ScriptedHttp(
            [$this->quotePath() => [self::ok($quote)]],
            [['$umid' => self::UMID, '$summary' => ['commit' => 1], '$streams' => ['new' => [], 'updated' => []]]],
            ['/api/check' => self::ok(self::resultBody())],
        );
        $seen = [];
        $stages = [];
        $result = $this->client($http)->checkWallet(
            self::ADDRESS,
            maxPrice: 50,
            fetch: $this->tronGrid($seen),
            fetchOptions: self::FAST,
            onProgress: static function (array $p) use (&$stages): void {
                $stages[] = $p['stage'];
            },
        );

        $this->assertSame(self::CHECK_ID, $result['id']);
        $this->assertSame($quote['ref'], $result['ref']);
        $this->assertSame(72, $result['score']);
        $this->assertSame(array_values(array_unique($stages)), ['quote', 'read', 'hold', 'check']);

        // The hold: Varnir.Plans holdService, owner-signed, naming the ref and the config stream.
        $hold = $http->requests[1]['body']['$tx'];
        $this->assertSame(self::PLANS . '@1', $hold['$contract']);
        $this->assertSame('holdService', $hold['$entry']);
        $this->assertSame(
            ['$stream' => '{identity}', 'service' => 'check', 'priceKeys' => ['check.basic'], 'credits' => 20, 'ref' => $quote['ref'], 'notAfter' => 4070908800000],
            $hold['$i']['owner'],
        );
        $this->assertSame(['config' => self::PLANS_CONFIG], $hold['$r']);

        // The run: the upload the read built, under the same ref.
        $post = json_decode($http->rawBodies[count($http->rawBodies) - 1], true);
        $this->assertSame(['owner', 'depth', 'ref', 'upload'], array_keys($post));
        $this->assertSame($quote['ref'], $post['ref']);
        $this->assertSame(self::ADDRESS, $post['upload']['address']);
        $this->assertCount(1, $post['upload']['transfers']);
        $this->assertSame(self::OTHER_ADDRESS, $post['upload']['transfers'][0]['from']);
        $this->assertStringContainsString('"counterparties":{', $http->rawBodies[count($http->rawBodies) - 1], 'counterparties is an object even when empty');
        $this->assertNotEmpty($seen);
    }

    public function testAFreeCheckPlacesNoHoldAndAMissingOneIsPlacedOnceAfterTheRun(): void
    {
        // Free: the run goes first; the backend says the hold is missing; it is placed once and the run repeats.
        $http = new ScriptedHttp(
            [$this->quotePath() => [self::ok(self::quote(0 + 1, true))]],
            [['$umid' => self::UMID, '$summary' => ['commit' => 1], '$streams' => ['new' => [], 'updated' => []]]],
            ['/api/check' => [self::ok(['error' => 'hold_missing'], 409), self::ok(self::resultBody())]],
        );
        $seen = [];
        $result = $this->client($http)->checkWallet(self::ADDRESS, fetch: $this->tronGrid($seen), fetchOptions: self::FAST);
        $this->assertSame(self::CHECK_ID, $result['id']);
        $kinds = array_map(static fn (array $r): string => $r['base'] . ' ' . $r['verb'], $http->requests);
        $this->assertSame(['api GET', 'api POST', 'ledger POST', 'api POST'], $kinds);
    }

    public function testAHoldMissingThatPersistsAfterTheHoldWasPlacedIsRetriedThenRefused(): void
    {
        (new \ReflectionProperty(Client::class, 'walletCheckRetryDelayMs'))->setValue(null, 1);
        try {
            $http = new ScriptedHttp(
                [$this->quotePath() => [self::ok(self::quote())]],
                [['$umid' => self::UMID, '$summary' => ['commit' => 1], '$streams' => ['new' => [], 'updated' => []]]],
                ['/api/check' => self::ok(['error' => 'hold_missing', 'message' => 'no hold'], 409)],
            );
            $seen = [];
            try {
                $this->client($http)->checkWallet(self::ADDRESS, fetch: $this->tronGrid($seen), fetchOptions: self::FAST);
                $this->fail('a check with no visible hold completed');
            } catch (WalletCheckException $e) {
                $this->assertSame(ErrorCode::HoldRejected, $e->errorCode);
                $this->assertSame('same-ref', $e->retry);
                $this->assertSame(self::quote()['ref'], $e->ref);
            }
            $posts = array_filter($http->requests, static fn (array $r): bool => $r['base'] === 'api' && $r['verb'] === 'POST');
            $this->assertCount(4, $posts, 'the first run plus three retries');
        } finally {
            (new \ReflectionProperty(Client::class, 'walletCheckRetryDelayMs'))->setValue(null, 1500);
        }
    }

    public function testAPendingChargeIsAnErrorCarryingTheStoredResult(): void
    {
        $http = new ScriptedHttp(
            [$this->quotePath() => [self::ok(self::quote(20, true))]],
            [],
            ['/api/check' => self::ok(self::resultBody(['chargePending' => true]), 202)],
        );
        $seen = [];
        try {
            $this->client($http)->checkWallet(self::ADDRESS, fetch: $this->tronGrid($seen), fetchOptions: self::FAST);
            $this->fail('a charge-pending check returned');
        } catch (WalletCheckException $e) {
            $this->assertSame(ErrorCode::ChargePending, $e->errorCode);
            $this->assertSame(self::CHECK_ID, $e->id);
            $this->assertSame(72, $e->result['score']);
            $this->assertSame('same-ref', $e->retry);
            $this->assertTrue($e->retryable);
        }
    }

    public function testMaxPriceRefusesBeforeTheChainIsReadOrAnythingIsHeld(): void
    {
        $http = new ScriptedHttp([$this->quotePath() => [self::ok(self::quote(80))]], [], []);
        $seen = [];
        try {
            $this->client($http)->checkWallet(self::ADDRESS, maxPrice: 50, fetch: $this->tronGrid($seen), fetchOptions: self::FAST);
            $this->fail('a check above maxPrice ran');
        } catch (WalletCheckException $e) {
            $this->assertSame(ErrorCode::PriceTooHigh, $e->errorCode);
            $this->assertSame([80, 50], [$e->price, $e->maxPrice]);
            $this->assertSame('never', $e->retry);
        }
        $this->assertSame([], $seen, 'the chain must not be read for a check that will be refused');
        $this->assertCount(1, $http->requests);

        // A free check is never refused for its price.
        $free = new ScriptedHttp([$this->quotePath() => [self::ok(self::quote(80, true))]], [], ['/api/check' => self::ok(self::resultBody(['price' => 0, 'charged' => false, 'free' => true]))]);
        $result = $this->client($free)->checkWallet(self::ADDRESS, maxPrice: 1, fetch: $this->tronGrid($seen), fetchOptions: self::FAST);
        $this->assertTrue($result['free']);
    }

    public function testADeepDiveIsRequotedAtTheSizeTheReadFound(): void
    {
        // The first quote guesses small and single-key; the read finds one transfer (small) and a multi-key owner,
        // so the check is quoted again as multisig before the hold.
        $second = self::quote(40, true, 'deep');
        $second['multisig'] = true;
        $second['ref'] = 'c1.ds10.1fy5dzpc0.' . str_repeat('A', 22) . '.' . str_repeat('B', 22);
        $multiKey = function (string $url): ?array {
            if (preg_match('#/v1/accounts/' . self::ADDRESS . '\z#', $url) === 1) {
                $key = static fn (string $a): array => ['address' => $a, 'weight' => 1];

                return ['ok' => true, 'status' => 200, 'json' => ['data' => [['balance' => 1, 'owner_permission' => ['threshold' => 2, 'keys' => [$key(self::ADDRESS), $key(self::OTHER_ADDRESS)]]]]]];
            }

            return ['ok' => true, 'status' => 200, 'json' => ['data' => []]];
        };
        // The report must say deep too, or the answer disagrees with itself.
        $body = self::resultBody();
        $body['report']['depth'] = 'deep';
        $body['depth'] = 'deep';
        $body['requestedDepth'] = 'deep';
        $http = new ScriptedHttp(
            [
                "/api/check/quote?depth=deep&size=small&multisig=0&premium=0&identity=" . self::IDENTITY => [self::ok(self::quote(40, false, 'deep'))],
                "/api/check/quote?depth=deep&size=small&multisig=1&premium=0&identity=" . self::IDENTITY => [self::ok($second)],
            ],
            [],
            ['/api/check' => self::ok($body)],
        );
        $result = $this->client($http)->checkWallet(self::ADDRESS, depth: 'deep', fetch: $multiKey, fetchOptions: self::FAST);
        $this->assertSame('deep', $result['depth']);
        $quotes = array_values(array_filter($http->requests, static fn (array $r): bool => str_contains($r['path'], '/api/check/quote')));
        $this->assertCount(2, $quotes);
        $this->assertStringContainsString('multisig=1', $quotes[1]['path']);
        $this->assertSame($second['ref'], $result['ref']);
    }

    public function testAThrottledTronGridMovesThisAndEveryLaterReadToTheSignedProxy(): void
    {
        $quote = self::quote(20, true);
        $proxied = '/api/check/chain/v1/accounts/' . self::ADDRESS . '?identity=' . self::IDENTITY . '&chain=tron-nile';
        $http = new ScriptedHttp(
            [
                "/api/check/quote?depth=basic&identity=" . self::IDENTITY => [self::ok($quote)],
                $proxied => [self::ok(['data' => [[ 'balance' => 1 ]]])],
            ],
            [],
            ['/api/check' => self::ok(self::resultBody(['report' => self::resultBody()['report']]))],
        );
        $directCalls = [];
        $direct = static function (string $url) use (&$directCalls): array {
            $directCalls[] = $url;

            return ['ok' => false, 'status' => 429, 'json' => null];
        };
        try {
            $this->client($http)->checkWallet(self::ADDRESS, chain: 'tron-nile', fetch: $direct, fetchOptions: self::FAST + ['maxRetries' => 0]);
        } catch (\Throwable) {
            // The rest of the proxy is unscripted; the point is where the reads went.
        }
        $this->assertCount(1, $directCalls, 'TronGrid was asked once, then never again');
        $proxyReads = array_values(array_filter($http->requests, static fn (array $r): bool => str_starts_with($r['path'], '/api/check/chain/')));
        $this->assertNotEmpty($proxyReads);
        $this->assertSame(str_replace(self::IDENTITY, '{identity}', $proxied), $proxyReads[0]['path']);
    }

    public function testACancelledCheckStopsAtTheNextCheckpointAndCarriesItsRef(): void
    {
        $http = new ScriptedHttp([$this->quotePath() => [self::ok(self::quote())]], [], []);
        $cancel = false;
        $seen = [];
        try {
            $this->client($http)->checkWallet(
                self::ADDRESS,
                fetch: $this->tronGrid($seen),
                fetchOptions: self::FAST,
                onProgress: static function (array $p) use (&$cancel): void {
                    $cancel = $p['stage'] === 'read';
                },
                isCancelled: static function () use (&$cancel): bool {
                    return $cancel;
                },
            );
            $this->fail('a cancelled check completed');
        } catch (WalletCheckCancelled $e) {
            $this->assertSame('The check was cancelled.', $e->getMessage());
        }
        foreach ($http->requests as $request) {
            $this->assertNotSame('ledger', $request['base'], 'a cancelled check must not place the hold');
        }

        $this->expectException(WalletCheckCancelled::class);
        $this->client(new ScriptedHttp([], [], []))->checkWallet(self::ADDRESS, isCancelled: static fn (): bool => true);
    }

    public function testACheckNeedsThePlansIdsAndAValidRequestBeforeAnythingIsSent(): void
    {
        $http = new ScriptedHttp([], [], []);
        $off = $this->client($http, plans: false);
        try {
            $off->checkWallet(self::ADDRESS);
            $this->fail('a check ran with no Plans ids');
        } catch (WalletCheckException $e) {
            $this->assertSame(ErrorCode::CheckNotEnabled, $e->errorCode);
        }

        $client = $this->client($http);
        $bad = [
            ['not a tron address', []],
            [self::ADDRESS, ['chain' => 'eth']],
            [self::ADDRESS, ['depth' => 'wide']],
            [self::ADDRESS, ['maxPrice' => 0]],
            [self::ADDRESS, ['ref' => 'nope']],
            [self::ADDRESS, ['premium' => true]],
            [self::ADDRESS, ['depth' => 'basic', 'ref' => self::quote(1, false, 'deep')['ref']]],
        ];
        foreach ($bad as [$address, $options]) {
            try {
                $client->checkWallet($address, ...$options);
                $this->fail('an invalid check request was accepted: ' . json_encode($options));
            } catch (VarnirException $e) {
                $this->assertSame(ErrorCode::Validation, $e->errorCode, $e->getMessage());
            }
        }
        $this->assertSame([], $http->requests);
    }

    public function testTheWalletCheckRoutesAreAlwaysSignedByTheOwnerKey(): void
    {
        $http = new ScriptedHttp([$this->quotePath() => [self::ok(self::quote())]], [], []);
        $client = $this->client($http);
        $client->useApiKey('0x' . str_repeat('11', 32), \Varnir\Signing::publicKeyFor('0x' . str_repeat('11', 32)));
        $client->quoteWalletCheck();
        $this->assertCount(1, $http->requests);
    }

    // ---- the chain reader -------------------------------------------------------

    public function testTheReaderBacksOffOnARateLimitAndStopsAtItsTimeBudgetWithWhatItHas(): void
    {
        $clock = 1_700_000_000_000;
        $sleeps = [];
        $calls = 0;
        $fetch = static function (string $url) use (&$calls): ?array {
            $calls++;
            if (str_contains($url, '/transactions')) {
                return ['ok' => true, 'status' => 200, 'json' => ['data' => []]];
            }

            // The account: rate-limited once, then fine.
            return $calls === 1
                ? ['ok' => false, 'status' => 429, 'json' => null]
                : ['ok' => true, 'status' => 200, 'json' => ['data' => [['balance' => 3]]]];
        };
        $upload = WalletCheckFetch::read(
            self::ADDRESS,
            'basic',
            $fetch,
            static function () use (&$clock): int {
                return $clock;
            },
            static function (int $ms) use (&$clock, &$sleeps): void {
                $sleeps[] = $ms;
                $clock += $ms;
            },
        );
        $this->assertContains(2500, $sleeps, 'one back-off of backoffMs after the 429');
        $this->assertFalse($upload['partial']);
        $this->assertSame('3', $upload['account']['balance_sun']);

        // A budget so small the first pacing wait runs out: nothing but the account can be read, flagged partial.
        $clock = 1_700_000_000_000;
        $upload = WalletCheckFetch::read(
            self::ADDRESS,
            'basic',
            static fn (string $url): array => ['ok' => true, 'status' => 200, 'json' => ['data' => [['balance' => 3]]]],
            static function () use (&$clock): int {
                return $clock;
            },
            static function (int $ms) use (&$clock): void {
                $clock += $ms;
            },
            options: ['budgetMs' => ['basic' => 1200, 'deep' => 1200]],
        );
        $this->assertTrue($upload['partial']);
    }

    public function testTheReaderRefusesWhenTheAccountItselfCannotBeRead(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Couldn't read the account from TronGrid.");
        WalletCheckFetch::read(
            self::ADDRESS,
            'basic',
            static fn (string $url): array => ['ok' => true, 'status' => 200, 'json' => ['nodata' => true]],
            static fn (): int => 1_700_000_000_000,
            static function (int $ms): void {
            },
        );
    }

    public function testTronHexAddressesRoundTripAndOnlyRealOnesValidate(): void
    {
        $payload = Bitcoin::base58checkDecode(self::ADDRESS);
        $hex = implode('', array_map(static fn (int $b): string => sprintf('%02x', $b), $payload));
        $this->assertSame(42, strlen($hex));
        $this->assertSame(self::ADDRESS, WalletCheckFetch::tronHexToBase58($hex));
        $this->assertTrue(WalletCheckFetch::isTronAddress(self::ADDRESS));
        $this->assertFalse(WalletCheckFetch::isTronAddress('TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYX'));
        $this->assertFalse(WalletCheckFetch::isTronAddress(0));
    }

    public function testARefPricesWhatItSaysAndAMalformedOneIsNull(): void
    {
        $ref = 'c1.dm11.1fy5dzpc0.' . str_repeat('A', 22) . '.' . str_repeat('B', 22);
        $this->assertSame(
            ['depth' => 'deep', 'size' => 'medium', 'multisig' => true, 'premium' => true, 'notAfter' => 4070908800000],
            WalletCheck::parseRef($ref),
        );
        $this->assertNull(WalletCheck::parseRef('c1.xx00.1.a.b'));
        // Past 2^53 a notAfter is not a safe integer.
        $this->assertNull(WalletCheck::parseRef('c1.bs00.zzzzzzzzzzz.' . str_repeat('A', 22) . '.' . str_repeat('B', 22)));
        $this->assertSame('small', WalletCheck::sizeOf(['transfers' => array_fill(0, 1000, 1)]));
        $this->assertSame('medium', WalletCheck::sizeOf(['transfers' => array_fill(0, 1001, 1)]));
        $this->assertSame('large', WalletCheck::sizeOf(['transfers' => array_fill(0, 5001, 1)]));
    }

    public function testAHoldRefusalIsMappedToTheCodeTheCallerCanActOn(): void
    {
        $cases = [
            ['Not enough credits to hold', ErrorCode::InsufficientCredits],
            ['Varnir.Plans: check is switched off', ErrorCode::CheckNotEnabled],
            ['Hold request expired', ErrorCode::QuoteExpired],
            ['At most 3 holds may be open at once', ErrorCode::RateLimited],
            ['something else entirely', ErrorCode::HoldRejected],
        ];
        foreach ($cases as [$message, $code]) {
            $mapped = WalletCheck::holdFailure(new VarnirException(ErrorCode::ContractRejected, $message), 'REF');
            $this->assertInstanceOf(WalletCheckException::class, $mapped);
            $this->assertSame($code, $mapped->errorCode, $message);
            $this->assertSame('REF', $mapped->ref);
        }
        $down = WalletCheck::holdFailure(new VarnirException(ErrorCode::NodeUnreachable, 'no node', retryable: true), 'REF');
        $this->assertSame(ErrorCode::CheckUnavailable, $down->errorCode);
        $this->assertSame('ledger', $down->serverCode);
        $plain = new \LogicException('not ours');
        $this->assertSame($plain, WalletCheck::holdFailure($plain, 'REF'));
    }
}
