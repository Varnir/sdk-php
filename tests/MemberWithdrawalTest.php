<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\JsonObject;
use PHPUnit\Framework\TestCase;
use Varnir\CheckedHttpClient;
use Varnir\Client;
use Varnir\EntryNode;
use Varnir\ErrorCode;
use Varnir\Keys;
use Varnir\Networks;
use Varnir\Settlement;
use Varnir\TenantTag;
use Varnir\Transactions;
use Varnir\VarnirException;

/**
 * A little ledger for an L1 withdrawal (W2): four nodes that answer
 * `POST /a/stream` from one map of stream documents and record every
 * transaction POST, and a gateway that answers the advisory order-book read
 * and the identity's balance stream.
 */
final class WithdrawalLedgerStub implements CheckedHttpClient
{
    /** @var array<string, array<string, mixed>> stream id => document, on every node */
    public array $streams = [];

    /** @var list<array{host: string, tx: array<string, mixed>}> */
    public array $sent = [];

    /** @var list<string> node reads' request bodies */
    public array $streamReads = [];

    /** @var list<array<string, mixed>|\Closure|null> scripted answers to transaction POSTs, in order (null: no answer) */
    public array $ledgerReplies = [];

    /** @var list<array<string, mixed>> the order book the gateway answers */
    public array $orders = [];

    /** @var array<string, mixed>|null the identity stream the gateway answers (balances) */
    public ?array $identityDoc = null;

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        $r = $this->sendChecked($method, $url, $body, $headers);

        return $r === null ? null : $r['body'];
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (str_starts_with($host, 'node')) {
            if (str_ends_with($url, '/a/stream')) {
                $this->streamReads[] = (string) $body;
                $reply = [];
                foreach (json_decode((string) $body, true)['$streams'] as $id) {
                    if (isset($this->streams[$id])) {
                        $reply[] = $this->streams[$id];
                    }
                }

                return ['status' => 200, 'body' => json_encode($reply, JSON_THROW_ON_ERROR)];
            }
            $this->sent[] = ['host' => $host, 'tx' => json_decode((string) $body, true)['$tx']];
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

            return ['status' => 200, 'body' => json_encode(['$umid' => 'umid-w2', '$summary' => ['commit' => 1, 'errors' => []]])];
        }
        if (str_contains($url, '/book/orders')) {
            return ['status' => 200, 'body' => json_encode($this->orders)];
        }
        if (str_contains($url, '/console/stream/') && $this->identityDoc !== null) {
            return ['status' => 200, 'body' => json_encode($this->identityDoc)];
        }

        return ['status' => 200, 'body' => '[]'];
    }

    /** A document (and its meta) on every node. */
    public function put(string $id, array $doc): void
    {
        $this->streams[$id] = $doc;
        $this->streams["{$id}:stream"] = ['_id' => "{$id}:stream", '_rev' => '1-m', 'umid' => 'u-' . $id];
    }

    public function remove(string $id): void
    {
        unset($this->streams[$id], $this->streams["{$id}:stream"]);
    }
}

/**
 * The member-paid L1 withdrawal (W2), TenantTag::quoteMemberFee and
 * Client::quoteTenantFee. Mirrors chain-client's W2 block in
 * test/tenant-tag.test.ts and Python's tests/test_member_withdrawal.py;
 * every expected value is worked out here (sha256 shard id, floor fee), not
 * taken from the SDK.
 */
final class MemberWithdrawalTest extends TestCase
{
    private const TENANT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const PARENT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const SENDER = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';
    private const CHAIN = 'niles';
    private const TO = 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH';
    private const RATES = ['transfer' => ['bps' => 100, 'flat' => '5'], 'withdrawal' => ['bps' => 200, 'flat' => '7']];
    private const SWITCH_OFF = 'Tenants - a shard named without a tenant id needs tag-free fees (tenantFeeFromIdentity), which are not on';
    private const NAME_SHARD = 'Tenants - this identity belongs to a tenancy: name its shard ($o.tenant)';

    private string $identity = self::SENDER;

    /** sha256(tenantId + "tenant.shard." + index), index = first 8 hex of sha256(sender) mod shards. */
    private static function shard(string $tenantId, string $sender, int $shards): string
    {
        $index = ((int) hexdec(substr(hash('sha256', $sender), 0, 8))) % $shards;

        return hash('sha256', $tenantId . 'tenant.shard.' . $index);
    }

    /** @return array<string, mixed> */
    private static function master(string $id, array $over = []): array
    {
        return array_replace([
            '_id' => $id,
            '_rev' => '3-a',
            'kind' => 'varnir.tenant',
            'tenantId' => $id,
            'suspended' => false,
            'signing' => ['mode' => 'membership'],
            'feeConfig' => ['version' => 2, 'shards' => 4, 'rates' => self::RATES],
        ], $over);
    }

    /** @return array<string, mixed> the sub-tenancy of the spec's worked example */
    private static function sub(): array
    {
        return self::master(self::TENANT, [
            'parentId' => self::PARENT,
            'feeConfig' => ['version' => 7, 'shards' => 2, 'rates' => ['withdrawal' => ['bps' => 30, 'flat' => '1']]],
        ]);
    }

    /** The membership hash, worked out here: sha256(root|sub|sender|varnir.tenant.member). */
    private static function memberHash(string $root, string $subId, string $sender): string
    {
        return hash('sha256', "{$root}|{$subId}|{$sender}|varnir.tenant.member");
    }

    /** @return array<string, mixed> */
    private function ownStream(string $root, string $subId = '', array $tm = []): array
    {
        return [
            '_id' => $this->identity,
            '_rev' => '9-a',
            'tm' => array_replace([
                'h' => self::memberHash($root, $subId, $this->identity),
                'issued' => (int) floor(microtime(true) * 1000) - 1000,
                'm' => $subId !== '' ? $subId : $root,
            ], $tm),
        ];
    }

    private static function plainTx(string $amount = '10000'): JsonObject
    {
        return Transactions::send(self::SENDER, 'TRX-NILE', '#native', $amount, self::TO, 'ct@1', 'varnir', 1_700_000_000_000);
    }

    /** @return array<string, mixed> */
    private static function decoded(JsonObject $tx): array
    {
        return json_decode(Transactions::canonical($tx), true);
    }

    /** @return array<string, mixed> */
    private function build(array $over = []): array
    {
        $master = self::master(self::TENANT);

        return TenantTag::buildMemberWithdrawal(array_replace([
            'tx' => self::plainTx(),
            'from' => self::SENDER,
            'amount' => '10000',
            'tenantId' => self::TENANT,
            'master' => $master,
            'senderState' => $this->ownStream(self::TENANT),
        ], $over));
    }

    private static function assertRefused(\Closure $f, ErrorCode $code, string $message): void
    {
        try {
            $f();
            self::fail('expected ' . $code->value);
        } catch (VarnirException $e) {
            self::assertSame($code, $e->errorCode);
            self::assertSame($code->value . ': ' . $message, $e->getMessage());
        }
    }

    // ---- the pure builder ----

    public function testQuoteMemberFeeIsFloorBpsPlusFlatPerOp(): void
    {
        $master = self::master(self::TENANT);
        // floor(10000 * 200 / 10000) + 7 and floor(10000 * 100 / 10000) + 5
        self::assertSame(['fee' => '207'], TenantTag::quoteMemberFee($master, null, 'withdrawal', '10000'));
        self::assertSame(['fee' => '105'], TenantTag::quoteMemberFee($master, null, 'transfer', '10000'));
        self::assertSame(
            ['base' => '207', 'overlay' => '31', 'fee' => '238'],
            TenantTag::quoteMemberFee(self::sub(), $master, 'withdrawal', '10000')
        );
    }

    public function testTheWithdrawalNamesTheShardUnsignedWithTheVersionBoundInTheSignedKeyOrder(): void
    {
        $plain = self::plainTx();
        $before = Transactions::canonical($plain);

        $built = $this->build(['tx' => $plain]);

        self::assertSame($before, Transactions::canonical($plain), 'the input is not changed');
        $shard = self::shard(self::TENANT, self::SENDER, 4);
        self::assertSame($shard, $built['shardId']);
        self::assertSame(['fee' => '207', 'total' => '10207'], $built['quote']);
        self::assertSame(self::TENANT, $built['entryLabel']);
        $tx = self::decoded($built['tx']);
        self::assertSame(['$contract', '$namespace', '$entry', '$i', '$r', '$o', '$expire'], array_keys($tx));
        self::assertSame('sign', $tx['$entry']);
        self::assertSame(['$stream', 'network', 'token', 'amount', 'to', 'tenant'], array_keys($tx['$i']['owner']));
        self::assertSame(['version' => 2], $tx['$i']['owner']['tenant']);
        self::assertSame(['tenant' => ['$stream' => $shard]], $tx['$o']);
        self::assertStringContainsString('"$r":{}', Transactions::canonical($built['tx']));
        self::assertSame(1_700_000_000_000, $tx['$expire']);
    }

    public function testRefAndRepeatStayBeforeTheTag(): void
    {
        $tx = Transactions::send(self::SENDER, 'TRX-NILE', '#native', '10000', self::TO, 'ct@1', 'varnir', 1, ref: 'inv-1', repeat: true);
        $built = $this->build(['tx' => $tx]);
        self::assertSame(['$stream', 'network', 'token', 'amount', 'to', 'ref', 'repeat', 'tenant'], array_keys(self::decoded($built['tx'])['$i']['owner']));
    }

    public function testACapIsSignedAsMaxFeeAndOneBelowTheQuoteOrMalformedIsRefused(): void
    {
        self::assertSame(['version' => 2, 'maxFee' => '207'], self::decoded($this->build(['maxFee' => '207'])['tx'])['$i']['owner']['tenant']);
        self::assertRefused(
            fn () => $this->build(['maxFee' => '206']),
            ErrorCode::Validation,
            "This identity's tenancy now charges a fee of 207 on this withdrawal, above the 206 agreed. Nothing was signed; review the fee and send again."
        );
        self::assertRefused(
            fn () => $this->build(['maxFee' => '2.5']),
            ErrorCode::Validation,
            "maxTenantFee must be a whole-number string in the asset's smallest unit"
        );
    }

    public function testNoWithdrawalRateIsAZeroFeeAndTheShardIsStillNamed(): void
    {
        $master = self::master(self::TENANT, ['feeConfig' => ['version' => 2, 'shards' => 4, 'rates' => ['transfer' => self::RATES['transfer']]]]);
        $built = $this->build(['master' => $master]);
        self::assertSame(['fee' => '0', 'total' => '10000'], $built['quote']);
        self::assertSame(['tenant' => ['$stream' => self::shard(self::TENANT, self::SENDER, 4)]], self::decoded($built['tx'])['$o']);

        $capped = $this->build(['master' => $master, 'maxFee' => '0']);
        self::assertSame(['version' => 2, 'maxFee' => '0'], self::decoded($capped['tx'])['$i']['owner']['tenant']);
        self::assertRefused(
            fn () => $this->build(['maxFee' => '0']),
            ErrorCode::Validation,
            "This identity's tenancy now charges a fee of 207 on this withdrawal, above the 0 agreed. Nothing was signed; review the fee and send again."
        );
    }

    public function testAPriorityMapNamesTheReservedShard(): void
    {
        $master = self::master(self::TENANT, ['feeConfig' => ['version' => 2, 'shards' => 4, 'rates' => self::RATES, 'priority' => [self::SENDER => 257]]]);
        $built = $this->build(['master' => $master]);
        self::assertSame(hash('sha256', self::TENANT . 'tenant.shard.257'), $built['shardId']);
    }

    public function testASubTenancyAddsParentVersionAndRParentPricesBothAndEntersAtTheParent(): void
    {
        $built = $this->build([
            'master' => self::sub(),
            'parent' => self::master(self::PARENT),
            'senderState' => $this->ownStream(self::PARENT, self::TENANT),
        ]);
        $tx = self::decoded($built['tx']);
        self::assertSame(['version' => 7, 'parentVersion' => 2], $tx['$i']['owner']['tenant']);
        self::assertSame(['parent' => self::PARENT], $tx['$r']);
        self::assertSame(['$contract', '$namespace', '$entry', '$i', '$r', '$o', '$expire'], array_keys($tx));
        self::assertSame(['base' => '207', 'overlay' => '31', 'fee' => '238', 'total' => '10238'], $built['quote']);
        self::assertSame(self::PARENT, $built['entryLabel']);
        self::assertSame(self::shard(self::TENANT, self::SENDER, 2), $built['shardId']);

        self::assertRefused(
            fn () => $this->build(['master' => self::sub(), 'senderState' => $this->ownStream(self::PARENT, self::TENANT)]),
            ErrorCode::NotFound,
            "The sub-tenant's parent master could not be read."
        );
    }

    public function testRefusalsInTheSpecsOrder(): void
    {
        self::assertRefused(fn () => $this->build(['tenantId' => 'nope']), ErrorCode::Validation, 'the tenancy id must be the 64-character hex id of a tenant master');
        self::assertRefused(fn () => $this->build(['amount' => '0']), ErrorCode::Validation, 'amount must be a positive whole-number string');
        self::assertRefused(fn () => $this->build(['amount' => '1.5']), ErrorCode::Validation, 'amount must be a positive whole-number string');
        self::assertRefused(fn () => $this->build(['master' => self::master(self::PARENT)]), ErrorCode::NotFound, self::TENANT . ' is not a tenant stream');
        self::assertRefused(fn () => $this->build(['master' => self::master(self::TENANT, ['feeConfig' => ['shards' => 4]])]), ErrorCode::Validation, 'The tenant has no usable fee config.');
        self::assertRefused(
            fn () => $this->build(['master' => self::master(self::TENANT, ['signing' => ['mode' => 'live']])]),
            ErrorCode::TenantNeedsGateway,
            'This tenant signs every operation (signing live): withdraw through the tenant gateway.'
        );
        self::assertRefused(
            fn () => $this->build(['senderState' => ['_id' => self::SENDER]]),
            ErrorCode::TenantNotMember,
            'This identity is not a member of tenant ' . self::TENANT . ": join it first (through the tenant's own app or gateway)."
        );
        self::assertRefused(
            fn () => $this->build(['master' => self::master(self::TENANT, ['revokedBefore' => (int) floor(microtime(true) * 1000)])]),
            ErrorCode::TenantNotMember,
            "This identity's membership of tenant " . self::TENANT . ' was revoked: join again.'
        );
    }

    // ---- send() to L1 ----

    /** @return list<string> */
    private static function nodes(): array
    {
        return array_map(static fn (int $n): string => "https://node{$n}.invalid", [1, 2, 3, 4]);
    }

    private function client(WithdrawalLedgerStub $stub): Client
    {
        $pair = Keys::generateKey(Keys::SECP256K1);
        $this->identity = $pair->identity();

        return Client::create(
            identity: $pair->identity(),
            privateKey: $pair->privateKey,
            nodes: self::nodes(),
            transferContract: 'transfercontract',
            gateways: ['https://gateway.invalid'],
            http: $stub,
        );
    }

    /** @return array{0: WithdrawalLedgerStub, 1: Client} a client whose identity is a member of the tenancy above */
    private function memberLedger(): array
    {
        $stub = new WithdrawalLedgerStub();
        $client = $this->client($stub);
        $stub->put(self::TENANT, self::master(self::TENANT));
        $stub->put($this->identity, $this->ownStream(self::TENANT));

        return [$stub, $client];
    }

    /** 0.01 TRX is 10000 sun. */
    private static function withdraw(Client $client, ?string $cap = null): \Varnir\SendResult
    {
        return $client->send(self::CHAIN, self::TO, '0.01', settlement: Settlement::L1, maxTenantFee: $cap);
    }

    /** @return array<string, mixed> */
    private static function reject(string $message): array
    {
        return ['$umid' => 'umid-x', '$summary' => ['commit' => 0, 'errors' => [$message]]];
    }

    public function testAMembersWithdrawalNamesTheShardAndEntersAtTheTenantsNode(): void
    {
        self::assertSame(6, Networks::chainConfig(self::CHAIN)->nativeDecimals);
        [$stub, $client] = $this->memberLedger();

        $result = self::withdraw($client);

        self::assertCount(1, $stub->sent);
        $tx = $stub->sent[0]['tx'];
        $shard = self::shard(self::TENANT, $this->identity, 4);
        self::assertSame('sign', $tx['$entry']);
        self::assertSame('10000', $tx['$i']['owner']['amount']);
        self::assertSame(['version' => 2], $tx['$i']['owner']['tenant']);
        self::assertSame(['tenant' => ['$stream' => $shard]], $tx['$o']);
        self::assertSame([], $tx['$r']);
        self::assertSame(['$contract', '$namespace', '$entry', '$i', '$r', '$o', '$expire'], array_keys($tx));
        self::assertSame((string) parse_url(EntryNode::order(self::nodes(), self::TENANT)[0], PHP_URL_HOST), $stub->sent[0]['host']);
        self::assertSame('l1', $result->settledOn);
        self::assertSame(['shardId' => $shard, 'quote' => ['fee' => '207', 'total' => '10207']], $result->tenant);
    }

    public function testTheAdvisoryCheckCountsAmountPlusTheWithdrawalFee(): void
    {
        $setBook = function (WithdrawalLedgerStub $stub, string $balance): void {
            // One own resting order reserves 1; the balance leaves $balance - 1 available.
            $stub->orders = [['orderHash' => 'h1', 'order' => ['maker' => $this->identity, 'give' => ['network' => 'TRX-NILE', 'token' => '#native', 'amount' => '1']]]];
            $stub->identityDoc = ['_id' => $this->identity, 'layer2' => ['TRX-NILE' => ['#native' => ['balance' => $balance]]]];
        };

        [$stub, $client] = $this->memberLedger();
        $setBook($stub, '10207'); // 10206 available: the fee does not fit
        try {
            self::withdraw($client);
            self::fail('a member withdrawal past the available balance was sent');
        } catch (VarnirException $e) {
            self::assertSame(ErrorCode::InsufficientBalance, $e->errorCode);
            self::assertStringContainsString('send: 10207 exceeds the available balance of 10206', $e->getMessage());
        }
        self::assertSame([], $stub->sent);

        $setBook($stub, '10208'); // 10207 available: amount + fee fits
        self::withdraw($client);
        self::assertCount(1, $stub->sent);

        // A hub sender is checked on the amount alone.
        $stub = new WithdrawalLedgerStub();
        $client = $this->client($stub);
        $setBook($stub, '10001');
        self::assertNull(self::withdraw($client)->tenant);
        self::assertCount(1, $stub->sent);
    }

    public function testACapIsSignedAsMaxFeeAndTheTransferQuoteIsRefused(): void
    {
        [$stub, $client] = $this->memberLedger();
        self::withdraw($client, '300');
        self::assertSame(['version' => 2, 'maxFee' => '300'], $stub->sent[0]['tx']['$i']['owner']['tenant']);

        [$stub, $client] = $this->memberLedger();
        try {
            self::withdraw($client, '105');
            self::fail('a cap below the withdrawal fee was signed');
        } catch (VarnirException $e) {
            self::assertSame(ErrorCode::Validation, $e->errorCode);
            self::assertStringContainsString('fee of 207 on this withdrawal, above the 105 agreed', $e->getMessage());
        }
        self::assertSame([], $stub->sent);
    }

    public function testAnyoneTheLedgerDoesNotCountAMemberSendsThePlainWithdrawal(): void
    {
        $cases = [
            'no record' => fn (WithdrawalLedgerStub $s) => $s->put($this->identity, ['_id' => $this->identity]),
            'no m' => fn (WithdrawalLedgerStub $s) => $s->put($this->identity, ['_id' => $this->identity, 'tm' => array_diff_key($this->ownStream(self::TENANT)['tm'], ['m' => 1])]),
            'stopped' => fn (WithdrawalLedgerStub $s) => $s->put(self::TENANT, self::master(self::TENANT, ['suspended' => true])),
            'live signing' => fn (WithdrawalLedgerStub $s) => $s->put(self::TENANT, self::master(self::TENANT, ['signing' => ['mode' => 'live']])),
            'own stream absent' => fn (WithdrawalLedgerStub $s) => $s->remove($this->identity),
        ];
        foreach ($cases as $name => $change) {
            [$stub, $client] = $this->memberLedger();
            $change($stub);
            // A non-member's cap is ignored on L1: nothing to bound.
            $result = self::withdraw($client, '1');
            self::assertCount(1, $stub->sent, $name);
            self::assertArrayNotHasKey('$o', $stub->sent[0]['tx'], $name);
            self::assertArrayNotHasKey('tenant', $stub->sent[0]['tx']['$i']['owner'], $name);
            self::assertNull($result->tenant, $name);
        }
    }

    public function testTheSwitchOffMemorySequence(): void
    {
        [$stub, $client] = $this->memberLedger();

        // Switch off: the shard is refused, the plain withdrawal goes once, nothing charged.
        $stub->ledgerReplies = [self::reject(self::SWITCH_OFF)];
        $result = self::withdraw($client);
        self::assertCount(2, $stub->sent);
        self::assertArrayHasKey('$o', $stub->sent[0]['tx']);
        self::assertArrayNotHasKey('$o', $stub->sent[1]['tx']);
        self::assertNull($result->tenant);

        // Remembered: the next withdrawal (a capped one too) is plain, with only the own stream read.
        $stub->sent = [];
        $stub->streamReads = [];
        self::withdraw($client);
        self::withdraw($client, '300');
        self::assertCount(2, $stub->sent);
        foreach ($stub->sent as $sent) {
            self::assertArrayNotHasKey('$o', $sent['tx']);
        }
        foreach ($stub->streamReads as $body) {
            self::assertSame(['$streams' => [$this->identity, $this->identity . ':stream']], json_decode($body, true));
        }

        // Switch on: the plain withdrawal is refused "name its shard"; the memory is
        // cleared and the shard is named in the same call.
        $stub->sent = [];
        $stub->ledgerReplies = [self::reject(self::NAME_SHARD)];
        $result = self::withdraw($client);
        self::assertCount(2, $stub->sent);
        self::assertArrayNotHasKey('$o', $stub->sent[0]['tx']);
        self::assertArrayHasKey('$o', $stub->sent[1]['tx']);
        self::assertSame('207', $result->tenant['quote']['fee']);

        $stub->sent = [];
        self::withdraw($client);
        self::assertArrayHasKey('$o', $stub->sent[0]['tx'], 'the memory is cleared');
    }

    public function testACapDoesNotSkipTheWithdrawalSwitchOffMemory(): void
    {
        [$stub, $client] = $this->memberLedger();
        $stub->ledgerReplies = [self::reject(self::SWITCH_OFF)];
        self::withdraw($client);
        self::assertCount(2, $stub->sent, 'the switch is off: shard named, then plain; remembered');
        $stub->sent = [];
        $stub->streamReads = [];

        // Unlike a capped transfer (which names the tenancy id), a capped withdrawal names no id:
        // the ledger would refuse its shard too, so the memory holds and it goes plain at once.
        $result = self::withdraw($client, '300');

        self::assertCount(1, $stub->sent, 'one write, no shard attempt and no retry');
        self::assertSame(['$contract', '$namespace', '$entry', '$i', '$r', '$expire'], array_keys($stub->sent[0]['tx']));
        self::assertSame(['$stream', 'network', 'token', 'amount', 'to'], array_keys($stub->sent[0]['tx']['$i']['owner']));
        self::assertNull($result->tenant);
        self::assertNotEmpty($stub->streamReads);
        foreach ($stub->streamReads as $body) {
            self::assertSame(['$streams' => [$this->identity, $this->identity . ':stream']], json_decode($body, true), 'only the own stream is read');
        }
    }

    public function testRefusedBothWaysTheFirstRefusalIsThrownAndOtherRefusalsAreNotRetried(): void
    {
        [$stub, $client] = $this->memberLedger();
        $stub->ledgerReplies = [self::reject(self::SWITCH_OFF), self::reject(self::NAME_SHARD)];
        try {
            self::withdraw($client);
            self::fail('accepted');
        } catch (VarnirException $e) {
            self::assertStringContainsString('needs tag-free fees', $e->getMessage());
        }
        self::assertCount(2, $stub->sent);

        [$stub, $client] = $this->memberLedger();
        $stub->ledgerReplies = [self::reject('Tenants - something else entirely')];
        try {
            self::withdraw($client);
            self::fail('accepted');
        } catch (VarnirException $e) {
            self::assertStringContainsString('something else entirely', $e->getMessage());
        }
        self::assertCount(1, $stub->sent);

        // A transport failure, then a switch-off refusal: the first may have committed, so never a plain write.
        [$stub, $client] = $this->memberLedger();
        $stub->ledgerReplies = [null, self::reject(self::SWITCH_OFF)];
        try {
            self::withdraw($client);
            self::fail('accepted');
        } catch (VarnirException $e) {
            self::assertTrue($e->afterTransportFailure);
        }
        self::assertNotEmpty($stub->sent);
        foreach ($stub->sent as $sent) {
            self::assertArrayHasKey('$o', $sent['tx'], 'no plain write after a transport failure');
        }
    }

    public function testAStaleMemoryAndAMemberWhoLeftThrowsTheRefusalWithOneWrite(): void
    {
        [$stub, $client] = $this->memberLedger();
        $stub->ledgerReplies = [self::reject(self::SWITCH_OFF)];
        self::withdraw($client);
        $stub->sent = [];

        $stub->ledgerReplies = [function () use ($stub) {
            // The member left meanwhile: its record no longer names a tenancy.
            $stub->put($this->identity, ['_id' => $this->identity]);

            return self::reject(self::NAME_SHARD);
        }];
        try {
            self::withdraw($client);
            self::fail('accepted');
        } catch (VarnirException $e) {
            self::assertStringContainsString('name its shard', $e->getMessage());
        }
        self::assertCount(1, $stub->sent);
    }

    // ---- quoteTenantFee ----

    public function testQuoteTenantFeeForAMemberASubMemberAndAHubSender(): void
    {
        [$stub, $client] = $this->memberLedger();
        self::assertSame([
            'tenantId' => self::TENANT,
            'shardId' => self::shard(self::TENANT, $this->identity, 4),
            'transfer' => ['fee' => '105'],
            'withdrawal' => ['fee' => '207'],
        ], $client->quoteTenantFee('10000'));
        self::assertSame([], $stub->sent);

        $stub = new WithdrawalLedgerStub();
        $client = $this->client($stub);
        $stub->put(self::PARENT, self::master(self::PARENT));
        $stub->put(self::TENANT, self::master(self::TENANT, [
            'parentId' => self::PARENT,
            'feeConfig' => ['version' => 7, 'shards' => 2, 'rates' => ['transfer' => ['bps' => 30, 'flat' => '1']]],
        ]));
        $stub->put($this->identity, $this->ownStream(self::PARENT, self::TENANT));
        $quote = $client->quoteTenantFee('10000');
        self::assertSame(['base' => '105', 'overlay' => '31', 'fee' => '136'], $quote['transfer']);
        self::assertSame(['base' => '207', 'overlay' => '0', 'fee' => '207'], $quote['withdrawal']);
        self::assertSame(self::shard(self::TENANT, $this->identity, 2), $quote['shardId']);
        self::assertSame([], $stub->sent);

        [$stub, $client] = $this->memberLedger();
        $stub->put($this->identity, ['_id' => $this->identity, 'tm' => array_diff_key($this->ownStream(self::TENANT)['tm'], ['m' => 1])]);
        self::assertNull($client->quoteTenantFee('10000'));
    }

    public function testQuoteTenantFeeRefusesAnAmountBeforeAnyReadAndIgnoresTheSwitchOffMemory(): void
    {
        [$stub, $client] = $this->memberLedger();
        self::assertRefused(
            fn () => $client->quoteTenantFee('1.5'),
            ErrorCode::Validation,
            'amountRaw must be a whole-number string in the smallest unit of the asset sent.'
        );
        self::assertSame([], $stub->streamReads);

        $stub->ledgerReplies = [self::reject(self::SWITCH_OFF)];
        self::withdraw($client);
        self::assertSame('207', $client->quoteTenantFee('10000')['withdrawal']['fee'], 'the quote reads past the memory');
    }

    public function testQuoteTenantFeeOnAnUnusableFeeConfigIsValidation(): void
    {
        [$stub, $client] = $this->memberLedger();
        $stub->put(self::TENANT, self::master(self::TENANT, ['feeConfig' => ['version' => 2, 'shards' => 4, 'rates' => ['withdrawal' => ['bps' => 'x', 'flat' => '1']]]]));
        self::assertRefused(
            fn () => $client->quoteTenantFee('10000'),
            ErrorCode::Validation,
            "This identity's tenancy fee cannot be quoted: the tenant's bps rate is malformed"
        );
    }
}
