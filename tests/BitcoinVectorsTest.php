<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\Bitcoin;
use Varnir\ErrorCode;
use Varnir\Networks;
use Varnir\VarnirException;

/**
 * Bitcoin conformance. tests/vectors/bitcoin.json is generated FROM
 * @varnir/btc-core and the network registry (generate-bitcoin.ts). A failure
 * means this port accepts or refuses an address btc-core does not.
 */
final class BitcoinVectorsTest extends TestCase
{
    /** @return array<string, mixed> */
    private function vectors(): array
    {
        $path = __DIR__ . '/vectors/bitcoin.json';
        if (!is_file($path)) {
            $this->fail("bitcoin vectors missing at {$path} - run ./copy-vectors.sh");
        }

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testAddressesMatchBtcCore(): void
    {
        $cases = $this->vectors()['addresses'];
        $this->assertGreaterThanOrEqual(20, count($cases));
        foreach ($cases as $c) {
            $label = "{$c['network']} '{$c['input']}'";
            if ($c['ok']) {
                $d = Bitcoin::decode($c['network'], $c['input']);
                $this->assertSame($c['normalised'], $d->address, $label);
                $this->assertSame($c['type'], $d->type, $label);
                $this->assertSame($c['hash'], $d->hash, $label);
                $this->assertSame($c['normalised'], Bitcoin::normalise($c['network'], $c['input']), $label);
                $this->assertTrue(Bitcoin::isValid($c['network'], $c['input']), $label);
            } else {
                $this->assertFalse(Bitcoin::isValid($c['network'], $c['input']), $label);
                try {
                    Bitcoin::normalise($c['network'], $c['input']);
                    $this->fail("{$label} should be refused");
                } catch (VarnirException $e) {
                    $this->assertSame(ErrorCode::Validation, $e->errorCode, $label);
                }
            }
        }
    }

    public function testFamiliesMatchTheRegistry(): void
    {
        $families = $this->vectors()['families'];
        $sawBitcoin = false;
        foreach ($families as $f) {
            $this->assertSame($f['family'], Networks::family($f['canonical']));
            $this->assertSame($f['family'], Networks::family($f['ledger']));
            $sawBitcoin = $sawBitcoin || $f['family'] === 'bitcoin';
        }
        $this->assertTrue($sawBitcoin);
        $this->assertSame('bitcoin', Networks::family('btc-testnet4'));
        $this->assertNull(Networks::family('nope'));
    }
}
