<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\CheckedHttpClient;
use Varnir\Client;
use Varnir\EntryNode;
use Varnir\ErrorCode;
use Varnir\Keys;
use Varnir\Networks;
use Varnir\TenantTag;
use Varnir\VarnirException;

/**
 * A little ledger for Client::transferOnLedger({tenant}): four nodes that
 * answer `POST /a/stream` from a per-node map of stream documents, a
 * transaction POST that is recorded and committed, and one gateway that is
 * only ever asked for what the test lets it.
 */
final class TenantLedgerStub implements CheckedHttpClient
{
    /** @var array<int, array<string, array<string, mixed>>> node number (1-4) => stream id => document */
    public array $streams = [];

    /** @var list<array{host: string, tx: array<string, mixed>, sigs: array<string, string>}> */
    public array $sent = [];

    /** @var list<string> node reads' request bodies */
    public array $streamReads = [];

    /** @var list<string> every gateway request line */
    public array $gatewayRequests = [];

    /** @var array<string, array<string, mixed>> gateway stream documents, by id */
    public array $gatewayStreams = [];

    /** @var list<array<string, mixed>|\Closure|null> scripted answers to transaction POSTs, in order (null: no answer; a Closure is called for the answer) */
    public array $ledgerReplies = [];

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        $r = $this->sendChecked($method, $url, $body, $headers);

        return $r === null ? null : $r['body'];
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (str_starts_with($host, 'node')) {
            $n = (int) substr($host, 4, 1);
            if (str_ends_with($url, '/a/stream')) {
                $this->streamReads[] = (string) $body;
                $ask = json_decode((string) $body, true)['$streams'];
                $reply = [];
                foreach ($ask as $id) {
                    if (isset($this->streams[$n][$id])) {
                        $reply[] = $this->streams[$n][$id];
                    }
                }

                return ['status' => 200, 'body' => json_encode($reply, JSON_THROW_ON_ERROR)];
            }
            $envelope = json_decode((string) $body, true);
            $this->sent[] = ['host' => $host, 'tx' => $envelope['$tx'], 'sigs' => $envelope['$sigs']];
            if ($this->ledgerReplies !== []) {
                $reply = array_shift($this->ledgerReplies);
                if ($reply instanceof \Closure) {
                    $reply = $reply();
                }
                if ($reply === null) {
                    return null; // no answer: a transport failure
                }

                return ['status' => 200, 'body' => json_encode($reply)];
            }

            return ['status' => 200, 'body' => json_encode(['$umid' => 'umid-tenant', '$summary' => ['commit' => 1, 'errors' => []]])];
        }

        $this->gatewayRequests[] = "{$method} {$url}";
        if (preg_match('#/console/stream/([0-9a-f]+)#', $url, $m) === 1) {
            return ['status' => 200, 'body' => json_encode($this->gatewayStreams[$m[1]] ?? ['notFound' => true])];
        }

        return ['status' => 200, 'body' => '[]']; // the advisory /orders read
    }

    /** Every node holds the same document for $id (and a meta for its umid). */
    public function everywhere(string $id, array $doc): void
    {
        foreach ([1, 2, 3, 4] as $n) {
            $this->streams[$n][$id] = $doc;
            $this->streams[$n]["{$id}:stream"] = ['_id' => "{$id}:stream", '_rev' => '1-m', 'umid' => 'u-' . $id];
        }
    }
}

final class TenantTransferTest extends TestCase
{
    private const TENANT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const PARENT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const RECIPIENT = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const CHAIN = 'niles';

    private string $identity;

    private function client(TenantLedgerStub $stub, bool $fallback = false): Client
    {
        $pair = Keys::generateKey(Keys::SECP256K1);
        $this->identity = $pair->identity();

        return Client::create(
            identity: $pair->identity(),
            privateKey: $pair->privateKey,
            nodes: array_map(static fn (int $n): string => "https://node{$n}.invalid", [1, 2, 3, 4]),
            transferContract: 'transfercontract',
            gateways: ['https://gateway.invalid'],
            http: $stub,
            nodeReadQuorum: 2,
            nodeReadGatewayFallback: $fallback,
        );
    }

    /** @return array<string, mixed> */
    private function master(string $id, array $over = []): array
    {
        return array_replace([
            '_id' => $id,
            '_rev' => '3-a',
            'kind' => 'varnir.tenant',
            'tenantId' => $id,
            'suspended' => false,
            'signing' => ['mode' => 'membership', 'leaseMs' => 2592000000],
            'feeConfig' => ['version' => 2, 'shards' => 4, 'rates' => ['transfer' => ['bps' => 100, 'flat' => '5']]],
        ], $over);
    }

    /** @return array<string, mixed> the member's own stream, holding a live `tm` for $master */
    private function member(array $master, int $expiresInMs = 86_400_000): array
    {
        $now = (int) floor(microtime(true) * 1000);

        return [
            '_id' => $this->identity,
            '_rev' => '9-a',
            'tm' => [
                'h' => TenantTag::tenantMemberHash($master, $this->identity),
                'issued' => $now - 1000,
                'expires' => $now + $expiresInMs,
            ],
        ];
    }

    private function ledger(TenantLedgerStub $stub, ?array $master = null, ?array $member = null): array
    {
        $master ??= $this->master(self::TENANT);
        $stub->everywhere(self::TENANT, $master);
        $stub->everywhere($this->identity, $member ?? $this->member($master));

        return $master;
    }

    public function testTaggedTransferIsBuiltSignedAndSentAtTheTenantsEntryNodeWithoutAGateway(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $this->ledger($stub);

        $result = $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', tenant: ['id' => self::TENANT]);

        self::assertSame('umid-tenant', $result->umid);
        self::assertTrue($result->settled);
        $ledgerCode = Networks::chainConfig(self::CHAIN)->ledgerCode;
        $raw = '1' . str_repeat('0', Networks::chainConfig(self::CHAIN)->nativeDecimals);
        $fee = (string) (intdiv((int) $raw * 100, 10000) + 5); // bps 100 + flat 5
        self::assertNotNull($result->tenant);
        self::assertSame($fee, $result->tenant['quote']['fee']);
        self::assertSame((string) ((int) $raw + (int) $fee), $result->tenant['quote']['total']);
        self::assertSame(TenantTag::shardStreamId(self::TENANT, TenantTag::shardIndex($this->identity, 4)), $result->tenant['shardId']);

        // One signed transaction, signed by this identity alone, at the tenant's entry node.
        self::assertCount(1, $stub->sent);
        $sent = $stub->sent[0];
        self::assertSame([$this->identity], array_keys($sent['sigs']));
        self::assertNotSame('', $sent['sigs'][$this->identity]);
        self::assertSame(
            (string) parse_url(EntryNode::order(array_map(static fn (int $n): string => "https://node{$n}.invalid", [1, 2, 3, 4]), self::TENANT)[0], PHP_URL_HOST),
            $sent['host']
        );
        self::assertSame(['$contract', '$namespace', '$entry', '$i', '$o', '$r', '$expire'], array_keys($sent['tx']));
        $owner = $sent['tx']['$i']['owner'];
        self::assertSame($ledgerCode, $owner['network']);
        self::assertSame($raw, $owner['amount']);
        self::assertSame(['id' => self::TENANT, 'version' => 2, 'maxFee' => $fee], $owner['tenant']);
        self::assertSame(['tenant' => self::TENANT], $sent['tx']['$r']);
        self::assertSame(['$stream' => $result->tenant['shardId']], $sent['tx']['$o']['tenant']);

        // The node reads: one request per node with both ids, then nothing more; no gateway stream read.
        self::assertCount(4, $stub->streamReads);
        self::assertSame(
            ['$streams' => [self::TENANT, self::TENANT . ':stream', $this->identity, $this->identity . ':stream']],
            json_decode($stub->streamReads[0], true)
        );
        self::assertSame([], array_filter($stub->gatewayRequests, static fn (string $r): bool => str_contains($r, '/console/stream/')));
    }

    public function testTaggedTransferCarriesRefAndWalletAfterTheTag(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $this->ledger($stub);
        $wallet = str_repeat('f', 64);

        $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', wallet: $wallet, ref: 'inv-7', tenant: ['id' => self::TENANT]);

        $tx = $stub->sent[0]['tx'];
        self::assertSame(['$stream', 'network', 'token', 'amount', 'tenant', 'ref'], array_keys($tx['$i']['owner']));
        self::assertSame(['$stream' => self::RECIPIENT, 'wallet' => $wallet], $tx['$o']['to']);
    }

    public function testSubTenantReadsItsParentAndTagsBoth(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $parent = $this->master(self::PARENT);
        $sub = $this->master(self::TENANT, ['parentId' => self::PARENT, 'feeConfig' => ['version' => 3, 'shards' => 2, 'rates' => ['transfer' => ['bps' => 50, 'flat' => '0']], 'terms' => ['baseAdjustBps' => 0]]]);
        $stub->everywhere(self::PARENT, $parent);
        $this->ledger($stub, $sub);

        $result = $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', tenant: ['id' => self::TENANT]);

        self::assertArrayHasKey('base', $result->tenant['quote']);
        self::assertArrayHasKey('overlay', $result->tenant['quote']);
        self::assertSame(['tenant' => self::TENANT, 'parent' => self::PARENT], $stub->sent[0]['tx']['$r']);
        self::assertSame(3, $stub->sent[0]['tx']['$i']['owner']['tenant']['version']);
        self::assertSame(2, $stub->sent[0]['tx']['$i']['owner']['tenant']['parentVersion']);
        // It enters at the PARENT's node: the tenant family's root.
        $nodes = array_map(static fn (int $n): string => "https://node{$n}.invalid", [1, 2, 3, 4]);
        self::assertSame((string) parse_url(EntryNode::order($nodes, self::PARENT)[0], PHP_URL_HOST), $stub->sent[0]['host']);
        // The parent was read in a second round, by its own id.
        self::assertSame(['$streams' => [self::PARENT, self::PARENT . ':stream']], json_decode($stub->streamReads[4], true));
    }

    public function testNodesThatDisagreeGiveTenantReadFailedAndNothingIsSentOrAskedOfAGateway(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $master = $this->ledger($stub);
        // 2-2 split on the master's content.
        foreach ([3, 4] as $n) {
            $stub->streams[$n][self::TENANT]['feeConfig']['rates']['transfer']['bps'] = 1;
        }

        try {
            $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', tenant: ['id' => self::TENANT]);
            self::fail('expected TENANT_READ_FAILED');
        } catch (VarnirException $e) {
            self::assertSame(ErrorCode::TenantReadFailed, $e->errorCode);
            self::assertStringContainsString('Could not read the tenant master ' . self::TENANT, $e->getMessage());
        }
        self::assertSame([], $stub->sent);
        self::assertSame([], array_filter($stub->gatewayRequests, static fn (string $r): bool => str_contains($r, '/console/stream/')));
        self::assertNotNull($master);
    }

    public function testAnUnreadableOwnStreamIsTenantReadFailedNeverNotAMember(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $this->ledger($stub);
        foreach ([1, 2, 3, 4] as $n) {
            unset($stub->streams[$n][$this->identity], $stub->streams[$n][$this->identity . ':stream']);
        }

        try {
            $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', tenant: ['id' => self::TENANT]);
            self::fail('expected TENANT_READ_FAILED');
        } catch (VarnirException $e) {
            self::assertSame(ErrorCode::TenantReadFailed, $e->errorCode);
            self::assertStringContainsString("this identity's own stream", $e->getMessage());
        }
        self::assertSame([], $stub->sent);
    }

    public function testMissingTenantMasterIsTenantReadFailed(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $stub->everywhere($this->identity, ['_id' => $this->identity, '_rev' => '1-a']);

        $this->expectException(VarnirException::class);
        $this->expectExceptionMessage('TENANT_READ_FAILED');
        $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', tenant: ['id' => self::TENANT]);
    }

    public function testGatewayFallbackIsUsedOnlyWhenAskedFor(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub, fallback: true);
        $master = $this->master(self::TENANT);
        $this->ledger($stub, $master);
        // The nodes split on the master; the gateway holds the real one.
        foreach ([3, 4] as $n) {
            $stub->streams[$n][self::TENANT]['_rev'] = '3-other';
        }
        $stub->gatewayStreams[self::TENANT] = $master;

        $result = $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', tenant: ['id' => self::TENANT]);

        self::assertSame('umid-tenant', $result->umid);
        self::assertCount(1, array_filter($stub->gatewayRequests, static fn (string $r): bool => str_contains($r, '/console/stream/' . self::TENANT)));
    }

    public function testLiveTenantNeedsItsGatewayAndNothingIsSent(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $this->ledger($stub, $this->master(self::TENANT, ['signing' => ['mode' => 'live']]));

        try {
            $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', tenant: ['id' => self::TENANT]);
            self::fail('expected TENANT_NEEDS_GATEWAY');
        } catch (VarnirException $e) {
            self::assertSame(ErrorCode::TenantNeedsGateway, $e->errorCode);
        }
        self::assertSame([], $stub->sent);
    }

    public function testNoMembershipLeaseARecordPastExpiresIsStillAMember(): void
    {
        // No membership lease (2026-11-30): tm.expires is not read, as the ledger reads it not.
        foreach ([60_000, -86_400_000] as $offset) {
            $stub = new TenantLedgerStub();
            $client = $this->client($stub);
            $master = $this->master(self::TENANT);
            $stub->everywhere(self::TENANT, $master);
            $stub->everywhere($this->identity, $this->member($master, $offset));
            $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', tenant: ['id' => self::TENANT]);
            self::assertCount(1, $stub->sent);
        }
    }

    public function testNoMembershipIsTenantNotMember(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $this->ledger($stub, null, ['_id' => $this->identity, '_rev' => '1-a']);

        try {
            $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', tenant: ['id' => self::TENANT]);
            self::fail('expected TENANT_NOT_MEMBER');
        } catch (VarnirException $e) {
            self::assertSame(ErrorCode::TenantNotMember, $e->errorCode);
        }
    }

    public function testBadTenantArgumentIsValidationBeforeAnyRead(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);

        foreach ([['id' => 'nope'], ['id' => strtoupper(self::TENANT)], ['id' => self::TENANT . "\n"], [], ['id' => self::TENANT, 'x' => 1]] as $bad) {
            try {
                $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', tenant: $bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (VarnirException $e) {
                self::assertSame(ErrorCode::Validation, $e->errorCode);
                self::assertStringContainsString('tenant.id must be the 64-character hex id of the tenant master this identity joined.', $e->getMessage());
            }
        }
        self::assertSame([], $stub->streamReads);
    }

    public function testNodeReadQuorumBelowOneIsRefusedWhenTheClientIsBuilt(): void
    {
        $pair = Keys::generateKey(Keys::SECP256K1);
        foreach ([0, -1] as $q) {
            try {
                Client::create($pair->identity(), $pair->privateKey, ['https://node1.invalid'], nodeReadQuorum: $q);
                self::fail("accepted quorum {$q}");
            } catch (VarnirException $e) {
                self::assertSame(ErrorCode::Validation, $e->errorCode);
                self::assertStringContainsString('at least 1', $e->getMessage());
            }
        }
    }

    public function testAnUntaggedTransferIsUnchanged(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);

        $result = $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');

        self::assertNull($result->tenant);
        // Tag-free fees (B7): the identity's own stream is read (a member would be tagged); it is on no node, so the
        // transfer goes untagged, exactly as before.
        foreach ($stub->streamReads as $body) {
            self::assertSame(['$streams' => [$this->identity, $this->identity . ':stream']], json_decode($body, true));
        }
        self::assertSame(['$contract', '$namespace', '$entry', '$i', '$o', '$expire'], array_keys($stub->sent[0]['tx']));
    }

    /** @return array<string, mixed> */
    private function memberWithM(array $master): array
    {
        $m = $this->member($master);
        $m['tm']['m'] = $master['tenantId'];

        return $m;
    }

    public function testNoTenantAMemberWithNoCapSendsTheTagFreeForm(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $master = $this->master(self::TENANT);
        $this->ledger($stub, $master, $this->memberWithM($master));

        $result = $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');

        self::assertCount(1, $stub->sent);
        $tx = $stub->sent[0]['tx'];
        // No cap: no id and no bound filled in (the ledger refuses a fee above 3% of the amount), no $r.tenant.
        self::assertSame(['version' => 2], $tx['$i']['owner']['tenant']);
        self::assertSame(['$stream' => $result->tenant['shardId']], $tx['$o']['tenant']);
        self::assertArrayNotHasKey('$r', $tx);
    }

    public function testNoTenantACapGoesThroughAsMaxFeeAndBelowTheQuoteIsRefused(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $master = $this->master(self::TENANT);
        $this->ledger($stub, $master, $this->memberWithM($master));
        $raw = '1' . str_repeat('0', Networks::chainConfig(self::CHAIN)->nativeDecimals);
        $fee = (string) (intdiv((int) $raw * 100, 10000) + 5);

        try {
            $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', maxTenantFee: (string) ((int) $fee - 1));
            self::fail('a cap below the quote was signed');
        } catch (VarnirException $e) {
            self::assertSame(ErrorCode::Validation, $e->errorCode);
        }
        self::assertSame([], $stub->sent);

        $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', maxTenantFee: '99999999');
        $tx = $stub->sent[0]['tx'];
        self::assertSame(['id' => self::TENANT, 'version' => 2, 'maxFee' => '99999999'], $tx['$i']['owner']['tenant']);
        self::assertSame(['tenant' => self::TENANT], $tx['$r']);
    }

    public function testNoTenantRevokedOrStoppedSendsUntagged(): void
    {
        foreach ([['suspended' => true], ['revokedBefore' => (int) floor(microtime(true) * 1000)]] as $over) {
            $stub = new TenantLedgerStub();
            $client = $this->client($stub);
            $master = $this->master(self::TENANT, $over);
            $this->ledger($stub, $master, $this->memberWithM($this->master(self::TENANT)));
            $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');
            self::assertArrayNotHasKey('tenant', $stub->sent[0]['tx']['$i']['owner']);
            self::assertArrayNotHasKey('tenant', $stub->sent[0]['tx']['$o']);
        }
    }

    /** @return array<string, mixed> */
    private static function reject(string $message): array
    {
        return ['$umid' => 'umid-x', '$summary' => ['commit' => 0, 'errors' => [$message]]];
    }

    public function testNoTenantASwitchOffRefusalIsSentOnceMoreUntaggedThenRemembered(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $master = $this->master(self::TENANT);
        $this->ledger($stub, $master, $this->memberWithM($master));
        $stub->ledgerReplies = [self::reject('Tenants - a shard named without a tenant id needs tag-free fees (tenantFeeFromIdentity), which are not on')];

        $result = $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');

        self::assertNull($result->tenant);
        self::assertCount(2, $stub->sent);
        self::assertArrayHasKey('tenant', $stub->sent[0]['tx']['$i']['owner']);
        self::assertArrayNotHasKey('tenant', $stub->sent[1]['tx']['$i']['owner']);

        // Remembered for the same tm: the next send goes untagged at once.
        $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');
        self::assertCount(3, $stub->sent);
        self::assertArrayNotHasKey('tenant', $stub->sent[2]['tx']['$i']['owner']);
    }

    public function testNoTenantTheSwitchTurnedOnDuringTheMemoryIsSentTaggedInTheSameCall(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $master = $this->master(self::TENANT);
        $this->ledger($stub, $master, $this->memberWithM($master));
        $stub->ledgerReplies = [self::reject('Tenants - a shard named without a tenant id needs tag-free fees (tenantFeeFromIdentity), which are not on')];
        $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');
        self::assertCount(2, $stub->sent, 'the switch is off: tagged, untagged; remembered');

        // The switch is turned on: the untagged send is refused "name its shard", then sent tagged in the same call.
        $stub->ledgerReplies = [self::reject('Tenants - this identity belongs to a tenancy: name its shard ($o.tenant)')];
        $result = $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');
        self::assertCount(4, $stub->sent);
        self::assertArrayNotHasKey('tenant', $stub->sent[2]['tx']['$o']);
        self::assertArrayHasKey('tenant', $stub->sent[3]['tx']['$o'], 'the in-call retry is tagged');
        self::assertNotNull($result->tenant);

        $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');
        self::assertArrayHasKey('tenant', $stub->sent[4]['tx']['$o'], 'the memory is cleared: the next send is tagged');
    }

    private const SHARD_REFUSAL = 'Tenants - this identity belongs to a tenancy: name its shard ($o.tenant)';

    /**
     * A member client whose switch-off refusal is remembered (tagged refused with the switch off, untagged accepted).
     *
     * @return array{0: TenantLedgerStub, 1: Client, 2: array<string, mixed>}
     */
    private function remembering(): array
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $master = $this->master(self::TENANT);
        $this->ledger($stub, $master, $this->memberWithM($master));
        $stub->ledgerReplies = [self::reject('Tenants - a shard named without a tenant id needs tag-free fees (tenantFeeFromIdentity), which are not on')];
        $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');
        self::assertCount(2, $stub->sent, 'the switch is off: tagged, untagged; remembered');
        $stub->sent = [];

        return [$stub, $client, $master];
    }

    public function testNoTenantACapSkipsTheSwitchOffMemory(): void
    {
        [$stub, $client] = $this->remembering();
        $result = $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', maxTenantFee: '99999999');
        self::assertCount(1, $stub->sent);
        self::assertSame(['id' => self::TENANT, 'version' => 2, 'maxFee' => '99999999'], $stub->sent[0]['tx']['$i']['owner']['tenant']);
        self::assertNotNull($result->tenant);
    }

    public function testNoTenantTheDoubleSendGuardUnderTheMemory(): void
    {
        [$stub, $client] = $this->remembering();
        $stub->ledgerReplies = [null, self::reject(self::SHARD_REFUSAL)];
        try {
            $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');
            self::fail('accepted');
        } catch (VarnirException $e) {
            self::assertTrue($e->afterTransportFailure);
            self::assertStringContainsString('name its shard', $e->getMessage());
        }
        self::assertCount(1, array_unique(array_map(fn ($s) => json_encode($s['tx']), $stub->sent)), 'one untagged transaction, no second send');
        foreach ($stub->sent as $sent) {
            self::assertArrayNotHasKey('tenant', $sent['tx']['$o'], 'no tagged send');
        }
        // The memory is cleared: the next send reads the tenancy and is tagged.
        $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');
        self::assertArrayHasKey('tenant', end($stub->sent)['tx']['$o']);
    }

    public function testNoTenantTheFreshReadFindingNoTenancyThrowsTheRefusal(): void
    {
        [$stub, $client, $master] = $this->remembering();
        $stub->ledgerReplies = [function () use ($stub, $master) {
            // The member left meanwhile: its record no longer names a tenancy.
            $this->ledger($stub, $master, $this->member($master));

            return self::reject(self::SHARD_REFUSAL);
        }];
        try {
            $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1');
            self::fail('accepted');
        } catch (VarnirException $e) {
            self::assertStringContainsString('name its shard', $e->getMessage());
        }
        self::assertCount(1, $stub->sent, 'no second send');
    }

    public function testNoTenantASwitchOffRefusalAfterATransportFailureIsNeverRetriedUntagged(): void
    {
        $stub = new TenantLedgerStub();
        $client = $this->client($stub);
        $master = $this->master(self::TENANT);
        $this->ledger($stub, $master, $this->memberWithM($master));
        $stub->ledgerReplies = [null, self::reject('Tenants - a key with a spending policy cannot send a tenant-tagged transfer')];

        try {
            $client->transferOnLedger(self::CHAIN, self::RECIPIENT, '1', maxTenantFee: '99999999');
            self::fail('accepted');
        } catch (VarnirException $e) {
            self::assertTrue($e->afterTransportFailure);
        }
        foreach ($stub->sent as $sent) {
            self::assertArrayHasKey('tenant', $sent['tx']['$i']['owner'], 'no untagged retry after a transport failure');
        }
    }
}
