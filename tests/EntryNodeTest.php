<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\CanonicalJson;
use PHPUnit\Framework\TestCase;
use Varnir\CheckedHttpClient;
use Varnir\EntryNode;
use Varnir\ErrorCode;
use Varnir\Transport;
use Varnir\VarnirException;

/**
 * Answers every POST with the next scripted reply, recording the host asked.
 * A reply is `null` (no answer), or a commit/refusal.
 */
final class EntryStub implements CheckedHttpClient
{
    /** @var list<string> */
    public array $hosts = [];

    /** @param list<array{commit?: int, errors?: list<string>}|null> $replies */
    public function __construct(private array $replies)
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        $r = $this->sendChecked($method, $url, $body, $headers);

        return $r === null ? null : $r['body'];
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        $this->hosts[] = (string) parse_url($url, PHP_URL_HOST);
        $reply = array_shift($this->replies);
        if ($reply === null) {
            return null;
        }

        return ['status' => 200, 'body' => (string) json_encode([
            '$umid' => 'u1',
            '$summary' => ['commit' => $reply['commit'] ?? 1, 'errors' => $reply['errors'] ?? []],
        ])];
    }
}

/**
 * The entry-node rules: rendezvous hashing over node POSITIONS (the same
 * vectors the TypeScript SDK and the tenant gateway check), and the
 * lock-refusal retry of sending at that entry node.
 */
final class EntryNodeTest extends TestCase
{
    private const NODES = [
        'https://node1-testnet.varnir.site',
        'https://node2-testnet.varnir.site',
        'https://node3-testnet.varnir.site',
        'https://node4-testnet.varnir.site',
    ];

    /** Shared with the tenant gateway's test/entry-node.test.ts: label char repeated 64 times -> node positions. */
    private const VECTORS = ['a' => [2, 0, 1, 3], 'b' => [3, 1, 2, 0], 'c' => [0, 1, 3, 2], 'd' => [1, 3, 2, 0], 'e' => [0, 3, 1, 2]];

    public function testRendezvousOrderMatchesTheSharedVectors(): void
    {
        foreach (self::VECTORS as $char => $positions) {
            $expected = array_map(static fn (int $p): string => self::NODES[$p], $positions);
            self::assertSame($expected, EntryNode::order(self::NODES, str_repeat($char, 64)), "label {$char}");
        }
    }

    public function testTheLabelIsLowerCased(): void
    {
        self::assertSame(str_repeat('c', 64), EntryNode::tenantLabel(strtoupper(str_repeat('c', 64))));
        self::assertSame(
            EntryNode::order(self::NODES, str_repeat('c', 64)),
            EntryNode::order(self::NODES, EntryNode::tenantLabel(str_repeat('C', 64)))
        );
    }

    public function testLockRefusalAndRetryDelay(): void
    {
        self::assertTrue(EntryNode::isLockRefusal('1301: Busy Locks on stream x'));
        self::assertTrue(EntryNode::isLockRefusal('peer said IBL01'));
        self::assertFalse(EntryNode::isLockRefusal('balance too low'));
        // doubling from the base, jittered to 50-100%
        self::assertSame(125, EntryNode::lockRetryDelayMs(1, 250, 0.0));
        self::assertSame(250, EntryNode::lockRetryDelayMs(1, 250, 1.0));
        self::assertSame(500, EntryNode::lockRetryDelayMs(3, 250, 0.0));
        self::assertSame(1000, EntryNode::lockRetryDelayMs(3, 250, 1.0));
    }

    private function envelope(): \Activeledger\JsonObject
    {
        return CanonicalJson::object()->set('$sigs', CanonicalJson::object())->set('$tx', CanonicalJson::object()->set('$entry', 'transfer'));
    }

    private function nodes(EntryStub $stub): Transport
    {
        return new Transport(self::NODES, http: $stub);
    }

    public function testSendsToTheLabelsNodeFirstAndFailsOverInItsOrder(): void
    {
        $label = str_repeat('c', 64);
        $order = EntryNode::order(self::NODES, $label);
        // First two nodes in the label's order do not answer; the third commits.
        $stub = new EntryStub([null, null, ['commit' => 1]]);

        $result = $this->nodes($stub)->submitEnvelopeAtEntry($this->envelope(), $label);

        self::assertSame('u1', $result['umid']);
        self::assertSame(
            array_map(static fn (string $u): string => (string) parse_url($u, PHP_URL_HOST), array_slice($order, 0, 3)),
            $stub->hosts
        );
    }

    public function testLockRefusalIsRetriedWithTheSameBytesThenSucceeds(): void
    {
        $stub = new EntryStub([
            ['commit' => 0, 'errors' => ['Busy Locks']],
            ['commit' => 0, 'errors' => ['1301 IBL01']],
            ['commit' => 1],
        ]);
        $waits = [];

        $result = $this->nodes($stub)->submitEnvelopeAtEntry(
            $this->envelope(),
            str_repeat('c', 64),
            sleepMs: static function (int $ms) use (&$waits): void {
                $waits[] = $ms;
            },
            random: static fn (): float => 0.0,
        );

        self::assertSame('u1', $result['umid']);
        self::assertCount(3, $stub->hosts);
        self::assertSame([125, 250], $waits, 'doubling, jittered');
    }

    public function testLockRefusalIsThrownAfterTheLastAttempt(): void
    {
        $stub = new EntryStub(array_fill(0, 4, ['commit' => 0, 'errors' => ['Busy Locks']]));

        try {
            $this->nodes($stub)->submitEnvelopeAtEntry(
                $this->envelope(),
                str_repeat('c', 64),
                sleepMs: static function (int $ms): void {
                },
            );
            self::fail('expected the lock refusal');
        } catch (VarnirException $e) {
            self::assertStringContainsString('Busy Locks', $e->getMessage());
        }
        self::assertCount(4, $stub->hosts, 'four sends in all');
    }

    public function testOtherRefusalsAreNotRetried(): void
    {
        $stub = new EntryStub([['commit' => 0, 'errors' => ['balance too low']], ['commit' => 1]]);

        try {
            $this->nodes($stub)->submitEnvelopeAtEntry($this->envelope(), str_repeat('c', 64));
            self::fail('expected a refusal');
        } catch (VarnirException $e) {
            self::assertSame(ErrorCode::InsufficientBalance, $e->errorCode);
        }
        self::assertCount(1, $stub->hosts);
    }

    /** A resend that meets "Transaction Exists" may have committed the first time: never a clean refusal. */
    public function testTransactionExistsOnAResendIsAnUnknownOutcome(): void
    {
        $stub = new EntryStub([
            ['commit' => 0, 'errors' => ['Busy Locks']],
            ['commit' => 0, 'errors' => ['Transaction Exists']],
        ]);

        try {
            $this->nodes($stub)->submitEnvelopeAtEntry(
                $this->envelope(),
                str_repeat('c', 64),
                sleepMs: static function (int $ms): void {
                },
            );
            self::fail('expected a refusal');
        } catch (VarnirException $e) {
            self::assertTrue($e->afterTransportFailure);
            self::assertStringContainsString('Transaction Exists', $e->getMessage());
        }
    }

    public function testTransactionExistsOnTheFirstSendIsAnUnknownOutcomeToo(): void
    {
        $stub = new EntryStub([['commit' => 0, 'errors' => ['Transaction Exists']]]);

        try {
            $this->nodes($stub)->submitEnvelopeAtEntry($this->envelope(), str_repeat('c', 64));
            self::fail('expected a refusal');
        } catch (VarnirException $e) {
            self::assertTrue($e->afterTransportFailure);
        }
    }

    /** A refusal that follows a lost reply is never retried: the first node may have committed. */
    public function testARefusalAfterATransportFailureIsNotRetried(): void
    {
        $stub = new EntryStub([null, ['commit' => 0, 'errors' => ['Busy Locks']], ['commit' => 1]]);

        try {
            $this->nodes($stub)->submitEnvelopeAtEntry($this->envelope(), str_repeat('c', 64));
            self::fail('expected a refusal');
        } catch (VarnirException $e) {
            self::assertTrue($e->afterTransportFailure);
        }
        self::assertCount(2, $stub->hosts);
    }
}
