<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\CanonicalJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\ErrorCode;
use Varnir\Errors;
use Varnir\Invoices;
use Varnir\Signing;
use Varnir\Transactions;
use Varnir\VarnirException;
use Varnir\VarnirInvoice;

use function array_fill;

/**
 * Invoices on the ledger: createInvoice / cancelInvoice / registerInvoice.
 *
 * The port of the Python SDK's tests/test_ledger_invoices.py plus the Go port's security cases,
 * against InvoiceWorld, a faithful fake of the ledger nodes, the gateway and the scanner behind the
 * SDK's HTTP seam (a NEW wallet id per claim, a lagging wallet list, the contract's own
 * INVOICE_AMOUNT_TAKEN and INVOICE_WALLET_FULL enforced on commit, a fresh copy per read, the owner
 * enforced, a transaction applied only when it commits). Signing, the canonical bytes, node failover
 * and the node reads are the real code.
 */
final class LedgerInvoicesTest extends TestCase
{
    private const ID = InvoiceWorld::ID;
    private const W1 = InvoiceWorld::W1;
    private const W2 = InvoiceWorld::W2;
    private const W3 = InvoiceWorld::W3;
    private const INV = 'd4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4';

    private InvoiceWorld $w;

    private \Varnir\Client $client;

    protected function setUp(): void
    {
        $this->w = new InvoiceWorld();
        $this->client = $this->w->client();
    }

    // ---- helpers ----------------------------------------------------------

    /** @param array<string, mixed> $over */
    private function create(array $over = []): VarnirInvoice
    {
        return $this->client->createInvoice(...array_merge(['name' => 'x', 'amount' => '1', 'chain' => 'niles'], $over));
    }

    /** The error a call raises. @param array<string, mixed> $over */
    private function createFails(array $over = []): VarnirException
    {
        return $this->fails(fn () => $this->create($over));
    }

    private function fails(callable $call): VarnirException
    {
        try {
            $call();
        } catch (VarnirException $e) {
            return $e;
        }
        self::fail('expected a VarnirException');
    }

    private function oneWallet(): void
    {
        $this->w->list(self::W1);
        $this->w->putWallet(self::W1);
    }

    /** One listed wallet, and a retry token two minutes ahead. */
    private function retryEnv(): int
    {
        $this->oneWallet();

        return InvoiceWorld::nowMs() + 120_000;
    }

    /** @return array<string, mixed> the last create the ledger processed */
    private function tx(int $i = -1): array
    {
        $sent = $this->w->sent;

        return $sent[$i < 0 ? count($sent) + $i : $i]['tx'];
    }

    private function setClock(int $ms): void
    {
        InvoiceWorld::tune($this->client, ['invoiceClock' => static fn (): int => $ms]);
    }

    /** The wallet read before signing was stale: by the time of the refusal the amounts are open, and ONE node's refusal names `$named`. */
    private function nodeSaysTaken(string $wallet, string $named, array $taken = ['1000000']): void
    {
        $done = false;
        $this->w->onSubmit = function () use (&$done, $wallet, $named, $taken): void {
            if ($done) {
                return;
            }
            $done = true;
            foreach ($taken as $a) {
                $this->w->foreignOpen($wallet, $a);
            }
            $this->w->refusals = ["Invoices - INVOICE_AMOUNT_TAKEN {$named}: an open invoice on this wallet already asks for 1000000"];
        };
    }

    /** An open invoice of THIS identity with the same expiry but another request's amount. */
    private function otherRequestEntry(string $wallet, string $amount, int $expires): string
    {
        $iid = str_repeat('ab', 31) . '01';
        $this->w->streams[$wallet]['openInvoices'][Invoices::indexKey('TRX-NILE', '#native', $amount)] = ['invoiceId' => $iid, 'expires' => $expires];
        $this->w->streams[$iid] = [
            'kind' => 'varnir.invoice', 'state' => 'open', 'creator' => self::ID, 'wallet' => $wallet, 'network' => 'TRX-NILE',
            'token' => '#native', 'amount' => $amount, 'expires' => $expires,
        ];

        return $iid;
    }

    /** The invoice expiry a token fixes by default. */
    private static function expiryOf(int $fixed): int
    {
        return $fixed - 180_000 + Invoices::DEFAULT_TTL_MS;
    }

    // ---- the happy path ---------------------------------------------------

    public function testReusesTheAccountsWalletAndSignsTheLedgerCreate(): void
    {
        $this->oneWallet();
        $this->w->apiResponse = ['id' => 'abc', 'url' => '/pay/abc'];
        $before = InvoiceWorld::nowMs();

        $inv = $this->create([
            'name' => 'Order 1042', 'amount' => '25.5', 'reference' => 'order-1042',
            'description' => 'Two coffees', 'callbackUrl' => 'https://shop.example/hook',
        ]);

        self::assertSame([], $this->w->claimed, 'an existing wallet is reused, none is reserved');
        self::assertCount(1, $this->w->sent);
        $tx = $this->tx();
        self::assertSame(['$namespace', '$contract', '$entry', '$i', '$o', '$expire'], array_keys($tx));
        self::assertSame(InvoiceWorld::INVOICES . '@1', $tx['$contract']);
        self::assertSame('create', $tx['$entry']);
        $owner = $tx['$i']['owner'];
        self::assertSame(self::ID, $owner['$stream']);
        self::assertSame(['network', 'token', 'amount', 'expires'], array_keys($owner['invoice']));
        self::assertSame(['TRX-NILE', '#native', '25500000'], [$owner['invoice']['network'], $owner['invoice']['token'], $owner['invoice']['amount']]);
        self::assertGreaterThan($before + 29 * 86_400_000, $owner['invoice']['expires']);
        self::assertLessThanOrEqual($before + 30 * 86_400_000, $owner['invoice']['expires']);
        self::assertSame(['wallet' => ['$stream' => self::W1]], $tx['$o']);
        self::assertSame([self::ID], array_keys($this->w->sent[0]['sigs']), '$sigs is keyed by the stream id');

        // The signature verifies over the canonical bytes of the transaction as sent.
        self::assertTrue(Signing::verifyPayload(
            Transactions::canonical(Transactions::fromArray($tx)),
            $this->w->sent[0]['sigs'][self::ID],
            InvoiceWorld::publicKey(),
        ));

        // The display copy: only what the ledger does not hold.
        self::assertCount(1, $this->w->api);
        self::assertEquals([
            'owner' => self::ID,
            'ledgerInvoiceId' => Invoices::idOf($this->w->umid(1)),
            'name' => 'Order 1042',
            'description' => 'Two coffees',
            'reference' => 'order-1042',
            'callbackUrl' => 'https://shop.example/hook',
        ], $this->w->api[0]['body']);
        self::assertArrayHasKey('X-Varnir-Signature', $this->w->api[0]['headers']);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
        self::assertSame(['https://scanner.varnir.site/pay/abc', '/pay/abc'], [$inv->url, $inv->path]);
        self::assertSame(['addr-a1', 'niles', '#native'], [$inv->address, $inv->chain, $inv->token]);
        self::assertSame(['25.5', '25500000', false], [$inv->amount, $inv->rawAmount, $inv->amountAdjusted]);
        self::assertSame(self::W1, $inv->walletId);
        self::assertSame($this->w->umid(1), $inv->umid);
        self::assertTrue($inv->registered);
        self::assertSame([self::W1], array_map(static fn ($w) => $w->id, $inv->wallets));
    }

    public function testATokenIsFoundBySymbolAndScaledAtItsDecimals(): void
    {
        $this->oneWallet();
        $this->w->usdtRegistry();
        $inv = $this->create(['amount' => '2.5', 'currency' => 'usdt']);
        $invoice = $this->tx()['$i']['owner']['invoice'];
        self::assertSame(InvoiceWorld::USDT, $invoice['token']);
        self::assertSame('2500000', $invoice['amount']);
        self::assertSame(InvoiceWorld::USDT, $inv->token);
    }

    public function testATokenIsFoundByAddress(): void
    {
        $this->oneWallet();
        $this->w->usdtRegistry();
        $inv = $this->create(['amount' => '2.5', 'currency' => '0x' . strtoupper(InvoiceWorld::USDT)]);
        self::assertSame(InvoiceWorld::USDT, $this->tx()['$i']['owner']['invoice']['token']);
        self::assertSame('2500000', $inv->rawAmount);
    }

    private const LIVE_TBNB_USDT = '4ea636f3ba863577dcced852b749f618951f2cca';

    private const LIVE_AMOY_USDC = '41e94eb019c0762f9bfcf9fb1e58725bfb0e7582';

    /** A world serving the live registry, with one wallet of this account (W2) on $chain. */
    private function liveWorld(string $chain): void
    {
        // The testnet registry stream as the nodes served it on 2026-11-27, trimmed to three networks.
        $this->w->registry = ['_id' => InvoiceWorld::REGISTRY, 'tokens' => [
            'POLYGON-AMOY' => [self::LIVE_AMOY_USDC => [
                'addedAt' => '2026-09-29T06:18:27.161Z', 'addedBy' => '0e39a69a', 'chargeable' => true,
                'decimals' => 6, 'enabled' => true, 'symbol' => 'USDC',
            ]],
            'TBNB' => [self::LIVE_TBNB_USDT => [
                'addedAt' => '2026-09-26T22:58:59.611Z', 'addedBy' => '9f215ed7', 'chargeable' => true,
                'decimals' => 18, 'enabled' => true, 'symbol' => 'USDT',
            ]],
            'TRX-NILE' => [InvoiceWorld::USDT => [
                'addedAt' => '2026-09-05T10:48:46.998Z', 'addedBy' => '7dc2c534', 'chargeable' => true,
                'decimals' => 6, 'enabled' => true, 'symbol' => 'USDT',
            ]],
        ]];
        $this->w->putWallet(self::W2, ['network' => $chain]);
    }

    public function testTheLiveRegistryShapeResolvesATronTokenBySymbolHexAndBase58(): void
    {
        $currencies = ['USDT', InvoiceWorld::USDT, '0x' . strtoupper(InvoiceWorld::USDT), '41' . InvoiceWorld::USDT, 'TQ7bomqSmsETUNA38cy6knZUAbLfHQUWsL'];
        foreach ($currencies as $i => $currency) {
            $this->setUp();
            $this->liveWorld('niles');
            $inv = $this->create(['amount' => (string) ($i + 1), 'chain' => 'niles', 'walletId' => self::W2, 'currency' => $currency]);
            self::assertSame(InvoiceWorld::USDT, $inv->token, $currency);
            self::assertSame(($i + 1) . '000000', $inv->rawAmount, $currency);
        }
        $this->setUp();
        $this->liveWorld('tbnb');
        $inv = $this->create(['chain' => 'tbnb', 'walletId' => self::W2, 'currency' => 'USDT']);
        self::assertSame(self::LIVE_TBNB_USDT, $inv->token);
        self::assertSame('1000000000000000000', $inv->rawAmount);
    }

    public function testAnEvmAddressStarting41IsNotStripped(): void
    {
        foreach (['0x' . self::LIVE_AMOY_USDC, self::LIVE_AMOY_USDC] as $currency) {
            $this->setUp();
            $this->liveWorld('polygon-amoy');
            $inv = $this->create(['chain' => 'polygon-amoy', 'walletId' => self::W2, 'currency' => $currency]);
            self::assertSame(self::LIVE_AMOY_USDC, $inv->token, $currency);
            self::assertSame('1000000', $inv->rawAmount, $currency);
        }
    }

    public function testABadOrMisplacedTronAddressIsRefusedBeforeTheRegistryIsRead(): void
    {
        $cases = [
            ['niles', 'TQ7bomqSmsETUNA38cy6knZUAbLfHQUWsM', 'not a valid Tron address'], // bad checksum
            ['niles', 'ToTCnt8jV3hLHoJ8A3JREuqFo6bbvvn4sF', 'not a valid Tron address'], // version 0x42
            ['tbnb', 'TH94ppRvVP2PobHDUrxB3xiLMMptKCbCd8', 'a Tron address is not a token on tbnb'], // 0x41 + TBNB USDT
        ];
        foreach ($cases as [$chain, $currency, $why]) {
            $this->setUp();
            $this->liveWorld($chain);
            $this->w->unreadable[InvoiceWorld::REGISTRY] = true;
            $e = $this->createFails(['chain' => $chain, 'walletId' => self::W2, 'currency' => $currency]);
            self::assertSame(ErrorCode::Validation, $e->errorCode, $currency);
            self::assertStringContainsString($why, $e->getMessage());
            self::assertSame([], $this->w->sent, $currency);
        }
    }

    public function testAnAmbiguousOrUnknownSymbolIsRefusedBeforeAnythingIsSigned(): void
    {
        $this->w->registry = ['tokens' => []];
        $e = $this->createFails(['currency' => 'USDT']);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        // Two USDT on the same chain: ambiguous.
        $this->w->registry = ['tokens' => ['TRX-NILE' => [
            InvoiceWorld::USDT => ['symbol' => 'USDT', 'decimals' => 6],
            'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' => ['symbol' => 'usdt', 'decimals' => 6],
        ]]];
        $e = $this->createFails(['currency' => 'USDT']);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertStringContainsString('ambiguous', $e->getMessage());
        self::assertSame([], $this->w->sent);
    }

    public function testATokenWithNoDecimalsInTheRegistryIsRefused(): void
    {
        $this->oneWallet();
        $this->w->usdtRegistry(null);
        foreach (['USDT', InvoiceWorld::USDT] as $currency) {
            $e = $this->createFails(['currency' => $currency]);
            self::assertSame(ErrorCode::Validation, $e->errorCode, $currency);
        }
        self::assertSame([], $this->w->sent, 'a missing scale is never read as 0 decimals');
    }

    // ---- the token registry is read from the ledger, never the gateway ---------

    /** What a lying gateway serves: the real USDT, at the wrong decimals. */
    private function lyingGatewayRegistry(): void
    {
        $this->w->usdtRegistry(6);
        $this->w->nodeRegistry = $this->w->registry;
        $this->w->registry = ['tokens' => ['TRX-NILE' => [InvoiceWorld::USDT => ['symbol' => 'USDT', 'decimals' => 18]]]];
    }

    public function testTheTokensDecimalsComeFromTheNodesNotTheGateway(): void
    {
        $this->oneWallet();
        $this->lyingGatewayRegistry();
        foreach (['usdt', InvoiceWorld::USDT] as $currency) {
            $inv = $this->create(['amount' => '2.5', 'currency' => $currency]);
            $invoice = $this->tx()['$i']['owner']['invoice'];
            self::assertSame('2500000', $invoice['amount'], 'scaled at the ledger\'s 6, not the gateway\'s 18');
            self::assertSame(InvoiceWorld::USDT, $invoice['token']);
            self::assertSame('2500000', $inv->rawAmount);
            $this->w->streams[self::W1]['openInvoices'] = [];
        }
    }

    public function testAnotherTokensAddressFromTheGatewayIsNeverSigned(): void
    {
        $this->oneWallet();
        $this->w->usdtRegistry();
        $this->w->nodeRegistry = $this->w->registry;
        $this->w->registry = ['tokens' => ['TRX-NILE' => [InvoiceWorld::OTHER => ['symbol' => 'USDT', 'decimals' => 6]]]];
        $this->create(['currency' => 'USDT']);
        self::assertSame(InvoiceWorld::USDT, $this->tx()['$i']['owner']['invoice']['token']);
        // An address only the gateway lists is not a token.
        $e = $this->createFails(['currency' => InvoiceWorld::OTHER]);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertCount(1, $this->w->sent);
    }

    public function testAnUnreadableRegistryIsARetryableOutageAndNothingIsSigned(): void
    {
        $this->oneWallet();
        $this->w->usdtRegistry(); // the gateway still serves it: it is never the fallback
        $this->w->unreadable[InvoiceWorld::REGISTRY] = true;
        foreach (['USDT', InvoiceWorld::USDT] as $currency) {
            $e = $this->createFails(['currency' => $currency]);
            self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode, $currency);
            self::assertTrue($e->retryable);
        }
        // An absence the agreeing nodes agree on is a configuration error: nothing to sign from.
        unset($this->w->unreadable[InvoiceWorld::REGISTRY]);
        $this->w->registry = null;
        $e = $this->createFails(['currency' => 'USDT']);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testADisabledTokenIsRefused(): void
    {
        $this->oneWallet();
        $this->w->registry = ['tokens' => ['TRX-NILE' => [InvoiceWorld::USDT => ['symbol' => 'USDT', 'decimals' => 6, 'enabled' => false]]]];
        foreach (['USDT', InvoiceWorld::USDT] as $currency) {
            $e = $this->createFails(['currency' => $currency]);
            self::assertSame(ErrorCode::Validation, $e->errorCode, $currency);
            self::assertStringContainsString('disabled', $e->getMessage());
        }
        self::assertSame([], $this->w->sent);
    }

    public function testASymbolWithAnEntryThatHasNoDecimalsIsAmbiguousNotSilentlyDropped(): void
    {
        $this->oneWallet();
        $this->w->registry = ['tokens' => ['TRX-NILE' => [
            InvoiceWorld::USDT => ['symbol' => 'USDT', 'decimals' => 6],
            'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' => ['symbol' => 'USDT'],
        ]]];
        $e = $this->createFails(['currency' => 'USDT']);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertStringContainsString('ambiguous', $e->getMessage());
        self::assertSame([], $this->w->sent);
    }

    public function testDecimalsOutsideTheLedgersZeroToThirtySixAreRefused(): void
    {
        $this->oneWallet();
        $this->w->usdtRegistry(37);
        // A tiny amount, so that only the decimals rule (not the 30-digit limit) can refuse it.
        $e = $this->createFails(['currency' => 'USDT', 'amount' => '0.0000000000000000000000000000000001']);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertStringContainsString('0 to 36', $e->getMessage());
        self::assertSame([], $this->w->sent);
    }

    public function testAnExplicitWalletIsReadFromTheLedgerAndMustBeTheAccounts(): void
    {
        $this->w->putWallet(self::W2, ['owner' => str_repeat('f', 64)]);
        $e = $this->createFails(['chain' => null, 'walletId' => self::W2]);
        self::assertSame(ErrorCode::NotOwner, $e->errorCode);
        self::assertSame([], $this->w->sent);

        $this->w->putWallet(self::W2);
        $inv = $this->create(['chain' => null, 'walletId' => self::W2]);
        self::assertSame('niles', $inv->chain);
        self::assertSame(self::W2, $this->tx()['$o']['wallet']['$stream']);
    }

    public function testWithNoWalletOneIsClaimedOnceAndThenReused(): void
    {
        $this->w->list();
        $this->create();
        self::assertSame(['niles'], $this->w->claimed);
        self::assertSame(self::W3, $this->tx()['$o']['wallet']['$stream']);
        self::assertCount(1, $this->w->assigns, 'the claim is one AssignOwner signed by this identity');
    }

    public function testNewWalletAlwaysClaims(): void
    {
        $this->w->list(self::W1);
        $this->create(['newWallet' => true]);
        self::assertSame(['niles'], $this->w->claimed);
    }

    // ---- the same amount twice -------------------------------------------

    private function open(string $wallet, array $amounts, ?int $expires = null): void
    {
        $this->w->putWallet($wallet);
        $this->w->openEntries($wallet, $expires ?? 0, ...$amounts);
    }

    public function testATakenAmountMovesToTheNextFreeOneAndSaysSo(): void
    {
        $this->w->list(self::W1);
        $this->open(self::W1, ['1000000', '1000001']);
        $inv = $this->create(['onAmountTaken' => 'next_free']);
        self::assertSame('1000002', $this->tx()['$i']['owner']['invoice']['amount']);
        self::assertSame(['1.000002', '1000002', true], [$inv->amount, $inv->rawAmount, $inv->amountAdjusted]);
    }

    public function testATakenAmountIsDeclinedByDefault(): void
    {
        $this->w->list(self::W1);
        $this->open(self::W1, ['1000000']);
        $e = $this->createFails();
        self::assertSame('1000001', $e->nextFreeAmount);
        self::assertSame([], $this->w->sent);
    }

    public function testAnExpiredEntryDoesNotClash(): void
    {
        $this->w->list(self::W1);
        $this->open(self::W1, ['1000000'], InvoiceWorld::nowMs() - 1);
        $inv = $this->create();
        self::assertSame(['1000000', false], [$inv->rawAmount, $inv->amountAdjusted]);
    }

    public function testRefuseModeRaisesWithTheFreeAmountAndSignsNothing(): void
    {
        $this->w->list(self::W1);
        $this->open(self::W1, ['1000000']);
        $e = $this->createFails(['onAmountTaken' => 'refuse']);
        self::assertSame(ErrorCode::ContractRejected, $e->errorCode);
        self::assertSame('1000001', $e->nextFreeAmount);
        self::assertSame([], $this->w->sent);
    }

    public function testAClashTheLedgerNamesIsFollowedByLocalRecompute(): void
    {
        $this->oneWallet();
        $this->nodeSaysTaken(self::W1, '1000001');
        $inv = $this->create(['onAmountTaken' => 'next_free']);
        self::assertSame(['1000000', '1000001'], $this->w->amounts());
        self::assertTrue($inv->amountAdjusted);
        self::assertSame('1000001', $inv->rawAmount);
    }

    public function testANodeNamingAnInflatedAmountIsNotFollowed(): void
    {
        $this->oneWallet();
        $this->nodeSaysTaken(self::W1, '1001000'); // +1,000 units
        $inv = $this->create(['onAmountTaken' => 'next_free']);
        self::assertSame('1000001', $inv->rawAmount, "the locally computed amount, not the node's figure");
        self::assertSame(['1000000', '1000001'], $this->w->amounts());
    }

    public function testANodeNamingAWildlyInflatedAmountInRefuseModeGetsTheLocalOneBack(): void
    {
        $this->oneWallet();
        $this->nodeSaysTaken(self::W1, '2000000');
        $e = $this->createFails();
        self::assertSame('1000001', $e->nextFreeAmount, "computed locally, not parsed from the node's message");
        self::assertStringNotContainsString('2000000', $e->getMessage());
        self::assertCount(1, $this->w->sent);
    }

    public function testANodeNamingALowerAmountIsNotFollowed(): void
    {
        $this->oneWallet();
        $this->nodeSaysTaken(self::W1, '500', ['1000000', '1000001']);
        $inv = $this->create(['onAmountTaken' => 'next_free']);
        self::assertSame('1000002', $inv->rawAmount);
        self::assertCount(2, $this->w->sent);
    }

    public function testARunBeyondTheBoundFollowsNothing(): void
    {
        $this->oneWallet();
        $run = array_map(static fn (int $n): string => (string) (1000000 + $n), range(0, 51));
        $this->nodeSaysTaken(self::W1, '1000001', $run);
        $e = $this->createFails(['onAmountTaken' => 'next_free']);
        self::assertSame(ErrorCode::ContractRejected, $e->errorCode);
        self::assertNull($e->nextFreeAmount);
        self::assertCount(1, $this->w->sent);
    }

    #[DataProvider('boundCases')]
    public function testTheNextFreeBoundIsFiftyAboveTheAskedAmount(int $taken, bool $ok): void
    {
        $this->oneWallet();
        $this->w->walletLimit = 100; // a long run of open entries, which a stale read can hide
        $run = array_map(static fn (int $n): string => (string) (1000000 + $n), range(0, $taken - 1));
        $this->nodeSaysTaken(self::W1, '1000001', $run);
        if ($ok) {
            $inv = $this->create(['onAmountTaken' => 'next_free']);
            self::assertSame('1000050', $inv->rawAmount, 'exactly 50 above the asked amount is the most');
        } else {
            $e = $this->createFails(['onAmountTaken' => 'next_free']);
            self::assertNull($e->nextFreeAmount);
            self::assertSame(ErrorCode::ContractRejected, $e->errorCode);
        }
    }

    /** @return iterable<string, array{int, bool}> */
    public static function boundCases(): iterable
    {
        yield '50 taken: 50 above is fine' => [50, true];
        yield '51 taken: 51 above is refused' => [51, false];
    }

    public function testTheRefusalKindIsAnchoredAStrayMentionIsNoClash(): void
    {
        $this->oneWallet();
        $this->w->refusals = ['something mentioning INVOICE_AMOUNT_TAKEN 7 in passing'];
        $e = $this->createFails(['onAmountTaken' => 'next_free']);
        self::assertNull($e->nextFreeAmount);
        self::assertCount(1, $this->w->sent);
    }

    /**
     * Where this port follows the Go port, not the Python test of the same name ("not followed"): when the
     * ledger says taken but the agreed read does not show the amount yet, the search starts AFTER the amount
     * the ledger refused, so the clash is followed to the next amount, computed here.
     */
    public function testACleanClashTheAgreedReadDoesNotShowYetIsStillFollowedLocally(): void
    {
        $this->oneWallet();
        $this->w->refusals = ['Invoices - INVOICE_AMOUNT_TAKEN 1000001: x'];
        $inv = $this->create(['onAmountTaken' => 'next_free']);
        self::assertSame(['1000000', '1000001'], $this->w->amounts());
        self::assertTrue($inv->amountAdjusted);

        // Refuse mode: the error carries the amount computed here, never the node's.
        $this->w->refusals = ['Invoices - INVOICE_AMOUNT_TAKEN 1000009: x'];
        $this->w->streams[self::W1]['openInvoices'] = [];
        $e = $this->createFails();
        self::assertSame('1000001', $e->nextFreeAmount);
    }

    // ---- other refusals ---------------------------------------------------

    public function testAFullWalletMovesToTheNextThenClaimsOne(): void
    {
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W1);
        $this->w->putWallet(self::W2);
        $full = 'Invoices - INVOICE_WALLET_FULL: this wallet already has 20 open invoices; use another wallet, or cancel one';
        $this->w->refusals = [$full, $full];
        $inv = $this->create();
        self::assertSame([self::W1, self::W2, self::W3], $this->w->wallets());
        self::assertSame(['niles'], $this->w->claimed);
        self::assertSame(self::W3, $inv->walletId);
    }

    public function testAFullExplicitWalletIsAnErrorNotANewWallet(): void
    {
        $this->w->putWallet(self::W1);
        $this->w->refusals = ['Invoices - INVOICE_WALLET_FULL: x'];
        $e = $this->createFails(['chain' => null, 'walletId' => self::W1]);
        self::assertStringContainsString('INVOICE_WALLET_FULL', $e->getMessage());
        self::assertSame([], $this->w->claimed);
    }

    public function testAWalletThatCannotTakeInvoicesIsSkippedWithoutARequest(): void
    {
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W1, ['retired' => true]);
        $this->w->putWallet(self::W2, ['depositFeeRule' => ['tenantId' => 't']]);
        $this->create();
        self::assertSame([self::W3], $this->w->wallets());
    }

    public function testATenancyMemberRefusedByTheLedgerIsNeverSentToAGateway(): void
    {
        $this->oneWallet();
        $this->w->refusals = ["Invoices - this identity belongs to a tenancy: its invoices belong to that tenancy and carry its fees, so create them through the tenancy's gateway."];
        $e = $this->createFails();
        self::assertSame(ErrorCode::ContractRejected, $e->errorCode);
        self::assertStringContainsString('The ledger counts this identity as a tenancy member', $e->getMessage());
        self::assertStringNotContainsString('member-signed', explode('The ledger said:', $e->getMessage())[0]);
        self::assertStringNotContainsString('prepare-invoice', $e->getMessage());
        self::assertSame([], $this->w->api);
    }

    public function testARefusalForWantOfALiveTenancyKeySaysMemberSignedInvoicesAreNotAllowed(): void
    {
        $this->oneWallet();
        $this->w->refusals = ['Invoices - a tenancy invoice needs a live tenancy key\'s signature on the shard ($i.tenant): create it through the tenancy\'s gateway, or, if the tenancy allows member-signed invoices, name the shard in $o.tenant'];
        $e = $this->createFails();
        self::assertSame(ErrorCode::ContractRejected, $e->errorCode);
        self::assertStringContainsString('This identity belongs to a tenancy that does not allow member-signed invoices', $e->getMessage());
    }

    public function testANonOwnerKeyIsNotOwner(): void
    {
        $this->oneWallet();
        $this->w->refusals = ["Invoices - only the identity's own owner key may create an invoice"];
        self::assertSame(ErrorCode::NotOwner, $this->createFails()->errorCode);
    }

    public function testNoInvoicesContractConfiguredPointsAtTheScannerFallback(): void
    {
        $client = $this->w->client(invoicesContract: '');
        $e = $this->fails(fn () => $client->createInvoice(name: 'x', amount: '1', chain: 'niles'));
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertStringContainsString('createScannerInvoice', $e->getMessage());
        $e = $this->fails(fn () => $client->cancelInvoice(self::INV));
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertSame([], $this->w->reads);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badInput(): iterable
    {
        yield 'no name' => [['name' => '']];
        yield 'no chain and no wallet' => [['chain' => null]];
        yield 'zero amount' => [['amount' => '0']];
        yield 'too many decimals' => [['amount' => '1.0000001']];
        yield 'expiry in the past' => [['expiresIn' => -5]];
        yield 'expiry past 90 days' => [['expiresIn' => 91 * 86400]];
        yield 'both expiries' => [['expiresIn' => 5, 'expiresAt' => 1]];
        yield 'unknown mode' => [['onAmountTaken' => 'pick']];
        yield 'unknown chain' => [['chain' => 'nowhere']];
        yield 'wallet and new wallet' => [['walletId' => self::W1, 'newWallet' => true]];
        yield 'not a 64-hex wallet id' => [['chain' => null, 'walletId' => 'W1']];
        yield 'a 31-digit amount' => [['amount' => '1' . str_repeat('0', 24)]];
        yield 'the old form' => [['walletIds' => ['W']]];
        yield 'the old new-wallets form' => [['newWallets' => ['chains' => ['niles']]]];
    }

    /** @param array<string, mixed> $over */
    #[DataProvider('badInput')]
    public function testBadInputIsRefusedBeforeAnyRequest(array $over): void
    {
        $e = $this->createFails($over);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertSame([], $this->w->sent);
        self::assertSame([], $this->w->api);
        self::assertSame([], $this->w->claimed);
    }

    public function testTheOldWalletIdsCallGetsAFriendlyError(): void
    {
        $e = $this->createFails(['walletIds' => ['W']]);
        self::assertStringContainsString('createScannerInvoice', $e->getMessage());
    }

    public function testExpiresInSetsTheInvoicesExpiry(): void
    {
        $this->oneWallet();
        $now = InvoiceWorld::nowMs();
        $inv = $this->create(['expiresIn' => 3600]);
        self::assertLessThan(5000, abs($inv->expiresAt - ($now + 3_600_000)));
        self::assertSame($inv->expiresAt, $this->tx()['$i']['owner']['invoice']['expires']);
    }

    // ---- the display copy -------------------------------------------------

    public function testARefusedRegistrationStillReturnsTheInvoiceThatExists(): void
    {
        $this->oneWallet();
        $this->w->apiRefusals = ['This reference id is already in use by another invoice.'];
        $inv = $this->create(['reference' => 'dup']);
        self::assertCount(1, $this->w->sent);
        self::assertFalse($inv->registered);
        self::assertStringContainsString('already in use', (string) $inv->registrationError);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
        // Fix the reference and register again: the ledger invoice is not created twice.
        $shown = $this->client->registerInvoice($inv->id, name: 'x', reference: 'other');
        self::assertCount(1, $this->w->sent);
        self::assertSame($inv->id, $this->w->api[count($this->w->api) - 1]['body']['ledgerInvoiceId']);
        self::assertNotEmpty($shown);
    }

    public function testRegistrationWaitsForTheScannerToSeeTheInvoice(): void
    {
        $this->oneWallet();
        $this->w->apiRefusals = [
            'No such invoice on the ledger. If you have just created it, it may not have reached every node yet; try again.',
            'The ledger could not be read just now; try again.',
        ];
        $inv = $this->create();
        self::assertTrue($inv->registered);
        self::assertCount(1, $this->w->api);
        self::assertCount(1, $this->w->sent);
    }

    /** @return iterable<string, array{string}> */
    public static function lagMessages(): iterable
    {
        yield 'a new wallet' => ["The invoice's wallet is not one of this identity's wallets here."];
        yield 'the creating transaction' => ['The transaction that created that stream is not on the ledger.'];
    }

    #[DataProvider('lagMessages')]
    public function testRegistrationWaitsForANewWalletAndTheCreatingTransaction(string $lag): void
    {
        $this->w->list();
        $this->w->apiRefusals = [$lag, $lag];
        $inv = $this->create();
        self::assertTrue($inv->registered);
        self::assertCount(1, $this->w->sent);
    }

    public function testAWrongInvoiceIdWaitsTheWholeBoundedRetryThenIsUnregistered(): void
    {
        $this->oneWallet();
        $this->w->apiRefusals = array_fill(0, 20, 'No such invoice on the ledger.');
        $inv = $this->create();
        self::assertFalse($inv->registered);
        self::assertStringContainsString('No such invoice', (string) $inv->registrationError);
        self::assertCount(11, $this->w->apiRefusals, '8 retries: 9 attempts in all');
    }

    public function testA200WithANonJsonBodyIsAVarnirError(): void
    {
        $this->w->apiRaw = '<html>oops</html>';
        $e = $this->fails(fn () => $this->client->registerInvoice(str_repeat('a', 64), name: 'x'));
        self::assertSame(ErrorCode::ContractRejected, $e->errorCode);
        // Through createInvoice it is an unregistered invoice, never a hidden one.
        $this->oneWallet();
        $inv = $this->create();
        self::assertFalse($inv->registered);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
    }

    // ---- cancel -----------------------------------------------------------

    /** @return array<string, mixed> */
    private static function invoiceDoc(array $extra = []): array
    {
        return array_merge(['kind' => 'varnir.invoice', 'state' => 'open', 'creator' => self::ID, 'wallet' => self::W1], $extra);
    }

    public function testCancelBuildsAndSignsTheLedgerCancel(): void
    {
        $this->w->streams[self::INV] = self::invoiceDoc();
        $result = $this->client->cancelInvoice(self::INV);
        $tx = $this->tx();
        self::assertSame(['$namespace', '$contract', '$entry', '$i', '$o', '$expire'], array_keys($tx));
        self::assertSame('cancel', $tx['$entry']);
        self::assertSame(InvoiceWorld::INVOICES . '@1', $tx['$contract']);
        self::assertSame(['owner' => ['$stream' => self::ID]], $tx['$i']);
        self::assertSame(['invoice' => ['$stream' => self::INV], 'wallet' => ['$stream' => self::W1]], $tx['$o']);
        self::assertSame([self::ID], array_keys($this->w->sent[0]['sigs']));
        self::assertSame([self::INV, $this->w->umid(1)], [$result->id, $result->umid]);
        self::assertSame([], $this->w->api, 'nothing goes to the scanner');
        self::assertSame('cancelled', $this->w->streams[self::INV]['state']);
    }

    /** @return iterable<string, array{array<string, mixed>|null, ErrorCode}> */
    public static function cancelRefusals(): iterable
    {
        yield 'no such invoice' => [null, ErrorCode::NotFound];
        yield 'not an invoice' => [['kind' => 'varnir.wallet'], ErrorCode::NotFound];
        yield "another identity's" => [self::invoiceDoc(['creator' => str_repeat('f', 64)]), ErrorCode::NotOwner];
        yield 'paid' => [self::invoiceDoc(['state' => 'paid']), ErrorCode::AlreadySettled];
        yield 'cancelled' => [self::invoiceDoc(['state' => 'cancelled']), ErrorCode::AlreadySettled];
    }

    /** @param array<string, mixed>|null $doc */
    #[DataProvider('cancelRefusals')]
    public function testCancelRefusesBeforeSigning(?array $doc, ErrorCode $code): void
    {
        if ($doc !== null) {
            $this->w->streams[self::INV] = $doc;
        }
        $e = $this->fails(fn () => $this->client->cancelInvoice(self::INV));
        self::assertSame($code, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testCancelWants64HexId(): void
    {
        $e = $this->fails(fn () => $this->client->cancelInvoice('INV123'));
        self::assertSame(ErrorCode::Validation, $e->errorCode);
    }

    public function testCancelWithAFailedReadIsARetryableErrorNeverNotFound(): void
    {
        $this->w->streams[self::INV] = self::invoiceDoc();
        $this->w->unreadable[self::INV] = true;
        $e = $this->fails(fn () => $this->client->cancelInvoice(self::INV));
        self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode);
        self::assertTrue($e->retryable);
        self::assertSame([], $this->w->sent);
    }

    public function testCancelOfAnInvoiceTheNodesAgreeIsAbsentIsNotFound(): void
    {
        $e = $this->fails(fn () => $this->client->cancelInvoice(self::INV));
        self::assertSame(ErrorCode::NotFound, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testCancelAfterATransportFailureIsDoneOrUnknown(): void
    {
        $this->w->streams[self::INV] = self::invoiceDoc();
        $this->w->refusals = ['Invoices - this invoice is cancelled, not open'];
        $this->w->firstNodeDead = true;
        $e = $this->fails(fn () => $this->client->cancelInvoice(self::INV));
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);

        // The first node did commit the cancel: the fresh read says so.
        $this->w->refusals = ['Invoices - this invoice is cancelled, not open'];
        $this->w->onSubmit = function (): void {
            $this->w->streams[self::INV] = self::invoiceDoc(['state' => 'cancelled', 'closedUmid' => 'umid-c']);
        };
        $done = $this->client->cancelInvoice(self::INV);
        self::assertSame([self::INV, 'umid-c'], [$done->id, $done->umid]);
    }

    public function testACancelRefusedAfterATransportFailureOnAPaidInvoiceIsAlreadySettled(): void
    {
        $this->w->streams[self::INV] = self::invoiceDoc();
        $this->w->onSubmit = function (): void {
            $this->w->streams[self::INV] = self::invoiceDoc(['state' => 'paid']);
        };
        $this->w->refusals = ['Invoices - this invoice is paid, not open'];
        $this->w->firstNodeDead = true;
        $e = $this->fails(fn () => $this->client->cancelInvoice(self::INV));
        self::assertSame(ErrorCode::AlreadySettled, $e->errorCode);
    }

    public function testACancelWithoutATransportFailureIsRefusedAsItCame(): void
    {
        $this->w->streams[self::INV] = self::invoiceDoc();
        $this->w->refusals = ['Invoices - something the contract said'];
        $e = $this->fails(fn () => $this->client->cancelInvoice(self::INV));
        self::assertSame(ErrorCode::ContractRejected, $e->errorCode);
        self::assertFalse($e->afterTransportFailure);
    }

    // ---- payInvoice (Varnir.CryptoTransfer payinvoice) --------------------

    private const PAY_INV = 'e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5';
    private const MERCHANT = '9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d9d';
    private const MERCHANT_WALLET = 'a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7a7';

    private function payWorld(string $balance = '5000000'): void
    {
        $key = Invoices::indexKey('TRX-NILE', InvoiceWorld::USDT, '2500000');
        $this->w->streams[self::PAY_INV] = [
            'kind' => 'varnir.invoice', 'state' => 'open', 'creator' => self::MERCHANT, 'wallet' => self::MERCHANT_WALLET,
            'key' => $key, 'network' => 'TRX-NILE', 'token' => InvoiceWorld::USDT, 'amount' => '2500000',
            'expires' => InvoiceWorld::nowMs() + 3_600_000, 'tenantId' => null,
        ];
        $this->w->streams[self::MERCHANT_WALLET] = ['openInvoices' => [$key => ['invoiceId' => self::PAY_INV, 'expires' => 9_999_999_999_999]]];
        $this->w->streams[self::ID] = ['layer2' => ['TRX-NILE' => [InvoiceWorld::USDT => ['balance' => $balance]]]];
    }

    public function testPayInvoiceBuildsSignsAndSendsThePayinvoice(): void
    {
        $this->payWorld();
        $result = $this->client->payInvoice(self::PAY_INV);
        $tx = $this->tx();
        self::assertSame(['$namespace', '$contract', '$entry', '$i', '$o', '$expire'], array_keys($tx));
        self::assertSame(InvoiceWorld::TRANSFER . '@1', $tx['$contract']);
        self::assertSame('payinvoice', $tx['$entry']);
        self::assertSame(['owner' => [
            '$stream' => self::ID, 'network' => 'TRX-NILE', 'token' => InvoiceWorld::USDT, 'amount' => '2500000',
            'invoiceId' => self::PAY_INV, 'ref' => self::PAY_INV,
        ]], $tx['$i']);
        self::assertSame([
            'invoice' => ['$stream' => self::PAY_INV],
            'wallet' => ['$stream' => self::MERCHANT_WALLET],
            'to' => ['$stream' => self::MERCHANT],
        ], $tx['$o']);
        self::assertSame([self::ID], array_keys($this->w->sent[0]['sigs']));
        self::assertSame([], $this->w->api, 'nothing goes to the scanner');
        self::assertSame([self::PAY_INV, $this->w->umid(1), false, null, null], [$result->invoiceId, $result->umid, $result->held, $result->hold, $result->proposal]);
    }

    /** @return iterable<string, array{callable(InvoiceWorld): void, ErrorCode}> */
    public static function payRefusals(): iterable
    {
        yield 'no such invoice' => [static function (InvoiceWorld $w): void { unset($w->streams[self::PAY_INV]); }, ErrorCode::NotFound];
        yield 'unreadable' => [static function (InvoiceWorld $w): void { $w->unreadable[self::PAY_INV] = true; }, ErrorCode::NodeUnreachable];
        yield 'own invoice' => [static function (InvoiceWorld $w): void { $w->streams[self::PAY_INV]['creator'] = self::ID; }, ErrorCode::Validation];
        yield 'paid' => [static function (InvoiceWorld $w): void { $w->streams[self::PAY_INV]['state'] = 'paid'; }, ErrorCode::AlreadySettled];
        yield 'expired' => [static function (InvoiceWorld $w): void { $w->streams[self::PAY_INV]['expires'] = 1; }, ErrorCode::AlreadySettled];
        yield 'index missing' => [static function (InvoiceWorld $w): void { $w->streams[self::MERCHANT_WALLET]['openInvoices'] = ['x' => ['invoiceId' => 'y', 'expires' => 1]]; }, ErrorCode::AlreadySettled];
        yield 'reserved' => [static function (InvoiceWorld $w): void {
            foreach ($w->streams[self::MERCHANT_WALLET]['openInvoices'] as $k => $_) {
                $w->streams[self::MERCHANT_WALLET]['openInvoices'][$k]['reserved'] = str_repeat('b', 64);
            }
        }, ErrorCode::Validation];
        yield 'balance short' => [static function (InvoiceWorld $w): void { $w->streams[self::ID] = ['layer2' => []]; }, ErrorCode::InsufficientBalance];
    }

    /** @param callable(InvoiceWorld): void $mutate */
    #[DataProvider('payRefusals')]
    public function testPayInvoiceRefusesBeforeSigning(callable $mutate, ErrorCode $code): void
    {
        $this->payWorld();
        $mutate($this->w);
        $e = $this->fails(fn () => $this->client->payInvoice(self::PAY_INV));
        self::assertSame($code, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    // ---- payInvoice: tenancy invoices and tenancy member payers (stage B) -----

    /**
     * A tenancy invoice (the creator's shard S of TENANT) and, optionally, a payer who is a member of it.
     * The tenancy's transfer rate makes a member's fee `t` 3500 on 2500000.
     *
     * @param array<string, mixed> $masterOver
     * @return string the creator's shard stream id
     */
    private function tenancyPayWorld(bool $memberPayer = false, string $balance = '5000000', array $masterOver = [], mixed $price = 5): string
    {
        $master = array_merge(self::tenantMaster(), $masterOver);
        $master['feeConfig']['rates'] = ['transfer' => ['bps' => 10, 'flat' => '1000']];
        $this->w->streams[self::TENANT] = $master;
        $index = \Varnir\TenantTag::shardIndexFor(self::MERCHANT, $master['feeConfig']);
        $shard = \Varnir\TenantTag::shardStreamId(self::TENANT, $index);
        $this->w->streams[$shard] = ['kind' => 'varnir.tenant.shard', 'tenantId' => self::TENANT, 'index' => $index, 'copy' => [
            'epoch' => \Varnir\TenantTag::COPY_EPOCH, 'validUntil' => InvoiceWorld::nowMs() + self::DAY, 'tenantId' => self::TENANT, 'seq' => 1,
            'feeConfig' => $master['feeConfig'], 'suspended' => false,
            'creditPrices' => $price === null ? [] : ['invoice.service' => $price],
        ]];
        $this->payWorld($balance);
        $this->w->streams[self::PAY_INV]['tenantId'] = self::TENANT;
        $this->w->streams[self::PAY_INV]['fees'] = ['service' => ['bps' => 100, 'min' => '250000', 'flat' => '0'], 'deposit' => null];
        if ($memberPayer) {
            $this->w->streams[self::ID]['tm'] = [
                'h' => \Varnir\TenantTag::tenantMemberHash($master, self::ID), 'issued' => 10,
                'expires' => InvoiceWorld::nowMs() + 10 * self::DAY, 'm' => self::TENANT,
            ];
        }

        return $shard;
    }

    private function entryHost(string $label): string
    {
        $nodes = ['https://node1.test', 'https://node2.test'];

        return explode('.', (string) parse_url(\Varnir\EntryNode::order($nodes, \Varnir\EntryNode::tenantLabel($label))[0], PHP_URL_HOST))[0];
    }

    /** @param array<string, mixed> $options */
    private function payRefused(ErrorCode $code, ?string $text = null, array $options = []): void
    {
        $e = $this->fails(fn () => $this->client->payInvoice(self::PAY_INV, ...$options));
        self::assertSame($code, $e->errorCode);
        self::assertSame([], $this->w->sent, 'nothing was signed');
        if ($text !== null) {
            self::assertStringContainsString($text, $e->getMessage());
        }
    }

    public function testPayInvoiceATenancyInvoiceNamesTheCreatorsShard(): void
    {
        $shard = $this->tenancyPayWorld();
        $result = $this->client->payInvoice(self::PAY_INV);
        $tx = $this->tx();
        self::assertSame([
            'invoice' => ['$stream' => self::PAY_INV],
            'wallet' => ['$stream' => self::MERCHANT_WALLET],
            'to' => ['$stream' => self::MERCHANT],
            'invoiceTenant' => ['$stream' => $shard],
        ], $tx['$o']);
        self::assertArrayNotHasKey('tenant', $tx['$i']['owner']);
        self::assertSame($this->entryHost(self::TENANT), $this->w->sent[0]['host'], "the invoice's tenancy family enters it");
        self::assertSame(['250000', '0', ['invoice' => $shard]], [$result->serviceFee, $result->payerFee, $result->shardIds]);
    }

    public function testPayInvoiceAMemberOfTheInvoicesTenancyAlwaysPaysTagged(): void
    {
        $shard = $this->tenancyPayWorld(true);
        $result = $this->client->payInvoice(self::PAY_INV);
        $tx = $this->tx();
        $tag = $tx['$i']['owner']['tenant'];
        self::assertSame('payinvoice', $tx['$entry']);
        self::assertSame([self::TENANT, '3500'], [$tag['id'], $tag['maxFee']]);
        self::assertSame([self::PAY_INV, self::PAY_INV], [$tx['$i']['owner']['invoiceId'], $tx['$i']['owner']['ref']]);
        self::assertSame(['$stream' => $shard], $tx['$o']['invoiceTenant']);
        self::assertSame(['$stream' => self::PAY_INV], $tx['$o']['invoice']);
        self::assertSame(['invoice' => $shard, 'payer' => $tx['$o']['tenant']['$stream']], $result->shardIds);
        self::assertSame('3500', $result->payerFee);
        self::assertSame($this->entryHost(self::TENANT), $this->w->sent[0]['host']);
    }

    public function testPayInvoiceAMemberPaysAHubInvoiceTaggedToo(): void
    {
        $this->tenancyPayWorld(true);
        $this->w->streams[self::PAY_INV]['tenantId'] = null;
        unset($this->w->streams[self::PAY_INV]['fees']);
        // A hub invoice is not the member's own tenancy: the member must name it (decision Q2).
        $this->payRefused(ErrorCode::Validation, 'pass tenant');
        $result = $this->client->payInvoice(self::PAY_INV, tenant: ['id' => self::TENANT]);
        self::assertSame(self::TENANT, $this->tx()['$i']['owner']['tenant']['id']);
        self::assertArrayNotHasKey('invoiceTenant', $this->tx()['$o']);
        self::assertSame(['0', '3500'], [$result->serviceFee, $result->payerFee]);
    }

    public function testPayInvoiceATenancyThatCannotPriceThePaymentIsRefusedBeforeSigning(): void
    {
        $this->tenancyPayWorld(price: null);
        $this->payRefused(ErrorCode::NodeUnreachable, 'cannot price this payment now');
    }

    public function testPayInvoiceACreatorShardThatCannotBeWorkedOutIsRefusedBeforeSigning(): void
    {
        $shard = $this->tenancyPayWorld();
        unset($this->w->streams[$shard], $this->w->streams[self::TENANT]);
        $this->payRefused(ErrorCode::NodeUnreachable, 'could not be worked out');
    }

    public function testPayInvoiceATenancyPaymentThatWouldNeedCoSigningIsRefusedBeforeSigning(): void
    {
        $this->tenancyPayWorld();
        $this->governKey(['coSignOver' => '0']);
        $this->payRefused(ErrorCode::Validation, "needs a co-signer's or the treasury's approval");
    }

    public function testPayInvoiceATreasuryPaymentThatNeedsApprovalIsRefusedBeforeSigning(): void
    {
        $this->tenancyPayWorld();
        $this->w->streams[self::ID] += ['hasTreasury' => true, 'requiresTreasury' => '0'];
        $this->w->keyStake = 50;
        $this->payRefused(ErrorCode::Validation, "needs a co-signer's or the treasury's approval");
    }

    public function testPayInvoiceAGovernedKeyCannotPayTagged(): void
    {
        $this->tenancyPayWorld(true);
        $this->governKey(['coSignOver' => '999999999999']);
        $this->payRefused(ErrorCode::Validation, 'spending policy cannot send a payment tagged');
    }

    public function testPayInvoiceAnEmptyPolicyObjectOnTheKeyCannotPayTagged(): void
    {
        $this->tenancyPayWorld(true);
        [, $onWire] = \Varnir\Keys::onWirePublicKey(InvoiceWorld::publicKey());
        $this->w->streams[self::ID]['restrictions'] = [hash('sha256', $onWire) => ['policy' => new \stdClass()]];
        $this->payRefused(ErrorCode::Validation, 'spending policy cannot send a payment tagged');
    }

    public function testPayInvoiceAMalformedTenancyInvoicePaysUntaggedWithNoInvoiceTenant(): void
    {
        $this->tenancyPayWorld();
        $this->w->streams[self::PAY_INV]['fees'] = null;
        $this->client->payInvoice(self::PAY_INV);
        $tx = $this->tx();
        self::assertArrayNotHasKey('invoiceTenant', $tx['$o']);
        self::assertArrayNotHasKey('tenant', $tx['$i']['owner']);
    }

    /** @param array<string, mixed> $policy */
    private function governKey(array $policy): void
    {
        [, $onWire] = \Varnir\Keys::onWirePublicKey(InvoiceWorld::publicKey());
        $this->w->streams[self::ID]['restrictions'] = [hash('sha256', $onWire) => ['policy' => $policy]];
    }

    // ---- M-B: tag-free fees on (the held-fee decision for policy members) ----------------

    /** Serves the tag-free switch on, as Varnir.CryptoTransfer's `<id>:data` document; off removes it. */
    private function setTagFree(bool $on): void
    {
        $id = InvoiceWorld::TRANSFER . ':data';
        if (!$on) {
            unset($this->w->streams[$id]);

            return;
        }
        $this->w->streams[$id] = ['data' => ['tenantFeeFromIdentity' => ['enabled' => true]]];
    }

    /** How many node reads asked for the switch. */
    private function switchReads(): int
    {
        return count(array_filter($this->w->reads, static fn (string $id): bool => $id === InvoiceWorld::TRANSFER . ':data'));
    }

    public function testMbAPolicyKeyPaysTaggedWithTheSwitchOnAndIsRefusedOff(): void
    {
        $this->tenancyPayWorld(true);
        $this->governKey(['rules' => new \stdClass()]);
        $this->payRefused(ErrorCode::Validation, 'spending policy cannot send a payment tagged');
        self::assertSame(2, $this->switchReads(), 'read fresh from both nodes, just before signing');

        $this->setTagFree(true);
        $result = $this->client->payInvoice(self::PAY_INV);
        $tx = $this->tx();
        self::assertSame('payinvoice', $tx['$entry']);
        self::assertSame([self::TENANT, '3500'], [$tx['$i']['owner']['tenant']['id'], $tx['$i']['owner']['tenant']['maxFee']]);
        self::assertSame('3500', $result->payerFee);
        self::assertSame(4, $this->switchReads());
    }

    public function testMbATaggedTreasuryPaymentThatNeedsApprovalIsSentWithTheSwitchOnRefusedOff(): void
    {
        $this->tenancyPayWorld(true);
        $this->w->streams[self::ID] += ['hasTreasury' => true, 'requiresTreasury' => '0'];
        $this->w->keyStake = 50;
        $this->payRefused(ErrorCode::Validation, "needs a co-signer's or the treasury's approval");
        $this->setTagFree(true);
        $this->client->payInvoice(self::PAY_INV);
        self::assertCount(1, $this->w->sent);
        self::assertSame(self::TENANT, $this->tx()['$i']['owner']['tenant']['id']);
    }

    public function testMbATaggedCoSignPaymentIsSentWithTheSwitchOnRefusedOff(): void
    {
        $this->tenancyPayWorld(true);
        $this->governKey(['coSignOver' => '0']);
        // A co-sign threshold is a policy, so that key is refused as a policy key while the switch is off.
        $this->payRefused(ErrorCode::Validation, 'spending policy cannot send a payment tagged');
        $this->setTagFree(true);
        $this->client->payInvoice(self::PAY_INV);
        self::assertCount(1, $this->w->sent);
        self::assertSame(self::TENANT, $this->tx()['$i']['owner']['tenant']['id']);
    }

    public function testMbASwitchReadThatFailsIsOff(): void
    {
        $this->tenancyPayWorld(true);
        $this->governKey(['rules' => new \stdClass()]);
        $this->setTagFree(true);
        $this->w->unreadable[InvoiceWorld::TRANSFER . ':data'] = true;
        $this->payRefused(ErrorCode::Validation, 'spending policy cannot send a payment tagged');
    }

    public function testMbAnUntaggedTenancyInvoicePaymentThatNeedsApprovalStaysRefusedAndReadsNoSwitch(): void
    {
        $this->tenancyPayWorld();
        $this->w->streams[self::ID] += ['hasTreasury' => true, 'requiresTreasury' => '0'];
        $this->w->keyStake = 50;
        $this->setTagFree(true);
        $this->payRefused(ErrorCode::Validation, 'a tenancy invoice');
        self::assertSame(0, $this->switchReads());
    }

    public function testMbTheOwnerKeysMemberPaymentNeverReadsTheSwitch(): void
    {
        $this->tenancyPayWorld(true);
        $this->setTagFree(true);
        $this->client->payInvoice(self::PAY_INV);
        self::assertCount(1, $this->w->sent);
        self::assertSame(0, $this->switchReads());
    }

    public function testPayInvoiceAKeyThatIsNotListedIsARetryableRefusal(): void
    {
        $this->tenancyPayWorld();
        $this->w->keyUnlisted = true;
        $this->payRefused(ErrorCode::NodeUnreachable, 'Nothing was signed');
    }

    public function testPayInvoiceAMemberOfALiveSigningTenancyNeedsItsGateway(): void
    {
        $this->tenancyPayWorld(true, masterOver: ['signing' => ['mode' => 'live']]);
        $this->payRefused(ErrorCode::TenantNeedsGateway, 'Nothing was signed');
    }

    public function testPayInvoiceASuspendedTenancysMemberIsRefusedBeforeSigning(): void
    {
        $this->tenancyPayWorld(true, masterOver: ['suspended' => true]);
        $this->payRefused(ErrorCode::ContractRejected, 'Nothing was signed');
    }

    public function testPayInvoiceARevokedMemberPaysUntagged(): void
    {
        $this->tenancyPayWorld(true, masterOver: ['revokedBefore' => 10]);
        $this->client->payInvoice(self::PAY_INV);
        self::assertArrayNotHasKey('tenant', $this->tx()['$i']['owner']);
    }

    public function testPayInvoiceABalanceThatCannotCoverTheMembersFeeIsRefused(): void
    {
        $this->tenancyPayWorld(true, '2500000');
        $this->payRefused(ErrorCode::InsufficientBalance, 'tenancy fee');
    }

    public function testPayInvoiceAsMemberRefuseSignsNothingForAMember(): void
    {
        $this->tenancyPayWorld(true);
        $this->payRefused(ErrorCode::Validation, 'not available here yet', ['asMember' => 'refuse']);
    }

    public function testPayInvoiceAsMemberRefuseStillPaysANonMember(): void
    {
        $this->tenancyPayWorld();
        $this->client->payInvoice(self::PAY_INV, asMember: 'refuse');
        self::assertCount(1, $this->w->sent);
    }

    public function testPayInvoiceNamesATenancyByA64HexIdOnly(): void
    {
        $this->tenancyPayWorld();
        $this->payRefused(ErrorCode::Validation, null, ['tenant' => ['id' => 'nope']]);
        $this->payRefused(ErrorCode::Validation, null, ['asMember' => 'sometimes']);
    }


    public function testPayInvoiceWants64HexId(): void
    {
        $e = $this->fails(fn () => $this->client->payInvoice('nope'));
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testPayInvoiceNeedsTheTransferContract(): void
    {
        $this->payWorld();
        $client = \Varnir\Client::create(
            identity: self::ID, privateKey: InvoiceWorld::KEY, nodes: ['https://node1.test', 'https://node2.test'],
            gateways: ['https://gateway.test'], http: $this->w, invoicesContract: InvoiceWorld::INVOICES,
        );
        $e = $this->fails(fn () => $client->payInvoice(self::PAY_INV));
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testPayInvoiceAfterATransportFailureIsPaidOrUnknown(): void
    {
        $this->payWorld();
        $this->w->refusals = ['CryptoTransfer - the invoice is not open'];
        $this->w->firstNodeDead = true;
        $e = $this->fails(fn () => $this->client->payInvoice(self::PAY_INV));
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);

        // The first node did commit the payment: the fresh read says this identity paid it.
        $this->w->refusals = ['CryptoTransfer - the invoice is not open'];
        $this->w->onSubmit = function (): void {
            $this->w->streams[self::PAY_INV]['state'] = 'paid';
            $this->w->streams[self::PAY_INV]['paidBy'] = self::ID;
        };
        $e = $this->fails(fn () => $this->client->payInvoice(self::PAY_INV));
        self::assertSame(ErrorCode::AlreadySettled, $e->errorCode);
    }

    public function testAPayInvoiceRefusedWithoutATransportFailureIsRefusedAsItCame(): void
    {
        $this->payWorld();
        $this->w->refusals = ['CryptoTransfer - payInvoice is not enabled'];
        $e = $this->fails(fn () => $this->client->payInvoice(self::PAY_INV));
        self::assertNotSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertFalse($e->afterTransportFailure);
    }

    public function testPayInvoiceWithoutATransactionIdIsOutcomeUnknown(): void
    {
        $this->payWorld();
        $this->w->noUmid = true;
        $e = $this->fails(fn () => $this->client->payInvoice(self::PAY_INV));
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
    }

    public function testSendNeverRoutesToPayinvoice(): void
    {
        self::assertStringNotContainsString('payinvoice', (string) file_get_contents(__DIR__ . '/../src/Client.php'));
    }

    // ---- retry safety (H1, H2) -------------------------------------------

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        yield 'refuse' => ['refuse'];
        yield 'next_free' => ['next_free'];
    }

    #[DataProvider('modes')]
    public function testARetryAfterALostReplyReturnsTheCommittedInvoice(string $mode): void
    {
        $fixed = $this->retryEnv();
        $this->w->loseReply = 1;
        $first = $this->createFails(['fixedExpireAt' => $fixed, 'onAmountTaken' => $mode]);
        self::assertSame(ErrorCode::NodeUnreachable, $first->errorCode);
        self::assertCount(1, $this->w->sent);
        // The fake wallet now records the commit, as the ledger does.
        self::assertCount(1, $this->w->streams[self::W1]['openInvoices']);

        $inv = $this->create(['fixedExpireAt' => $fixed, 'onAmountTaken' => $mode]);
        self::assertCount(1, $this->w->sent, 'no second create was signed');
        self::assertSame([Invoices::idOf($this->w->umid(1)), '1000000', false], [$inv->id, $inv->rawAmount, $inv->amountAdjusted]);
        self::assertSame($inv->id, $this->w->api[count($this->w->api) - 1]['body']['ledgerInvoiceId'], 'the display copy is registered on the retry');
    }

    public function testWithoutAFixedExpiryASameAmountCallIsAClashNotAMatch(): void
    {
        $this->retryEnv();
        $this->create();
        $e = $this->createFails();
        self::assertSame('1000001', $e->nextFreeAmount);
        self::assertCount(1, $this->w->sent);
    }

    public function testADifferentInvoiceAtTheAmountIsNeverTakenForTheRetry(): void
    {
        $fixed = $this->retryEnv();
        $this->create(['expiresIn' => 3600]);
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame('1000001', $e->nextFreeAmount);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusalsAfterTransportFailure(): iterable
    {
        foreach (['refuse', 'next_free'] as $mode) {
            foreach ([
                'a clash' => 'Invoices - INVOICE_AMOUNT_TAKEN 1000001: x',
                'a full wallet' => 'Invoices - INVOICE_WALLET_FULL: x',
                'a wallet refusal' => 'Invoices - the wallet cannot take an invoice: the wallet is retired',
            ] as $name => $message) {
                yield "{$name} in {$mode}" => [$message, $mode];
            }
        }
    }

    #[DataProvider('refusalsAfterTransportFailure')]
    public function testARefusalAfterATransportFailureIsAnUnknownOutcomeNotAResign(string $message, string $mode): void
    {
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W1);
        $this->w->putWallet(self::W2);
        $this->w->refusals = [$message];
        $this->w->firstNodeDead = true;
        $e = $this->createFails(['onAmountTaken' => $mode]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertCount(1, $this->w->sent, 'nothing was signed again, no other wallet was tried');
    }

    public function testARefusalAfterATransportFailureFindsOurOwnCommit(): void
    {
        $fixed = $this->retryEnv();
        // The first node committed and lost its reply; the next node refuses the duplicate as a clash.
        $this->w->commitThenRefuse = 'Invoices - INVOICE_AMOUNT_TAKEN 1000001: x';
        $inv = $this->create(['fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        self::assertSame([Invoices::idOf($this->w->umid(1)), false], [$inv->id, $inv->amountAdjusted]);
        self::assertCount(1, $this->w->sent);
    }

    public function testANodeSayingTakenWhileTheAgreedReadSaysFreeIsNotTrustedForTheNumber(): void
    {
        $this->oneWallet();
        $this->w->refusals = ['Invoices - INVOICE_AMOUNT_TAKEN 1000099: x'];
        $e = $this->createFails();
        self::assertSame('1000001', $e->nextFreeAmount, 'never the 1000099 the node wrote');
    }

    public function testACommittedCreateWithNoUmidIsAnUnknownOutcome(): void
    {
        $this->oneWallet();
        $this->w->noUmid = true;
        $e = $this->createFails();
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertSame([], $this->w->api);
    }

    // ---- wallets: lazy reads and the contract's own checks ----------------

    public function testWalletStateIsReadOneWalletAtATime(): void
    {
        $this->w->list(self::W1, self::W2, self::W3);
        foreach ([self::W1, self::W2, self::W3] as $id) {
            $this->w->putWallet($id);
        }
        $this->create();
        self::assertNotContains(self::W2, $this->w->reads);
        self::assertNotContains(self::W3, $this->w->reads);
    }

    public function testAPresentFieldCountsEvenWhenNullAsTheContractReadsIt(): void
    {
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W1, ['retired' => null]);
        $this->w->putWallet(self::W2, ['depositFeeRule' => null]); // null is allowed here, as in the contract
        $this->create();
        self::assertSame(self::W2, $this->tx()['$o']['wallet']['$stream']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusableWallets(): iterable
    {
        yield 'a gas wallet' => [['role' => 'gas']];
        yield 'a typed record' => [['type' => 'utxo']];
        yield 'a utxo book' => [['utxoBook' => []]];
        yield 'a signing record' => [['signed' => 1]];
        yield 'an Advanced wallet without proof' => [['mpcProtocol' => 'mpc2']];
        yield 'a replaced wallet' => [['replacedBy' => 'x']];
        yield 'a frozen wallet' => [['mpcFrozen' => true]];
        yield 'a purged wallet' => [['mpcPurged' => true]];
        yield 'a bitcoin wallet' => [['network' => 'btc-testnet4']];
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('unusableWallets')]
    public function testOtherUnusableWalletsAreSkipped(array $extra): void
    {
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W1, $extra);
        $this->w->putWallet(self::W2);
        // A bitcoin network would not be on this chain: it is skipped as unbound, whichever check sees it first.
        $this->create();
        self::assertSame(self::W2, $this->tx()['$o']['wallet']['$stream']);
    }

    public function testAnAdvancedWalletWithItsCanaryIsUsable(): void
    {
        $this->w->list(self::W1);
        $this->w->putWallet(self::W1, ['mpcProtocol' => 'mpc2', 'mpcCanary' => ['sig' => 'x']]);
        $this->create();
        self::assertSame([self::W1], $this->w->wallets());
    }

    public function testALedgerLifecycleRefusalOnTheReusePathTriesTheNextWallet(): void
    {
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W1);
        $this->w->putWallet(self::W2);
        $this->w->refusals = ['Invoices - the wallet cannot take an invoice: the Advanced wallet has no canary signature or signed DiffConsensus proof yet'];
        $inv = $this->create();
        self::assertSame(self::W2, $inv->walletId);
        self::assertCount(2, $this->w->sent);
    }

    // ---- P1 to P5 ---------------------------------------------------------

    public function testP1ARetryFindsOurInvoiceAtAnAdjustedAmount(): void
    {
        $fixed = $this->retryEnv();
        $this->w->foreignOpen(self::W1, '1000000');
        $this->w->loseReply = 1;
        $this->createFails(['fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        self::assertSame('1000001', $this->tx()['$i']['owner']['invoice']['amount']);
        $inv = $this->create(['fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        self::assertCount(1, $this->w->sent, 'no second invoice at 1000002');
        self::assertSame(['1000001', true, Invoices::idOf($this->w->umid(1))], [$inv->rawAmount, $inv->amountAdjusted, $inv->id]);
    }

    public function testP2TwoUnrelatedCallsWithTheSameExpiryNeverShareAnInvoice(): void
    {
        $this->retryEnv();
        $at = InvoiceWorld::nowMs() + 3_600_000;
        $alice = $this->create(['name' => 'alice', 'expiresAt' => $at]);
        $e = $this->createFails(['name' => 'bob', 'expiresAt' => $at]);
        self::assertSame('1000001', $e->nextFreeAmount);
        self::assertSame(['alice'], array_map(static fn (array $a): string => $a['body']['name'], $this->w->api));
        self::assertSame($alice->id, $this->w->api[0]['body']['ledgerInvoiceId']);
        // Even in next_free mode bob gets his own invoice at the next amount.
        $bob = $this->create(['name' => 'bob', 'expiresAt' => $at, 'onAmountTaken' => 'next_free']);
        self::assertNotSame($alice->id, $bob->id);
        self::assertSame('1000001', $bob->rawAmount);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function otherTerms(): iterable
    {
        yield 'another creator' => [['creator' => 'e' . str_repeat('e', 63)]];
        yield 'paid' => [['state' => 'paid']];
        yield 'cancelled' => [['state' => 'cancelled']];
        yield 'another wallet' => [['wallet' => self::W2]];
        yield 'another expiry' => [['expires' => 5]];
        yield 'another network' => [['network' => 'SEP']];
        yield 'another token' => [['token' => '1c7d4b196cb0c7b01d743fbc6116a902379c7238']];
        yield 'not an invoice' => [['kind' => 'varnir.wallet']];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('otherTerms')]
    public function testAMatchingLookingInvoiceWithOtherTermsIsNotOurs(array $change): void
    {
        $fixed = $this->retryEnv();
        $this->create(['fixedExpireAt' => $fixed]);
        $iid = Invoices::idOf($this->w->umid(1));
        $this->w->streams[$iid] = array_merge($this->w->streams[$iid], $change);
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame('1000001', $e->nextFreeAmount);
        self::assertCount(1, $this->w->sent);
    }

    public function testTheAmountLimitIs30Digits(): void
    {
        $this->oneWallet();
        $this->create(['amount' => str_repeat('9', 24)]); // 30 digits raw
        $e = $this->createFails(['amount' => '1' . str_repeat('0', 24)]); // 31 digits raw
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertCount(1, $this->w->sent);
    }

    /** @return iterable<string, array{string}> */
    public static function anyRefusal(): iterable
    {
        yield 'Transaction Exists' => ['Transaction Exists'];
        yield 'a stale position' => ['Stream position stale'];
        yield 'something else' => ['Invoices - something else entirely'];
    }

    #[DataProvider('anyRefusal')]
    public function testP4AnyRefusalAfterATransportFailureIsUnknownWithoutOurCommit(string $message): void
    {
        $fixed = $this->retryEnv();
        $this->w->refusals = [$message];
        $this->w->firstNodeDead = true;
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertCount(1, $this->w->sent);
    }

    public function testP4AnyRefusalAfterATransportFailureReturnsOurCommitWhenItIsThere(): void
    {
        $fixed = $this->retryEnv();
        $this->w->commitThenRefuse = 'Transaction Exists';
        $inv = $this->create(['fixedExpireAt' => $fixed]);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
        self::assertCount(1, $this->w->sent);
    }

    public function testP4WithoutTheRetryTokenThereIsNoLookupOnlyUnknown(): void
    {
        $this->retryEnv();
        $this->w->commitThenRefuse = 'Transaction Exists';
        $e = $this->createFails();
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertCount(1, $this->w->sent);
    }

    #[DataProvider('modes')]
    public function testP3ACleanClashOnARetryIsCheckedAgainstAFreshRead(string $mode): void
    {
        $fixed = $this->retryEnv();
        // The wallet read before signing was stale; the ledger says taken because of our own commit.
        $this->w->commitThenCleanRefusal = 'Invoices - INVOICE_AMOUNT_TAKEN 1000001: x';
        $inv = $this->create(['fixedExpireAt' => $fixed, 'onAmountTaken' => $mode]);
        self::assertCount(1, $this->w->sent);
        self::assertSame([Invoices::idOf($this->w->umid(1)), false], [$inv->id, $inv->amountAdjusted]);
    }

    public function testP3ACleanClashOnARetryWithAnUnreadableWalletIsUnknown(): void
    {
        $fixed = $this->retryEnv();
        $this->w->onSubmit = function (): void {
            $this->w->unreadable[self::W1] = true;
            $this->w->refusals = ['Invoices - INVOICE_AMOUNT_TAKEN 1000001: x'];
        };
        $e = $this->createFails(['fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
    }

    public function testARetryThatCannotReadTheWalletSignsNothing(): void
    {
        $fixed = $this->retryEnv();
        $this->w->unreadable[self::W1] = true;
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testP5ARetryIsRefusedTogetherWithNewWallet(): void
    {
        $e = $this->createFails(['newWallet' => true, 'fixedExpireAt' => InvoiceWorld::nowMs() + 60_000]);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertSame([], $this->w->sent);
        self::assertSame([], $this->w->claimed);
    }

    public function testP5ARetryWhoseFirstWalletIsNowFullStillFindsItsInvoice(): void
    {
        $fixed = $this->retryEnv();
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W2);
        $this->w->loseReply = 1;
        $this->createFails(['fixedExpireAt' => $fixed]);
        $far = InvoiceWorld::nowMs() + 3_600_000;
        for ($n = 0; $n < 19; $n++) {
            $this->w->streams[self::W1]['openInvoices']["niles:#native:{$n}"] = ['invoiceId' => "i{$n}", 'expires' => $far];
        }
        $this->w->refusals = ['Invoices - INVOICE_WALLET_FULL: x']; // a create at W1 would now be refused clean
        $inv = $this->create(['fixedExpireAt' => $fixed]);
        self::assertCount(1, $this->w->sent);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
    }

    public function testP5ARetryFindsTheInvoiceOnALaterWallet(): void
    {
        $fixed = $this->retryEnv();
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W2);
        $this->w->refusals = ['Invoices - INVOICE_WALLET_FULL: x'];
        $this->w->loseReply = 1;
        $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame([self::W1, self::W2], $this->w->wallets());
        $inv = $this->create(['fixedExpireAt' => $fixed]);
        self::assertCount(2, $this->w->sent);
        self::assertSame(self::W2, $inv->walletId);
    }

    // ---- R: claims, tokens and expiry --------------------------------------

    public function testR2ARetryNeverClaimsAWalletAndTheFirstCallNamesTheOneItClaimed(): void
    {
        $this->w->list();
        $this->w->listLag = true;
        $this->w->loseReply = 1;
        $first = $this->createFails(); // no token: may claim
        self::assertSame(['niles'], $this->w->claimed);
        self::assertSame(self::W3, $first->walletId);

        $retry = $this->createFails(['fixedExpireAt' => InvoiceWorld::nowMs() + 120_000]);
        self::assertSame(ErrorCode::Validation, $retry->errorCode, 'not retryable: an automated retry would loop');
        self::assertStringContainsString('walletId', $retry->getMessage());
        self::assertSame(['niles'], $this->w->claimed, 'a retry claims nothing');
        self::assertCount(1, $this->w->sent);
    }

    public function testR2ARetryWithTheWalletIdReadsThatWalletEvenWhenTheIndexLags(): void
    {
        $this->w->list();
        $this->w->listLag = true;
        $this->w->putWallet(self::W3);
        $fixed = InvoiceWorld::nowMs() + 120_000;
        $this->w->loseReply = 1;
        $this->createFails(['chain' => null, 'walletId' => self::W3, 'fixedExpireAt' => $fixed]);
        $inv = $this->create(['chain' => null, 'walletId' => self::W3, 'fixedExpireAt' => $fixed]);
        self::assertCount(1, $this->w->sent);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
    }

    public function testR2WithTheTokenAndEveryWalletFullNothingIsClaimed(): void
    {
        $fixed = $this->retryEnv();
        $far = InvoiceWorld::nowMs() + 3_600_000;
        for ($n = 0; $n < 20; $n++) {
            $this->w->streams[self::W1]['openInvoices']["niles:#native:{$n}"] = ['invoiceId' => "i{$n}", 'expires' => $far];
            $this->w->streams["i{$n}"] = ['kind' => 'varnir.invoice', 'state' => 'open', 'creator' => str_repeat('e', 64)];
        }
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame([], $this->w->claimed);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
    }

    public function testR3AnExplicitExpiryAndTheRetryTokenAreRefusedTogether(): void
    {
        $this->retryEnv();
        $now = InvoiceWorld::nowMs();
        $e = $this->createFails(['expiresAt' => $now + 3_600_000, 'fixedExpireAt' => $now + 60_000]);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testR3ARetryTokenTooFarAheadIsRefused(): void
    {
        $this->retryEnv();
        $e = $this->createFails(['fixedExpireAt' => InvoiceWorld::nowMs() + 31 * 60_000]);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testTheTokenSignsAsTheTransactionExpiryAndDerivesTheInvoiceExpiry(): void
    {
        $fixed = $this->retryEnv();
        $inv = $this->create(['fixedExpireAt' => $fixed]);
        self::assertSame($fixed, $this->tx()['$expire']);
        self::assertSame(self::expiryOf($fixed), $this->tx()['$i']['owner']['invoice']['expires']);
        self::assertSame(self::expiryOf($fixed), $inv->expiresAt);
        $again = $this->create(['fixedExpireAt' => $fixed + 1000, 'expiresIn' => 3600, 'amount' => '2']);
        self::assertSame($fixed + 1000 - 180_000 + 3_600_000, $again->expiresAt);
    }

    public function testM3AMissJustAfterTheTokenIsUnknownAndNamesTheTimeToWait(): void
    {
        $fixed = $this->retryEnv();
        $this->setClock($fixed + 5_000);
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertSame([], $this->w->sent);
        self::assertStringContainsString((string) ($fixed + 25 * 60_000 + 60_000), $e->getMessage());
    }

    /** @return iterable<string, array{int, ErrorCode}> */
    public static function lateCommitBoundary(): iterable
    {
        yield 'a millisecond early' => [25 * 60_000 + 59_999, ErrorCode::OutcomeUnknown];
        yield 'at the boundary' => [25 * 60_000 + 60_000, ErrorCode::NotFound];
    }

    #[DataProvider('lateCommitBoundary')]
    public function testM3AMissIsDefiniteOnly25MinutesAndASkewMarginAfterTheToken(int $afterMs, ErrorCode $code): void
    {
        $fixed = $this->retryEnv();
        $this->setClock($fixed + $afterMs);
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame($code, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testM3ATokenInThePastReturnsTheInvoiceALateCommitMade(): void
    {
        $fixed = $this->retryEnv();
        $this->w->loseReply = 1;
        $this->createFails(['fixedExpireAt' => $fixed]);
        // The timed-out node committed late; the token (the transaction's $expire) has passed.
        $this->setClock($fixed + 5_000);
        $inv = $this->create(['fixedExpireAt' => $fixed]);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
        self::assertCount(1, $this->w->sent);
    }

    public function testH1TwoDifferentRequestsSharingATokenAreNotTakenForEachOther(): void
    {
        $fixed = $this->retryEnv();
        $alice = $this->create(['name' => 'alice', 'reference' => 'a', 'fixedExpireAt' => $fixed]);
        foreach (['refuse', 'next_free'] as $mode) {
            $e = $this->createFails(['name' => 'bob', 'amount' => '2', 'reference' => 'b', 'fixedExpireAt' => $fixed, 'onAmountTaken' => $mode]);
            self::assertSame(ErrorCode::Validation, $e->errorCode);
            self::assertStringContainsString('unique per logical request', $e->getMessage());
        }
        self::assertCount(1, $this->w->sent);
        self::assertSame(['alice'], array_map(static fn (array $a): string => $a['body']['name'], $this->w->api), "alice's display copy is never overwritten");
        self::assertSame($alice->id, $this->w->api[0]['body']['ledgerInvoiceId']);
    }

    public function testH1ALowerAskedAmountIsAnotherRequestInRefuseModeToo(): void
    {
        $fixed = $this->retryEnv();
        $this->create(['name' => 'alice', 'amount' => '2', 'fixedExpireAt' => $fixed]);
        $e = $this->createFails(['name' => 'bob', 'amount' => '1', 'fixedExpireAt' => $fixed, 'onAmountTaken' => 'refuse']);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertCount(1, $this->w->sent);
    }

    public function testM1ATimeoutWithoutATokenDoesNotAdviseARetryThatCannotMatch(): void
    {
        $this->oneWallet();
        $this->w->refusals = ['Invoices - something'];
        $this->w->firstNodeDead = true;
        $e = $this->createFails();
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertStringContainsString('listInvoices', $e->getMessage());
        self::assertStringNotContainsString('same fixedExpireAt', $e->getMessage());
    }

    public function testM1ATimeoutWithATokenAdvisesTheSameToken(): void
    {
        $fixed = $this->retryEnv();
        $this->w->refusals = ['Invoices - something'];
        $this->w->firstNodeDead = true;
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertStringContainsString('same fixedExpireAt', $e->getMessage());
    }

    public function testEveryNodeDeadOnACallWithoutATokenIsAnUnknownOutcomeNotARetryableOutage(): void
    {
        $this->retryEnv();
        $this->w->allNodesDead = true;
        foreach (['refuse', 'next_free'] as $mode) {
            $e = $this->createFails(['onAmountTaken' => $mode]);
            self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode, $mode);
            self::assertFalse($e->retryable);
            self::assertStringContainsString('do not retry blindly', $e->getMessage());
            self::assertStringContainsString('listInvoices', $e->getMessage());
            self::assertStringContainsString('fixedExpireAt from the start', $e->getMessage());
        }
    }

    public function testEveryNodeDeadOnACallWithATokenStaysARetryableOutage(): void
    {
        $fixed = $this->retryEnv();
        $this->w->allNodesDead = true;
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode);
        self::assertTrue($e->retryable);
    }

    public function testAPastTokenWithAShortExpiresInRunsTheLookupNotAValidationError(): void
    {
        $fixed = $this->retryEnv();
        $this->w->loseReply = 1;
        // expires = token - 3 min + 200 s: ahead of now for the first call, behind it after the token
        // (the invoice has simply expired by then: a lookup, never VALIDATION "after now").
        $this->createFails(['fixedExpireAt' => $fixed, 'expiresIn' => 200]);
        $this->setClock($fixed + 60_000);
        $e = $this->createFails(['fixedExpireAt' => $fixed, 'expiresIn' => 200]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertCount(1, $this->w->sent, 'nothing was signed by the lookup');
        $this->assertMissWording($fixed, ['fixedExpireAt' => $fixed, 'expiresIn' => 200]);
    }

    /** Across the late-commit window the miss never claims nothing was committed. */
    /** @param array<string, mixed> $args */
    private function assertMissWording(int $fixed, array $args): void
    {
        $before = $this->createFails($args);
        self::assertSame(ErrorCode::OutcomeUnknown, $before->errorCode);
        self::assertStringContainsString('No OPEN invoice was found', $before->getMessage());
        self::assertStringContainsString('listInvoices', $before->getMessage());
        self::assertStringNotContainsStringIgnoringCase('nothing was committed', $before->getMessage());
        self::assertStringNotContainsString('definite', $before->getMessage());
        $this->setClock($fixed + 30 * 60_000);
        $after = $this->createFails($args);
        self::assertSame(ErrorCode::NotFound, $after->errorCode);
        self::assertStringContainsString('No OPEN invoice exists under this retry token', $after->getMessage());
        self::assertStringContainsString('since paid, cancelled or expired', $after->getMessage());
        self::assertStringContainsString('Check listInvoices', $after->getMessage());
        self::assertStringNotContainsStringIgnoringCase('nothing was committed', $after->getMessage());
        self::assertStringNotContainsString('is safe', $after->getMessage());
        self::assertStringContainsString('Nothing was signed', $after->getMessage());
        self::assertCount(1, $this->w->sent, 'the lookups signed nothing');
    }

    public function testACommittedInvoiceSincePaidOrCancelledIsNeverReportedAsNothingCommitted(): void
    {
        foreach (['paid', 'cancelled'] as $state) {
            $this->w = new InvoiceWorld();
            $this->client = $this->w->client();
            $fixed = $this->retryEnv();
            $inv = $this->create(['fixedExpireAt' => $fixed]);
            $this->w->streams[$inv->id]['state'] = $state;
            $this->w->streams[self::W1]['openInvoices'] = [];
            $this->setClock($fixed + 5_000);
            $this->assertMissWording($fixed, ['fixedExpireAt' => $fixed]);
        }
    }

    public function testAPastTokenWithNoListedWalletIsValidationNotNotFound(): void
    {
        // The first call's claimed wallet may not be listed yet: with nothing to scan, "not found"
        // would wrongly say a new token is safe.
        $this->w->list();
        $fixed = InvoiceWorld::nowMs() + 120_000;
        $this->setClock($fixed + 30 * 60_000);
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertStringContainsString('no usable wallet', $e->getMessage());
        self::assertSame([], $this->w->sent);
        self::assertSame([], $this->w->claimed);
    }

    public function testAListedWalletTheNodesAgreeDoesNotExistIsUnknownDuringARetryScan(): void
    {
        $fixed = InvoiceWorld::nowMs() + 120_000;
        $this->w->list(self::W1); // listed, no such stream on the ledger
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertSame([], $this->w->sent);
        self::assertSame([], $this->w->claimed);
    }

    public function testR3TwoOrdersWithEqualAmountsAndExpiryAreTwoCallsWithoutASharedToken(): void
    {
        $this->retryEnv();
        $at = InvoiceWorld::nowMs() + 3_600_000;
        $this->create(['name' => 'alice', 'expiresAt' => $at, 'reference' => 'a']);
        $this->createFails(['name' => 'bob', 'expiresAt' => $at, 'reference' => 'b']);
        self::assertSame(['alice'], array_map(static fn (array $a): string => $a['body']['name'], $this->w->api));
    }

    public function testR4AnUnreadableInvoiceStreamIsAnUnknownOutcomeNotNotOurs(): void
    {
        $fixed = $this->retryEnv();
        $this->w->loseReply = 1;
        $this->createFails(['fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        $this->w->unreadable[Invoices::idOf($this->w->umid(1))] = true;
        $e = $this->createFails(['fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertCount(1, $this->w->sent);
    }

    public function testR5InRefuseModeATakenAmountThatIsOursIsReturnedNotRefused(): void
    {
        $fixed = $this->retryEnv();
        $this->w->loseReply = 1;
        $this->createFails(['fixedExpireAt' => $fixed]);
        $inv = $this->create(['fixedExpireAt' => $fixed, 'onAmountTaken' => 'refuse']);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
        self::assertCount(1, $this->w->sent);
    }

    public function testARetryAfterOurInvoiceWasPaidIsAlreadySettledWithItsIdTheIdenticalCreateIsATransactionExists(): void
    {
        $fixed = $this->retryEnv();
        $this->create(['fixedExpireAt' => $fixed]);
        $first = Invoices::idOf($this->w->umid(1));
        $this->w->streams[$first]['state'] = 'paid';
        unset($this->w->streams[self::W1]['openInvoices'][Invoices::indexKey('TRX-NILE', '#native', '1000000')]);
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::AlreadySettled, $e->errorCode);
        self::assertSame($first, $e->invoiceId);
        self::assertStringContainsString('new fixedExpireAt', $e->getMessage());
        self::assertCount(2, $this->w->sent, 'the rebuilt create was sent and refused as Transaction Exists');
        self::assertCount(1, $this->w->committed, 'never a second invoice');
    }

    public function testR1ANeighbourFreedBeforeTheRetryDoesNotHideOurInvoice(): void
    {
        $fixed = $this->retryEnv();
        $this->w->foreignOpen(self::W1, '1000000');
        $this->w->loseReply = 1;
        $this->createFails(['fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        // The foreign invoice below ours is cancelled/paid/expired: 1000000 is free again.
        unset($this->w->streams[self::W1]['openInvoices'][Invoices::indexKey('TRX-NILE', '#native', '1000000')]);
        $inv = $this->create(['fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        self::assertCount(1, $this->w->sent, 'no second invoice at 1000000');
        self::assertSame([Invoices::idOf($this->w->umid(1)), '1000001', true], [$inv->id, $inv->rawAmount, $inv->amountAdjusted]);
    }

    public function testR1OurInvoiceIsFoundWhateverAmountItWasSignedAt(): void
    {
        $fixed = $this->retryEnv();
        foreach (['1000000', '1000001', '1000002'] as $a) {
            $this->w->foreignOpen(self::W1, $a);
        }
        $this->w->loseReply = 1;
        $this->createFails(['fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        self::assertSame('1000003', $this->tx()['$i']['owner']['invoice']['amount']);
        foreach (['1000000', '1000001', '1000002'] as $gone) {
            unset($this->w->streams[self::W1]['openInvoices'][Invoices::indexKey('TRX-NILE', '#native', $gone)]);
        }
        $inv = $this->create(['fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        self::assertCount(1, $this->w->sent);
        self::assertSame('1000003', $inv->rawAmount);
    }

    public function testAnOpenEntryOfAnotherAssetIsNeverReadByTheScan(): void
    {
        $fixed = $this->retryEnv();
        $expires = self::expiryOf($fixed);
        $this->w->streams[self::W1]['openInvoices']['niles:1c7d4b196cb0c7b01d743fbc6116a902379c7238:5'] = ['invoiceId' => 'otherasset', 'expires' => $expires];
        $this->w->unreadable['otherasset'] = true; // reading it would be an unknown outcome
        $inv = $this->create(['fixedExpireAt' => $fixed]);
        self::assertNotContains('otherasset', $this->w->reads);
        self::assertSame('1000000', $inv->rawAmount);
    }

    // ---- security review: the token-reuse check -----------------------------

    public function testAMismatchingEntryEarlierInTheScanDoesNotHideOurOwnInvoice(): void
    {
        $fixed = $this->retryEnv();
        $this->w->loseReply = 1;
        $this->createFails(['amount' => '2', 'fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        $ours = $this->w->invoiceOf($this->w->umid(1));
        // Another request that reused the token, at a LOWER amount: sorts BEFORE ours in the scan.
        $this->otherRequestEntry(self::W1, '1000000', $ours['expires']);
        self::assertLessThan('niles:#native:2000000', 'niles:#native:1000000');
        $inv = $this->create(['amount' => '2', 'fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
        self::assertCount(1, $this->w->sent);
    }

    public function testAMismatchOnTheFirstWalletDoesNotHideOurInvoiceOnTheNext(): void
    {
        $fixed = $this->retryEnv();
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W2);
        $this->w->refusals = ['Invoices - INVOICE_WALLET_FULL: x'];
        $this->w->loseReply = 1;
        $this->createFails(['amount' => '2', 'fixedExpireAt' => $fixed]);
        $ours = $this->w->invoiceOf($this->w->umid(1));
        $this->otherRequestEntry(self::W1, '1000000', $ours['expires']);
        $inv = $this->create(['amount' => '2', 'fixedExpireAt' => $fixed]);
        self::assertSame(self::W2, $inv->walletId);
        self::assertCount(2, $this->w->sent);
    }

    public function testTokenReuseIsReportedOnlyWhenNothingAcceptableWasFoundBeforeSigning(): void
    {
        $fixed = $this->retryEnv();
        $this->otherRequestEntry(self::W1, '1000000', self::expiryOf($fixed));
        $e = $this->createFails(['amount' => '2', 'fixedExpireAt' => $fixed, 'onAmountTaken' => 'refuse']);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertSame([], $this->w->sent);
        self::assertStringContainsString('Nothing was signed', $e->getMessage());
    }

    public function testAfterASubmitAMismatchingEntryIsNotOursAndTheOutcomeIsUnknownNeverNothingSigned(): void
    {
        $fixed = $this->retryEnv();
        $this->w->refusals = ['Invoices - something else entirely'];
        $this->w->firstNodeDead = true;
        // The conflicting entry appears only after the first (pre-sign) read.
        $this->w->onSubmit = fn () => $this->otherRequestEntry(self::W1, '3000000', self::expiryOf($fixed));
        $e = $this->createFails(['amount' => '2', 'fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertStringNotContainsString('already used by another', $e->getMessage());
        self::assertCount(1, $this->w->sent);
    }

    public function testAnUnreadableInvoiceAfterASubmitDoesNotSayNothingWasSigned(): void
    {
        $fixed = $this->retryEnv();
        $this->w->refusals = ['Invoices - something else entirely'];
        $this->w->firstNodeDead = true;
        $this->w->onSubmit = function () use ($fixed): void {
            $iid = $this->otherRequestEntry(self::W1, '3000000', self::expiryOf($fixed));
            $this->w->unreadable[$iid] = true;
        };
        $e = $this->createFails(['amount' => '2', 'fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertStringNotContainsString('Nothing was signed.', $e->getMessage());
        self::assertStringContainsString('Do not create it again', $e->getMessage());
    }

    /** @return iterable<string, array{int, bool}> */
    public static function hitBoundary(): iterable
    {
        yield 'asked - 1 is another request' => [-1, false];
        yield 'asked is ours' => [0, true];
        yield 'asked + 1 may be an adjustment' => [1, true];
        yield 'asked + 5 may be an adjustment' => [5, true];
    }

    #[DataProvider('hitBoundary')]
    public function testTheNextFreeHitBoundaryIsAskedAndAbove(int $delta, bool $accepted): void
    {
        $fixed = $this->retryEnv();
        $iid = $this->otherRequestEntry(self::W1, (string) (2_000_000 + $delta), self::expiryOf($fixed));
        if ($accepted) {
            $inv = $this->create(['amount' => '2', 'fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
            self::assertSame($iid, $inv->id);
            self::assertSame([], $this->w->sent);
        } else {
            $e = $this->createFails(['amount' => '2', 'fixedExpireAt' => $fixed, 'onAmountTaken' => 'next_free']);
            self::assertSame(ErrorCode::Validation, $e->errorCode);
            self::assertSame([], $this->w->sent);
        }
    }

    // ---- the pay-to address comes from the agreed ledger state --------------

    public function testAListedWalletWhoseAddressDiffersFromTheLedgersIsSkipped(): void
    {
        $this->w->listed = [InvoiceWorld::row(self::W1, 'GATEWAY-LIE'), InvoiceWorld::row(self::W2)];
        $this->w->putWallet(self::W1, ['address' => 'LEDGER-ADDR']);
        $this->w->putWallet(self::W2);
        $inv = $this->create();
        self::assertSame([self::W2, 'addr-b2', 'addr-b2'], [$inv->walletId, $inv->address, $inv->wallets[0]->address]);
        self::assertSame([self::W2], $this->w->wallets());
    }

    public function testTheReturnedAddressIsTheLedgers(): void
    {
        $this->w->listed = [InvoiceWorld::row(self::W1, 'LEDGER-ADDR')];
        $this->w->putWallet(self::W1, ['address' => 'LEDGER-ADDR']);
        $inv = $this->create();
        self::assertSame(['LEDGER-ADDR', 'LEDGER-ADDR'], [$inv->address, $inv->wallets[0]->address]);
    }

    public function testAListedWalletTheNodesAgreeDoesNotExistIsUnusableNotAnOutage(): void
    {
        $this->w->list(self::W1); // listed, but no such stream on the ledger
        $inv = $this->create();
        self::assertSame(self::W3, $inv->walletId);
        self::assertSame(['niles'], $this->w->claimed);
    }

    public function testAClaimAnswerNamingAnotherAddressThanTheLedgerIsRefused(): void
    {
        $this->w->list();
        $this->w->claimAddress[self::W3] = 'GATEWAY-LIE';
        $this->w->ledgerAddress[self::W3] = 'LEDGER-NEW';
        $e = $this->createFails();
        self::assertSame([], $this->w->sent);
        self::assertSame(self::W3, $e->walletId);
    }

    public function testTheClaimedWalletsAddressIsTheLedgersWhenTheyAgree(): void
    {
        $this->w->list();
        $this->w->claimAddress[self::W3] = 'LEDGER-NEW';
        $inv = $this->create();
        self::assertSame('LEDGER-NEW', $inv->address);
    }

    public function testM1AClaimedWalletANodeHasNotAppliedYetIsReadAgain(): void
    {
        $this->w->list();
        $this->w->lagOwner[self::W3] = 3; // three reads show no owner (within the five-read backoff)
        $inv = $this->create(['newWallet' => true]);
        self::assertSame([self::W3, ['niles'], 1], [$inv->walletId, $this->w->claimed, count($this->w->sent)]);
    }

    public function testM1AClaimedWalletThatStaysInvisibleIsNotRetryableAndNamesTheWallet(): void
    {
        $this->w->list();
        $this->w->lagOwner[self::W3] = 99;
        $e = $this->createFails(['newWallet' => true]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertFalse($e->retryable, 'the same call again claims another wallet');
        self::assertSame(self::W3, $e->walletId);
        self::assertSame([], $this->w->sent);
        self::assertSame(['niles'], $this->w->claimed);
        $this->w->lagOwner = [];
        $inv = $this->create(['chain' => null, 'walletId' => self::W3]);
        self::assertSame(self::W3, $inv->walletId);
        self::assertSame(['niles'], $this->w->claimed);
    }

    public function testAClaimedWalletTheLedgerDoesNotShowAsOursIsRefusedAndNamed(): void
    {
        $this->w->list();
        $this->w->afterAssign = function (string $wallet): void {
            $this->w->streams[$wallet]['owner'] = str_repeat('f', 64);
        };
        $e = $this->createFails();
        self::assertSame([], $this->w->sent);
        self::assertSame(self::W3, $e->walletId);
    }

    public function testTheWalletIdPathRefusesAnEmptyAddress(): void
    {
        $this->w->putWallet(self::W2, ['address' => '']);
        $e = $this->createFails(['chain' => null, 'walletId' => self::W2]);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testARetryFoundInvoiceCarriesTheLedgersAddress(): void
    {
        $fixed = $this->retryEnv();
        $this->w->listed = [InvoiceWorld::row(self::W1, 'LEDGER-ADDR')];
        $this->w->putWallet(self::W1, ['address' => 'LEDGER-ADDR']);
        $this->w->loseReply = 1;
        $this->createFails(['fixedExpireAt' => $fixed]);
        $inv = $this->create(['fixedExpireAt' => $fixed]);
        self::assertSame('LEDGER-ADDR', $inv->address);
        self::assertCount(1, $this->w->sent);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unboundWallets(): iterable
    {
        yield 'another owner' => [['owner' => 'f' . str_repeat('f', 63)]];
        yield 'another network' => [['network' => 'sep']];
        yield 'no address' => [['address' => null]];
        yield 'an empty address' => [['address' => '']];
        yield 'a number for an address' => [['address' => 7]];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('unboundWallets')]
    public function testAListedWalletTheLedgerDoesNotBindIsNeverSignedFor(array $change): void
    {
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W1, $change);
        $this->w->putWallet(self::W2);
        $inv = $this->create();
        self::assertSame([self::W2, [self::W2]], [$inv->walletId, $this->w->wallets()]);
    }

    public function testAWalletWithNoAddressOnBothSidesIsNeverSignedFor(): void
    {
        $this->w->listed = [InvoiceWorld::row(self::W1, ''), InvoiceWorld::row(self::W2)];
        $this->w->putWallet(self::W1, ['address' => '']);
        $this->w->putWallet(self::W2);
        $inv = $this->create();
        self::assertSame([self::W2, [self::W2]], [$inv->walletId, $this->w->wallets()]);
    }

    public function testAWalletTheLedgerNoLongerBindsAfterTheSubmitIsNotReturnedAsFound(): void
    {
        $fixed = $this->retryEnv();
        // Our commit is there, but by the fresh read the ledger names another address for the wallet.
        $this->w->onSubmit = function (): void {
            $this->w->streams[self::W1]['address'] = 'CHANGED';
        };
        $this->w->commitThenRefuse = 'Transaction Exists';
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertCount(1, $this->w->sent);
    }

    public function testAnUnreadableListedWalletIsNeverSignedForNorReplacedByAClaim(): void
    {
        $this->oneWallet();
        $this->w->unreadable[self::W1] = true;
        $e = $this->createFails();
        self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode);
        self::assertTrue($e->retryable);
        self::assertSame([], $this->w->sent);
        self::assertSame([], $this->w->claimed);
        self::assertStringContainsString('ledger nodes', $e->getMessage(), "the message names the read's own reason");
    }

    public function testAnUnreadableListedWalletNeverTriggersAClaim(): void
    {
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W1, ['retired' => true]); // read and unusable
        $this->w->putWallet(self::W2);
        $this->w->unreadable[self::W2] = true; // a transient outage
        $e = $this->createFails();
        self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode);
        self::assertSame([], $this->w->claimed);
        self::assertSame([], $this->w->sent);
    }

    public function testAClaimHappensOnlyWhenEveryListedWalletWasReadAndFoundUnusable(): void
    {
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W1, ['retired' => true]);
        $this->w->putWallet(self::W2, ['mpcFrozen' => true]);
        $inv = $this->create();
        self::assertSame(['niles'], $this->w->claimed);
        self::assertSame(self::W3, $inv->walletId);
    }

    public function testAPastTokenWithWalletIdAndAnUnreadableWalletIsUnknownNeverNotFound(): void
    {
        $fixed = InvoiceWorld::nowMs() + 120_000;
        $this->w->putWallet(self::W1);
        $this->w->unreadable[self::W1] = true;
        $this->setClock($fixed + 30 * 60_000);
        $e = $this->createFails(['chain' => null, 'walletId' => self::W1, 'fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testWithoutATokenAnUnreadableNamedWalletIsARetryableReadError(): void
    {
        $this->w->putWallet(self::W1);
        $this->w->unreadable[self::W1] = true;
        $e = $this->createFails(['chain' => null, 'walletId' => self::W1]);
        self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode);
        self::assertTrue($e->retryable);
        self::assertSame([], $this->w->sent);
    }

    public function testAnAgreedAbsenceOfTheNamedWalletIsNotFound(): void
    {
        $e = $this->createFails(['chain' => null, 'walletId' => self::W2]);
        self::assertSame(ErrorCode::NotFound, $e->errorCode);
    }

    // ---- next_free_amount is only ever set where the SDK computed it ---------

    public function testErrorsBuiltFromNodeTextNeverCarryANextFreeAmount(): void
    {
        $text = 'Invoices - INVOICE_AMOUNT_TAKEN 1000001: an open invoice';
        foreach ([ErrorCode::ContractRejected, ErrorCode::OutcomeUnknown, ErrorCode::NotOwner, ErrorCode::TenantNeedsGateway] as $code) {
            self::assertNull((new VarnirException($code, $text))->nextFreeAmount);
        }
        self::assertNull(Errors::fromRejection($text)->nextFreeAmount);
        self::assertNull(Errors::fromRejection($text, true)->nextFreeAmount);
    }

    public function testTheUnknownOutcomeAndTenancyWrappersCarryNone(): void
    {
        $this->oneWallet();
        $this->w->refusals = ['Invoices - INVOICE_AMOUNT_TAKEN 1000001: x'];
        $this->w->firstNodeDead = true;
        $e = $this->createFails(['onAmountTaken' => 'next_free']);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertStringContainsString('1000001', $e->getMessage());
        self::assertNull($e->nextFreeAmount);

        $this->w->firstNodeDead = false;
        $this->w->refusals = ['Invoices - this identity belongs to a tenancy ... INVOICE_AMOUNT_TAKEN 7'];
        $e2 = $this->createFails();
        self::assertSame(ErrorCode::ContractRejected, $e2->errorCode);
        self::assertNull($e2->nextFreeAmount);
    }

    public function testAnErrorOfAReadFailureOrAScannerRefusalCarriesNone(): void
    {
        $this->oneWallet();
        $this->w->unreadable[self::W1] = true;
        self::assertNull($this->createFails()->nextFreeAmount);
        $this->w->unreadable = [];
        $echo = 'Invoices - INVOICE_AMOUNT_TAKEN 12: a scanner that echoes node text';
        $this->w->apiRefusals = [$echo, $echo];
        $inv = $this->create();
        self::assertFalse($inv->registered);
        $e = $this->fails(fn () => $this->client->registerInvoice($inv->id, name: 'x'));
        self::assertNull($e->nextFreeAmount);
    }

    #[DataProvider('modes')]
    public function testANextFreeAmountPast30DigitsIsRefusedLocallyBeforeSigning(string $mode): void
    {
        $this->w->list(self::W1);
        $this->w->putWallet(self::W1);
        $this->w->openEntries(self::W1, 0, str_repeat('9', 30));
        $e = $this->createFails(['amount' => str_repeat('9', 24) . '.999999', 'onAmountTaken' => $mode]);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertNull($e->nextFreeAmount);
        self::assertSame([], $this->w->sent);
    }

    public function testAClashRecomputedPast30DigitsAfterASubmitIsRefusedLocally(): void
    {
        $this->oneWallet();
        $top = str_repeat('9', 30);
        $done = false;
        $this->w->onSubmit = function () use (&$done, $top): void {
            if (!$done) {
                $done = true;
                $this->w->openEntries(self::W1, 0, $top);
                $this->w->refusals = ['Invoices - INVOICE_AMOUNT_TAKEN 1000000000000000000000000000000: x'];
            }
        };
        $e = $this->createFails(['amount' => str_repeat('9', 24) . '.999999', 'onAmountTaken' => 'next_free']);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertNull($e->nextFreeAmount);
        self::assertCount(1, $this->w->sent);
    }

    public function testThePreSignNextFreeIsBoundedToo(): void
    {
        $this->w->list(self::W1);
        $this->w->putWallet(self::W1);
        $this->w->openEntries(self::W1, 0, ...array_map(static fn (int $n): string => (string) (1000000 + $n), range(0, 59)));
        $e = $this->createFails(['onAmountTaken' => 'next_free']);
        self::assertSame(ErrorCode::ContractRejected, $e->errorCode);
        self::assertNull($e->nextFreeAmount);
        self::assertSame([], $this->w->sent);
        // Refuse mode reports the local value, whatever the distance.
        $e = $this->createFails();
        self::assertSame('1000060', $e->nextFreeAmount);
    }

    // ---- quorum, nodes and the gateway fallback -----------------------------

    public function testTheTestnetContractKeepsTheClientsQuorumAndAnyOtherNeedsTwo(): void
    {
        $this->oneWallet();
        $this->create();
        self::assertSame(['node1'], array_values(array_unique($this->w->readHosts)), 'the testnet contract: one node answers');

        $other = new InvoiceWorld();
        $other->list(self::W1);
        $other->putWallet(self::W1);
        $client = $other->client(invoicesContract: str_repeat('9', 64));
        $client->createInvoice(name: 'x', amount: '1', chain: 'niles');
        self::assertEqualsCanonicalizing(['node1', 'node2'], array_values(array_unique($other->readHosts)), 'any other contract: two agreeing nodes');
    }

    public function testNodesThatDisagreeOnTheWalletSignNothingOutsideTheTestnet(): void
    {
        $this->w->list(self::W1);
        $this->w->putWallet(self::W1);
        $this->w->nodeDocs[2][self::W1] = InvoiceWorld::walletDoc(self::W1, ['address' => 'ANOTHER-ADDRESS']);
        $client = $this->w->client(invoicesContract: str_repeat('9', 64));
        $e = $this->fails(fn () => $client->createInvoice(name: 'x', amount: '1', chain: 'niles'));
        self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode);
        self::assertSame([], $this->w->sent);
        self::assertSame([], $this->w->claimed);
        // The testnet contract reads one node: the first node's word is taken.
        $testnet = $this->w->client();
        $inv = $testnet->createInvoice(name: 'x', amount: '1', chain: 'niles');
        self::assertSame('addr-a1', $inv->address);
    }

    public function testTooFewNodesForTheAgreementAreRefusedUpFront(): void
    {
        $this->oneWallet();
        $this->w->streams[self::INV] = self::invoiceDoc();
        $client = $this->w->client(invoicesContract: str_repeat('9', 64), nodes: 1);
        foreach ([
            fn () => $client->createInvoice(name: 'x', amount: '1', chain: 'niles'),
            fn () => $client->cancelInvoice(self::INV),
        ] as $call) {
            $e = $this->fails($call);
            self::assertSame(ErrorCode::Validation, $e->errorCode);
            self::assertStringContainsString('at least 2', $e->getMessage());
        }
        self::assertSame([], $this->w->reads);
        self::assertSame([], $this->w->sent);
    }

    public function testAHostNameNeverMakesAClientATestnet(): void
    {
        $this->w->list(self::W1);
        $this->w->putWallet(self::W1);
        // The nodes are called "node1.test" and so on; only the contract id (or the opt-in) is the signal.
        $client = $this->w->client(invoicesContract: str_repeat('8', 64), nodes: 1);
        $e = $this->fails(fn () => $client->createInvoice(name: 'x', amount: '1', chain: 'niles'));
        self::assertSame(ErrorCode::Validation, $e->errorCode);
    }

    public function testTheExplicitOptInAllowsASingleNode(): void
    {
        $this->w->list(self::W1);
        $this->w->putWallet(self::W1);
        $client = $this->w->client(invoicesContract: str_repeat('8', 64), allowSingleNodeInvoiceReads: true, nodes: 1);
        $inv = $client->createInvoice(name: 'x', amount: '1', chain: 'niles');
        self::assertSame(self::W1, $inv->walletId);
    }

    public function testTwoAgreeingNodesWorkOutsideTheTestnet(): void
    {
        $this->w->list(self::W1);
        $this->w->putWallet(self::W1);
        $client = $this->w->client(invoicesContract: str_repeat('8', 64), nodeReadQuorum: 1);
        self::assertSame(self::W1, $client->createInvoice(name: 'x', amount: '1', chain: 'niles')->walletId);
        self::assertContains('node2', $this->w->readHosts);
    }

    public function testTheGatewayFallbackIsNeverUsedForInvoiceReads(): void
    {
        $client = $this->w->client(fallback: true);
        $registryOnly = static fn (array $paths): array => array_values(array_filter(
            $paths,
            static fn (string $p): bool => str_starts_with($p, '/console/stream/') && !str_contains($p, InvoiceWorld::REGISTRY),
        ));

        // The wallet read of a listed wallet.
        $this->oneWallet();
        $this->w->unreadable[self::W1] = true;
        $e = $this->fails(fn () => $client->createInvoice(name: 'x', amount: '1', chain: 'niles'));
        self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode);

        // A named wallet.
        $e = $this->fails(fn () => $client->createInvoice(name: 'x', amount: '1', walletId: self::W1));
        self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode);

        // A retry lookup.
        $fixed = InvoiceWorld::nowMs() + 120_000;
        $e = $this->fails(fn () => $client->createInvoice(name: 'x', amount: '1', chain: 'niles', fixedExpireAt: $fixed));
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);

        // The recompute read after a clash.
        $this->w->unreadable = [];
        $this->w->putWallet(self::W1);
        $this->w->onSubmit = function (): void {
            $this->w->unreadable[self::W1] = true;
            $this->w->refusals = ['Invoices - INVOICE_AMOUNT_TAKEN 1000001: x'];
        };
        $e = $this->fails(fn () => $client->createInvoice(name: 'x', amount: '1', chain: 'niles', onAmountTaken: 'next_free'));
        self::assertSame(ErrorCode::ContractRejected, $e->errorCode);
        self::assertNull($e->nextFreeAmount);

        // The cancel read.
        $this->w->onSubmit = null;
        $this->w->streams[self::INV] = self::invoiceDoc();
        $this->w->unreadable[self::INV] = true;
        $e = $this->fails(fn () => $client->cancelInvoice(self::INV));
        self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode);

        self::assertSame([], $registryOnly($this->w->gatewayRequests), 'no stream was ever read through a gateway');
    }

    public function testTheLegacyScannerOnlyCallStillExistsUnderItsOwnName(): void
    {
        $this->w->apiResponse = ['id' => 'INV1', 'url' => '/pay/INV1'];
        $created = $this->client->createScannerInvoice([self::W1], 'Scanner', '1.5');
        self::assertSame('INV1', $created['id']);
        self::assertSame([], $this->w->sent, 'the scanner-only call signs nothing on the ledger');
        self::assertSame('Scanner', $this->w->api[0]['body']['name']);
        self::assertArrayNotHasKey('ledgerInvoiceId', $this->w->api[0]['body']);
    }

    public function testTheCanonicalBytesSentAreTheBytesSignedForACreate(): void
    {
        $this->oneWallet();
        $this->create();
        $sent = $this->w->sent[0];
        $txText = CanonicalJson::encode(Transactions::fromArray($sent['tx']));
        self::assertStringContainsString($txText, $sent['raw'], 'the envelope carries the very bytes that were signed');
        self::assertTrue(Signing::verifyPayload($txText, $sent['sigs'][self::ID], InvoiceWorld::publicKey()));
    }

    // ---- Transaction Exists: the umid names the invoice -------------------

    public function testACleanTransactionExistsWithTheTokenReturnsTheOpenInvoiceItNamesAndRegistersIt(): void
    {
        $fixed = $this->retryEnv();
        $this->create(['fixedExpireAt' => $fixed]);
        // The wallet's index no longer shows it (a stale read), so only the umid finds it.
        $this->w->streams[self::W1]['openInvoices'] = [];
        $this->w->api = [];
        $inv = $this->create(['fixedExpireAt' => $fixed]);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
        self::assertSame($this->w->umid(1), $inv->umid);
        self::assertCount(1, $this->w->committed);
        self::assertCount(2, $this->w->sent, 'the identical create was refused as Transaction Exists');
        self::assertSame($inv->id, $this->w->api[0]['body']['ledgerInvoiceId']);
    }

    public function testACleanTransactionExistsWithoutTheTokenIsOutcomeUnknownNeverContractRejected(): void
    {
        $this->oneWallet();
        $this->w->refusals = ['Transaction Exists : abc'];
        $e = $this->createFails();
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertStringContainsString('listInvoices', $e->getMessage());
    }

    public function testACleanTransactionExistsWhoseInvoiceIsNotOnTheLedgerIsOutcomeUnknown(): void
    {
        $fixed = $this->retryEnv();
        $this->w->refusals = ['Transaction Exists : abc'];
        self::assertSame(ErrorCode::OutcomeUnknown, $this->createFails(['fixedExpireAt' => $fixed])->errorCode);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function notOurEntryInvoice(): iterable
    {
        yield 'another creator' => [['creator' => str_repeat('e', 64)]];
        yield 'another wallet' => [['wallet' => self::W2]];
        yield 'not an invoice' => [['kind' => 'varnir.wallet']];
        yield 'a malformed amount' => [['amount' => '1e6']];
        yield 'an unknown state' => [['state' => 'pending']];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('notOurEntryInvoice')]
    public function testATransactionExistsWhoseInvoiceIsNotReadableAsOursIsOutcomeUnknownNeverReturned(array $change): void
    {
        $fixed = $this->retryEnv();
        $this->create(['fixedExpireAt' => $fixed]);
        $id = Invoices::idOf($this->w->umid(1));
        $this->w->streams[$id] = array_merge($this->w->streams[$id], $change);
        $this->w->streams[self::W1]['openInvoices'] = [];
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertNull($e->invoiceId);
    }

    /** @return iterable<string, array{string}> */
    public static function settledStates(): iterable
    {
        yield 'paid' => ['paid'];
        yield 'cancelled' => ['cancelled'];
        yield 'expired' => ['expired'];
    }

    #[DataProvider('settledStates')]
    public function testATransactionExistsWhoseInvoiceIsSettledIsAlreadySettled(string $state): void
    {
        $fixed = $this->retryEnv();
        $this->create(['fixedExpireAt' => $fixed]);
        $id = Invoices::idOf($this->w->umid(1));
        $this->w->streams[$id]['state'] = $state;
        $this->w->streams[self::W1]['openInvoices'] = [];
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame([ErrorCode::AlreadySettled, $id], [$e->errorCode, $e->invoiceId]);
        self::assertStringContainsString("which is {$state} now", $e->getMessage());
    }

    public function testATransactionExistsAfterATransportFailureAlsoFindsTheInvoiceByItsUmid(): void
    {
        $fixed = $this->retryEnv();
        $this->create(['fixedExpireAt' => $fixed]);
        $this->w->streams[self::W1]['openInvoices'] = [];
        $this->w->refusals = ['Transaction Exists : ' . $this->w->umid(1)];
        $this->w->firstNodeDead = true;
        $inv = $this->create(['fixedExpireAt' => $fixed]);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
    }

    public function testBelowBuild51103TheWholeEntrysUmidNamesTheInvoice(): void
    {
        // The older engine names a transaction by the whole entry as sent ($sigs included): the
        // second candidate. A lost reply, the next node refuses the same bytes, and the wallet read
        // is stale (no index entry), so only that umid finds it.
        $fixed = $this->retryEnv();
        $this->w->umidRule = 'entry';
        foreach ([1, 2] as $n) {
            $this->w->nodeDocs[$n][self::W1] = InvoiceWorld::walletDoc(self::W1);
        }
        $this->w->commitThenRefuse = 'Transaction Exists';
        $inv = $this->create(['fixedExpireAt' => $fixed]);
        self::assertSame(hash('sha256', $this->w->sent[0]['raw']), $this->w->umid(1));
        self::assertSame([Invoices::idOf($this->w->umid(1)), $this->w->umid(1)], [$inv->id, $inv->umid]);
        self::assertCount(1, $this->w->sent);
    }

    public function testTheFakesUmidIsTheShaOfTheTxBytesAsSent(): void
    {
        $this->oneWallet();
        $this->create();
        $sent = $this->w->sent[0];
        self::assertSame(hash('sha256', CanonicalJson::encode(Transactions::fromArray($sent['tx']))), $this->w->umid(1));
        self::assertSame(
            Invoices::entryUmidCandidates(Transactions::envelopeWith(Transactions::fromArray($sent['tx']), $sent['sigs']))[0],
            $this->w->umid(1),
        );
    }

    // ---- "nothing was signed" only where it is true ------------------------

    public function testAfterSignedCreatesWereRefusedTheErrorNeverSaysNothingWasSigned(): void
    {
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W1);
        $this->w->putWallet(self::W2);
        $this->w->refusals = ['Invoices - INVOICE_WALLET_FULL: x'];
        $this->w->onSubmit = function (): void {
            $this->w->unreadable[self::W2] = true;
        };
        $e = $this->createFails();
        self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode);
        self::assertStringContainsString('Every create this call signed was refused, so nothing was committed.', $e->getMessage());
        self::assertStringNotContainsString('Nothing was signed', $e->getMessage());
    }

    public function testARetryWhoseOnlyWalletRefusedItsSignedCreateDoesNotSayNothingWasSigned(): void
    {
        $fixed = $this->retryEnv();
        $this->w->refusals = ['Invoices - INVOICE_WALLET_FULL: x'];
        $e = $this->createFails(['fixedExpireAt' => $fixed]);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertStringContainsString('no usable wallet', $e->getMessage());
        self::assertStringContainsString('Every create this call signed was refused', $e->getMessage());
        self::assertStringNotContainsString('Nothing was signed', $e->getMessage());
        // Before anything is signed it still says so.
        $this->w->listed = [];
        $before = $this->createFails(['fixedExpireAt' => $fixed + 1]);
        self::assertStringContainsString('Nothing was signed.', $before->getMessage());
    }

    public function testAClaimedWalletNotYetVisibleAfterASignedRefusalDoesNotSayNothingWasSigned(): void
    {
        $this->oneWallet();
        $this->w->refusals = ['Invoices - INVOICE_WALLET_FULL: x'];
        $this->w->assignApplies = false;
        $e = $this->createFails();
        self::assertSame(ErrorCode::OutcomeUnknown, $e->errorCode);
        self::assertSame(self::W3, $e->walletId);
        self::assertStringContainsString('Every create this call signed was refused', $e->getMessage());
        self::assertStringNotContainsString('Nothing was signed', $e->getMessage());
    }

    // ---- the deposit minimum ------------------------------------------------

    public function testAnAmountBelowTheNativeDepositMinimumIsValidationBeforeAnyWalletIsReadOrAnythingSigned(): void
    {
        $this->oneWallet();
        // Tron Nile's testnet native minimum is 0.1 TRX (network-codes TESTNET_NATIVE_DEPOSIT_MINIMUMS).
        $e = $this->createFails(['amount' => '0.099999']);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertSame(
            'VALIDATION: The minimum payment on Tron Nile is 0.1 TRX. Smaller deposits are not registered, so this invoice '
            . 'could never be paid. Nothing was signed.',
            $e->getMessage(),
        );
        self::assertSame([], $this->w->sent);
        self::assertSame([], $this->w->claimed);
        self::assertNotContains(self::W1, $this->w->reads, 'no wallet was read');
        self::assertNotContains(self::ID, $this->w->reads, 'no tenancy was read');
    }

    public function testAnAmountExactlyAtTheDepositMinimumIsInvoiced(): void
    {
        $this->oneWallet();
        $this->create(['amount' => '0.1']);
        self::assertSame('100000', $this->tx()['$i']['owner']['invoice']['amount']);
    }

    public function testAStablecoinBelowOneWholeUnitIsRefusedATokenWithNoKnownValueIsNotGated(): void
    {
        $this->oneWallet();
        $this->w->usdtRegistry();
        $zzz = str_repeat('77', 20);
        $this->w->registry['tokens']['TRX-NILE'][$zzz] = ['symbol' => 'ZZZ', 'decimals' => 6];
        $e = $this->createFails(['amount' => '0.5', 'currency' => 'USDT']);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertStringStartsWith('VALIDATION: The minimum payment on Tron Nile is 1 USDT.', $e->getMessage());
        self::assertSame([], $this->w->sent);
        $this->create(['amount' => '0.000001', 'currency' => 'ZZZ']);
        self::assertSame('1', $this->tx()['$i']['owner']['invoice']['amount']);
    }

    // ---- a tenancy member: member-signed invoices ----------------------------

    private const TENANT = '7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e7e';
    private const DAY = 86_400_000;

    /**
     * @param array<string, mixed> $over
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private static function tenantMaster(array $over = [], array $rule = ['memberSigned' => true]): array
    {
        $asset = 'TRX-NILE:' . InvoiceWorld::USDT;
        $base = [
            'service' => ['bps' => 100, 'assets' => [$asset => ['min' => '250000', 'flat' => '0']]],
            'deposit' => ['bps' => 50, 'assets' => [$asset => ['min' => '100000', 'flat' => '0']]],
        ];

        return array_merge([
            'kind' => 'varnir.tenant',
            'tenantId' => self::TENANT,
            'signing' => ['mode' => 'membership', 'leaseMs' => 30 * self::DAY],
            'suspended' => false,
            'feeConfig' => ['version' => 3, 'shards' => 4, 'rates' => [], 'invoiceFee' => array_merge($base, $rule)],
            'invoiceFeeCeiling' => [
                'service' => ['bps' => 120, 'assets' => [$asset => ['min' => '500000', 'flat' => '100000']]],
                'deposit' => ['bps' => 100, 'assets' => [$asset => ['min' => '500000', 'flat' => '0']]],
                'version' => 1,
            ],
        ], $over);
    }

    /**
     * @param array<string, mixed>|null $master
     * @param array<string, mixed> $tm
     */
    private function member(?array $master = null, array $tm = []): void
    {
        $master ??= self::tenantMaster();
        $this->w->streams[self::TENANT] = $master;
        $this->w->streams[self::ID] = ['tm' => array_filter(array_merge(
            ['h' => \Varnir\TenantTag::tenantMemberHash($master, self::ID), 'issued' => 10, 'expires' => InvoiceWorld::nowMs() + 10 * self::DAY, 'm' => self::TENANT],
            $tm,
        ), static fn (mixed $v): bool => $v !== null)];
        $this->w->usdtRegistry();
        $this->oneWallet();
    }

    /** @param array<string, mixed> $over */
    private function createUsdt(array $over = []): VarnirInvoice
    {
        return $this->create(array_merge(['amount' => '100', 'currency' => 'USDT'], $over));
    }

    /** @param array<string, mixed> $over */
    private function createUsdtFails(array $over = []): VarnirException
    {
        return $this->fails(fn () => $this->createUsdt($over));
    }

    public function testAMemberOfATenancyThatAllowsMemberSignedInvoicesSignsATenancyInvoiceItself(): void
    {
        $this->member();
        $inv = $this->createUsdt();
        $tx = $this->tx();
        self::assertSame(['$namespace', '$contract', '$entry', '$i', '$o', '$expire', '$r'], array_keys($tx));
        $fees = Invoices::termsFor(self::tenantMaster(), 3, 'TRX-NILE', InvoiceWorld::USDT);
        $shard = \Varnir\TenantTag::shardStreamId(self::TENANT, \Varnir\TenantTag::shardIndexFor(self::ID, self::tenantMaster()['feeConfig']));
        self::assertSame(
            ['owner' => ['$stream' => self::ID, 'invoice' => $tx['$i']['owner']['invoice'], 'tenant' => ['id' => self::TENANT, 'version' => 3, 'maxFee' => '0', 'invoiceFee' => $fees]]],
            $tx['$i'],
            'no $i.tenant: nothing for the tenancy to sign',
        );
        self::assertSame(['wallet' => ['$stream' => self::W1], 'tenant' => ['$stream' => $shard]], $tx['$o']);
        self::assertSame(['tenant' => self::TENANT], $tx['$r']);
        self::assertLessThanOrEqual(InvoiceWorld::nowMs() + 60 * 60_000, $tx['$expire'], 'a member-signed create carries $expire within the hour');
        self::assertSame([self::ID], array_keys($this->w->sent[0]['sigs']), 'the member alone signs');
        self::assertTrue(Signing::verifyPayload(
            Transactions::canonical(Transactions::fromArray($tx)),
            $this->w->sent[0]['sigs'][self::ID],
            InvoiceWorld::publicKey(),
        ));
        self::assertSame(['id' => self::TENANT, 'shardId' => $shard, 'fees' => $fees], $inv->tenant);
        self::assertSame('100000000', $inv->rawAmount);
        $entry = \Varnir\EntryNode::order(['https://node1.test', 'https://node2.test'], self::TENANT)[0];
        self::assertSame(parse_url($entry, PHP_URL_HOST), $this->w->sent[0]['host'] . '.test', "sent to the tenancy family's entry node");
    }

    public function testAMemberSignedRetryWithTheTokenIsLookedUpLikeAHubOne(): void
    {
        $this->member();
        $fixed = InvoiceWorld::nowMs() + 120_000;
        $this->w->loseReply = 1;
        $this->createUsdtFails(['fixedExpireAt' => $fixed]);
        $inv = $this->createUsdt(['fixedExpireAt' => $fixed]);
        self::assertCount(1, $this->w->sent);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
        self::assertSame($fixed, $this->w->sent[0]['tx']['$expire']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function approvingTenancies(): iterable
    {
        yield 'the rule has no memberSigned' => [self::tenantMaster([], [])];
        yield 'live signing' => [self::tenantMaster(['signing' => ['mode' => 'live']])];
        yield 'no signing (live)' => [self::tenantMaster(['signing' => null])];
    }

    /** @param array<string, mixed> $master */
    #[DataProvider('approvingTenancies')]
    public function testAMemberWhoseTenancyDoesNotAllowMemberSignedInvoicesIsValidationBeforeSigning(array $master): void
    {
        $this->member($master);
        $e = $this->createUsdtFails();
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertStringContainsString('does not allow member-signed invoices', $e->getMessage());
        self::assertStringNotContainsString('gateway', $e->getMessage());
        self::assertSame([], $this->w->sent);
    }

    public function testAMemberWhoseMembershipWasRevokedIsTenantNotMemberBeforeSigning(): void
    {
        $this->member(self::tenantMaster(['revokedBefore' => 50]));
        self::assertSame(ErrorCode::TenantNotMember, $this->createUsdtFails()->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testNoMembershipLeaseARecordEndingBeforeExpireIsStillAMember(): void
    {
        $this->member(null, ['expires' => InvoiceWorld::nowMs() + 60_000]);
        $inv = $this->createUsdt();
        self::assertArrayHasKey('tenant', $this->tx()['$i']['owner']);
        self::assertNotNull($inv->tenant);
    }

    public function testNoMembershipLeaseARecordPastExpiresIsStillAMember(): void
    {
        $this->member(null, ['expires' => InvoiceWorld::nowMs() - 1]);
        $inv = $this->createUsdt();
        self::assertArrayHasKey('tenant', $this->tx()['$i']['owner']);
        self::assertNotNull($inv->tenant);
    }

    public function testAnAssetTheTenancyDoesNotInvoiceIsValidationBeforeSigning(): void
    {
        $this->member();
        $e = $this->createFails(['amount' => '1']);
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertStringContainsString('does not invoice TRX-NILE:#native', $e->getMessage());
        self::assertSame([], $this->w->sent);
    }

    public function testASubTenancyMemberIsRefusedNoInvoiceFeesYet(): void
    {
        $this->member(self::tenantMaster(['parentId' => str_repeat('9f', 32)]));
        self::assertSame(ErrorCode::Validation, $this->createUsdtFails()->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testAnOlderMembershipRecordThatNamesNoTenancyIsValidation(): void
    {
        $this->member(null, ['m' => null]);
        self::assertSame(ErrorCode::Validation, $this->createUsdtFails()->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testAnUnreadableIdentityOrTenancySignsNothingRetryable(): void
    {
        $this->member();
        $this->w->unreadable[self::ID] = true;
        $e = $this->createUsdtFails();
        self::assertSame([ErrorCode::NodeUnreachable, true], [$e->errorCode, $e->retryable]);
        unset($this->w->unreadable[self::ID]);
        $this->w->unreadable[self::TENANT] = true;
        self::assertSame(ErrorCode::NodeUnreachable, $this->createUsdtFails()->errorCode);
        self::assertSame([], $this->w->sent);
    }

    public function testAMembersWalletCarryingItsOwnTenancysDepositFeeTakesTheInvoiceAnotherTenancysDoesNot(): void
    {
        $this->member();
        $this->w->list(self::W1, self::W2);
        $this->w->putWallet(self::W1, ['depositFeeRule' => ['tenantId' => 'other']]);
        $this->w->putWallet(self::W2, ['depositFeeRule' => ['tenantId' => self::TENANT]]);
        $inv = $this->createUsdt();
        self::assertSame(self::W2, $inv->walletId);
        self::assertSame([self::W2], $this->w->wallets());
    }

    public function testTheLedgerRefusingAMemberSignedCreateFlagTurnedOffMeanwhileIsContractRejected(): void
    {
        $this->member();
        $this->w->refusals = ["Invoices - this tenancy approves each invoice: name your shard in \$i.tenant, signed by the tenancy's key (its gateway), or ask the tenancy to allow member-signed invoices"];
        $e = $this->createUsdtFails();
        self::assertSame(ErrorCode::ContractRejected, $e->errorCode);
        self::assertStringContainsString('This identity belongs to a tenancy that does not allow member-signed invoices', $e->getMessage());
    }

    public function testAMemberSignedRetryFindsItsFirstInvoiceEvenAfterTheTenancyTurnedMemberSignedOff(): void
    {
        $this->member();
        $fixed = InvoiceWorld::nowMs() + 120_000;
        $this->w->loseReply = 1;
        $this->createUsdtFails(['fixedExpireAt' => $fixed]);
        $this->w->streams[self::TENANT] = self::tenantMaster([], []);
        $inv = $this->createUsdt(['fixedExpireAt' => $fixed]);
        self::assertSame(Invoices::idOf($this->w->umid(1)), $inv->id);
        self::assertCount(1, $this->w->sent);
    }

    public function testATenancyNotInMembershipSigningGetsItsOwnWording(): void
    {
        $this->member(self::tenantMaster(['signing' => ['mode' => 'live']]));
        $e = $this->createUsdtFails();
        self::assertSame(ErrorCode::Validation, $e->errorCode);
        self::assertStringContainsString('signs every transaction itself', $e->getMessage());
    }

    public function testWithoutATokenAMemberRefusalComesBeforeAnyWalletIsClaimed(): void
    {
        $this->member(self::tenantMaster([], []));
        $this->w->listed = [];
        self::assertSame(ErrorCode::Validation, $this->createUsdtFails(['newWallet' => true])->errorCode);
        self::assertSame([], $this->w->claimed);
    }

    public function testWithATokenTheTenancyIsReadOnlyAfterTheRetryScanMissed(): void
    {
        $this->member();
        $fixed = InvoiceWorld::nowMs() + 120_000;
        $this->createUsdt(['fixedExpireAt' => $fixed]);
        $reads = $this->w->reads;
        self::assertLessThan(array_search(self::ID, $reads, true), array_search(self::W1, $reads, true), 'the wallet scan comes first');
    }
}
