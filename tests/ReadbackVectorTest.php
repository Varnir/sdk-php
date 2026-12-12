<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\Client;
use Varnir\ErrorCode;
use Varnir\HttpClient;
use Varnir\Keys;
use Varnir\VarnirException;

/**
 * Cross-language conformance for read-after-write: reading back the streams a
 * committed transaction created, through lagging and failing gateways.
 *
 * `tests/vectors/readback.json` is generated FROM `@varnir/chain-client` by
 * `generate-readback.ts`, and copied in by
 * `copy-vectors.sh`. Answers go through the HttpClient seam, so the real
 * gateway walk runs: a `transport` answer is a null (no response) and the
 * walk moves to the next gateway. A stream that never appears must be
 * OutcomeUnknown carrying the committed umid - never NotFound, which a caller
 * reads as "nothing happened" and resends.
 */
final class ReadbackVectorTest extends TestCase
{
    protected function setUp(): void
    {
        $this->setDelays([0, 0, 0, 0, 0]);
    }

    protected function tearDown(): void
    {
        $this->setDelays([250, 500, 1000, 2000, 4000]);
    }

    /** @param list<int> $delays */
    private function setDelays(array $delays): void
    {
        (new \ReflectionProperty(Client::class, 'createdStreamRetryDelaysMs'))->setValue(null, $delays);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function cases(): iterable
    {
        $raw = file_get_contents(__DIR__ . '/vectors/readback.json');
        self::assertIsString($raw, 'tests/vectors/readback.json missing - run ./copy-vectors.sh');
        $vectors = json_decode($raw, true);
        foreach ($vectors['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('cases')]
    public function testReadbackMatchesTheReference(array $case): void
    {
        $own = Keys::generateKey(Keys::SECP256K1);
        $http = new ReadbackGateways($case);
        $client = Client::create(
            identity: $own->identity(),
            privateKey: $own->privateKey,
            nodes: ['http://node.invalid'],
            transferContract: 'transfercontract',
            gateways: array_map(static fn (int $i): string => "http://gate{$i}.invalid", range(0, $case['gateways'] - 1)),
            http: $http,
        );
        $expected = $case['expected'];

        $result = null;
        $error = null;
        try {
            $result = $client->transferOnLedger('niles', str_repeat('f', 64), '1.5');
        } catch (VarnirException $e) {
            $error = $e;
        }

        if ($expected['outcome'] === 'OUTCOME_UNKNOWN') {
            self::assertNull($result, 'an unknown outcome must not read as a settled transfer');
            self::assertNotNull($error);
            self::assertSame(ErrorCode::OutcomeUnknown, $error->errorCode);
            self::assertSame($expected['committedUmid'], $error->committedUmid);
            self::assertFalse($error->retryable);
        } else {
            self::assertNull($error, (string) $error?->getMessage());
            self::assertSame($expected['outcome'] === 'held', $result->held);
            self::assertSame($expected['proposalId'] ?? null, $result->proposal?->id);
        }
        foreach ($expected['reads'] as $id => $count) {
            self::assertCount($count, $http->readGateways[$id] ?? [], "reads of {$id}");
        }
        foreach ($expected['readGateways'] as $id => $gateways) {
            self::assertSame($gateways, $http->readGateways[$id] ?? [], "gateways of {$id}");
        }
        self::assertSame(1, $http->sent, 'exactly one transaction, never a resend');
    }
}

/** Answers each stream read from that stream's queue, whichever gateway is asked. */
final class ReadbackGateways implements HttpClient
{
    /** @var array<string, list<int>> */
    public array $readGateways = [];
    public int $sent = 0;
    /** @var array<string, list<array<string, mixed>>> */
    private array $queues;

    /** @param array<string, mixed> $case */
    public function __construct(private readonly array $case)
    {
        $this->queues = $case['answers'];
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        if ($method === 'POST' && $body !== null && str_contains($body, '$tx')) {
            $this->sent++;

            return (string) json_encode([
                '$umid' => $this->case['umid'],
                '$summary' => ['commit' => 1],
                '$streams' => ['new' => array_map(static fn (string $id): array => ['id' => $id], $this->case['created'])],
            ]);
        }
        if (preg_match('#^http://gate(\d)\.invalid/console/stream/([^/?]+)$#', $url, $m) === 1) {
            $id = $m[2];
            $this->readGateways[$id][] = (int) $m[1];
            $queue = $this->queues[$id] ?? [['kind' => 'notFound']];
            $answer = count($queue) > 1 ? array_shift($this->queues[$id]) : $queue[0];

            return match ($answer['kind']) {
                'transport' => null,
                'doc' => (string) json_encode($answer['body']),
                default => '{"error":"Stream not found"}',
            };
        }

        return '{"tokens":{}}';
    }
}
