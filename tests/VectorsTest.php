<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\CanonicalJson;
use PHPUnit\Framework\TestCase;
use Varnir\Amounts;
use Varnir\Chain;
use Varnir\ErrorCode;
use Varnir\Errors;
use Varnir\Keys;
use Varnir\Networks;
use Varnir\Transactions;

/**
 * The shared golden vectors, generated FROM the TypeScript client and copied
 * in at test time from tests/vectors/core.json.
 *
 * A port that agrees with itself proves nothing. These bytes are the only
 * thing that makes this a port rather than a second implementation with the
 * same intentions - and they caught five silent divergences during the Python
 * port, and a bug two agreeing ports shared during the .NET one.
 */
final class VectorsTest extends TestCase
{
    private const IDENTITY = '3518a21e0e856e212dd79ab6e381d598388794c9b76f05258845fd2f07b4d256';
    private const EXPIRE = 1800000000000;

    /** @return array<string, mixed> */
    private function vectors(): array
    {
        $path = __DIR__ . '/vectors/core.json';
        // Missing is a hard failure: a conformance suite that silently checks
        // zero cases is worse than none.
        if (!is_file($path)) {
            $this->fail("golden vectors missing at {$path} - run ./copy-vectors.sh");
        }
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($decoded['toRawAmount'] ?? [], 'vectors loaded but empty');

        return $decoded;
    }

    public function testAmountsMatchTheReference(): void
    {
        $v = $this->vectors();
        foreach ($v['toRawAmount'] as $case) {
            if (($case['expected'] ?? '') === '') {
                continue; // error cases are covered separately
            }
            $this->assertSame(
                $case['expected'],
                Amounts::toRaw($case['amount'], $case['decimals']),
                "toRaw({$case['amount']}, {$case['decimals']})"
            );
        }
        foreach ($v['fromRawAmount'] as $case) {
            $this->assertSame(
                $case['expected'],
                Amounts::fromRaw($case['raw'], $case['decimals']),
                "fromRaw({$case['raw']}, {$case['decimals']})"
            );
        }
    }

    public function testChainsMatchTheReference(): void
    {
        $v = $this->vectors();
        foreach ($v['chains'] as $case) {
            $chain = Networks::chainConfig($case['alias']);
            $this->assertNotNull($chain, "chain {$case['alias']}");
            $this->assertSame($case['ledgerCode'], $chain->ledgerCode);
            $this->assertSame($case['nativeDecimals'], $chain->nativeDecimals);
            $this->assertSame($case['nativeSymbol'], $chain->nativeSymbol);
            $this->assertSame($case['nativeSendGasReserve'], $chain->nativeSendGasReserve);
        }
        foreach ($v['toLedgerCode'] as $case) {
            $this->assertSame($case['expected'], Networks::toLedgerCode($case['input']));
        }
    }

    /**
     * The chain table is the embedded network registry: src/networks.json is
     * the file generate.ts wrote from @varnir/network-codes, byte for byte,
     * and the table holds exactly what it says - and what the old hand table
     * said.
     */
    public function testChainTableIsNetworksJson(): void
    {
        $generated = __DIR__ . '/vectors/networks.json';
        if (!is_file($generated)) {
            $this->fail("networks.json missing at {$generated} - run ./copy-vectors.sh");
        }
        $this->assertSame(
            (string) file_get_contents($generated),
            (string) file_get_contents(Networks::NETWORKS_JSON_PATH),
            'embedded networks.json drifted - run ./copy-vectors.sh'
        );
        $fromJson = Networks::chainsFromRegistry((string) file_get_contents($generated));
        // The hand table this replaced, verbatim.
        $old = [
            'sep' => new Chain('sep', 'SEP', 'eth', 18, 'ETH', '100000000000000'),
            'niles' => new Chain('niles', 'TRX-NILE', 'trx', 6, 'TRX', '1100000'),
            'tbnb' => new Chain('tbnb', 'tBNB', 'eth', 18, 'BNB', '500000000000000'),
            // Gate G5 (2026-09-29): the first Phase C pool; its ledger code is its own code.
            'base-sepolia' => new Chain('base-sepolia', 'base-sepolia', 'eth', 18, 'ETH', '720000000000000'),
            'arb-sepolia' => new Chain('arb-sepolia', 'arb-sepolia', 'eth', 18, 'ETH', '1800000000000000'),
            'polygon-amoy' => new Chain('polygon-amoy', 'polygon-amoy', 'eth', 18, 'POL', '24000000000000000'),
            // Bitcoin Signet. Testnet4 is on hold (disabled) since 2026-10-02, so it is not a chain.
            'btc-signet' => new Chain('btc-signet', 'btc-signet', 'btc', 8, 'BTC', '0'),
        ];
        $this->assertEquals($old, $fromJson);
        $this->assertSame(array_keys($old), array_keys($fromJson));
        foreach ($old as $alias => $chain) {
            $this->assertEquals($chain, Networks::chainConfig($alias));
        }
    }

    /** generate.ts lists enabled TESTNET entries with a pool; the port must too. */
    public function testEnabledProductionEntryIsNotAChain(): void
    {
        $doc = json_decode((string) file_get_contents(Networks::NETWORKS_JSON_PATH), true);
        foreach ($doc['networks'] as &$n) {
            if ($n['canonical'] === 'eth') {
                $n['enabled'] = true;
            }
        }
        unset($n);
        $this->assertArrayNotHasKey('eth', Networks::chainsFromRegistry((string) json_encode($doc)));
    }

    public function testIdentityMatchesTheReference(): void
    {
        $v = $this->vectors();
        foreach ($v['keyTypeAndIdentity'] as $case) {
            [, $onWire] = Keys::onWirePublicKey($case['publicKey']);
            $this->assertSame($case['onWire'], $onWire);
            $this->assertSame($case['identity'], Keys::computeIdentity($case['publicKey']));
        }
    }

    /**
     * The test this package exists to pass.
     *
     * The signature is over the exact bytes, so "close enough" is a payment
     * the ledger refuses with a message about signatures rather than about
     * field order.
     */
    public function testTxShapesAreByteIdenticalToTheReference(): void
    {
        $v = $this->vectors();
        $want = [];
        foreach ($v['txShapes'] as $shape) {
            $want[$shape['name']] = $shape['canonical'];
        }

        $built = [
            'onboard' => Transactions::canonical(
                Transactions::onboard('0xabc', Keys::SECP256K1, 'onboardcontract', 'varnir', self::EXPIRE)
            ),
            'send-with-to' => Transactions::canonical(
                Transactions::send(self::IDENTITY, 'TRX-NILE', '#native', '1000000', 'TSC9KBw', 'transfercontract', 'varnir', self::EXPIRE)
            ),
            'send-without-to' => Transactions::canonical(
                Transactions::send(self::IDENTITY, 'TRX-NILE', '#native', '1000000', null, 'transfercontract', 'varnir', self::EXPIRE)
            ),
            'transfer-on-ledger' => Transactions::canonical(
                Transactions::transferOnLedger(self::IDENTITY, 'deadbeef', 'TRX-NILE', '#native', '1000000', 'transfercontract', 'varnir', self::EXPIRE)
            ),
            'transfer-on-ledger-with-wallet' => Transactions::canonical(
                Transactions::transferOnLedger(
                    self::IDENTITY,
                    'deadbeef',
                    'TRX-NILE',
                    '#native',
                    '1000000',
                    'transfercontract',
                    'varnir',
                    self::EXPIRE,
                    wallet: 'W',
                    toAddress: '0xresolvable',
                )
            ),
            'key-change' => Transactions::canonical(
                Transactions::addKey(self::IDENTITY, '0xabc', Keys::SECP256K1, 'keyscontract', 'varnir', self::EXPIRE)
            ),
        ];

        foreach ($built as $name => $got) {
            $this->assertArrayHasKey($name, $want, "no vector named {$name}");
            $this->assertSame($want[$name], $got, "{$name} is NOT byte-identical to the reference");
        }
        $this->assertCount(
            count($want),
            $built,
            'the shapes and the vectors have diverged - one has grown a shape the other has not'
        );
    }

    /**
     * Why this SDK carries no canonical serialiser of its own: upstream's
     * reproduces the reference bytes. Re-checked here on every upstream bump,
     * because a change there would otherwise be silent.
     */
    public function testUpstreamCanonicalMatchesTheReference(): void
    {
        $v = $this->vectors();
        $onboard = null;
        foreach ($v['txShapes'] as $shape) {
            if ($shape['name'] === 'onboard') {
                $onboard = $shape['canonical'];
            }
        }
        $this->assertNotNull($onboard);

        $tx = CanonicalJson::object()
            ->set('$contract', 'onboardcontract')
            ->set('$namespace', 'varnir')
            ->set('$i', CanonicalJson::object()->set('otk', CanonicalJson::object()
                ->set('publicKey', '0xabc')
                ->set('type', 'secp256k1')))
            ->set('$expire', self::EXPIRE);

        $this->assertSame($onboard, CanonicalJson::encode($tx));
    }

    /**
     * An omitted optional field must be ABSENT, not empty. {"to":""} and no
     * "to" at all are different signed messages, and the difference is
     * invisible until two peers disagree about what the same payment is.
     */
    public function testAnOmittedFieldIsAbsentNotEmpty(): void
    {
        $with = Transactions::canonical(
            Transactions::send(self::IDENTITY, 'TRX-NILE', '#native', '1000000', 'TSC9KBw', 'transfercontract', 'varnir', self::EXPIRE)
        );
        $without = Transactions::canonical(
            Transactions::send(self::IDENTITY, 'TRX-NILE', '#native', '1000000', null, 'transfercontract', 'varnir', self::EXPIRE)
        );
        $this->assertNotSame($with, $without);
        $this->assertStringNotContainsString('"to"', $without);
    }

    /** $expire must be LAST - the reference appends it onto a built object. */
    public function testExpireIsLast(): void
    {
        $got = Transactions::canonical(
            Transactions::onboard('0xabc', Keys::SECP256K1, 'onboardcontract', 'varnir', self::EXPIRE)
        );
        $this->assertStringEndsWith('"$expire":1800000000000}', $got);
    }

    /** onboard and key-change omit $entry ENTIRELY - absent, not empty. */
    public function testOnboardAndKeyChangeOmitEntry(): void
    {
        foreach ([
            'onboard' => Transactions::canonical(
                Transactions::onboard('0xabc', Keys::SECP256K1, 'onboardcontract', 'varnir', self::EXPIRE)
            ),
            'key-change' => Transactions::canonical(
                Transactions::addKey(self::IDENTITY, '0xabc', Keys::SECP256K1, 'keyscontract', 'varnir', self::EXPIRE)
            ),
        ] as $name => $got) {
            $this->assertStringNotContainsString('"$entry"', $got, "{$name} must omit \$entry");
        }
    }

    /**
     * PHP's integers are 64-bit and an 18-decimal amount overflows into a
     * float. The arithmetic is string-based for exactly this reason, so the
     * boundary is worth asserting rather than trusting.
     */
    public function testLargeAmountsDoNotLosePrecision(): void
    {
        $this->assertSame('1500000000000000000', Amounts::toRaw('1.5', 18));
        $this->assertSame('1.5', Amounts::fromRaw('1500000000000000000', 18));
        // Past 2^53, where a float would start rounding.
        $this->assertSame('123456789012345678901', Amounts::toRaw('123.456789012345678901', 18));
    }

    public function testExcessPrecisionIsRefusedRatherThanTruncated(): void
    {
        $this->expectExceptionMessageMatches('/more precision/');
        Amounts::toRaw('0.1', 0);
    }

    /**
     * Errors::parseRepeatRefusal and classifyRejection's REPEAT_PAYMENT
     * bucket, pinned against core.json's repeatRefusals vectors - generated
     * from the TypeScript reference's own parseRepeatRefusal/
     * REPEAT_PAYMENT_PATTERN.
     */
    public function testRepeatRefusalsParseLikeTypeScript(): void
    {
        $v = $this->vectors();
        $this->assertNotEmpty($v['repeatRefusals'] ?? [], 'no repeatRefusals in the golden vectors');

        foreach ($v['repeatRefusals'] as $case) {
            $got = Errors::parseRepeatRefusal($case['message']);
            $expected = $case['prior'];

            if ($expected === null) {
                $this->assertNull($got, $case['message']);

                continue;
            }

            $this->assertSame(
                ['priorUmid' => $expected['priorUmid'], 'priorAt' => $expected['priorAt']],
                $got,
                $case['message']
            );

            $err = Errors::fromRejection($case['message']);
            $this->assertSame(ErrorCode::RepeatPayment, $err->errorCode, $case['message']);
            $this->assertSame($expected['priorUmid'], $err->priorUmid, $case['message']);
            $this->assertSame($expected['priorAt'], $err->priorAt, $case['message']);
        }
    }
}
