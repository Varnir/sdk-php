<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\CheckedHttpClient;
use Varnir\Client;
use Varnir\ErrorCode;
use Varnir\Keys;
use Varnir\PayoutSpeed;
use Varnir\SendResult;
use Varnir\Settlement;
use Varnir\Signing;
use Varnir\VarnirException;
use Varnir\VarnirKeyPair;

/**
 * send()'s payout speed: validated before anything goes out, reported on an
 * L1 withdrawal's result, and - only when the caller chose one explicitly -
 * recorded with Varnir's API by a signed, best-effort
 * POST /api/withdrawals/speed that can never fail the send.
 *
 * Ported from the reference's test/send-speed.test.ts.
 * No network: every request is answered by SpeedStub below.
 *
 * The signature check uses Signing::verifyPayload over
 * "<routeTag>\n<timestamp>\n<body>" - the message the scanner's
 * requireIdentityOwner verifies - and the identity check is the same
 * computeIdentity comparison it makes.
 */
final class SendSpeedTest extends TestCase
{
    private const RECIPIENT_IDENTITY = 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff';
    private const EXTERNAL_ADDRESS = 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH';
    private const API = 'https://api.invalid';
    private const CHAIN = 'niles';
    private const ROUTE_TAG = 'POST /api/withdrawals/speed';

    private VarnirKeyPair $own;

    protected function setUp(): void
    {
        $this->own = Keys::generateKey(Keys::SECP256K1);
        // The 2 s production retry delay would make the 503 cases slow;
        // shorten it through the one seam the client leaves for this.
        $this->setRetryDelayMs(5);
    }

    protected function tearDown(): void
    {
        $this->setRetryDelayMs(2000);
    }

    private function setRetryDelayMs(int $ms): void
    {
        (new \ReflectionProperty(Client::class, 'withdrawalSpeedRetryDelayMs'))->setValue(null, $ms);
    }

    private function client(SpeedStub $stub, bool $withApi = true): Client
    {
        return Client::create(
            identity: $this->own->identity(),
            privateKey: $this->own->privateKey,
            nodes: ['https://node.invalid'],
            transferContract: 'transfercontract',
            gateways: ['https://gateway.invalid'],
            apiBaseUrl: $withApi ? self::API : '',
            http: $stub,
        );
    }

    /** @return array{0: ?SendResult, 1: ?\Throwable} */
    private function send(SpeedStub $stub, PayoutSpeed|string|null $speed, string $to = self::EXTERNAL_ADDRESS, ?Client $client = null): array
    {
        try {
            return [($client ?? $this->client($stub))->send(self::CHAIN, $to, '1', speed: $speed), null];
        } catch (\Throwable $e) {
            return [null, $e];
        }
    }

    // ---- An unknown speed is refused before anything goes out. ----------

    /** @return iterable<string, array{string}> */
    public static function badSpeeds(): iterable
    {
        foreach (['fast', 'ECONOMY', '', ' economy'] as $bad) {
            yield json_encode($bad) => [$bad];
        }
    }

    #[DataProvider('badSpeeds')]
    public function testAnUnknownSpeedIsValidationAndNothingIsSent(string $bad): void
    {
        $stub = new SpeedStub();
        [$result, $error] = $this->send($stub, $bad);

        $this->assertNull($result);
        $this->assertInstanceOf(VarnirException::class, $error);
        $this->assertSame(ErrorCode::Validation, $error->errorCode);
        $this->assertStringContainsString('speed', $error->getMessage());
        $this->assertSame([], $stub->urls, 'nothing at all went out - not even the address lookup');
    }

    public function testABadSpeedOnALedgerBoundSendIsRefusedToo(): void
    {
        $stub = new SpeedStub();
        [, $error] = $this->send($stub, 'warp', self::RECIPIENT_IDENTITY);

        $this->assertInstanceOf(VarnirException::class, $error);
        $this->assertSame(ErrorCode::Validation, $error->errorCode);
        $this->assertSame([], $stub->urls);
    }

    public function testTheSpeedsAreListedSlowestFirst(): void
    {
        $this->assertSame(['economy', 'standard', 'instant'], array_map(static fn (PayoutSpeed $s): string => $s->value, PayoutSpeed::cases()));
        $this->assertSame(PayoutSpeed::Economy, PayoutSpeed::DEFAULT);
    }

    // ---- Omitted: no extra request, economy, speedRecorded null. --------

    public function testAnOmittedSpeedDefaultsToEconomyAndSendsNothingExtra(): void
    {
        $stub = new SpeedStub();
        [$result, $error] = $this->send($stub, null);

        $this->assertNull($error);
        $this->assertSame('l1', $result->settledOn);
        $this->assertSame(SpeedStub::UMID, $result->umid);
        $this->assertSame(PayoutSpeed::Economy, $result->speed);
        $this->assertNull($result->speedRecorded, 'left unset when the caller chose nothing');
        $this->assertSame([], $stub->speedCalls);
    }

    // ---- Explicit: exactly one signed POST, body {umid, speed}. ---------

    /** @return iterable<string, array{PayoutSpeed|string, PayoutSpeed}> */
    public static function explicitSpeeds(): iterable
    {
        foreach (PayoutSpeed::cases() as $speed) {
            yield $speed->value => [$speed, $speed];
            yield $speed->value . ' as a string' => [$speed->value, $speed];
        }
    }

    #[DataProvider('explicitSpeeds')]
    public function testAnExplicitSpeedIsRecordedWithOneSignedPost(PayoutSpeed|string $given, PayoutSpeed $speed): void
    {
        $stub = new SpeedStub();
        [$result, $error] = $this->send($stub, $given);

        $this->assertNull($error);
        $this->assertSame(SpeedStub::UMID, $result->umid);
        $this->assertSame($speed, $result->speed);
        $this->assertTrue($result->speedRecorded);
        $this->assertCount(1, $stub->speedCalls);

        $call = $stub->speedCalls[0];
        $this->assertSame('POST', $call['method']);
        $this->assertSame(self::API . '/api/withdrawals/speed', $call['url']);
        $this->assertSame(
            '{"umid":"' . SpeedStub::UMID . '","speed":"' . $speed->value . '"}',
            $call['body'],
            'the body is exactly {"umid","speed"}, in that order'
        );
        $this->assertSame('application/json', $call['headers']['content-type'] ?? null);

        $publicKey = $call['headers']['X-Varnir-Api-Key'] ?? '';
        $timestamp = $call['headers']['X-Varnir-Timestamp'] ?? '';
        $signature = $call['headers']['X-Varnir-Signature'] ?? '';
        $this->assertSame($this->own->publicKey, $publicKey, "signed with the identity's own onboarding key");
        $this->assertSame($this->own->identity(), Keys::computeIdentity($publicKey));
        $this->assertMatchesRegularExpression('/^\d+$/', $timestamp);
        $this->assertLessThan(60_000, abs((int) round(microtime(true) * 1000) - (int) $timestamp), 'ms since the epoch, current');
        $this->assertTrue(
            Signing::verifyPayload(self::ROUTE_TAG . "\n{$timestamp}\n{$call['body']}", $signature, $publicKey),
            'the signature verifies over the route\'s own message'
        );
        $this->assertFalse(
            Signing::verifyPayload("POST /api/invoices\n{$timestamp}\n{$call['body']}", $signature, $publicKey),
            'and does not verify under another route tag'
        );

        $this->assertCount(1, $stub->sent);
        $this->assertStringNotContainsString('speed', (string) json_encode($stub->sent[0]), 'the speed is never in the signed $tx');
    }

    public function testSettlementL1TakesASpeedToo(): void
    {
        $stub = new SpeedStub();
        $result = $this->client($stub)->send(self::CHAIN, self::EXTERNAL_ADDRESS, '1', settlement: Settlement::L1, speed: PayoutSpeed::Standard);

        $this->assertSame(PayoutSpeed::Standard, $result->speed);
        $this->assertTrue($result->speedRecorded);
        $this->assertSame(0, $stub->lookupCalls);
    }

    // ---- Retry and give-up rules. ---------------------------------------

    public function testA503ThenA200IsRetriedOnceAndRecorded(): void
    {
        $stub = new SpeedStub([503, 200]);
        [$result, $error] = $this->send($stub, PayoutSpeed::Instant);

        $this->assertNull($error);
        $this->assertCount(2, $stub->speedCalls);
        $this->assertTrue($result->speedRecorded);
        $this->assertSame($stub->speedCalls[0]['body'], $stub->speedCalls[1]['body'], 'the retry carries the same body');
    }

    public function testTwo503sGiveUpAfterOneRetry(): void
    {
        $stub = new SpeedStub([503]);
        [$result, $error] = $this->send($stub, PayoutSpeed::Instant);

        $this->assertNull($error);
        $this->assertCount(2, $stub->speedCalls);
        $this->assertFalse($result->speedRecorded);
        $this->assertSame(PayoutSpeed::Instant, $result->speed);
        $this->assertTrue($result->settled, 'the send itself succeeded');
    }

    /** @return iterable<string, array{int}> */
    public static function giveUpStatuses(): iterable
    {
        foreach ([429, 401, 400, 500] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[DataProvider('giveUpStatuses')]
    public function testAnyOtherFailureIsGivenUpAtOnce(int $status): void
    {
        $stub = new SpeedStub([$status]);
        [$result, $error] = $this->send($stub, PayoutSpeed::Standard);

        $this->assertNull($error);
        $this->assertCount(1, $stub->speedCalls, 'no retry');
        $this->assertFalse($result->speedRecorded);
        $this->assertSame(SpeedStub::UMID, $result->umid);
    }

    public function testANetworkErrorNeverFailsTheSendAndIsRetriedOnce(): void
    {
        $stub = new SpeedStub([null]);
        [$result, $error] = $this->send($stub, PayoutSpeed::Standard);

        $this->assertNull($error);
        $this->assertSame('l1', $result->settledOn);
        $this->assertFalse($result->speedRecorded);
        $this->assertCount(2, $stub->speedCalls);
    }

    public function testANetworkErrorThenA200IsRecorded(): void
    {
        $stub = new SpeedStub([null, 200]);
        [$result] = $this->send($stub, PayoutSpeed::Standard);

        $this->assertTrue($result->speedRecorded);
    }

    public function testTheRetryWaitsTheConfiguredDelay(): void
    {
        $this->setRetryDelayMs(200);
        $stub = new SpeedStub([503, 200]);
        $started = microtime(true);
        $this->send($stub, PayoutSpeed::Instant);

        $this->assertGreaterThanOrEqual(0.19, microtime(true) - $started);
    }

    public function testNoApiBaseUrlReportsFalseAndSendsNothingExtra(): void
    {
        $stub = new SpeedStub();
        $result = $this->client($stub, withApi: false)->send(self::CHAIN, self::EXTERNAL_ADDRESS, '1', speed: PayoutSpeed::Instant);

        $this->assertTrue($result->settled);
        $this->assertSame(PayoutSpeed::Instant, $result->speed);
        $this->assertFalse($result->speedRecorded);
        $this->assertSame([], $stub->speedCalls);
    }

    // ---- Nothing went out: no speed, no request. ------------------------

    public function testAProposalCarriesNoSpeedAndRecordsNothing(): void
    {
        $stub = new SpeedStub();
        $stub->proposal = true;
        [$result, $error] = $this->send($stub, PayoutSpeed::Instant);

        $this->assertNull($error);
        $this->assertSame(SpeedStub::PROPOSAL_STREAM, $result->proposal?->id);
        $this->assertTrue($result->held);
        $this->assertNull($result->speed);
        $this->assertNull($result->speedRecorded);
        $this->assertSame([], $stub->speedCalls);
    }

    public function testACosignHoldCarriesNoSpeedAndRecordsNothing(): void
    {
        $stub = new SpeedStub();
        $stub->cosignHold = true;
        [$result, $error] = $this->send($stub, PayoutSpeed::Instant);

        $this->assertNull($error);
        $this->assertTrue($result->held);
        $this->assertNull($result->speed);
        $this->assertNull($result->speedRecorded);
        $this->assertSame([], $stub->speedCalls);
    }

    public function testALedgerSettlementIgnoresTheSpeed(): void
    {
        $stub = new SpeedStub();
        [$result, $error] = $this->send($stub, PayoutSpeed::Instant, self::RECIPIENT_IDENTITY);

        $this->assertNull($error);
        $this->assertSame('ledger', $result->settledOn);
        $this->assertNull($result->speed);
        $this->assertNull($result->speedRecorded);
        $this->assertSame([], $stub->speedCalls);
    }

    // ---- An attached API key does not replace the ledger key. -----------

    public function testTheRecordIsSignedByTheOnboardingKeyEvenWithAnApiKeyAttached(): void
    {
        $stub = new SpeedStub();
        $client = $this->client($stub);
        $other = Keys::generateKey(Keys::SECP256K1);
        $client->useApiKey($other->privateKey, $other->publicKey);

        [$result] = $this->send($stub, PayoutSpeed::Economy, client: $client);

        $this->assertSame($this->own->publicKey, $stub->speedCalls[0]['headers']['X-Varnir-Api-Key'] ?? null);
        $this->assertTrue($result->speedRecorded);
    }
}

/**
 * Routes every request by shape, like the reference test's `capture`:
 *
 *  - .../api/withdrawals/speed      -> captured in speedCalls, answered from
 *                                      `replies` in order (the last repeats);
 *                                      a null reply is a network failure
 *  - GET .../wallets/by-address/... -> 404 (not a Varnir address, so L1)
 *  - a POST carrying $tx            -> captured in `sent`; answered with UMID
 *                                      (plus a new proposal stream when
 *                                      `proposal`, or a co-sign refusal when
 *                                      `cosignHold`)
 *  - GET .../console/stream/PROPOSAL_STREAM -> a treasury proposal document
 *  - anything else (the advisory /orders read) -> a benign empty answer
 */
final class SpeedStub implements CheckedHttpClient
{
    public const UMID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    public const PROPOSAL_STREAM = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @var list<string> every URL requested, in order */
    public array $urls = [];

    /** @var list<array{url: string, method: string, headers: array<string, string>, body: ?string}> */
    public array $speedCalls = [];

    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public int $lookupCalls = 0;
    public bool $proposal = false;
    public bool $cosignHold = false;

    /** @param list<?int> $replies status per speed attempt; null = network failure */
    public function __construct(private readonly array $replies = [200])
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        $result = $this->sendChecked($method, $url, $body, $headers);

        return $result === null ? null : $result['body'];
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        $this->urls[] = $url;

        if (str_contains($url, '/api/withdrawals/speed')) {
            $this->speedCalls[] = ['url' => $url, 'method' => $method, 'headers' => $headers, 'body' => $body];
            $status = $this->replies[min(count($this->speedCalls), count($this->replies)) - 1];

            return $status === null ? null : ['status' => $status, 'body' => $status < 300 ? '{"ok":true,"recorded":true}' : '{"error":"no"}'];
        }

        if (str_contains($url, '/wallets/by-address/')) {
            $this->lookupCalls++;

            return ['status' => 404, 'body' => '{"status":404,"error":"not found"}'];
        }

        if ($method === 'POST' && $body !== null && str_contains($body, '$tx')) {
            $envelope = json_decode($body, true);
            $this->sent[] = is_array($envelope['$tx'] ?? null) ? $envelope['$tx'] : [];
            if ($this->cosignHold) {
                return ['status' => 200, 'body' => '{"$summary":{"commit":0,"errors":["Vote Failure - \"POLICY_COSIGN_REQUIRED\""]}}'];
            }

            return ['status' => 200, 'body' => (string) json_encode([
                '$umid' => self::UMID,
                '$summary' => ['commit' => 1],
                '$streams' => ['new' => $this->proposal ? [['id' => self::PROPOSAL_STREAM, 'name' => 'proposal']] : [], 'updated' => []],
            ])];
        }

        if (str_contains($url, '/console/stream/' . self::PROPOSAL_STREAM)) {
            return ['status' => 200, 'body' => (string) json_encode([
                'requiresTreasury' => true,
                'umid' => self::UMID,
                'request' => ['network' => 'TRX-NILE', 'token' => '#native', 'amount' => '1000000', 'to' => 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH'],
                'approved' => null,
                'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
            ])];
        }

        return ['status' => 200, 'body' => '[]'];
    }
}
