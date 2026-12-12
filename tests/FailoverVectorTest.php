<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\CanonicalJson;
use PHPUnit\Framework\TestCase;
use Varnir\Transport;
use Varnir\VarnirException;

/**
 * A transport whose network is a scripted list of answers, one per node -
 * exactly `TransportTest.php`'s own `FakeTransport`, extended to carry the
 * shared failover vectors' three answer kinds.
 *
 * `status` is deliberately unused: `Transport::submitEnvelope` reaches the
 * body through `request()`, which (both the real `file_get_contents` path
 * with `ignore_errors: true`, and a plain `HttpClient`) already returns the
 * body regardless of HTTP status - so a non-2xx status with a valid JSON
 * body is already read as an answer here, with no production change needed
 * for that part; only `answers[]`'s `kind` drives what this fake returns.
 */
final class FailoverTransport extends Transport
{
    private int $index = 0;

    /** @param list<array{kind: string, body?: mixed, status?: int}> $answers */
    public function __construct(private readonly array $answers)
    {
        parent::__construct(array_fill(0, count($answers), 'http://node.invalid'));
    }

    /** How many node requests were made - never more than the reference's. */
    public function calls(): int
    {
        return $this->index;
    }

    protected function request(string $method, string $url, ?string $body, array $headers = []): ?string
    {
        $answer = $this->answers[$this->index++];

        return match ($answer['kind']) {
            'transport' => null,
            'unreadable' => '<html>502</html>',
            default => json_encode($answer['body'], JSON_THROW_ON_ERROR),
        };
    }
}

/**
 * Cross-language conformance for node failover: this SDK's
 * `Transport::submitEnvelope` must reach the same outcome as the TypeScript
 * reference (`sendToAnyNode`) for a scripted sequence of node answers.
 *
 * `tests/vectors/failover.json` is generated FROM `@varnir/chain-client` by
 * `generate-failover.ts`, and copied in by
 * `copy-vectors.sh`. The point of `afterTransportFailure`: a rejection that
 * follows a lost reply may mean an earlier node already committed, so the
 * caller must not treat it as a clean refusal safe to edit and retry.
 */
final class FailoverVectorTest extends TestCase
{
    public function testFailoverMatchesTypeScript(): void
    {
        $path = __DIR__ . '/vectors/failover.json';
        $raw = @file_get_contents($path);
        self::assertNotFalse($raw, "missing {$path} - run copy-vectors.sh first");

        $vectors = json_decode((string) $raw, true, flags: JSON_THROW_ON_ERROR);
        self::assertNotEmpty(
            $vectors['cases'],
            'no cases loaded - a conformance suite that checks zero cases is worse than none'
        );

        foreach ($vectors['cases'] as $case) {
            $name = $case['name'];
            $expected = $case['expected'];
            $transport = new FailoverTransport($case['answers']);
            $envelope = CanonicalJson::object()->set('x', 1);

            if ($expected['outcome'] === 'committed') {
                $result = $transport->submitEnvelope($envelope);
                self::assertSame($expected['umid'], $result['umid'], $name);
                self::assertSame($expected['calls'], $transport->calls(), "{$name} node calls");
                continue;
            }

            try {
                $transport->submitEnvelope($envelope);
                self::fail("{$name}: expected a VarnirException");
            } catch (VarnirException $e) {
                self::assertSame($expected['code'], $e->errorCode->value, "{$name} code");
                if ($expected['outcome'] === 'rejection') {
                    self::assertSame(
                        $expected['afterTransportFailure'],
                        $e->afterTransportFailure,
                        "{$name} afterTransportFailure"
                    );
                    self::assertSame($expected['priorUmid'], $e->priorUmid, "{$name} priorUmid");
                }
            }
            // Exactly as many node requests as the reference: a rejection
            // stops the loop, so its bytes are never replayed to another node.
            self::assertSame($expected['calls'], $transport->calls(), "{$name} node calls");
        }
    }
}
