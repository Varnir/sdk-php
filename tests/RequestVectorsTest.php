<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\Client;
use Varnir\HttpClient;
use Varnir\OrderLeg;
use Varnir\PayoutSpeed;
use Varnir\Settlement;
use Varnir\SignedOrder;
use Varnir\Signing;
use Varnir\SwapTx;

/** One request as it went out. */
final class RecordedRequest
{
    /** @param list<string> $headerNames */
    public function __construct(
        public readonly string $verb,
        public readonly string $path,
        public readonly ?string $body,
        public readonly array $headerNames,
        /** The X-Varnir-Api-Key header's value, when there was one: which key signed is the point of useApiKey. */
        public readonly ?string $apiKey = null,
    ) {
    }

    /**
     * Which service this was for, BY PATH PREFIX - the same discriminator
     * the recorder uses. Not by origin: the client resolves both bases
     * itself, and an origin check reported "gateway" for /api routes when
     * the generator first tried it.
     */
    public function base(): string
    {
        return str_starts_with($this->path, '/api/') ? 'api' : 'gateway';
    }
}

/**
 * The network, replaced: records what was sent and answers with a canned
 * body, so a client method can be driven to the point of issuing its
 * request without anything being executed.
 */
final class Recorder implements HttpClient
{
    /** @var list<RecordedRequest> */
    public array $requests = [];

    /** Paused while a test builds a fixture, so the setup is not recorded. */
    public bool $recording = true;

    /** @param array<string, string> $responses path => response body */
    public function __construct(public array $responses = [])
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        $parts = parse_url($url);
        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }

        if ($this->recording) {
            $this->requests[] = new RecordedRequest($method, $path, $body, array_keys($headers), $headers['X-Varnir-Api-Key'] ?? null);
        }

        return $this->responses[$path] ?? null;
    }
}

/**
 * The REQUEST vectors: what this client SENDS.
 *
 * core.json pins what the SDKs compute. It says nothing about what they
 * send, and that gap is not theoretical - this port and the Go one both
 * shipped `getBalances` against `/api/balances/{identity}`, an endpoint that
 * does not exist. Their tests used a fake transport and asserted the
 * RESPONSE, so nothing noticed. Three bugs this year got through the same
 * way, two of them invented endpoints.
 *
 * So this asserts the request: verb, base URL, path, header NAMES and the
 * exact body, field order included, against `tests/vectors/requests.json` -
 * generated FROM the TypeScript reference client, which is what makes it
 * evidence rather than a second opinion about the spec.
 *
 * IT ITERATES THE FILE, never a hand-written list. A recorded method nobody
 * ported is a red test rather than silence, and the only way out is the
 * named allow-list below, which carries a reason per entry.
 */
final class RequestVectorsTest extends TestCase
{
    private const IDENTITY = '3518a21e0e856e212dd79ab6e381d598388794c9b76f05258845fd2f07b4d256';
    private const OTHER = '9a1d4c0f7b23e8d6a5c4b3920e1f8d7c6b5a49382716f0e9d8c7b6a5948372f1';
    private const PRIVATE_KEY = '0xe01fea8a48e2854fdd0255c12b1d704967d9401f11c3f4980006ced8977574dc';
    private const PUBLIC_KEY = '0x02a1633cafcc01ebfb6d78e39f687a1f0995c62fc95f51ead10a02ee0be551b5dc';
    private const ADDRESS = 'TLyqzVGLV1srkB7dToTAEqgDSfPtXRJZYH';
    private const VARNIR_ADDRESS = 'TLa2f6VPqDgRE67v1736s7bJ8Ray5wYjU7';
    private const CHAIN = 'niles';
    private const EXPIRE = 1800000000000;
    private const SPEED_UMID = 'c0ffee0000000000000000000000000000000000000000000000000000000000';
    /** PRIVATE_KEY's own on-wire public key, the authority a confirm checks. */
    private const OWN_WIRE_KEY = '0x02a7451395735369f2ecdfc829c0f774e88ef1303dfe5b2f04dbaab30a535dfdd6';

    private const TRANSFER_CONTRACT = '088067b4445fe980865ae3c7fcf20564580abe0ca3f08bf123719c4a75611d1f';
    private const KEYS_CONTRACT = 'b6270b7200a7deefdd568a2cb174f5658af5756b021adc67a6dd7e958e8994c1';
    private const SWAP_CONTRACT = '0a1bfa700f4d0798442c985c6b677a2819e3c67250fda438bca377c4fb7dff29';
    private const ASSIGN_OWNER_CONTRACT = 'fd9e832e1169d5fb1aa7a591cdbd8bb74dff7addde4e26176bf21f6569ef8e64';
    private const TOKEN_REGISTRY = 'cfc6d4133fbe5ea99762c7b8dd9925074b158bf3ad24dc88cd2c5113f2dc02c0';
    private const RECOVERY_CONTRACT = '23e033bbba208de4a7ce51f27a23ee299909847ff0f5f4f4eb5445c379f2ce79';
    private const PLANS_CONTRACT = '76f193e869e21934868647c20411a7bf168eda74da82e4635e677e479ec35420';
    private const PLANS_CONFIG = '838429b38548b2847e0cc8e2f574c7cff0ef3af065e9289dc928851384dc08ab';
    private const TENANTS_CONTRACT = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';
    private const TENANT_MASTER = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const API_PRIVATE_KEY = '0x1111111111111111111111111111111111111111111111111111111111111111';
    private const HOLD_UNTIL = '2099-01-01T00:00:00.000Z';
    private const HOLD_CODE = 'abcd-efgh-jkmn-pqrs';
    private const CHECK_ID = '0123456789abcdef0123456789abcdef';

    /**
     * Recorded methods this port deliberately does not drive, each with the
     * reason. EMPTY, and it should stay that way: an entry here is a hole in
     * the coverage that is merely visible rather than fixed.
     *
     * @var array<string, string>
     */
    private const NOT_DRIVEN = [];

    public function testEveryRecordedRequestIsWhatThisClientSends(): void
    {
        $vectors = $this->vectors();
        $recorder = new Recorder();
        $client = $this->client($recorder);

        // Built once, with recording paused, so the advisory book read each
        // makes does not land in the case being measured. Both are ordinary
        // client calls - a hand-built stub would only prove this test can
        // build stubs.
        $signed = $this->fixtureOrder($client, $recorder);
        $counterparty = $signed->withMaker(self::OTHER);
        $swap = $this->fixtureSwap($client, $recorder);

        $handlers = $this->handlers($client, $recorder, $signed, $counterparty, $swap);

        /** @var array<string, list<array<string, mixed>>> $grouped */
        $grouped = [];
        foreach ($vectors['requests'] as $entry) {
            $grouped[$entry['method']][] = $entry;
        }

        foreach ($grouped as $method => $expected) {
            if (isset(self::NOT_DRIVEN[$method])) {
                continue;
            }
            $this->assertArrayHasKey(
                $method,
                $handlers,
                "requests.json records {$method} and nothing here drives it - either port the method or add it "
                . 'to NOT_DRIVEN with a reason. A recorded method with no test is how two invented endpoints shipped.'
            );

            $recorder->requests = [];
            $recorder->responses = array_merge($this->cannedResponses(), $this->responseOverrides()[$method] ?? []);
            try {
                $handlers[$method]();
            } catch (\Throwable) {
                // Every method is RECORDED, not executed: the canned answers
                // refuse on purpose, exactly as the generator's stub does, so
                // nothing runs on past the request being measured.
            }

            // The generator deduplicates identical requests (a failover walk, or a
            // method that reads the same stream twice: speedUpTransfer on a ledger
            // hold, placeOrder's identity state), so the comparison does too.
            $issued = $this->deduplicated($recorder->requests);
            $this->assertSame(
                count($expected),
                count($issued),
                "{$method} issued " . count($issued) . ' request(s), the vector records '
                . count($expected) . ': ' . $this->describe($issued)
            );

            foreach ($expected as $index => $want) {
                $got = $issued[$index];
                $where = "{$method}[{$index}]";

                $this->assertSame($want['verb'], $got->verb, "{$where} verb");
                $this->assertSame($want['base'], $got->base(), "{$where} base URL");
                $this->assertSame($want['path'], $this->substitute($got->path), "{$where} path");

                $wantHeaders = $want['headers'] ?? [];
                $gotHeaders = $got->headerNames;
                if ($want['path'] === '/a/stream') {
                    // A node read names its own User-Agent on purpose (Cloudflare refuses a default agent); the
                    // reference's fetch adds its agent itself, so the vector does not list it.
                    $gotHeaders = array_values(array_filter($gotHeaders, static fn (string $h): bool => strtolower($h) !== 'user-agent'));
                }
                sort($gotHeaders);
                $this->assertSame($wantHeaders, $gotHeaders, "{$where} header names");

                $this->assertSame(
                    $want['body'] ?? null,
                    $this->normalisedBody($got->body),
                    "{$where} body - field ORDER is the signed message, so this compares it"
                );

                // useApiKey / useOwnKey: which key signed is the whole point.
                if (isset($want['apiKeyHeader'])) {
                    $this->assertSame(
                        $want['apiKeyHeader'],
                        $got->apiKey === Signing::publicKeyFor(self::PRIVATE_KEY) ? '{ownKey}'
                            : ($got->apiKey === Signing::publicKeyFor(self::API_PRIVATE_KEY) ? '{apiKey}' : $got->apiKey),
                        "{$where} which key signed"
                    );
                }
            }
        }
    }

    /** A handler for a method nobody records any more is dead weight - say so. */
    /** A NOT_DRIVEN entry must name a recorded method that no handler drives: otherwise it hides nothing or contradicts a handler. */
    public function testEveryNotDrivenEntryIsARecordedMethodWithNoHandler(): void
    {
        $recorded = [];
        foreach ($this->vectors()['requests'] as $entry) {
            $recorded[$entry['method']] = true;
        }
        $recorder = new Recorder();
        $client = $this->client($recorder);
        $signed = $this->fixtureOrder($client, $recorder);
        $handlers = $this->handlers($client, $recorder, $signed, $signed->withMaker(self::OTHER), $this->fixtureSwap($client, $recorder));
        foreach (array_keys(self::NOT_DRIVEN) as $method) {
            $this->assertArrayHasKey($method, $recorded, "NOT_DRIVEN lists {$method}, which is not a recorded method");
            $this->assertArrayNotHasKey($method, $handlers, "NOT_DRIVEN lists {$method}, which a handler also drives");
        }
        $this->assertSame([], array_keys(self::NOT_DRIVEN), 'NOT_DRIVEN is meant to stay empty');
    }

    public function testEveryHandlerCorrespondsToARecordedMethod(): void
    {
        $recorded = [];
        foreach ($this->vectors()['requests'] as $entry) {
            $recorded[$entry['method']] = true;
        }

        $recorder = new Recorder();
        $client = $this->client($recorder);
        $signed = $this->fixtureOrder($client, $recorder);
        $handlers = $this->handlers($client, $recorder, $signed, $signed->withMaker(self::OTHER), $this->fixtureSwap($client, $recorder));

        foreach (array_keys($handlers) as $method) {
            $this->assertArrayHasKey($method, $recorded, "{$method} is driven here but no longer recorded");
        }
    }

    /**
     * The guard the correction to this port's own spec added: a `:volatile`
     * document holds key-share material and must never be ASKED for, not
     * even to be refused by the gateway.
     */
    public function testAVolatileStreamIsNeverRequested(): void
    {
        $recorder = new Recorder($this->cannedResponses());
        $client = $this->client($recorder);

        try {
            $client->getTransferProposal('abc:volatile');
            $this->fail('a volatile stream id was read instead of refused');
        } catch (\Varnir\VarnirException $e) {
            $this->assertStringContainsString('volatile', $e->getMessage());
        }

        $this->assertSame([], $recorder->requests, 'a volatile stream id reached the network');
    }

    /**
     * A $ref outside 1-256 characters is refused before any request is
     * issued - a client-side bound, not a round trip to be told so.
     */
    public function testRefOutside1To256CharsRefusesBeforeAnyRequest(): void
    {
        $recorder = new Recorder($this->cannedResponses());
        $client = $this->client($recorder);
        $longRef = str_repeat('x', 257);

        try {
            $client->send(self::CHAIN, self::OTHER, '1.5', ref: $longRef);
            $this->fail('an over-long ref was accepted');
        } catch (\Varnir\VarnirException $e) {
            $this->assertSame(\Varnir\ErrorCode::Validation, $e->errorCode);
        }
        $this->assertSame([], $recorder->requests, 'ref validation must fail before any request is issued');

        try {
            $client->transferOnLedger(self::CHAIN, self::OTHER, '1.5', ref: $longRef);
            $this->fail('an over-long ref was accepted');
        } catch (\Varnir\VarnirException $e) {
            $this->assertSame(\Varnir\ErrorCode::Validation, $e->errorCode);
        }
        $this->assertSame([], $recorder->requests, 'ref validation must fail before any request is issued');
    }

    /**
     * The token registry is per-deployment CONFIG, not a constant. A client
     * without it must say which option to set rather than read whatever
     * stream some other deployment happens to use - wrong decimals and
     * wrong symbols, on the money path.
     */
    public function testTheTokenRegistryStreamIsRequiredRatherThanAssumed(): void
    {
        $recorder = new Recorder($this->cannedResponses());
        $client = Client::create(
            identity: self::IDENTITY,
            privateKey: self::PRIVATE_KEY,
            nodes: ['https://node.test'],
            http: $recorder,
        );

        try {
            $client->listTokens();
            $this->fail('listTokens guessed a registry stream');
        } catch (\Varnir\VarnirException $e) {
            $this->assertStringContainsString('tokenRegistryStream', $e->getMessage());
        }

        $this->assertSame([], $recorder->requests, 'a registry read went out with no registry configured');
    }

    /** A client with no apiBaseUrl must name the option, not aim /api at a gateway. */
    public function testTheApiMethodsRefuseWithoutAnApiBaseUrl(): void
    {
        $recorder = new Recorder($this->cannedResponses());
        $client = Client::create(
            identity: self::IDENTITY,
            privateKey: self::PRIVATE_KEY,
            nodes: ['https://node.test'],
            http: $recorder,
        );

        try {
            // listInvoices, not listWallets: wallets moved to the gateway
            // and no longer need the API base at all.
            $client->listInvoices();
            $this->fail('listInvoices ran without an API base URL');
        } catch (\Varnir\VarnirException $e) {
            $this->assertStringContainsString('apiBaseUrl', $e->getMessage());
        }

        $this->assertSame([], $recorder->requests, 'an /api request went out with no API base URL');
    }

    /**
     * An unsigned swap would go out with an empty $sigs and be refused as a
     * signature failure - which reads like a key problem rather than like a
     * forgotten step.
     */
    public function testAnUnsignedSwapIsRefusedRatherThanSentEmpty(): void
    {
        $recorder = new Recorder($this->cannedResponses());
        $client = $this->client($recorder);
        $swap = $this->fixtureSwap($client, $recorder);

        $recorder->requests = [];
        try {
            $client->submitSwap($swap);
            $this->fail('an unsigned swap was submitted');
        } catch (\Varnir\VarnirException $e) {
            $this->assertStringContainsString('signSwap', $e->getMessage());
        }

        $this->assertSame([], $recorder->requests, 'an unsigned swap reached the network');
    }

    /**
     * The two fill refusals that must happen BEFORE anything is submitted.
     *
     * A self-trade and a dust-leaving partial are both rejected by the
     * contract as well - but paying for a transaction to be told so is the
     * avoidable half, and a dust fill that slipped through would create
     * fractional units nobody can spend.
     */
    public function testAFillIsRefusedBeforeTheNetworkWhenItCannotSucceed(): void
    {
        $recorder = new Recorder($this->cannedResponses());
        $client = $this->client($recorder);
        $own = $this->fixtureOrder($client, $recorder);

        $recorder->requests = [];
        try {
            $client->fillOrder($own);
            $this->fail('a maker filled its own order');
        } catch (\Varnir\VarnirException $e) {
            $this->assertStringContainsString('your own order', $e->getMessage());
        }

        // A 1:1 order divides evenly at any amount, so this one must get
        // past the guards and reach the ledger - which the canned response
        // then refuses, as it refuses every write here.
        $counterparty = $own->withMaker(self::OTHER);
        $recorder->requests = [];
        try {
            $client->fillOrder($counterparty, '1499999');
        } catch (\Varnir\VarnirException) {
            // the canned ledger answers "committed nothing"
        }
        $this->assertCount(1, $recorder->requests, 'an evenly-dividing partial fill never reached the ledger');

        $recorder->requests = [];
        try {
            $client->fillOrder($counterparty, '1500001');
            $this->fail('a fill larger than the order was accepted');
        } catch (\Varnir\VarnirException $e) {
            $this->assertStringContainsString("exceeds the order's want", $e->getMessage());
        }
        $this->assertSame([], $recorder->requests, 'an impossible fill reached the network');
    }

    // ---- fixtures ----------------------------------------------------------

    private function client(Recorder $recorder): Client
    {
        return Client::create(
            identity: self::IDENTITY,
            privateKey: self::PRIVATE_KEY,
            // Separate lists on purpose: a write goes to a node, a read to a
            // gateway, and on testnet those are different hosts.
            nodes: ['https://node.test'],
            transferContract: self::TRANSFER_CONTRACT,
            keysContract: self::KEYS_CONTRACT,
            gateways: ['https://gateway.test'],
            apiBaseUrl: 'https://api.test',
            tokenRegistryStream: self::TOKEN_REGISTRY,
            swapContract: self::SWAP_CONTRACT,
            assignOwnerContract: self::ASSIGN_OWNER_CONTRACT,
            http: $recorder,
            recoveryContract: self::RECOVERY_CONTRACT,
            tenantsContract: self::TENANTS_CONTRACT,
            plansContract: self::PLANS_CONTRACT,
            plansConfig: self::PLANS_CONFIG,
        );
    }

    /**
     * What each route answers. Everything here refuses or comes back empty:
     * the point is to get each method as far as its request and no further.
     *
     * The ledger POST answers "committed nothing", which is a real answer
     * rather than a dead socket - so a method that would otherwise carry on
     * to a second request (cancelOrder's prune fan-out) stops exactly where
     * the recorded run stopped.
     *
     * @return array<string, string>
     */
    /**
     * Per-method answers on top of cannedResponses(), for a method the
     * generator answers rather than refuses.
     *
     * @return array<string, array<string, string>>
     */
    private function responseOverrides(): array
    {
        return [
            // A held ON-LEDGER transfer, and this key at stake 80 - the reads
            // generate-requests.ts answers, so the confirm (naming the stored
            // recipient on $o.to) is reached.
            'confirmTransfer.heldTransfer' => self::heldTransferReads(true),

            // The reads generate-requests.ts SCRIPTED_READS answers, so the write
            // behind each is reached and its body pinned.
            'speedUpTransfer.l1' => self::ownerReads() + [self::stream('HOLDL1') => self::holdDoc('l1')],
            'speedUpTransfer.l2' => self::ownerReads() + [self::stream('HOLDL2') => self::holdDoc('l2')],
            'cancelHeldTransfer' => [self::stream('HOLDL1') => self::holdDoc('l1')],
            'setWithdrawalHold.off' => self::ownerReads(),
            // Approving and voiding an ORDER proposal: the proposal, the identity meta
            // (this key at stake 80, which did not raise it) and the identity state.
            'approveOrder' => self::orderProposalReads(),
            'voidOrderProposal' => self::orderProposalReads(),
            // The reference's two reads here run together (Promise.all) and the first
            // is refused, which ends the call after both are recorded. Refused here too.
            'placeOrder' => [self::stream(self::IDENTITY . '%3Astream') => null],
            // Derived from the identity stream now, so the generator's refusal of that
            // one read ends the call there: one request, as recorded.
            'getBalances' => [self::stream(self::IDENTITY) => null],
        ];
    }

    private static function stream(string $id): string
    {
        return '/console/stream/' . $id;
    }

    /** This client's key listed at stake 100, so the owner-key gate (signsWithOwnerKey -> listLedgerKeys) passes. */
    private static function ownerReads(): array
    {
        return [
            self::stream(self::IDENTITY . '%3Astream') => '{"authorities":[{"public":"' . self::OWN_WIRE_KEY
                . '","type":"secp256k1","stake":100,"label":"owner"}]}',
            self::stream(self::IDENTITY) => '{"restrictions":{}}',
        ];
    }

    private static function holdDoc(string $kind): string
    {
        return $kind === 'l1'
            ? '{"toAddress":"' . self::ADDRESS . '","wallet":"WALLETSTREAM1","hold":{"id":"HOLDL1","kind":"l1","reason":"new-address",'
                . '"state":"held","until":"' . self::HOLD_UNTIL . '","failedAttempts":1}}'
            : '{"to":"' . self::OTHER . '","hold":{"id":"HOLDL2","kind":"l2","reason":"new-address",'
                . '"state":"held","until":"' . self::HOLD_UNTIL . '","failedAttempts":0}}';
    }

    /** @return array<string, string> */
    private static function orderProposalReads(): array
    {
        // order.expire is far in the future here (the reference's fixture dates from
        // 2027-01 and would read as an expired order from then on); the transaction
        // carries no order terms, only $o.proposal, so the vector is unaffected.
        $doc = '{"kind":"swap-order","umid":"UMIDPROPOSE","identity":"' . self::IDENTITY . '","order":{"maker":"' . self::IDENTITY
            . '","give":{"network":"TRX-NILE","token":"#native","amount":"1500000"},"want":{"network":"TRX-NILE","token":"#native",'
            . '"amount":"1500000"},"expire":4102444800000,"salt":"aa"},"sig":"SIG","orderHash":"ORDERHASH","proposedBy":"'
            . str_repeat('f', 64) . '","at":"2026-10-02T12:00:00.000Z","expiresAt":"2099-01-01T00:00:00.000Z","confirmations":{}}';

        return [
            self::stream('PROPORDER') => $doc,
            self::stream(self::IDENTITY . '%3Astream') => '{"authorities":[{"public":"' . self::OWN_WIRE_KEY
                . '","type":"secp256k1","stake":80,"label":"treasury"}]}',
            self::stream(self::IDENTITY) => '{"restrictions":{}}',
        ];
    }

    /** @return array<string, string> */
    private static function heldTransferReads(bool $withRecipient): array
    {
        $recipient = $withRecipient
            ? '"recipient":{"stream":"' . self::OTHER . '","wallet":"WALLETSTREAM1","toAddress":"' . self::VARNIR_ADDRESS . '"},'
            : '';

        return [
            '/console/stream/PROPXFER' => '{"requiresTreasury":true,"umid":"UMIDRAISE","entry":"transfer",'
                . '"request":{"$stream":"' . self::IDENTITY . '","network":"TRX-NILE","token":"#native","amount":"1500000"},'
                . $recipient . '"proposedBy":"' . str_repeat('f', 64) . '","expiresAt":"2099-01-01T00:00:00.000Z"}',
            '/console/stream/' . self::IDENTITY . '%3Astream' => '{"authorities":[{"public":"' . self::OWN_WIRE_KEY
                . '","type":"secp256k1","stake":80,"label":"treasury"}]}',
            '/console/stream/' . self::IDENTITY => '{"restrictions":{}}',
        ];
    }

    /**
     * A transfer proposal raised before the ledger stored its recipient has
     * nobody to credit. Refused before anything is sent, with the contract's
     * own message.
     */
    public function testALegacyTransferProposalIsRefusedBeforeSending(): void
    {
        $recorder = new Recorder(array_merge($this->cannedResponses(), self::heldTransferReads(false)));
        $client = $this->client($recorder);

        try {
            $client->confirmTransfer('PROPXFER');
            $this->fail('a legacy transfer proposal was confirmed');
        } catch (\Varnir\VarnirException $e) {
            $this->assertSame(\Varnir\ErrorCode::Validation, $e->errorCode);
            $this->assertStringContainsString('proposal predates recipient storage; void and resubmit', $e->getMessage());
        }
        foreach ($recorder->requests as $request) {
            $this->assertNotSame('POST', $request->verb, 'nothing may be submitted for a legacy proposal');
        }
    }

    private function cannedResponses(): array
    {
        return [
            '/' => '{"$summary":{"commit":0,"errors":["recorded, not executed"]}}',
            '/console/stream/' . self::IDENTITY => '{"layer2":{},"restrictions":{}}',
            '/console/stream/' . self::IDENTITY . '%3Astream' => '{"authorities":[]}',
            '/console/stream/' . self::TOKEN_REGISTRY => '{"tokens":{}}',
            '/console/stream/PROP123' => '{}',
            '/identity/' . self::IDENTITY . '/exists' => '{"exists":true}',
            '/transactions?from=0&limit=25' => '[]',
            '/receipt/UMID123' => '{}',
            '/orders' => '[]',
            '/order' => '{"status":"fail","error":"recorded, not executed"}',
            '/order/prune' => '{}',
            '/d/TXHASH123' => '{}',
            '/pull-verify/niles/TXHASH123' => '{}',
            // An empty pool, which is how a gateway says no: a 200 carrying
            // an error. The claim walks on and then gives up, so nothing
            // reaches the assignment - exactly as in the recorded run.
            '/pregen-pool/claim/niles/trx/standard?identity=' . self::IDENTITY => '{"error":"no wallets available"}',
            '/users/' . self::IDENTITY . '/wallets' => '[]',
            '/api/users/' . self::IDENTITY . '/invoices' => '[]',
            '/api/users/' . self::IDENTITY . '/webhook' => '{"callback_url":null,"secret":null}',
            '/api/invoices' => '{"error":"recorded, not executed"}',
        ];
    }

    private function fixtureOrder(Client $client, Recorder $recorder): SignedOrder
    {
        return $this->unrecorded($recorder, static fn (): SignedOrder => $client->createOrder(
            new OrderLeg(self::CHAIN, '1.5'),
            new OrderLeg(self::CHAIN, '1.5'),
            self::EXPIRE,
            salt: 'a1b2c3d4',
        ));
    }

    private function fixtureSwap(Client $client, Recorder $recorder): SwapTx
    {
        return $this->unrecorded($recorder, static fn (): SwapTx => $client->buildSwap(
            self::IDENTITY,
            new OrderLeg(self::CHAIN, '1.5'),
            self::OTHER,
            new OrderLeg(self::CHAIN, '1.5'),
        ));
    }

    private function unrecorded(Recorder $recorder, callable $build): mixed
    {
        $responses = $recorder->responses;
        $recorder->responses = $this->cannedResponses();
        $recorder->recording = false;
        try {
            return $build();
        } finally {
            $recorder->recording = true;
            $recorder->responses = $responses;
        }
    }

    /**
     * One driver per recorded method. A method that is recorded and missing
     * from here fails the test by name.
     *
     * @return array<string, callable(): mixed>
     */
    private function handlers(
        Client $c,
        Recorder $r,
        SignedOrder $signed,
        SignedOrder $counterparty,
        SwapTx $swap,
    ): array {
        $leg = new OrderLeg(self::CHAIN, '1.5');

        return [
            // Reads - gateway
            'getIdentityStream' => static fn () => $c->getIdentityStream(),
            'identityExists' => static fn () => $c->identityExists(self::IDENTITY),
            'listTokens' => static fn () => $c->listTokens(),
            'getToken' => static fn () => $c->getToken('TRX-NILE', '0xabc'),
            'listTransactions' => static fn () => $c->listTransactions(),
            'getTransfer' => static fn () => $c->getTransfer('UMID123'),
            'getTransferProposal' => static fn () => $c->getTransferProposal('PROP123'),
            'listPendingApprovals' => static fn () => $c->listPendingApprovals(),
            'listLedgerKeys' => static fn () => $c->listLedgerKeys(),
            'getOrderBook' => static fn () => $c->getOrderBook(),
            'getDeposit' => static fn () => $c->getDeposit(self::CHAIN, 'TXHASH123'),
            'getBalances' => static fn () => $c->getBalances(),

            // Reads - gateway since #64
            'listWallets' => static fn () => $c->listWallets(),
            'getWallet' => static function () use ($c, $r) {
                // The one case that needs a wallet to exist: with an empty
                // index getWallet would go on to CLAIM one, which is a
                // different method's request.
                $r->responses['/users/' . self::IDENTITY . '/wallets'] = json_encode([[
                    'id' => 'WALLET1',
                    'address' => self::ADDRESS,
                    'network' => 'TRX-NILE',
                    'key_method' => 'standard',
                ]]);

                return $c->getWallet(self::CHAIN);
            },
            'getWalletL1Balances' => static fn () => $c->getWalletL1Balances(self::CHAIN),
            'listInvoices' => static fn () => $c->listInvoices(),
            'getInvoice' => static fn () => $c->getInvoice('INV123'),
            'getWebhookSettings' => static fn () => $c->getWebhookSettings(),

            // Ledger writes
            // send() in the four shapes the reference records. The external
            // address is not canned, so its lookup gets no answer and Auto
            // falls back to L1 - the same requests the reference's 404 gives.
            'send.toIdentity' => static fn () => $c->send(self::CHAIN, self::OTHER, '1.5'),
            'send.toExternalAddress' => static fn () => $c->send(self::CHAIN, self::ADDRESS, '1.5'),
            'send.toVarnirAddress' => static function () use ($c, $r) {
                $r->responses['/wallets/by-address/TRX-NILE/' . self::VARNIR_ADDRESS] =
                    json_encode(['id' => 'WALLETSTREAM1', 'owner' => self::OTHER]);

                return $c->send(self::CHAIN, self::VARNIR_ADDRESS, '1.5');
            },
            'send.settlementL1' => static fn () => $c->send(self::CHAIN, self::VARNIR_ADDRESS, '1.5', settlement: Settlement::L1),
            'transferOnLedger' => static fn () => $c->transferOnLedger(self::CHAIN, self::OTHER, '1.5'),

            // The repeat-payment guard's client-side fields: ref alone, ref
            // with repeat:true, and ref on the L1-withdrawal (external
            // address) path.
            'send.toIdentity.ref' => static fn () => $c->send(self::CHAIN, self::OTHER, '1.5', ref: 'inv-42'),
            'send.toIdentity.repeat' => static fn () => $c->send(self::CHAIN, self::OTHER, '1.5', ref: 'inv-42', repeat: true),
            'send.toExternalAddress.ref' => static fn () => $c->send(self::CHAIN, self::ADDRESS, '1.5', ref: 'inv-42'),
            // An explicit payout speed: the ONE ledger write that is answered
            // rather than refused, exactly as the generator's stub does - the
            // speed is recorded only AFTER the withdrawal is accepted, so a
            // refusal would leave that request unreached. Answered as a plain
            // committed transfer with no new streams, so no proposal read
            // follows. The speed record itself is answered too, so it is not
            // retried (the generator's retry is deduplicated away).
            'send.toExternalAddress.speed' => static function () use ($c, $r) {
                $r->responses['/'] = json_encode([
                    '$umid' => self::SPEED_UMID,
                    '$summary' => ['commit' => 1],
                    '$streams' => ['new' => [], 'updated' => []],
                ]);
                $r->responses['/api/withdrawals/speed'] = '{"ok":true,"recorded":true}';

                return $c->send(self::CHAIN, self::ADDRESS, '1.5', speed: PayoutSpeed::Instant);
            },
            'transferOnLedger.ref' => static fn () => $c->transferOnLedger(self::CHAIN, self::OTHER, '1.5', ref: 'inv-42'),

            'addKey' => static fn () => $c->addKey(self::PUBLIC_KEY, 'secp256k1'),
            'removeKey' => static fn () => $c->removeKey(self::PUBLIC_KEY),
            'setApprovalThreshold' => static fn () => $c->setApprovalThreshold('1000000'),
            'confirmTransfer' => static fn () => $c->confirmTransfer('PROP123'),
            'confirmTransfer.heldTransfer' => static fn () => $c->confirmTransfer('PROPXFER'),
            'voidTransfer' => static fn () => $c->voidTransfer('PROP123'),
            'createWallet' => static fn () => $c->createWallet(self::CHAIN),

            // Exchange
            'createOrder' => static fn () => $c->createOrder($leg, $leg, self::EXPIRE),
            'postOrder' => static fn () => $c->postOrder($signed),
            'fillOrder' => static fn () => $c->fillOrder($counterparty),
            'matchOrders' => static fn () => $c->matchOrders($signed, $counterparty),
            'marketOrder' => static fn () => $c->marketOrder($leg, 'TRX-NILE'),
            'cancelOrder' => static fn () => $c->cancelOrder('HASH1'),
            'pruneOrder' => static fn () => $c->pruneOrder('HASH1'),
            'buildSwap' => static fn () => $c->buildSwap(self::IDENTITY, $leg, self::OTHER, $leg),
            'submitSwap' => static fn () => $c->submitSwap($c->signSwap($swap)),

            // Commerce
            'createInvoice' => static fn () => $c->createScannerInvoice([self::ADDRESS], 'Invoice 1', '1.5'),
            'setWebhookUrl' => static fn () => $c->setWebhookUrl('https://example.test/hook'),
            'deleteWebhookUrl' => static fn () => $c->deleteWebhookUrl(),

            // ---- SDK parity wave 1 ----------------------------------------------
            // Order proposals (approval and hold)
            'getOrderProposal' => static fn () => $c->getOrderProposal('PROPORDER'),
            'listPendingOrderApprovals' => static fn () => $c->listPendingOrderApprovals(),
            'proposeOrder' => static fn () => $c->proposeOrder($leg, $leg, self::EXPIRE),
            'approveOrder' => static fn () => $c->approveOrder('PROPORDER'),
            'voidOrderProposal' => static fn () => $c->voidOrderProposal('PROPORDER'),
            'releaseOrderHold' => static fn () => $c->releaseOrderHold('HASH1'),
            'placeOrder' => static fn () => $c->placeOrder($leg, $leg, self::EXPIRE),

            // New-recipient withdrawal holds
            'getTransferHold' => static fn () => $c->getTransferHold('HOLDL1'),
            'getWithdrawalHoldSetting' => static fn () => $c->getWithdrawalHoldSetting(),
            'speedUpTransfer.l1' => static fn () => $c->speedUpTransfer('HOLDL1', self::HOLD_CODE),
            'speedUpTransfer.l2' => static fn () => $c->speedUpTransfer('HOLDL2', self::HOLD_CODE),
            'cancelHeldTransfer' => static fn () => $c->cancelHeldTransfer('HOLDL1'),
            'setWithdrawalHold.on' => static fn () => $c->setWithdrawalHold(true),
            'setWithdrawalHold.off' => static fn () => $c->setWithdrawalHold(false),
            // Upper-case and duplicate ids pin the lower-casing and the de-duplication.
            'learnKnownAddresses' => static fn () => $c->learnKnownAddresses(
                [str_repeat('AA', 32), str_repeat('bb', 32), str_repeat('aa', 32)],
                [str_repeat('cc', 32)],
            ),
            'learnKnownAddresses.signOnly' => static fn () => $c->learnKnownAddresses([str_repeat('bb', 32)]),

            // Wallet check
            'quoteWalletCheck' => static fn () => $c->quoteWalletCheck(),
            'quoteWalletCheck.deep' => static fn () => $c->quoteWalletCheck('deep', 'medium', true, true),
            'listWalletChecks' => static fn () => $c->listWalletChecks(),
            'listWalletChecks.cursor' => static fn () => $c->listWalletChecks(5, '1700000000000.' . self::CHECK_ID),
            'getWalletCheck' => static fn () => $c->getWalletCheck(self::CHECK_ID),
            'shareWalletCheck' => static fn () => $c->shareWalletCheck(self::CHECK_ID),
            'revokeWalletCheckShare' => static fn () => $c->revokeWalletCheckShare(self::CHECK_ID),
            'checkWallet' => static fn () => $c->checkWallet(self::ADDRESS),

            // Leaving a tenant
            'leaveTenant' => static fn () => $c->leaveTenant(),
            'leaveTenant.tenantId' => static fn () => $c->leaveTenant(self::TENANT_MASTER),

            // addKey: every role, scopes and spend policy ('addKey' above is the plain proposer)
            'addKey.offledger' => static fn () => $c->addKey(self::PUBLIC_KEY, role: 'offledger', scopes: ['invoices:create', 'webhooks:manage']),
            'addKey.offledger.noScopes' => static fn () => $c->addKey(self::PUBLIC_KEY, role: 'offledger'),
            'addKey.proposer.policy' => static fn () => $c->addKey(self::PUBLIC_KEY, role: 'proposer', policy: [
                'version' => 1,
                'coSignOver' => '5000000',
                'rules' => ['TRX-NILE:#native' => ['perTxMax' => '1000000', 'periodCap' => '9000000', 'windowMs' => 86400000]],
                'recipients' => [self::OTHER],
                'assetsAllowlisted' => true,
            ]),
            'addKey.verifier' => static fn () => $c->addKey(self::PUBLIC_KEY, role: 'verifier'),
            'addKey.dual.perAsset' => static fn () => $c->addKey(self::PUBLIC_KEY, role: 'dual', approvalThreshold: ['TRX-NILE.#native' => '0']),
            'addKey.readonly.scopes' => static fn () => $c->addKey(self::PUBLIC_KEY, 'secp256k1', 'readonly', ['webhooks:manage']),

            // Which key signs an API request: the attached one, or the identity's own.
            'useApiKey.setWebhookUrl' => function () use ($r) {
                $client = $this->client($r);
                $client->useApiKey(self::API_PRIVATE_KEY, Signing::publicKeyFor(self::API_PRIVATE_KEY));

                return $client->setWebhookUrl('https://example.test/hook');
            },
            // Wallet checks are owner-only and ignore the attached key.
            'useApiKey.quoteWalletCheck' => function () use ($r) {
                $client = $this->client($r);
                $client->useApiKey(self::API_PRIVATE_KEY, Signing::publicKeyFor(self::API_PRIVATE_KEY));

                return $client->quoteWalletCheck();
            },
            'useOwnKey.setWebhookUrl' => function () use ($r) {
                $client = $this->client($r);
                $client->useApiKey(self::API_PRIVATE_KEY, Signing::publicKeyFor(self::API_PRIVATE_KEY));
                $client->useOwnKey();

                return $client->setWebhookUrl('https://example.test/hook');
            },
        ];
    }

    /** @return list<array{id: string, email: string}> */
    /**
     * Collapses identical requests, keeping the first of each - what the
     * generator's recorder does.
     *
     * @param list<RecordedRequest> $requests
     * @return list<RecordedRequest>
     */
    private function deduplicated(array $requests): array
    {
        $seen = [];
        $out = [];
        foreach ($requests as $request) {
            $headers = $request->headerNames;
            sort($headers);
            $key = json_encode([$request->verb, $this->substitute($request->path), $this->normalisedBody($request->body), $headers, $request->apiKey]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $request;
        }

        return $out;
    }

    // ---- comparison --------------------------------------------------------

    /** @return array<string, mixed> */
    private function vectors(): array
    {
        $path = __DIR__ . '/vectors/requests.json';
        if (!is_file($path)) {
            $this->fail("request vectors missing at {$path} - run ./copy-vectors.sh");
        }
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($decoded['requests'] ?? [], 'the request vectors loaded but are empty');

        return $decoded;
    }

    /** The identities swapped back out, so a vector is about the SHAPE. */
    private function substitute(string $value): string
    {
        return str_replace([self::IDENTITY, self::OTHER], ['{identity}', '{other}'], $value);
    }

    private function normalisedBody(?string $body): mixed
    {
        if ($body === null) {
            return null;
        }
        // Substituted in the body too, not just the path: one of the
        // identities is the $sigs KEY, and the keying rule is exactly the
        // sort of thing a port gets subtly wrong.
        $raw = $this->substitute($body);
        $decoded = json_decode($raw, true);

        return $decoded === null ? $raw : $this->normalise($decoded);
    }

    /**
     * Replaces the values that change every run, exactly as the recorder
     * does: $sigs entries, $expire, an order's expire and salt, and the sig
     * and orderHash derived from them. Everything else - field names, field
     * ORDER, and which fields are present at all - is the contract, and is
     * compared as it stands.
     */
    private function normalise(mixed $value, ?string $key = null): mixed
    {
        if ($key === '$sigs' && is_array($value)) {
            return array_map(static fn (): string => '{sig}', $value);
        }
        if ($key === '$expire' || $key === 'expire' || $key === 'expireMs') {
            return '{expire}';
        }
        if ($key === 'salt') {
            return '{salt}';
        }
        if ($key === 'sig') {
            return '{sig}';
        }
        if ($key === 'orderHash') {
            return '{orderHash}';
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map(fn (mixed $item): mixed => $this->normalise($item), $value);
            }
            $out = [];
            foreach ($value as $childKey => $child) {
                $out[$childKey] = $this->normalise($child, (string) $childKey);
            }

            return $out;
        }

        return $value;
    }

    /** @param list<RecordedRequest> $requests */
    private function describe(array $requests): string
    {
        return implode(', ', array_map(
            fn (RecordedRequest $request): string => $request->verb . ' ' . $this->substitute($request->path),
            $requests,
        )) ?: '(none)';
    }
}
