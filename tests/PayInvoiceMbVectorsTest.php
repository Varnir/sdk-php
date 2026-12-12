<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\CheckedHttpClient;
use Varnir\Client;
use Varnir\Invoices;
use Varnir\Keys;
use Varnir\TagFreeSwitch;
use Varnir\TransferProposal;
use Varnir\Transport;
use Varnir\VarnirException;

/**
 * A tenancy member's invoice payment with tag-free tenancy fees on (M-B,
 * the held-fee decision for policy members) against `pay-invoice-mb.json`: the shared vectors
 * generated from the TypeScript SDK (copied in by copy-vectors.sh, never edited). The approval check with
 * `tagFreeOn`, the fail-closed switch read, the stored proposal's `invoice` and `tenantFee`, and the confirm of a
 * `payinvoice` proposal (its bytes, `$o` order and refusals) must match exactly.
 */
final class PayInvoiceMbVectorsTest extends TestCase
{
    /** Exact counts, so a regenerated or truncated file cannot silently shrink the suite. */
    private const COUNTS = ['approvals' => 15, 'switchReads' => 17, 'proposals' => 8, 'confirms' => 14];

    /** @return array<string, mixed> */
    private static function all(): array
    {
        $path = __DIR__ . '/vectors/pay-invoice-mb.json';
        self::assertFileExists($path, 'run ./copy-vectors.sh first');

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    private static function cases(string $group): iterable
    {
        $cases = self::all()[$group];
        self::assertCount(self::COUNTS[$group], $cases, "{$group}: every vector is driven; change the count only with the vectors");
        foreach ($cases as $case) {
            yield (string) $case['name'] => [$case];
        }
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function approvals(): iterable
    {
        return self::cases('approvals');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function switchReads(): iterable
    {
        return self::cases('switchReads');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function proposals(): iterable
    {
        return self::cases('proposals');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function confirms(): iterable
    {
        return self::cases('confirms');
    }

    protected function tearDown(): void
    {
        TagFreeSwitch::clearCache();
    }

    public function testEveryGroupIsDriven(): void
    {
        $all = self::all();
        self::assertSame(['context', ...array_keys(self::COUNTS)], array_keys($all));
        foreach (self::COUNTS as $group => $count) {
            self::assertCount($count, $all[$group], $group);
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('approvals')]
    public function testApprovals(array $case): void
    {
        self::assertSame(
            $case['expected'],
            Invoices::payApprovalProblem(
                $case['payerDoc'],
                $case['key'],
                $case['give'],
                $case['tagged'],
                $case['tenancyInvoice'],
                (bool) ($case['tagFreeOn'] ?? false),
            ),
        );
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('switchReads')]
    public function testSwitchReads(array $case): void
    {
        $nodes = new SwitchNodes($case['replies'], $case['body']);
        $on = TagFreeSwitch::readOnFromNodes(new Transport($case['nodes'], http: $nodes), $case['cryptoTransferId'], true);
        self::assertSame($case['expected'], $on);
        $asked = $nodes->asked;
        sort($asked);
        self::assertSame($case['asked'], $asked);
        self::assertSame([], $nodes->badBodies);
    }

    public function testSwitchReadsAreCachedUnlessFresh(): void
    {
        $on = self::all()['switchReads'][0];
        self::assertSame('all-four-on', $on['name']);
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $nodes = new SwitchNodes($on['replies'], $on['body']);
        $transport = new Transport($on['nodes'], http: $nodes);
        $read = static fn (bool $fresh): bool => TagFreeSwitch::readOnFromNodes($transport, $on['cryptoTransferId'], $fresh, $clock);

        self::assertTrue($read(false));
        self::assertTrue($read(false));
        self::assertCount(4, $nodes->asked, 'the second read is the cached answer');
        self::assertTrue($read(true));
        self::assertCount(8, $nodes->asked, 'fresh asks the nodes again');
        $now += TagFreeSwitch::CACHE_SECONDS + 1;
        self::assertTrue($read(false));
        self::assertCount(12, $nodes->asked, 'an expired answer is read again');

        // No node answered: OFF, cached 30 s only.
        $down = new SwitchNodes([], $on['body']);
        $downTransport = new Transport(['https://d1.test'], http: $down);
        $readDown = static fn (): bool => TagFreeSwitch::readOnFromNodes($downTransport, $on['cryptoTransferId'], false, $clock);
        self::assertFalse($readDown());
        self::assertFalse($readDown());
        self::assertCount(1, $down->asked, 'a failed read is cached');
        $now += TagFreeSwitch::FAILED_CACHE_SECONDS + 1;
        self::assertFalse($readDown());
        self::assertCount(2, $down->asked, 'a failed read is cached 30 s only');
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('proposals')]
    public function testProposals(array $case): void
    {
        $p = TransferProposal::fromStream($case['id'], $case['doc']);
        self::assertNotNull($p);
        self::assertSame($case['expected'], [
            'entry' => $p->entry,
            'recipient' => $p->recipient,
            'invoice' => $p->invoice,
            'tenantFee' => $p->tenantFee,
        ]);
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('confirms')]
    public function testConfirms(array $case): void
    {
        $ctx = self::all()['context'];
        [, $onWire] = Keys::onWirePublicKey($ctx['publicKey']);
        $gateway = new ConfirmGateway([
            $case['proposalId'] => $case['proposal'],
            $ctx['identity'] . '%3Astream' => ['authorities' => [['public' => $onWire, 'type' => 'secp256k1', 'stake' => 100]]],
            $ctx['identity'] => ['restrictions' => new \stdClass()],
        ]);
        $client = Client::create(
            identity: $ctx['identity'],
            privateKey: $ctx['privateKey'],
            nodes: ['https://l1.test', 'https://l2.test'],
            gateways: ['https://gateway.test'],
            transferContract: $ctx['cryptoTransfer'],
            namespace: $ctx['namespace'],
            http: $gateway,
            nodeReadQuorum: 2,
        );
        // The agreed invoice reads: a document, "unreadable", or not found.
        $streams = $case['streams'] ?? [];
        InvoiceWorld::tune($client, ['nodeReadStandIn' => static function (array $ids) use ($streams): array {
            $out = [];
            foreach ($ids as $id) {
                $out[$id] = match (true) {
                    !array_key_exists($id, $streams) => ['ok' => true, 'doc' => null],
                    $streams[$id] === 'unreadable' => ['ok' => false, 'reason' => 'no quorum of nodes answered'],
                    default => ['ok' => true, 'doc' => $streams[$id]],
                };
            }

            return $out;
        }]);

        $expected = $case['expected'];
        if (($expected['error'] ?? null) !== null) {
            try {
                $client->confirmTransfer($case['proposalId']);
                self::fail('refused');
            } catch (VarnirException $e) {
                self::assertSame($expected['error']['code'], $e->errorCode->value);
                self::assertSame($expected['error']['code'] . ': ' . $expected['error']['message'], $e->getMessage());
            }
            self::assertSame([], $gateway->posted, 'nothing is signed');

            return;
        }
        $client->confirmTransfer($case['proposalId']);
        self::assertCount(1, $gateway->posted);
        $tx = json_decode($gateway->posted[0], true, 512, JSON_THROW_ON_ERROR)['$tx'];
        self::assertIsInt($tx['$expire']);
        unset($tx['$expire']);
        self::assertEquals($expected['tx'], $tx);
        // Key order is the signed bytes' order: $o names its outputs as the reference does.
        self::assertSame(array_keys($expected['tx']['$o']), array_keys($tx['$o']));
    }
}

/** POST <node>/a/stream answered from a switch-read vector's replies ("down", or absent, is no answer). */
final class SwitchNodes implements CheckedHttpClient
{
    /** @var list<string> */
    public array $asked = [];

    /** @var list<string> */
    public array $badBodies = [];

    /**
     * @param array<string, mixed> $replies
     * @param array<string, mixed>|null $body the request body every node must be sent (null: none is asked)
     */
    public function __construct(private array $replies, private ?array $body)
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        return $this->sendChecked($method, $url, $body, $headers)['body'] ?? null;
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        if ($method !== 'POST' || json_decode((string) $body, true) !== $this->body) {
            $this->badBodies[] = "{$method} {$url} {$body}";
        }
        $this->asked[] = $url;
        $parts = parse_url($url);
        $reply = $this->replies[($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '')] ?? null;

        return is_array($reply) ? ['status' => (int) $reply['status'], 'body' => (string) $reply['body']] : null;
    }
}

/** The gateway for a confirm: the proposal, this client's key listing and the identity; records every submit. */
final class ConfirmGateway implements CheckedHttpClient
{
    /** @var list<string> */
    public array $posted = [];

    /** @param array<string, mixed> $docs id (as in the URL) => document */
    public function __construct(private array $docs)
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        return $this->sendChecked($method, $url, $body, $headers)['body'] ?? null;
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
        if ($method === 'POST' && $body !== null && str_contains($body, '$tx')) {
            $this->posted[] = $body;

            return ['status' => 200, 'body' => json_encode(['$umid' => str_repeat('cd', 32), '$summary' => ['commit' => 1]])];
        }
        if ($method === 'GET' && str_starts_with($path, '/console/stream/')) {
            $id = substr($path, strlen('/console/stream/'));
            if (isset($this->docs[$id])) {
                return ['status' => 200, 'body' => (string) json_encode($this->docs[$id], JSON_UNESCAPED_SLASHES)];
            }

            return ['status' => 404, 'body' => '{}'];
        }
        throw new \LogicException("unexpected request {$method} {$url}");
    }
}
