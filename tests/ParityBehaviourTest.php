<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\Client;
use Varnir\EntryNode;
use Varnir\ErrorCode;
use Varnir\Keys;
use Varnir\PendingApproval;
use Varnir\PendingApprovalWatcher;
use Varnir\PlacedOrder;
use Varnir\Signing;
use Varnir\TransferHold;
use Varnir\VarnirException;
use Varnir\WithdrawalHold;

/**
 * Behaviour the shared vectors cannot see, for the SDK parity wave 1 groups:
 * what the parity port list calls "vectors cannot see", plus
 * the validations and refusals that happen before anything is sent.
 *
 * Each of these is transcribed from the TypeScript SDK's src/varnir-client.ts
 * and is NOT PINNED by a vector; the source says so where it applies.
 */
final class ParityBehaviourTest extends TestCase
{
    private const IDENTITY = '3518a21e0e856e212dd79ab6e381d598388794c9b76f05258845fd2f07b4d256';
    private const OTHER = '9a1d4c0f7b23e8d6a5c4b3920e1f8d7c6b5a49382716f0e9d8c7b6a5948372f1';
    private const PRIVATE_KEY = '0xe01fea8a48e2854fdd0255c12b1d704967d9401f11c3f4980006ced8977574dc';
    private const PUBLIC_KEY = '0x02a1633cafcc01ebfb6d78e39f687a1f0995c62fc95f51ead10a02ee0be551b5dc';
    private const TRANSFER = '088067b4445fe980865ae3c7fcf20564580abe0ca3f08bf123719c4a75611d1f';
    private const KEYS = 'b6270b7200a7deefdd568a2cb174f5658af5756b021adc67a6dd7e958e8994c1';
    private const SWAP = '0a1bfa700f4d0798442c985c6b677a2819e3c67250fda438bca377c4fb7dff29';
    private const RECOVERY = '23e033bbba208de4a7ce51f27a23ee299909847ff0f5f4f4eb5445c379f2ce79';
    private const FUTURE = '2099-01-01T00:00:00.000Z';
    private const UMID = 'abababababababababababababababababababababababababababababababab';
    private const CODE = 'ABCD-EFGH-JKMN-PQRS';
    private const OWNER_WIRE = '0x02a7451395735369f2ecdfc829c0f774e88ef1303dfe5b2f04dbaab30a535dfdd6';

    private function http(array $reads = [], array $ledger = [], array $posts = []): ScriptedHttp
    {
        return new ScriptedHttp($reads, $ledger, $posts);
    }

    private function client(ScriptedHttp $http, ?string $identity = null, bool $recovery = true): Client
    {
        return Client::create(
            identity: $identity ?? self::IDENTITY,
            privateKey: self::PRIVATE_KEY,
            nodes: ['https://node.test'],
            transferContract: self::TRANSFER,
            keysContract: self::KEYS,
            gateways: ['https://gate.test'],
            apiBaseUrl: 'https://api.test',
            swapContract: self::SWAP,
            http: $http,
            recoveryContract: $recovery ? self::RECOVERY : '',
            tenantsContract: str_repeat('d', 64),
        );
    }

    /** @return array{status: int, body: mixed} */
    private static function ok(mixed $body): array
    {
        return ['status' => 200, 'body' => $body];
    }

    private static function committed(array $extra = []): array
    {
        return ['$umid' => self::UMID, '$summary' => ['total' => 4, 'vote' => 4, 'commit' => 1], '$streams' => ['new' => [], 'updated' => []]] + $extra;
    }

    private static function holdDoc(string $state = 'held'): array
    {
        return ['to' => self::OTHER, 'hold' => ['id' => 'HOLDL2', 'kind' => 'l2', 'state' => $state, 'until' => self::FUTURE, 'failedAttempts' => 0]];
    }

    /** @param array<string, mixed> $facts */
    private function assertRefuses(ErrorCode $code, callable $call, string $contains = ''): VarnirException
    {
        try {
            $call();
        } catch (VarnirException $e) {
            $this->assertSame($code, $e->errorCode, $e->getMessage());
            if ($contains !== '') {
                $this->assertStringContainsString($contains, $e->getMessage());
            }

            return $e;
        }
        $this->fail("expected {$code->value}, but the call returned");
    }

    // ---- G2: the client's memory of holds ----------------------------------

    public function testASendThatReportsAHoldIsRememberedByUmidUntilItIsCancelled(): void
    {
        $holdPath = '/console/stream/HOLDL2';
        $http = $this->http(
            ['/book/orders' => [self::ok([])], $holdPath => [self::ok(self::holdDoc())], '/receipt/' . self::UMID => [self::ok(['success' => true, 'umid' => self::UMID])]],
            [
                self::committed(['$responses' => [[['id' => 'X'], ['id' => 'HOLDL2', 'hold' => ['kind' => 'l2', 'state' => 'held', 'until' => self::FUTURE]]]]]),
                self::committed(),
            ],
        );
        $client = $this->client($http);
        $sent = $client->transferOnLedger('niles', self::OTHER, '1.5');
        $this->assertSame('HOLDL2', $sent->hold?->id);

        // Given only the umid string, the client still knows it was held.
        $e = $this->assertRefuses(ErrorCode::WithdrawalHeld, static fn () => $client->waitForTransfer($sent->umid));
        $this->assertSame(self::FUTURE, $e->holdUntil);
        $this->assertSame('HOLDL2', $e->holdId);

        // Cancelling forgets it, so the umid now polls as normal.
        $client->cancelHeldTransfer('HOLDL2');
        $receipt = $client->waitForTransfer($sent->umid, intervalMs: 0);
        $this->assertTrue($receipt['success']);
    }

    public function testCancellingAHeldInvoicePaymentNamesTheInvoiceWallet(): void
    {
        // A held payinvoice records `invoice: {id, wallet, key, tenantId}` on its l2.hold stream; the contract refuses
        // the cancel unless it names that wallet as `$o.wallet`. A plain ledger hold sends `$o.hold` alone.
        $wallet = str_repeat('9', 64);
        $outputs = function (array $doc): array {
            $http = $this->http(['/console/stream/HOLDL2' => [self::ok($doc)]], [self::committed()]);
            $this->client($http)->cancelHeldTransfer('HOLDL2');
            foreach ($http->rawBodies as $raw) {
                if (str_contains($raw, 'holdcancel')) {
                    return json_decode($raw, true)['$tx']['$o'];
                }
            }
            $this->fail('no holdcancel was sent');
        };
        $invoiceDoc = self::holdDoc() + ['invoice' => ['id' => str_repeat('b', 64), 'wallet' => $wallet, 'key' => 'niles:#native:5', 'tenantId' => null]];
        $this->assertSame(['hold' => ['$stream' => 'HOLDL2'], 'wallet' => ['$stream' => $wallet]], $outputs($invoiceDoc));
        $this->assertSame(['hold' => ['$stream' => 'HOLDL2']], $outputs(self::holdDoc()));
    }

    public function testAHoldHoldingItsTenancyFeeNamesTheShardAndEntersAtTheTenancyFamilyNode(): void
    {
        // Decision D3 + review M2 (chain-client speedUpTransfer): while `tenantFee` is "held" the release names that
        // shard as `$o.tenant` and enters at the tenancy's node (the parent's for a sub-tenancy, from the shard's copy).
        $identity = Keys::computeIdentity(Signing::publicKeyFor(self::PRIVATE_KEY));
        $nodes = ['https://n1.test', 'https://n2.test', 'https://n3.test', 'https://n4.test'];
        // Ids whose entry node is neither the first node nor each other's, so the check cannot pass by coincidence.
        $pick = static function (array $avoid) use ($nodes): string {
            foreach (str_split('123456789abcdef') as $c) {
                $id = str_repeat($c, 64);
                if (!in_array(EntryNode::order($nodes, $id)[0], $avoid, true)) {
                    return $id;
                }
            }
            throw new \LogicException('no id routes away from the avoided nodes');
        };
        $tenant = $pick([$nodes[0]]);
        $parent = $pick([$nodes[0], EntryNode::order($nodes, $tenant)[0]]);
        $shard = str_repeat('7', 64);
        $released = self::committed(['$responses' => [['hold' => ['id' => 'HOLDL2', 'kind' => 'l2', 'state' => 'released-early', 'until' => self::FUTURE, 'failedAttempts' => 0]]]]);
        $cases = [
            ['held', ['kind' => 'varnir.tenant.shard', 'tenantId' => $tenant], $tenant],
            ['held', ['kind' => 'varnir.tenant.shard', 'tenantId' => $tenant, 'copy' => ['parentId' => $parent]], $parent],
            ['paid', null, null],
        ];
        foreach ($cases as [$state, $shardDoc, $family]) {
            $doc = self::holdDoc() + ['tenantFee' => ['state' => $state, 'tenantId' => $tenant, 'shard' => $shard, 'fee' => '105', 'asset' => 'sep:#native']];
            $reads = ['/console/stream/HOLDL2' => [self::ok($doc)]];
            if ($shardDoc !== null) {
                $reads['/console/stream/' . $shard] = [self::ok($shardDoc)];
            }
            $http = $this->http($reads, [$released]);
            Client::create(
                identity: $identity,
                privateKey: self::PRIVATE_KEY,
                nodes: $nodes,
                transferContract: self::TRANSFER,
                keysContract: self::KEYS,
                gateways: ['https://gate.test'],
                apiBaseUrl: 'https://api.test',
                http: $http,
            )->speedUpTransfer('HOLDL2', self::CODE);
            $sent = null;
            foreach ($http->rawBodies as $raw) {
                if (str_contains($raw, 'holdrelease')) {
                    $sent = json_decode($raw, true)['$tx']['$o'];
                }
            }
            $this->assertNotNull($sent, 'a holdrelease was sent');
            if ($family === null) {
                $this->assertArrayNotHasKey('tenant', $sent, 'a settled fee names no shard');
            } else {
                $this->assertSame(['$stream' => $shard], $sent['tenant']);
                $this->assertStringStartsWith(EntryNode::order($nodes, $family)[0], end($http->ledgerUrls), 'enters at the tenancy family\'s node');
            }
        }
    }

    public function testSpeedingUpAHeldInvoicePaymentIsRefusedBeforeAnythingIsSent(): void
    {
        // A held payinvoice's release needs the invoice's streams as outputs, which speedUpTransfer does not name.
        $identity = Keys::computeIdentity(Signing::publicKeyFor(self::PRIVATE_KEY));
        $doc = self::holdDoc() + ['invoice' => ['id' => str_repeat('b', 64), 'wallet' => str_repeat('9', 64), 'key' => 'niles:#native:5', 'tenantId' => null]];
        $http = $this->http(['/console/stream/HOLDL2' => [self::ok($doc)]]);
        $this->assertRefuses(ErrorCode::Validation, fn () => $this->client($http, $identity)->speedUpTransfer('HOLDL2', self::CODE), 'payment of an invoice');
        foreach ($http->requests as $request) {
            $this->assertSame('GET', $request['verb'], 'nothing may be submitted');
        }
    }

    // ---- the known-holds memory stays bounded --------------------------------

    private static function hex(int $n): string
    {
        return str_pad(dechex($n), 64, '0', STR_PAD_LEFT);
    }

    /** The client's private rememberHold, with an injected clock (ms). */
    private static function remember(Client $client, string $umid, string $holdId, ?int $at = null): void
    {
        $hold = new TransferHold($holdId, self::FUTURE, 'held', null, 'l1', 5);
        \Closure::bind(function () use ($umid, $hold, $at): void {
            $this->rememberHold($umid, $hold, $at);
        }, $client, Client::class)();
    }

    private static function forget(Client $client, string $holdId): void
    {
        \Closure::bind(function () use ($holdId): void {
            $this->forgetHold($holdId);
        }, $client, Client::class)();
    }

    /** @return array{0: list<string>, 1: array<string, string>} the remembered umids, oldest first, and the hold id -> umid map */
    private static function memory(Client $client): array
    {
        return \Closure::bind(fn (): array => [array_map('strval', array_keys($this->knownHolds)), $this->knownHoldUmids], $client, Client::class)();
    }

    public function testACancelledKnownHoldIsKeptAndStillRejectsAndAReleasedOneIsDropped(): void
    {
        $doc = static fn (string $state) => self::ok(['hold' => ['id' => 'HOLDL2', 'kind' => 'l2', 'state' => $state, 'until' => self::FUTURE, 'failedAttempts' => 0]]);
        $http = $this->http([
            '/console/stream/HOLDL2' => [$doc('cancelled'), $doc('cancelled'), $doc('released')],
            '/receipt/' . self::UMID => [self::ok(['success' => true, 'umid' => self::UMID])],
        ]);
        $client = $this->client($http);
        self::remember($client, self::UMID, 'HOLDL2');
        for ($i = 0; $i < 2; $i++) { // a repeat wait still rejects at once
            $this->assertRefuses(ErrorCode::ContractRejected, static fn () => $client->waitForTransfer(self::UMID, intervalMs: 0));
        }
        foreach ($http->requests as $r) {
            $this->assertStringNotContainsString('/receipt/', $r['path']);
        }
        $this->assertSame([self::UMID], self::memory($client)[0], 'a cancelled entry is kept');

        // Released: the entry and its reverse key both go.
        $this->assertTrue($client->waitForTransfer(self::UMID, intervalMs: 0)['success']);
        $this->assertSame([[], []], self::memory($client));
    }

    public function testKnownHoldsOlderThanAHoldAreEvictedOnInsert(): void
    {
        $client = $this->client($this->http());
        $t0 = 1_000_000_000_000;
        self::remember($client, self::hex(1), self::hex(101), $t0);
        self::remember($client, self::hex(2), self::hex(102), $t0 + 60_000);
        self::remember($client, self::hex(3), self::hex(103), $t0 + WithdrawalHold::HOLD_MS); // exactly 24 h after the first
        [$umids, $reverse] = self::memory($client);
        $this->assertSame([self::hex(2), self::hex(3)], $umids);
        $this->assertSame([self::hex(102), self::hex(103)], array_keys($reverse));
    }

    public function testKnownHoldsAreCappedOldestFirstAndReRememberingMovesToNewest(): void
    {
        $client = $this->client($this->http());
        $now = 1_000_000_000_000;
        for ($i = 0; $i < 1005; $i++) {
            self::remember($client, self::hex($i), self::hex(10_000 + $i), $now + $i);
        }
        [$umids, $reverse] = self::memory($client);
        $this->assertSame([1000, 1000], [count($umids), count($reverse)]);
        $this->assertSame(self::hex(5), $umids[0]); // the oldest five went first
        $this->assertSame(self::hex(1004), $umids[999]);

        // Re-remembering an existing umid refreshes it to newest rather than duplicating.
        self::remember($client, self::hex(5), self::hex(10_005), $now + 2000);
        self::remember($client, self::hex(2000), self::hex(12_000), $now + 2001);
        [$umids] = self::memory($client);
        $this->assertContains(self::hex(5), $umids);
        $this->assertNotContains(self::hex(6), $umids);
        $this->assertSame(1000, count($umids));
    }

    public function testForgetHoldIsADirectLookupAndCorrect(): void
    {
        $client = $this->client($this->http());
        $now = 1_000_000_000_000;
        for ($i = 0; $i < 1000; $i++) {
            self::remember($client, self::hex($i), self::hex(10_000 + $i), $now);
        }
        self::forget($client, self::hex(10_500));
        [$umids, $reverse] = self::memory($client);
        $this->assertNotContains(self::hex(500), $umids);
        $this->assertArrayNotHasKey(self::hex(10_500), $reverse);
        $this->assertSame([999, 999], [count($umids), count($reverse)]);
        self::forget($client, str_repeat('0', 63) . 'z'); // an unknown hold is a no-op
        $this->assertSame(999, count(self::memory($client)[0]));
    }

    public function testASendResultCanBePassedToWaitForTransferDirectly(): void
    {
        $http = $this->http(
            ['/book/orders' => [self::ok([])], '/console/stream/HOLDL2' => [self::ok(self::holdDoc())]],
            [self::committed(['$responses' => [['hold' => ['id' => 'HOLDL2', 'kind' => 'l2', 'until' => self::FUTURE]]]])],
        );
        $client = $this->client($http);
        $sent = $client->transferOnLedger('niles', self::OTHER, '1.5');
        $this->assertRefuses(ErrorCode::WithdrawalHeld, static fn () => $client->waitForTransfer($sent));
    }

    public function testWaitForTransferTimesOutWithAPlainRuntimeExceptionNotAVarnirOne(): void
    {
        $client = $this->client($this->http(['/receipt/' . self::UMID => [['status' => 200, 'text' => 'Invalid UMID']]]));
        try {
            $client->waitForTransfer(self::UMID, timeoutMs: 40, intervalMs: 5);
            $this->fail('a transfer with no receipt returned');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(VarnirException::class, $e);
            $this->assertStringContainsString('had not completed after 40ms', $e->getMessage());
        }
    }

    public function testAnOwnerKeyIsRecognisedWithoutAReadWhenItHashesToTheIdentity(): void
    {
        $identity = Keys::computeIdentity(Signing::publicKeyFor(self::PRIVATE_KEY));
        $http = $this->http(
            ['/console/stream/HOLDL1' => [self::ok(['toAddress' => 'T', 'hold' => ['id' => 'HOLDL1', 'kind' => 'l1', 'state' => 'held', 'until' => self::FUTURE]])]],
            [self::committed(['$responses' => [['hold' => ['id' => 'HOLDL1', 'kind' => 'l1', 'state' => 'released-early', 'until' => self::FUTURE]]]])],
        );
        $result = $this->client($http, $identity)->speedUpTransfer('HOLDL1', self::CODE);
        $this->assertTrue($result['released']);
        foreach ($http->requests as $request) {
            $this->assertStringNotContainsString('%3Astream', $request['path'], 'the authority list was read for a key that is the identity');
        }
    }

    public function testSetWithdrawalHoldReportsTheSubmitTimeWhenOnAndAFallbackWhenOffCannotBeReadBack(): void
    {
        $identity = Keys::computeIdentity(Signing::publicKeyFor(self::PRIVATE_KEY));
        $now = WithdrawalHold::nowMs();
        $on = $this->client($this->http([], [self::committed()]), $identity)->setWithdrawalHold(true);
        $this->assertEqualsWithDelta($now, WithdrawalHold::parseInstant($on['effectiveAt']), 5000);

        // Off, with neither $responses nor a readable identity: submit time + 24 hours.
        $off = $this->client($this->http([], [self::committed()]), $identity)->setWithdrawalHold(false);
        $this->assertEqualsWithDelta($now + WithdrawalHold::DISABLE_DELAY_MS, WithdrawalHold::parseInstant($off['effectiveAt']), 5000);
    }

    public function testLearnKnownAddressesRefusesBadIdsAndAnEmptyCall(): void
    {
        $client = $this->client($this->http());
        $this->assertRefuses(ErrorCode::Validation, static fn () => $client->learnKnownAddresses(['nope']), 'is not a 64-character hex id');
        $this->assertRefuses(ErrorCode::Validation, static fn () => $client->learnKnownAddresses([]), 'pass at least one id');
        $this->assertRefuses(ErrorCode::Validation, static fn () => $client->learnKnownAddresses([str_repeat('a', 64)], ['xyz']), 'is not a 64-character hex id');
    }

    public function testSpeedUpOfAHoldTheKeyCannotReleaseOrThatIsLockedIsRefusedBeforeSigning(): void
    {
        // The vector key is not the identity's owner key: the authority list says stake 80.
        $http = $this->http([
            '/console/stream/' . self::IDENTITY . '%3Astream' => [self::ok(['authorities' => [['public' => self::OWNER_WIRE, 'type' => 'secp256k1', 'stake' => 80, 'label' => 'treasury']]])],
            '/console/stream/' . self::IDENTITY => [self::ok(['restrictions' => []])],
        ]);
        $this->assertRefuses(ErrorCode::HoldOwnerKeyRequired, fn () => $this->client($http)->speedUpTransfer('HOLDL1', self::CODE));
        foreach ($http->requests as $request) {
            $this->assertSame('GET', $request['verb'], 'nothing may be submitted by a key that cannot speed up');
        }

        $this->assertRefuses(ErrorCode::HoldCodeInvalid, fn () => $this->client($this->http())->speedUpTransfer('HOLDL1', 'ABCD-0000'));
    }

    // ---- G1: order proposals -------------------------------------------------

    private function ownerMeta(): array
    {
        return [
            '/console/stream/' . self::IDENTITY . '%3Astream' => [self::ok(['authorities' => [['public' => self::OWNER_WIRE, 'type' => 'secp256k1', 'stake' => 100, 'label' => 'owner']]])],
            '/console/stream/' . self::IDENTITY => [self::ok(['layer2' => []])],
        ];
    }

    public function testAnOrderThatNeedsNoApprovalIsPostedAndOneThatIsGatedAtTheGatewayIsProposed(): void
    {
        $posted = $this->http($this->ownerMeta() + ['/book/orders' => [self::ok([])]], [], ['/order' => self::ok(['status' => 'ok'])]);
        $order = $this->client($posted)->placeOrder(new \Varnir\OrderLeg('niles', '1.5'), new \Varnir\OrderLeg('niles', '1.5'), 1800000000000);
        $this->assertSame(PlacedOrder::POSTED, $order->status);
        $this->assertNull($order->proposal);

        // The state changed between the read and the post: the gateways answer APPROVAL_REQUIRED,
        // and the SAME signed order is raised for approval, once.
        $gated = $this->http(
            $this->ownerMeta() + ['/book/orders' => [self::ok([])]],
            [self::committed(['$responses' => [['proposal' => 'PROP1', 'expiresAt' => self::FUTURE]]])],
            ['/order' => self::ok(['status' => 'fail', 'code' => 'APPROVAL_REQUIRED', 'error' => 'Order needs approval'])],
        );
        $order = $this->client($gated)->placeOrder(new \Varnir\OrderLeg('niles', '1.5'), new \Varnir\OrderLeg('niles', '1.5'), 1800000000000);
        $this->assertSame(PlacedOrder::AWAITING_APPROVAL, $order->status);
        $this->assertSame('PROP1', $order->proposal);
        $this->assertSame(self::UMID, $order->umid);
        $this->assertSame(self::FUTURE, $order->expiresAt);
        $last = $gated->requests[array_key_last($gated->requests)];
        $this->assertSame('proposeOrder', $last['body']['$tx']['$entry']);
    }

    public function testAnOpenOrdersPlanCapSurfacesAsPlanLimitWithItsFacts(): void
    {
        $http = $this->http(
            $this->ownerMeta() + ['/book/orders' => [self::ok([])]],
            [],
            ['/order' => self::ok(['status' => 'fail', 'code' => 'plan_limit', 'limit' => 'openOrders', 'planId' => 'free', 'count' => 5, 'cap' => 5])],
        );
        $e = $this->assertRefuses(
            ErrorCode::PlanLimit,
            fn () => $this->client($http)->placeOrder(new \Varnir\OrderLeg('niles', '1.5'), new \Varnir\OrderLeg('niles', '1.5'), 1800000000000),
            'The Free plan allows 5 open orders',
        );
        $this->assertSame('openOrders', $e->planLimit['limit'] ?? null);
    }

    public function testProposeOrderThatCommittedButNamedNoProposalIsAnUnknownOutcomeNotAResend(): void
    {
        $http = $this->http(['/book/orders' => [self::ok([])]], [self::committed()]);
        $e = $this->assertRefuses(
            ErrorCode::OutcomeUnknown,
            fn () => $this->client($http)->proposeOrder(new \Varnir\OrderLeg('niles', '1.5'), new \Varnir\OrderLeg('niles', '1.5'), 1800000000000),
            'Do NOT resend',
        );
        $this->assertSame(self::UMID, $e->committedUmid);
    }

    private function proposalDoc(array $over = []): array
    {
        return $over + [
            'kind' => 'swap-order', 'umid' => 'U', 'identity' => self::IDENTITY,
            'order' => ['maker' => self::IDENTITY, 'give' => ['network' => 'TRX-NILE', 'token' => '#native', 'amount' => '1500000'],
                'want' => ['network' => 'TRX-NILE', 'token' => '#native', 'amount' => '1500000'], 'expire' => 4102444800000, 'salt' => 'aa'],
            'sig' => 'S', 'orderHash' => 'H', 'proposedBy' => str_repeat('f', 64), 'at' => '2026-10-02T12:00:00.000Z',
            'expiresAt' => self::FUTURE,
        ];
    }

    public function testApproveAndVoidRefuseWhatTheLedgerWouldRefuseBeforeAnythingIsSigned(): void
    {
        $treasury = [
            '/console/stream/' . self::IDENTITY . '%3Astream' => [self::ok(['authorities' => [['public' => self::OWNER_WIRE, 'type' => 'secp256k1', 'stake' => 80, 'label' => 'treasury']]])],
            '/console/stream/' . self::IDENTITY => [self::ok(['restrictions' => []])],
        ];
        $cases = [
            'already approved' => [['approved' => 'U2', 'approvedBy' => 'k'], ErrorCode::AlreadySettled, 'already approved'],
            'voided' => [['voided' => 'U2', 'voidedBy' => 'k'], ErrorCode::AlreadySettled, 'was voided'],
            'window ended' => [['expiresAt' => '2020-01-01T00:00:00.000Z'], ErrorCode::Expired, 'approval window ended'],
            'order expired' => [['order' => ['expire' => 1000] + $this->proposalDoc()['order']], ErrorCode::Expired, 'the order itself has expired'],
            'own proposal' => [['proposedBy' => hash('sha256', self::OWNER_WIRE)], ErrorCode::TreasuryGated, 'raised by this same key'],
        ];
        foreach ($cases as $name => [$over, $code, $text]) {
            $http = $this->http(['/console/stream/PROP' => [self::ok($this->proposalDoc($over))]] + $treasury);
            $this->assertRefuses($code, fn () => $this->client($http)->approveOrder('PROP'), $text);
            foreach ($http->requests as $request) {
                $this->assertSame('GET', $request['verb'], "{$name}: nothing may be submitted");
            }
        }
        $this->assertRefuses(ErrorCode::NotFound, fn () => $this->client($this->http(['/console/stream/PROP' => [self::ok(['kind' => 'transfer'])]]))->approveOrder('PROP'), 'is not an order proposal');

        // A key below stake 80 cannot approve; void is open to the proposer, or to a treasury key.
        $weak = [
            '/console/stream/' . self::IDENTITY . '%3Astream' => [self::ok(['authorities' => [['public' => self::OWNER_WIRE, 'type' => 'secp256k1', 'stake' => 10, 'label' => 'agent']]])],
            '/console/stream/' . self::IDENTITY => [self::ok(['restrictions' => []])],
        ];
        $http = $this->http(['/console/stream/PROP' => [self::ok($this->proposalDoc())]] + $weak);
        $this->assertRefuses(ErrorCode::NotOwner, fn () => $this->client($http)->approveOrder('PROP'), 'approving needs a live key');
        $this->assertRefuses(ErrorCode::NotOwner, fn () => $this->client($http)->voidOrderProposal('PROP'), 'voiding needs the key that raised it');

        $mine = $this->http(['/console/stream/PROP' => [self::ok($this->proposalDoc(['proposedBy' => hash('sha256', self::OWNER_WIRE)]))]] + $weak, [self::committed()]);
        $this->assertSame(['proposal' => 'PROP', 'umid' => self::UMID], $this->client($mine)->voidOrderProposal('PROP'));
    }

    public function testListPendingOrderApprovalsDropsWhatTheProposalStreamSaysIsDone(): void
    {
        $summary = ['give' => ['network' => 'TRX-NILE', 'token' => '#native', 'amount' => '1'], 'want' => ['network' => 'SEP', 'token' => '#native', 'amount' => '2']];
        $http = $this->http([
            '/console/stream/' . self::IDENTITY => [self::ok(['pendingOrderApprovals' => ['OPEN' => $summary, 'DONE' => $summary, 'GONE' => $summary]])],
            '/console/stream/OPEN' => [self::ok($this->proposalDoc())],
            '/console/stream/DONE' => [self::ok($this->proposalDoc(['approved' => 'U9']))],
        ]);
        $pending = $this->client($http)->listPendingOrderApprovals();
        $this->assertCount(1, $pending);
        $this->assertSame('OPEN', $pending[0]->id);
        $this->assertSame('H', $pending[0]->orderHash);
        $this->assertSame('SEP', $pending[0]->want['network']);
        $this->assertSame(4102444800000, $pending[0]->expire);
        $this->assertFalse($pending[0]->isExpired);
    }

    // ---- balances ------------------------------------------------------------

    public function testAnApprovedOrdersGiveIsNotReservedASecondTime(): void
    {
        $http = $this->http([
            '/console/stream/' . self::IDENTITY => [self::ok(['layer2' => ['TRX-NILE' => ['#native' => ['balance' => '1000']]], 'orderHold' => ['HELD' => ['network' => 'TRX-NILE', 'amount' => '300']]])],
            '/book/orders' => [self::ok([
                ['orderHash' => 'HELD', 'order' => ['maker' => self::IDENTITY, 'give' => ['network' => 'TRX-NILE', 'token' => '#native', 'amount' => '300']]],
                ['orderHash' => 'OPEN', 'order' => ['maker' => self::IDENTITY, 'give' => ['network' => 'TRX-NILE', 'token' => '#native', 'amount' => '200']]],
            ])],
        ]);
        $balances = $this->client($http, recovery: false)->getBalances();
        $this->assertCount(1, $balances);
        $this->assertSame(['200', '800', '300', true], [$balances[0]->reserved, $balances[0]->available, $balances[0]->held, $balances[0]->reservedKnown]);
    }

    public function testARecoveredIdentitysHoldsDoNotCountHere(): void
    {
        $http = $this->http([
            '/console/stream/' . self::IDENTITY => [self::ok(['layer2' => [], 'recoveredTo' => str_repeat('a', 64), 'orderHold' => ['HELD' => ['network' => 'TRX-NILE', 'amount' => '300']]])],
            '/book/orders' => [self::ok([])],
        ]);
        $this->assertSame([], $this->client($http)->getBalances());
    }

    // ---- keys ------------------------------------------------------------------

    public function testAddKeyRefusesWhatIsWrongBeforeSigning(): void
    {
        $http = $this->http();
        $client = $this->client($http);
        $this->assertRefuses(ErrorCode::Validation, fn () => $client->addKey(self::PUBLIC_KEY, 'ml-dsa-65'), "does not match the key's actual type");
        $this->assertRefuses(ErrorCode::Validation, fn () => $client->addKey(self::PUBLIC_KEY, role: 'owner'), 'unknown key role');
        $this->assertRefuses(ErrorCode::Validation, fn () => $client->addKey(self::PUBLIC_KEY, role: 'offledger', approvalThreshold: '0'), 'not an offledger key');
        $this->assertRefuses(ErrorCode::Validation, fn () => $client->addKey(self::PUBLIC_KEY, role: 'proposer', approvalThreshold: '0'), 'not a proposer');
        $this->assertRefuses(
            ErrorCode::Validation,
            fn () => $client->addKey(self::PUBLIC_KEY, policy: ['version' => 1, 'rules' => ['TRX-NILE:#native' => ['periodCap' => '9']]]),
            'periodCap without windowMs',
        );
        $this->assertSame([], $http->requests, 'nothing may be sent for a refused key');
    }

    public function testAnEmptyPolicyRulesMapIsAnObjectOnTheLedgerNotAList(): void
    {
        $http = $this->http([], [self::committed()]);
        $this->client($http)->addKey(self::PUBLIC_KEY, policy: ['version' => 1, 'rules' => []]);
        $this->assertStringContainsString('"policy":{"version":1,"rules":{}}', $http->rawBodies[0]);
    }

    public function testAKeyLifetimeIsCheckedClientSide(): void
    {
        $identity = Keys::computeIdentity(self::PUBLIC_KEY);
        $other = self::PUBLIC_KEY;
        $future = gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 30);

        $client = $this->client($this->http(), $identity);
        $this->assertRefuses(ErrorCode::Validation, fn () => $client->addKey($other, expire: '2030-01-01'), 'explicit zone');
        $this->assertRefuses(ErrorCode::Validation, fn () => $client->addKey($other, expire: '2030-02-31T00:00:00Z'), 'not a real date');
        $this->assertRefuses(ErrorCode::Validation, fn () => $client->addKey($other, expire: '2020-01-01T00:00:00Z'), 'already in the past');
        $this->assertRefuses(ErrorCode::Validation, fn () => $client->addKey($other, expire: $future), "own stake-100 owner key");

        // Another identity: the key being given a lifetime must not be the only one without one.
        $only = $this->http(
            [
                '/console/stream/' . self::IDENTITY . '%3Astream' => [self::ok(['authorities' => [['public' => self::PUBLIC_KEY, 'type' => 'secp256k1', 'stake' => 80, 'label' => 'x']]])],
                '/console/stream/' . self::IDENTITY => [self::ok(['restrictions' => []])],
            ],
        );
        $this->assertRefuses(ErrorCode::Validation, fn () => $this->client($only)->addKey($other, expire: $future), 'only key');

        $spare = $this->http(
            [
                '/console/stream/' . self::IDENTITY . '%3Astream' => [self::ok(['authorities' => [
                    ['public' => self::PUBLIC_KEY, 'type' => 'secp256k1', 'stake' => 80, 'label' => 'x'],
                    ['public' => self::OWNER_WIRE, 'type' => 'secp256k1', 'stake' => 100, 'label' => 'owner'],
                ]])],
                '/console/stream/' . self::IDENTITY => [self::ok(['restrictions' => []])],
            ],
            [self::committed()],
        );
        $this->assertSame(self::UMID, $this->client($spare)->addKey($other, expire: $future));
        $post = $spare->requests[array_key_last($spare->requests)];
        $this->assertSame($future, $post['body']['$tx']['$i']['owner']['add']['expire']);
    }

    public function testTheOwnerKeyCannotBeAddedAgainInAnyRole(): void
    {
        $http = $this->http([], [self::committed()]);
        // OWNER_WIRE signs here; the identity is not its hash.
        $signer = $this->client($http);
        // The key the identity was computed from is the owner's, whichever key is signing.
        $founder = $this->client($http, Keys::computeIdentity(self::PUBLIC_KEY));
        foreach (['proposer', 'dual', 'verifier', 'readonly', 'offledger'] as $role) {
            foreach ([[$signer, self::OWNER_WIRE], [$signer, strtoupper(substr(self::OWNER_WIRE, 2))], [$founder, self::PUBLIC_KEY]] as [$client, $key]) {
                $this->assertRefuses(ErrorCode::Validation, fn () => $client->addKey($key, role: $role), 'own stake-100 owner key');
            }
        }
        $this->assertSame([], $http->requests, 'nothing may be sent for a refused key');
    }

    // ---- recovery and tenancy ------------------------------------------------------

    public function testTheRecoveryAndTenantMethodsNameTheContractIdTheyNeed(): void
    {
        $client = $this->client($this->http(), recovery: false);
        $this->assertRefuses(ErrorCode::Validation, fn () => $client->disableRecovery(), 'recoveryContract');
        $this->assertRefuses(ErrorCode::Validation, fn () => $client->cancelRecovery('R'), 'recoveryContract');
        $this->assertRefuses(ErrorCode::Validation, fn () => $client->getRecoveryBond(), 'recoveryContract');
        $this->assertRefuses(ErrorCode::Validation, fn () => Client::startRecovery(self::PRIVATE_KEY, self::OTHER, self::IDENTITY, ['https://node.test'], ''), 'recovery');
    }

    public function testLeaveTenantRefusesItsOwnIdentityAndTreatsOtherRefusalsAsErrors(): void
    {
        $client = $this->client($this->http());
        $this->assertRefuses(ErrorCode::Validation, static fn () => $client->leaveTenant(self::IDENTITY), 'names this identity');

        $rejected = $this->http([], [['$summary' => ['commit' => 0, 'errors' => ['Varnir.Tenants: the record belongs to another tenant']]]]);
        $this->assertRefuses(ErrorCode::ContractRejected, fn () => $this->client($rejected)->leaveTenant(), 'another tenant');

        $silent = $this->http([], [['$summary' => ['commit' => 1], '$streams' => ['new' => [], 'updated' => []]]]);
        $this->assertRefuses(ErrorCode::OutcomeUnknown, fn () => $this->client($silent)->leaveTenant(), 'no transaction id');
    }

    // ---- watchPendingApprovals -------------------------------------------------------

    private static function approval(string $id): PendingApproval
    {
        return new PendingApproval($id, 'U' . $id, 'TRX-NILE', '#native', '1', null, null, null, false);
    }

    public function testTheWatcherPollsAtOnceReportsEachIdOnceAndNeverEndsOnAnError(): void
    {
        $batches = [[self::approval('a'), self::approval('b')], 'boom', [self::approval('a'), self::approval('c')], []];
        $reported = [];
        $errors = [];
        $waits = [];
        $watcher = null;
        $watcher = new PendingApprovalWatcher(
            function () use (&$batches): array {
                $next = array_shift($batches);
                if (!is_array($next)) {
                    throw new \RuntimeException((string) $next);
                }

                return $next;
            },
            function (PendingApproval $a) use (&$reported): void {
                $reported[] = $a->id;
            },
            2500,
            function (\Throwable $e) use (&$errors): void {
                $errors[] = $e->getMessage();
            },
            function (int $ms) use (&$waits, &$watcher, &$batches): void {
                $waits[] = $ms;
                if ($batches === []) {
                    $watcher->stop();
                }
            },
        );
        $watcher->run();

        // The first poll ran before any wait; a is reported once though it came back; the error did not end it.
        $this->assertSame(['a', 'b', 'c'], $reported);
        $this->assertSame(['boom'], $errors);
        $this->assertSame([2500, 2500, 2500, 2500], $waits);
        $this->assertTrue($watcher->isStopped());
    }

    public function testAStoppedWatcherReportsNothingFurtherAndSwallowsErrorsWithoutAHandler(): void
    {
        $reported = [];
        $watcher = null;
        $watcher = new PendingApprovalWatcher(
            static fn (): array => [self::approval('a'), self::approval('b')],
            function (PendingApproval $a) use (&$reported, &$watcher): void {
                $reported[] = $a->id;
                $watcher->stop();
            },
        );
        $watcher->poll();
        $this->assertSame(['a'], $reported, 'b must not be reported after stop()');

        $quiet = new PendingApprovalWatcher(static function (): array {
            throw new \RuntimeException('x');
        }, static function (): void {
        });
        $quiet->poll();
        $this->assertFalse($quiet->isStopped());
    }

    public function testClientWatchPendingApprovalsListsThroughListPendingApprovals(): void
    {
        $http = $this->http(['/console/stream/' . self::IDENTITY => [self::ok(['pendingTreasury' => []])]]);
        $reported = [];
        $watcher = $this->client($http)->watchPendingApprovals(static function () use (&$reported): void {
            $reported[] = 1;
        });
        $watcher->poll();
        $watcher->poll();
        $this->assertSame([], $reported);
        $this->assertCount(2, $http->requests);
    }
}
