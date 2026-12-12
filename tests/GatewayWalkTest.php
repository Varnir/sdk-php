<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\CanonicalJson;
use PHPUnit\Framework\TestCase;
use Varnir\CheckedHttpClient;
use Varnir\ErrorCode;
use Varnir\Transport;
use Varnir\VarnirException;

/** Answers each request with the next scripted status and body (null = did not answer); the last repeats. */
final class StatusScript implements CheckedHttpClient
{
    /** @var list<string> "VERB host" per request, in order */
    public array $hits = [];

    /** @param list<array{int, string}|null> $answers */
    public function __construct(private array $answers)
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        return $this->sendChecked($method, $url, $body, $headers)['body'] ?? null;
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        $this->hits[] = $method . ' ' . parse_url($url, PHP_URL_HOST);
        $answer = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];

        return $answer === null ? null : ['status' => $answer[0], 'body' => $answer[1]];
    }
}

/**
 * How Transport walks the gateways when one answers a 5xx. The gateway answers
 * a fast 503 {status: 503, error: "Store unavailable"} when its store fails: a
 * GET must move on to the next gateway rather than read that body (its `error`
 * would make a record look missing and a balance empty). A POST, and a ledger
 * submit, must never be sent again because of a status: the gateway or node
 * may have acted on it.
 */
final class GatewayWalkTest extends TestCase
{
    private const STORE_DOWN = '{"status":503,"error":"Store unavailable"}';
    private const RECORD = '{"_id":"X","layer2":{"TRX-NILE":{"#native":{"balance":"2500000"}}}}';

    private function transport(StatusScript $http): Transport
    {
        return new Transport(['https://g1.test', 'https://g2.test', 'https://g3.test', 'https://g4.test'], 30, $http);
    }

    public function testAGetMovesPastA503ToTheNextGateway(): void
    {
        $http = new StatusScript([[503, self::STORE_DOWN], [200, self::RECORD]]);

        $doc = $this->transport($http)->getStream('X');

        $this->assertSame('X', $doc['_id']);
        $this->assertSame(['GET g1.test', 'GET g2.test'], $http->hits);
    }

    public function testEveryGateway503IsNodeUnreachableNotAnAnswer(): void
    {
        $http = new StatusScript([[503, self::STORE_DOWN]]);

        try {
            $this->transport($http)->getStream('X');
            $this->fail('four 503s were read as an answer');
        } catch (VarnirException $e) {
            $this->assertSame(ErrorCode::NodeUnreachable, $e->errorCode);
        }
        $this->assertCount(4, $http->hits);
    }

    public function testAGetStillReadsA4xxAsTheAnswer(): void
    {
        $http = new StatusScript([[404, '{"error":"not found"}'], [200, self::RECORD]]);

        $doc = $this->transport($http)->get('/console/stream/X');

        $this->assertSame(['error' => 'not found'], $doc);
        $this->assertSame(['GET g1.test'], $http->hits);
    }

    public function testAPostNeverWalksOnA503(): void
    {
        $http = new StatusScript([[503, self::STORE_DOWN], [200, '{"ok":true}']]);

        $answer = $this->transport($http)->postJson('/order', '{"x":1}');

        $this->assertSame('Store unavailable', $answer['error']);
        $this->assertSame(['POST g1.test'], $http->hits);
    }

    public function testALedgerSubmitNeverWalksOnA503(): void
    {
        $http = new StatusScript([[503, self::STORE_DOWN], [200, '{"$summary":{"commit":1},"$umid":"U"}']]);

        try {
            $this->transport($http)->submit(CanonicalJson::object()->set('x', 1));
            $this->fail('a 503 from the first node was read as a commit');
        } catch (VarnirException) {
        }
        $this->assertSame(['POST g1.test'], $http->hits);
    }
}
