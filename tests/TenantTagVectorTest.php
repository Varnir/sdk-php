<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\CanonicalJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\CheckedHttpClient;
use Varnir\NodeRead;
use Varnir\TenantTag;
use Varnir\Transport;
use Varnir\VarnirException;

/**
 * Answers `POST /a/stream` for four nodes from a vector's scripted `answers`:
 * `body` (a status and a JSON body), `raw` (a status and the exact response text), `transport` (connection refused) or
 * `timeout` (never answers). Both end as a null here: the reference ran the
 * timeout with a 20 ms wait, and this stub has no clock to wait on.
 */
final class ScriptedNodes implements CheckedHttpClient
{
    /** @var list<string> the body each node was sent, in node order */
    public array $requests = [];

    /** @var list<array<string, string>> the headers of each request */
    public array $headers = [];

    /** @var list<int> the 1-based node each request went to, in order sent */
    public array $hostsAsked = [];

    /** @param list<array{kind: string, status?: int, body?: mixed, text?: string}> $answers */
    public function __construct(private readonly array $answers)
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        $r = $this->sendChecked($method, $url, $body, $headers);

        return $r === null ? null : $r['body'];
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        if ($method !== 'POST' || !str_ends_with($url, '/a/stream')) {
            throw new \LogicException("unexpected request {$method} {$url}");
        }
        $this->requests[] = (string) $body;
        $this->headers[] = $headers;
        $index = (int) preg_replace('/\D/', '', (string) parse_url($url, PHP_URL_HOST)) - 1;
        $this->hostsAsked[] = $index + 1;
        $answer = $this->answers[$index];
        if ($answer['kind'] === 'raw') {
            // The response text byte for byte: key order, `1.0`, `1e0` and `1e999` survive.
            return ['status' => $answer['status'], 'body' => $answer['text']];
        }
        if ($answer['kind'] !== 'body') {
            return null;
        }

        return ['status' => $answer['status'] ?? 200, 'body' => json_encode($answer['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];
    }
}

/**
 * Cross-language conformance for the tenant-tagged transfer builder and the
 * quorum node read: this SDK must reach the same bytes, the same refusal code
 * and the same agreed document as the TypeScript reference.
 *
 * `tests/vectors/tenant-tag.json` is generated FROM `@varnir/chain-client` by
 * `generate-tenant-tag.ts` and copied in by
 * `copy-vectors.sh`.
 */
final class TenantTagVectorTest extends TestCase
{
    /** Exact counts, so a regenerated or truncated file cannot silently shrink the suite. */
    private const NODE_READ_CASES = 69;

    private const STRICT_NODE_READ_CASES = 49;

    private const SINGLE_NODE_READ_CASES = 20;

    private const BUILD_CASES = 28;

    /** @return array{nodeReads: list<array<string, mixed>>, builds: list<array<string, mixed>>} */
    private static function vectors(): array
    {
        $path = __DIR__ . '/vectors/tenant-tag.json';
        $raw = @file_get_contents($path);
        self::assertNotFalse($raw, "missing {$path} - run copy-vectors.sh first");

        // The file holds a lone surrogate escape, which json_decode refuses; decodeText keeps it, as JSON.parse does.
        return NodeRead::decodeText((string) $raw);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function builds(): iterable
    {
        $cases = self::vectors()['builds'];
        self::assertCount(self::BUILD_CASES, $cases, 'every build vector is driven: change the count only with the vectors');
        foreach ($cases as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function nodeReads(): iterable
    {
        $cases = self::vectors()['nodeReads'];
        self::assertCount(self::NODE_READ_CASES, $cases, 'every node-read vector is driven: change the count only with the vectors');
        $quorums = array_count_values(array_map(static fn (array $c): string => $c['quorum'] === 1 ? 'single' : 'strict', $cases));
        self::assertSame(self::STRICT_NODE_READ_CASES, $quorums['strict'] ?? 0, 'strict (quorum >= 2) node-read vectors');
        self::assertSame(self::SINGLE_NODE_READ_CASES, $quorums['single'] ?? 0, 'single-node (quorum 1) node-read vectors');
        foreach ($cases as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('builds')]
    public function testBuilderMatchesTypeScript(array $case): void
    {
        $in = $case['input'];
        $expected = $case['expected'];

        $build = static fn (): \Varnir\MembershipTransfer => TenantTag::buildMembershipTransfer(
            cryptoTransferId: $in['cryptoTransferId'],
            namespace: $in['namespace'],
            from: $in['from'],
            to: $in['to'],
            network: $in['network'],
            token: $in['token'],
            amount: $in['amount'],
            tenantId: $in['tenantId'],
            master: $in['master'],
            parent: $in['parent'] ?? null,
            senderState: $in['senderState'],
            expire: $in['expire'],
            nowMs: $in['now'],
            ownerExtra: $in['ownerExtra'] ?? [],
            toExtra: $in['toExtra'] ?? [],
        );

        if (isset($expected['error'])) {
            try {
                $build();
                self::fail("{$case['name']}: expected {$expected['error']}, built a transaction");
            } catch (VarnirException $e) {
                self::assertSame($expected['error'], $e->errorCode->value, $case['name']);
            }

            return;
        }

        $built = $build();
        // The signed bytes: insertion order is part of them.
        self::assertSame(CanonicalJson::encode($expected['tx']), CanonicalJson::encode($built->tx), "{$case['name']}: tx bytes");
        self::assertSame($expected['canonicalTx'], NodeRead::canonicalJson($built->tx), "{$case['name']}: canonicalTx");
        self::assertSame($expected['shardId'], $built->shardId, "{$case['name']}: shardId");
        self::assertEquals($expected['quote'], $built->quote, "{$case['name']}: quote");
        self::assertSame($expected['entryLabel'], $built->entryLabel, "{$case['name']}: entryLabel");
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('nodeReads')]
    public function testNodeReadQuorumMatchesTypeScript(array $case): void
    {
        $stub = new ScriptedNodes($case['answers']);
        $nodes = new Transport(
            array_map(static fn (int $n): string => "https://node{$n}.invalid", [1, 2, 3, 4]),
            http: $stub,
        );

        $result = NodeRead::read($nodes, $case['ids'], $case['quorum']);

        if (isset($case['expected']['requests'])) {
            // Single-node mode: the exact ordered requests; nodes not listed must not be asked.
            $want = $case['expected']['requests'];
            self::assertCount(count($want), $stub->requests, "{$case['name']}: number of requests");
            foreach ($want as $k => $req) {
                self::assertSame($req['node'], $stub->hostsAsked[$k], "{$case['name']}: node asked #{$k}");
                self::assertEquals($req['body'], json_decode($stub->requests[$k], true), "{$case['name']}: request body #{$k}");
            }
        } else {
            self::assertCount(4, $stub->requests, 'one request per node');
            foreach ($stub->requests as $sent) {
                self::assertEquals($case['expected']['requestBody'], json_decode($sent, true), "{$case['name']}: request body");
            }
        }
        self::assertNotEmpty($case['expected']['result'], "{$case['name']}: a case that expects nothing proves nothing");
        foreach ($case['expected']['result'] as $id => $want) {
            self::assertArrayHasKey($id, $result, $case['name']);
            self::assertSame($want['ok'], $result[$id]['ok'], "{$case['name']}: ok");
            if ($want['ok']) {
                self::assertSame(
                    $want['doc'] === null ? null : NodeRead::canonicalJson($want['doc']),
                    ($result[$id]['doc'] ?? null) === null ? null : NodeRead::canonicalJson($result[$id]['doc']),
                    "{$case['name']}: agreed document"
                );
            } else {
                self::assertNotEmpty($result[$id]['reason'] ?? '', "{$case['name']}: a failed read says why");
            }
        }
    }

    /** The Cloudflare gotcha: a request with no User-Agent is refused (403, error code 1010). */
    public function testNodeReadsSendAUserAgent(): void
    {
        $answers = array_fill(0, 4, ['kind' => 'body', 'status' => 200, 'body' => []]);
        $stub = new ScriptedNodes($answers);
        $nodes = new Transport(
            array_map(static fn (int $n): string => "https://node{$n}.invalid", [1, 2, 3, 4]),
            http: $stub,
        );

        NodeRead::read($nodes, [str_repeat('a', 64)], 2);

        self::assertCount(4, $stub->headers);
        foreach ($stub->headers as $headers) {
            $lower = array_change_key_case($headers, CASE_LOWER);
            self::assertStringStartsWith('varnir-sdk-php/', $lower['user-agent'] ?? '');
            self::assertSame('application/json', $lower['content-type'] ?? null);
        }
    }

    public function testNodeReadRefusesNonBareIdsAndWeakQuorum(): void
    {
        $nodes = new Transport(['https://node1.invalid'], http: new ScriptedNodes([['kind' => 'transport']]));
        foreach (['abc:volatile', 'abc:stream', ''] as $bad) {
            try {
                NodeRead::read($nodes, [$bad]);
                self::fail("accepted id '{$bad}'");
            } catch (VarnirException $e) {
                self::assertSame('VALIDATION', $e->errorCode->value);
            }
        }
        $this->expectException(VarnirException::class);
        NodeRead::read($nodes, [str_repeat('a', 64)], 0);
    }

    /** An empty object and an empty list are different documents; a node must not be able to swap one for the other. */
    public function testEmptyObjectAndEmptyListDoNotAgree(): void
    {
        $id = str_repeat('b', 64);
        $doc = static fn (string $extra): string => '[{"_id":"' . $id . '","_rev":"1-a","x":' . $extra . '}]';
        $answers = [];
        foreach ([$doc('{}'), $doc('{}'), $doc('[]'), $doc('[]')] as $body) {
            $answers[] = $body;
        }
        $http = new class ($answers) implements CheckedHttpClient {
            private int $i = 0;

            /** @param list<string> $bodies */
            public function __construct(private readonly array $bodies)
            {
            }

            public function send(string $method, string $url, ?string $body, array $headers): ?string
            {
                return $this->bodies[$this->i++];
            }

            public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
            {
                return ['status' => 200, 'body' => $this->bodies[$this->i++]];
            }
        };
        $nodes = new Transport(array_map(static fn (int $n): string => "https://node{$n}.invalid", [1, 2, 3, 4]), http: $http);

        $result = NodeRead::read($nodes, [$id], 2);

        self::assertFalse($result[$id]['ok'], 'a 2-2 split between {} and [] is a tie, not an agreement');
    }

    public function testTagFreeFeeVectorsMatchTypeScript(): void
    {
        $v = self::vectors();
        self::assertCount(28, $v['identityTenancy']);
        self::assertCount(8, $v['switchOffRefusals']);
        self::assertCount(7, $v['escrowShards']);
        self::assertCount(13, $v['feeShapes']);
        $tagged = 0;
        foreach ($v['identityTenancy'] as $c) {
            $i = $c['input'];
            self::assertSame($c['expected']['membershipTenancyId'], TenantTag::membershipTenancyId($i['senderState']), $c['name']);
            $got = TenantTag::identityTenancy($i['senderId'], $i['senderState'], $i['master'], $i['parent'] ?? null);
            self::assertSame($c['expected']['tenantId'], $got, $c['name']);
            $tagged += $got !== null ? 1 : 0;
        }
        self::assertSame(4, $tagged);
        foreach ($v['switchOffRefusals'] as $c) {
            self::assertSame($c['expected'], TenantTag::isSwitchOffTagRefusal($c['message']), $c['message']);
        }
        foreach ($v['escrowShards'] as $c) {
            self::assertSame($c['expected'], TenantTag::proposalEscrowShard($c['proposal']), $c['name']);
        }
        $refused = 0;
        foreach ($v['feeShapes'] as $c) {
            $build = null;
            foreach ($v['builds'] as $b) {
                if ($b['name'] === $c['build']) {
                    $build = $b;
                }
            }
            $in = $build['input'];
            $built = TenantTag::buildMembershipTransfer(
                cryptoTransferId: $in['cryptoTransferId'],
                namespace: $in['namespace'],
                from: $in['from'],
                to: $in['to'],
                network: $in['network'],
                token: $in['token'],
                amount: $in['amount'],
                tenantId: $in['tenantId'],
                master: $in['master'],
                parent: $in['parent'] ?? null,
                senderState: $in['senderState'],
                expire: $in['expire'],
                nowMs: $in['now'],
                ownerExtra: $in['ownerExtra'] ?? [],
                toExtra: $in['toExtra'] ?? [],
            );
            try {
                $shaped = TenantTag::feeBoundShape($built->tx, $c['quoteFee'], $c['maxFee'] ?? null);
            } catch (VarnirException $e) {
                self::assertSame($c['expected']['error'], $e->errorCode->value, $c['name']);
                $refused++;
                continue;
            }
            self::assertSame(CanonicalJson::encode($c['expected']['tx']), CanonicalJson::encode($shaped), "{$c['name']}: tx bytes");
            self::assertSame($c['expected']['canonicalTx'], NodeRead::canonicalJson($shaped), "{$c['name']}: canonicalTx");
        }
        self::assertSame(2, $refused);
    }

    public function testAProposalReadsItsEscrowedFeeShardForTheConfirm(): void
    {
        $shard = str_repeat('5', 64);
        $doc = ['requiresTreasury' => true, 'umid' => 'u', 'request' => [], 'entry' => 'transfer', 'recipient' => ['stream' => str_repeat('c', 64)]];
        self::assertSame($shard, \Varnir\TransferProposal::fromStream('p', $doc + ['tenantFee' => ['state' => 'held', 'shard' => $shard]])->tenantFeeShard);
        self::assertNull(\Varnir\TransferProposal::fromStream('p', $doc + ['tenantFee' => ['state' => 'paid', 'shard' => $shard]])->tenantFeeShard);
        self::assertNull(\Varnir\TransferProposal::fromStream('p', $doc)->tenantFeeShard);
    }
}
