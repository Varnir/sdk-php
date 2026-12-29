<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\Client;
use Varnir\ErrorCode;
use Varnir\HttpClient;
use Varnir\VarnirException;
use Varnir\VarnirWallet;

/**
 * Records every request and answers by exact path. A list of bodies is
 * answered in turn, the last one repeating.
 */
final class InvoiceWalletsRecorder implements HttpClient
{
    /** @var list<array{method: string, path: string, body: ?string}> */
    public array $requests = [];

    /** @var array<string, int> path => answers given */
    private array $served = [];

    /** @param array<string, string|list<string>> $responses path => response body (or bodies, in turn) */
    public function __construct(public array $responses)
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        $this->requests[] = ['method' => $method, 'path' => $path, 'body' => $body];

        $response = $this->responses[$path] ?? null;
        if (is_array($response)) {
            $n = $this->served[$path] = ($this->served[$path] ?? 0) + 1;

            return $response[min($n, count($response)) - 1];
        }

        return $response;
    }

    /**
     * The $o of every ledger transaction sent, in order.
     *
     * @return list<array<string, mixed>>
     */
    public function ledgerOutputs(): array
    {
        $outputs = [];
        foreach ($this->requests as $request) {
            if ($request['method'] === 'POST' && $request['path'] === '/') {
                $outputs[] = json_decode((string) $request['body'], true, 512, JSON_THROW_ON_ERROR)['$tx']['$o'];
            }
        }

        return $outputs;
    }

    /** @return list<string> */
    public function paths(string $prefix): array
    {
        $paths = [];
        foreach ($this->requests as $request) {
            if (str_starts_with($request['path'], $prefix)) {
                $paths[] = $request['path'];
            }
        }

        return $paths;
    }

    /** @return list<string> */
    public function invoiceBodies(): array
    {
        $bodies = [];
        foreach ($this->requests as $request) {
            if ($request['path'] === '/api/invoices') {
                $bodies[] = (string) $request['body'];
            }
        }

        return $bodies;
    }
}

/**
 * createInvoice's `newWallets`: a brand-new wallet per distinct chain, all
 * assigned in one AssignOwner transaction, then the usual invoice POST with
 * those wallet ids and `newWallets: true` last.
 */
final class InvoiceNewWalletsTest extends TestCase
{
    private const IDENTITY = '3518a21e0e856e212dd79ab6e381d598388794c9b76f05258845fd2f07b4d256';
    private const PRIVATE_KEY = '0xe01fea8a48e2854fdd0255c12b1d704967d9401f11c3f4980006ced8977574dc';
    private const ASSIGN_OWNER_CONTRACT = 'fd9e832e1169d5fb1aa7a591cdbd8bb74dff7addde4e26176bf21f6569ef8e64';
    private const COMMITTED = '{"$summary":{"commit":1,"errors":[]},"$umid":"UMID1","$streams":{"new":[]}}';
    private const KEY_ALREADY_ASSIGNED = '{"$summary":{"commit":0,"errors":["Key already assigned"]}}';

    private function recorder(): InvoiceWalletsRecorder
    {
        return new InvoiceWalletsRecorder([
            // AssignOwner commits.
            '/' => self::COMMITTED,
            '/pregen-pool/claim/sep/eth/standard' => '{"id":"W-SEP","address":"0xsep","key_method":"standard"}',
            '/pregen-pool/claim/niles/trx/standard' => '{"id":"W-NILE","address":"Tnile","key_method":"standard"}',
            // Both already indexed, so createWallet's index wait returns at once.
            '/users/' . self::IDENTITY . '/wallets' => '[{"id":"W-SEP","network":"SEP","address":"0xsep"},'
                . '{"id":"W-NILE","network":"TRX-NILE","address":"Tnile"}]',
            '/api/invoices' => '{"id":"INV1","url":"/pay/INV1"}',
        ]);
    }

    private function client(InvoiceWalletsRecorder $recorder): Client
    {
        return Client::create(
            identity: self::IDENTITY,
            privateKey: self::PRIVATE_KEY,
            nodes: ['https://node.test'],
            gateways: ['https://gateway.test'],
            apiBaseUrl: 'https://api.test',
            assignOwnerContract: self::ASSIGN_OWNER_CONTRACT,
            http: $recorder,
        );
    }

    public function testOneNewWalletPerDistinctChainAndTheBodyIsMarked(): void
    {
        $recorder = $this->recorder();
        $invoice = $this->client($recorder)->createScannerInvoice(
            [],
            'Invoice 1',
            '1.5',
            'USDT',
            // 'SEP' is the same network as 'sep' (its ledger code): dropped.
            newWallets: ['chains' => ['sep', 'niles', 'SEP']],
        );

        $this->assertSame(
            ['/pregen-pool/claim/sep/eth/standard', '/pregen-pool/claim/niles/trx/standard'],
            $recorder->paths('/pregen-pool/claim/'),
        );
        $bodies = $recorder->invoiceBodies();
        $this->assertCount(1, $bodies);
        $this->assertStringEndsWith(',"newWallets":true}', $bodies[0]);
        $decoded = json_decode($bodies[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['W-SEP', 'W-NILE'], $decoded['walletIds']);

        $this->assertSame('INV1', $invoice['id']);
        $this->assertContainsOnlyInstancesOf(VarnirWallet::class, $invoice['wallets']);
        $this->assertSame(['W-SEP', 'W-NILE'], array_map(static fn (VarnirWallet $w): string => $w->id, $invoice['wallets']));
    }

    /** The wallets are assigned (committed) but never reach the index: the same call again would claim others. */
    public function testAnIndexTimeoutAfterTheWalletsWereAssignedIsNotRetryableAndNamesTheWallet(): void
    {
        $recorder = $this->recorder();
        $recorder->responses['/users/' . self::IDENTITY . '/wallets'] = '[]';
        $client = $this->client($recorder);
        InvoiceWorld::tune($client, ['walletIndexTimeoutSeconds' => 0]);
        foreach ([
            static fn () => $client->createWallet('sep'),
            static fn () => $client->createScannerInvoice([], 'x', '1', 'USDT', newWallets: ['chains' => ['sep', 'niles']]),
        ] as $i => $call) {
            try {
                $call();
                self::fail('expected the index wait to time out');
            } catch (VarnirException $e) {
                self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode, $e->getMessage());
                self::assertFalse($e->retryable);
                self::assertSame('W-SEP', $e->walletId);
                self::assertSame($i === 1, str_contains($e->getMessage(), 'W-NILE'), 'every assigned wallet is named');
            }
        }
        self::assertSame([], $recorder->invoiceBodies());
    }

    /** The invoice request itself is lost after the wallets were assigned. */
    public function testALostInvoiceRequestAfterTheWalletsWereAssignedNamesTheWallet(): void
    {
        $recorder = $this->recorder();
        unset($recorder->responses['/api/invoices']);
        try {
            $this->client($recorder)->createScannerInvoice([], 'x', '1', newWallets: ['chains' => ['sep']]);
            self::fail('expected a VarnirException');
        } catch (VarnirException $e) {
            self::assertSame([ErrorCode::NodeUnreachable, false, 'W-SEP'], [$e->errorCode, $e->retryable, $e->walletId]);
        }
    }

    /** The scanner answered, but with no invoice in it. */
    public function testAnAnswerWithNoInvoiceNamesTheWallet(): void
    {
        $recorder = $this->recorder();
        $recorder->responses['/api/invoices'] = '{}';
        try {
            $this->client($recorder)->createScannerInvoice([], 'x', '1', newWallets: ['chains' => ['sep']]);
            self::fail('expected a VarnirException');
        } catch (VarnirException $e) {
            self::assertSame([ErrorCode::ContractRejected, false, 'W-SEP'], [$e->errorCode, $e->retryable, $e->walletId]);
        }
    }

    public function testTwoChainsAreAssignedInOneLedgerTransaction(): void
    {
        $recorder = $this->recorder();
        $this->client($recorder)->createScannerInvoice([], 'x', '1', 'USDT', newWallets: ['chains' => ['sep', 'niles']]);

        $this->assertSame(
            [['wallet' => ['$stream' => 'W-SEP'], 'wallet2' => ['$stream' => 'W-NILE']]],
            $recorder->ledgerOutputs(),
        );
    }

    public function testAKeyAlreadyAssignedRefusalIsRetriedWithFreshClaims(): void
    {
        $recorder = $this->recorder();
        $recorder->responses['/'] = [self::KEY_ALREADY_ASSIGNED, self::COMMITTED];
        $recorder->responses['/pregen-pool/claim/sep/eth/standard'] = [
            '{"id":"W-TAKEN","address":"0xtaken","key_method":"standard"}',
            '{"id":"W-SEP","address":"0xsep","key_method":"standard"}',
        ];
        $invoice = $this->client($recorder)->createScannerInvoice([], 'x', '1', 'USDT', newWallets: ['chains' => ['sep', 'niles']]);

        $this->assertSame(
            [
                ['wallet' => ['$stream' => 'W-TAKEN'], 'wallet2' => ['$stream' => 'W-NILE']],
                ['wallet' => ['$stream' => 'W-SEP'], 'wallet2' => ['$stream' => 'W-NILE']],
            ],
            $recorder->ledgerOutputs(),
        );
        // Every wallet is claimed again, not only the one that clashed.
        $this->assertCount(4, $recorder->paths('/pregen-pool/claim/'));
        $this->assertSame(['W-SEP', 'W-NILE'], array_map(static fn (VarnirWallet $w): string => $w->id, $invoice['wallets']));
    }

    public function testThreeKeyAlreadyAssignedRefusalsGiveUp(): void
    {
        $recorder = $this->recorder();
        $recorder->responses['/'] = self::KEY_ALREADY_ASSIGNED;
        try {
            $this->client($recorder)->createScannerInvoice([], 'x', '1', 'USDT', newWallets: ['chains' => ['sep', 'niles']]);
            $this->fail('the invoice was created despite every assignment being refused');
        } catch (VarnirException $e) {
            $this->assertStringContainsString('Key already assigned', $e->getMessage());
        }
        $this->assertCount(3, $recorder->ledgerOutputs());
        $this->assertSame([], $recorder->invoiceBodies());
    }

    public function testAnyOtherRefusalIsNotRetried(): void
    {
        $recorder = $this->recorder();
        $recorder->responses['/'] = '{"$summary":{"commit":0,"errors":["Input Signature Incorrect"]}}';
        try {
            $this->client($recorder)->createScannerInvoice([], 'x', '1', 'USDT', newWallets: ['chains' => ['sep', 'niles']]);
            $this->fail('the invoice was created despite the assignment being refused');
        } catch (VarnirException $e) {
            $this->assertStringContainsString('Input Signature Incorrect', $e->getMessage());
        }
        $this->assertCount(1, $recorder->ledgerOutputs());
        $this->assertSame([], $recorder->invoiceBodies());
    }

    public function testTheKeyMethodIsPassedThrough(): void
    {
        $recorder = $this->recorder();
        $recorder->responses['/pregen-pool/claim/niles/trx/mpc-tss'] = '{"id":"W-NILE","address":"Tnile","key_method":"mpc-tss"}';
        $this->client($recorder)->createScannerInvoice([], 'x', '1', newWallets: ['chains' => ['niles'], 'keyMethod' => 'mpc-tss']);

        $this->assertSame(['/pregen-pool/claim/niles/trx/mpc-tss'], $recorder->paths('/pregen-pool/claim/'));
    }

    public function testAPlanLimitClaimStopsAtTheFirstGateway(): void
    {
        $message = 'The Free plan allows 1 Standard wallet on NILES, and this account has 2.';
        $recorder = $this->recorder();
        $recorder->responses['/pregen-pool/claim/niles/trx/standard'] = json_encode(
            ['code' => 'plan_limit', 'limit' => 'standardWallets', 'over' => true, 'error' => $message],
            JSON_THROW_ON_ERROR,
        );
        $client = Client::create(
            identity: self::IDENTITY,
            privateKey: self::PRIVATE_KEY,
            nodes: ['https://node.test'],
            gateways: ['https://gate1.test', 'https://gate2.test'],
            apiBaseUrl: 'https://api.test',
            assignOwnerContract: self::ASSIGN_OWNER_CONTRACT,
            http: $recorder,
        );

        try {
            $client->createWallet('niles');
            $this->fail('a plan refusal created a wallet');
        } catch (VarnirException $e) {
            $this->assertSame(ErrorCode::PlanLimit, $e->errorCode);
            $this->assertStringContainsString($message, $e->getMessage());
        }
        // One claim, and nothing after it: no second gateway, no assignment.
        $this->assertCount(1, $recorder->requests);
    }

    public function testAnInvoiceWithoutNewWalletsSendsNoNewWalletsKey(): void
    {
        $recorder = $this->recorder();
        $invoice = $this->client($recorder)->createScannerInvoice(['W1'], 'x', '1');

        $bodies = $recorder->invoiceBodies();
        $this->assertCount(1, $bodies);
        $this->assertStringNotContainsString('newWallets', $bodies[0]);
        $this->assertSame([], $recorder->paths('/pregen-pool/claim/'));
        $this->assertArrayNotHasKey('wallets', $invoice);
    }

    /** @return array<string, array{0: list<string>, 1: array<string, mixed>, 2: string, 3: string}> */
    public static function refusals(): array
    {
        return [
            'native on two chains' => [[], ['chains' => ['sep', 'niles']], 'native',
                "A native-coin invoice belongs to one network - give one chain, or use currency 'USDT'."],
            'no chains' => [[], ['chains' => []], 'USDT', 'newWallets needs at least one chain.'],
            'chains not a list' => [[], ['chains' => 'sep'], 'USDT', 'newWallets.chains must be a list of chains.'],
            'both wallets and newWallets' => [['W1'], ['chains' => ['sep']], 'USDT', 'Give either wallets or newWallets, not both.'],
        ];
    }

    /**
     * @param list<string> $walletIds
     * @param array<string, mixed> $newWallets
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testRefusedBeforeAnyWalletIsCreated(array $walletIds, array $newWallets, string $currency, string $message): void
    {
        $recorder = $this->recorder();
        try {
            $this->client($recorder)->createScannerInvoice($walletIds, 'x', '1', $currency, newWallets: $newWallets);
            $this->fail('the invoice was not refused');
        } catch (VarnirException $e) {
            $this->assertSame(ErrorCode::Validation, $e->errorCode);
            $this->assertSame("VALIDATION: {$message}", $e->getMessage());
        }
        $this->assertSame([], $recorder->requests, 'nothing may be sent before the refusal');
    }
}
