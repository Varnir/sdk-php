<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\CheckedHttpClient;
use Varnir\Client;
use Varnir\ErrorCode;
use Varnir\GatewayHttpError;
use Varnir\Keys;
use Varnir\Settlement;
use Varnir\Transport;
use Varnir\VarnirException;

/**
 * Send() routes by settlement mode: it settles on the ledger (no L1 gas)
 * when `to` is a Varnir identity, or an address of a Varnir wallet the
 * ledger can still credit; otherwise it takes (or, under Settlement::L1,
 * always takes) the pre-existing L1 withdrawal path.
 *
 * Ported from the TS reference's test/
 * send-routing.test.ts - these are the same 8 cases (case 7 and case 8 each
 * split into their auto/ledger sub-cases, as separate PHPUnit tests), plus
 * two gateway-failover tests the controller notes call for directly on
 * Transport::getChecked.
 *
 * One deliberate deviation, matching the reference's own: the L1 path's
 * POST carries $entry "sign" - the contract's own vote() rewrites it to
 * "presign" server-side - so these assert "sign", the value this client
 * actually sends.
 */
final class SendRoutingTest extends TestCase
{
    private const RECIPIENT_IDENTITY = 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff';
    private const CHAIN = 'niles';

    private function client(RouteStub $stub): Client
    {
        $pair = Keys::generateKey(Keys::SECP256K1);

        return Client::create(
            identity: $pair->identity(),
            privateKey: $pair->privateKey,
            nodes: ['https://node.invalid'],
            transferContract: 'transfercontract',
            gateways: ['https://gateway.invalid'],
            http: $stub,
        );
    }

    // ---- gateway failover, asserted directly on Transport::getChecked -----

    public function testGetCheckedResolvesFromTheSecondGatewayWhenTheFirstIs404(): void
    {
        $transport = new Transport(
            ['https://gw1.invalid', 'https://gw2.invalid'],
            http: new PerNodeStatusStub([
                'https://gw1.invalid' => ['status' => 404, 'body' => '{"status":404,"error":"not found"}'],
                'https://gw2.invalid' => ['status' => 200, 'body' => '{"id":"W","owner":"B"}'],
            ]),
        );

        $result = $transport->getChecked('/wallets/by-address/TRX-NILE/0xdead');

        $this->assertSame(['id' => 'W', 'owner' => 'B'], $result);
    }

    public function testGetCheckedReportsA500ThenA404AsNotFound(): void
    {
        $transport = new Transport(
            ['https://gw1.invalid', 'https://gw2.invalid'],
            http: new PerNodeStatusStub([
                'https://gw1.invalid' => ['status' => 500, 'body' => 'boom'],
                'https://gw2.invalid' => ['status' => 404, 'body' => '{"status":404,"error":"not found"}'],
            ]),
        );

        try {
            $transport->getChecked('/wallets/by-address/TRX-NILE/0xdead');
            $this->fail('expected a GatewayHttpError');
        } catch (GatewayHttpError $e) {
            $this->assertSame(404, $e->status, 'a 500-then-404 sequence must report as not-found, not the 500');
        }
    }

    // ---- Case 1: `to` is a 64-hex identity - settles on the ledger, no lookup. ---

    public function testCase1IdentityDirectSettlesOnLedgerNoLookup(): void
    {
        $stub = new RouteStub();
        $client = $this->client($stub);

        $result = $client->send(self::CHAIN, self::RECIPIENT_IDENTITY, '1');

        $tx = $stub->sent[0];
        $this->assertSame('transfer', $tx['$entry'], 'a send to an identity must use the transfer entry');
        $this->assertSame(self::RECIPIENT_IDENTITY, $tx['$o']['to']['$stream']);
        $this->assertArrayNotHasKey(
            'wallet',
            $tx['$o']['to'],
            'no $o.to.wallet - the recipient was named directly, not resolved'
        );
        $this->assertSame(0, $stub->lookupCalls, 'the lookup was never called');
        $this->assertSame('ledger', $result->settledOn);
    }

    // ---- Case 2: `to` is an address that resolves to a Varnir wallet. ---

    public function testCase2ResolvableAddressSettlesOnLedger(): void
    {
        $stub = new RouteStub();
        $stub->lookupStatus = 200;
        $stub->lookupBody = '{"id":"W","owner":"B"}';
        $client = $this->client($stub);
        $address = 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH';

        $result = $client->send(self::CHAIN, $address, '1');

        $tx = $stub->sent[0];
        $this->assertSame('transfer', $tx['$entry'], 'a resolved address must use the transfer entry');
        $this->assertSame('B', $tx['$o']['to']['$stream'], '$o.to must be the resolved owner');
        $this->assertSame('W', $tx['$o']['to']['wallet'], '$o.to must carry the resolved wallet');
        $this->assertSame(
            $address,
            $tx['$i']['owner']['toAddress'],
            '$i.owner.toAddress must be the address that was actually looked up'
        );
        $this->assertSame('ledger', $result->settledOn);
    }

    // ---- Case 3: the lookup 404s - falls back to the pre-existing L1 path. ---

    public function testCase3A404LookupFallsBackToL1(): void
    {
        $stub = new RouteStub(); // default: 404
        $client = $this->client($stub);
        $address = 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH';

        $result = $client->send(self::CHAIN, $address, '1');

        $tx = $stub->sent[0];
        $this->assertSame('sign', $tx['$entry'], "a 404 lookup must take today's L1 path (the client's own 'sign' entry)");
        $this->assertSame($address, $tx['$i']['owner']['to'], 'the L1 body must still name the raw address');
        $this->assertSame('l1', $result->settledOn);
    }

    // ---- Case 4: the lookup resolves to an unassigned pool wallet (owner: null) - L1 path. ---

    public function testCase4UnassignedPoolWalletFallsBackToL1(): void
    {
        $stub = new RouteStub();
        $stub->lookupStatus = 200;
        $stub->lookupBody = '{"owner":null}';
        $client = $this->client($stub);

        $result = $client->send(self::CHAIN, 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH', '1');

        $this->assertSame('sign', $stub->sent[0]['$entry'], 'an unassigned pool wallet (owner: null) must take the L1 path');
        $this->assertSame('l1', $result->settledOn);
    }

    // ---- Case 5: settlement L1 skips the lookup entirely, even for a resolvable address. ---

    public function testCase5SettlementL1SkipsTheLookupEntirely(): void
    {
        $stub = new RouteStub();
        $stub->lookupStatus = 200;
        $stub->lookupBody = '{"id":"W","owner":"B"}';
        $client = $this->client($stub);

        $result = $client->send(self::CHAIN, 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH', '1', settlement: Settlement::L1);

        $this->assertSame('sign', $stub->sent[0]['$entry'], "settlement 'l1' must take the L1 path");
        $this->assertSame(0, $stub->lookupCalls, 'the lookup must never be called');
        $this->assertSame('l1', $result->settledOn);
    }

    // ---- Case 6: settlement ledger with a 404 lookup - refuses, sends nothing. ---

    public function testCase6SettlementLedgerWithNoRouteRefuses(): void
    {
        $stub = new RouteStub(); // default: 404
        $client = $this->client($stub);
        $address = 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH';

        try {
            $client->send(self::CHAIN, $address, '1', settlement: Settlement::Ledger);
            $this->fail("settlement 'ledger' with no route did not refuse");
        } catch (VarnirException $e) {
            $this->assertSame(ErrorCode::Validation, $e->errorCode);
            $this->assertSame(
                ErrorCode::Validation->value . ": {$address} is not a Varnir identity or wallet on "
                . self::CHAIN . ", and settlement 'ledger' does not allow L1",
                $e->getMessage(),
            );
        }
        $this->assertSame([], $stub->sent, 'nothing should have been posted to the ledger');
    }

    // ---- Case 7: the lookup itself fails (network error, not a 404). ---

    public function testCase7AutoFallsBackToL1WhenTheLookupItselfFails(): void
    {
        // 'auto' must not block a payment on a lookup outage - falls back to L1.
        $stub = new RouteStub();
        $stub->lookupNetworkError = true;
        $client = $this->client($stub);

        $result = $client->send(self::CHAIN, 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH', '1');

        $this->assertSame('sign', $stub->sent[0]['$entry'], "'auto' must fall back to L1 when the lookup itself fails (not a 404)");
        $this->assertSame('l1', $result->settledOn);
    }

    public function testCase7LedgerNeverDowngradesOnALookupOutage(): void
    {
        // 'ledger' never silently downgrades to L1 - the same failure throws.
        $stub = new RouteStub();
        $stub->lookupNetworkError = true;
        $client = $this->client($stub);

        try {
            $client->send(self::CHAIN, 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH', '1', settlement: Settlement::Ledger);
            $this->fail("settlement 'ledger' rethrows a lookup outage instead of falling back");
        } catch (VarnirException) {
            // expected
        }
        $this->assertSame([], $stub->sent, 'nothing should have been posted to the ledger');
    }

    // ---- Case 8: the address resolves, but the wallet's owner was recovered. ---

    public function testCase8AutoFallsBackToL1WhenTheOwnerWasRecovered(): void
    {
        // 'auto': the ledger credit is refused, so it falls back to L1 - the
        // deposit lands there and is later swept to the new identity.
        $newIdentity = str_repeat('c', 64);
        $stub = new RouteStub();
        $stub->lookupStatus = 200;
        $stub->lookupBody = '{"id":"W","owner":"B"}';
        $stub->postResponder = static function (array $tx, int $callIndex) use ($newIdentity): ?array {
            return $callIndex === 1 ? ['commit' => 0, 'errors' => ["Identity recovered - new identity is {$newIdentity}"]] : null;
        };
        $client = $this->client($stub);

        $result = $client->send(self::CHAIN, 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH', '1');

        $this->assertCount(2, $stub->sent, 'exactly two transactions must have been attempted: the ledger credit, then the L1 fallback');
        $this->assertSame('transfer', $stub->sent[0]['$entry'], 'the first attempt must be the ledger transfer');
        $this->assertSame('sign', $stub->sent[1]['$entry'], 'the second attempt must be the L1 path');
        $this->assertSame('l1', $result->settledOn);
    }

    public function testCase8LedgerRethrowsTheRecoveredIdentityRefusal(): void
    {
        // 'ledger': rethrows the recovered-identity refusal instead of falling back.
        $newIdentity = str_repeat('c', 64);
        $stub = new RouteStub();
        $stub->lookupStatus = 200;
        $stub->lookupBody = '{"id":"W","owner":"B"}';
        $stub->postResponder = static fn (array $tx, int $callIndex): array => [
            'commit' => 0,
            'errors' => ["Identity recovered - new identity is {$newIdentity}"],
        ];
        $client = $this->client($stub);

        try {
            $client->send(self::CHAIN, 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH', '1', settlement: Settlement::Ledger);
            $this->fail("settlement 'ledger' must rethrow the recovered-identity refusal");
        } catch (VarnirException $e) {
            $this->assertStringContainsString('Identity recovered', $e->getMessage());
        }
        $this->assertCount(1, $stub->sent, 'no L1 fallback should have been attempted');
    }
}

/**
 * Routes every request by shape, the same way RequestVectorsTest's Recorder
 * does but answering rather than merely capturing - the send-routing tests
 * need real responses, not just a record of what was sent:
 *
 *  - GET .../wallets/by-address/...  -> lookupStatus/lookupBody (default: a
 *                                       404, "not a Varnir address" - the
 *                                       gateway's real 404 body, and the
 *                                       common case when a test does not
 *                                       care about it), or a simulated
 *                                       network failure when
 *                                       lookupNetworkError is set.
 *  - any other GET (the advisory /orders read)  -> a benign empty answer.
 *  - a POST carrying $tx             -> captured in `sent`; answered by
 *                                       `postResponder($tx, $callIndex)`
 *                                       when set, else a plain commit.
 */
final class RouteStub implements CheckedHttpClient
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    public int $lookupCalls = 0;
    public int $lookupStatus = 404;
    public ?string $lookupBody = '{"status":404,"error":"not found"}';
    public bool $lookupNetworkError = false;

    /** @var null|callable(array<string, mixed>, int): (array{commit?: int, errors?: list<string>}|null) */
    public $postResponder = null;

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        $result = $this->sendChecked($method, $url, $body, $headers);

        return $result === null ? null : $result['body'];
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        if (str_contains($url, '/wallets/by-address/')) {
            $this->lookupCalls++;
            if ($this->lookupNetworkError) {
                return null;
            }

            return ['status' => $this->lookupStatus, 'body' => $this->lookupBody ?? '{}'];
        }

        if ($method === 'POST' && $body !== null && str_contains($body, '$tx')) {
            $envelope = json_decode($body, true);
            $tx = is_array($envelope) && is_array($envelope['$tx'] ?? null) ? $envelope['$tx'] : [];
            $this->sent[] = $tx;
            $callIndex = count($this->sent);

            $outcome = ($this->postResponder !== null ? ($this->postResponder)($tx, $callIndex) : null) ?? [];
            $commit = $outcome['commit'] ?? 1;
            $errors = $outcome['errors'] ?? [];

            $response = json_encode([
                '$umid' => 'umid-' . $callIndex,
                '$summary' => ['commit' => $commit, 'errors' => $errors],
            ]);

            return ['status' => 200, 'body' => (string) $response];
        }

        // A benign empty answer for the advisory /orders read.
        return ['status' => 200, 'body' => '[]'];
    }
}

/**
 * Answers a fixed status/body per HOST prefix, regardless of path or method
 * - for asserting Transport::getChecked's own gateway-failover behaviour
 * directly, independent of anything Client does with it.
 */
final class PerNodeStatusStub implements CheckedHttpClient
{
    /** @param array<string, array{status: int, body: string}> $byHost keyed by host prefix */
    public function __construct(private readonly array $byHost)
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        $result = $this->sendChecked($method, $url, $body, $headers);

        return $result === null ? null : $result['body'];
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        foreach ($this->byHost as $host => $answer) {
            if (str_starts_with($url, $host)) {
                return $answer;
            }
        }

        return null;
    }
}
