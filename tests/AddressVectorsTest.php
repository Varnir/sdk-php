<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\Client;
use Varnir\ErrorCode;
use Varnir\Keys;
use Varnir\L1Address;
use Varnir\Settlement;
use Varnir\VarnirException;

/**
 * send() destination validation. tests/vectors/addresses.json is generated
 * FROM the TypeScript reference (generate-addresses.ts). An invalid address
 * must be refused with Validation before any lookup, signature or request.
 */
final class AddressVectorsTest extends TestCase
{
    /** @return array<string, mixed> */
    private function vectors(): array
    {
        $path = __DIR__ . '/vectors/addresses.json';
        if (!is_file($path)) {
            $this->fail("address vectors missing at {$path} - run ./copy-vectors.sh");
        }

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testKeccak256MatchesTheReference(): void
    {
        $keccak = $this->vectors()['keccak'];
        $this->assertGreaterThanOrEqual(5, count($keccak));
        foreach ($keccak as $k) {
            $this->assertSame($k['hex'], bin2hex(L1Address::keccak256($k['input'])), substr($k['input'], 0, 10));
        }
    }

    public function testValidatorMatchesTheReference(): void
    {
        $cases = $this->vectors()['cases'];
        $this->assertGreaterThanOrEqual(30, count($cases));
        foreach ($cases as $c) {
            $this->assertSame($c['ok'], L1Address::isValid($c['network'], $c['address']), "{$c['network']} '{$c['address']}' ({$c['why']})");
        }
    }

    public function testSendRefusesAnInvalidAddressBeforeAnyRequest(): void
    {
        $sendChains = ['sep', 'tbnb', 'base-sepolia', 'polygon-amoy', 'niles', 'btc-testnet4', 'btc-signet', 'sol', 'soldev'];
        foreach ($this->vectors()['cases'] as $c) {
            if ($c['ok'] || !in_array($c['network'], $sendChains, true)) {
                continue;
            }
            foreach ([Settlement::Auto, Settlement::L1, Settlement::Ledger] as $mode) {
                // An identity id is a ledger target under auto/ledger; only L1 treats it as an address.
                if (preg_match('/^[0-9a-f]{64}$/', $c['address']) === 1 && $mode !== Settlement::L1) {
                    continue;
                }
                $stub = new RouteStub();
                $pair = Keys::generateKey(Keys::SECP256K1);
                $client = Client::create(
                    identity: $pair->identity(),
                    privateKey: $pair->privateKey,
                    nodes: ['https://node.invalid'],
                    transferContract: 'transfercontract',
                    gateways: ['https://gateway.invalid'],
                    http: $stub,
                );
                try {
                    $client->send($c['network'], $c['address'], '1', null, $mode);
                    $this->fail("{$c['network']} '{$c['address']}' should be refused");
                } catch (VarnirException $e) {
                    $this->assertSame(ErrorCode::Validation, $e->errorCode);
                }
                $this->assertSame(0, $stub->lookupCalls, "a lookup was made for {$c['network']} '{$c['address']}'");
                $this->assertSame([], $stub->sent, "a transaction was sent for {$c['network']} '{$c['address']}'");
            }
        }
    }

    public function testRegressionsStayRefused(): void
    {
        $list = $this->vectors()['regressions'];
        $this->assertGreaterThanOrEqual(13, count($list));
        foreach ($list as $r) {
            $mode = match ($r['settlement']) {
                'l1' => Settlement::L1,
                'ledger' => Settlement::Ledger,
                default => Settlement::Auto,
            };
            $stub = new RouteStub();
            $pair = Keys::generateKey(Keys::SECP256K1);
            $client = Client::create(
                identity: $pair->identity(),
                privateKey: $pair->privateKey,
                nodes: ['https://node.invalid'],
                transferContract: 'transfercontract',
                gateways: ['https://gateway.invalid'],
                http: $stub,
            );
            try {
                $client->send($r['network'], $r['address'], '1', null, $mode);
                $this->fail("{$r['id']} was accepted");
            } catch (VarnirException $e) {
                $this->assertSame(ErrorCode::Validation, $e->errorCode, $r['id']);
            }
            $this->assertSame(0, $stub->lookupCalls, $r['id']);
            $this->assertSame([], $stub->sent, $r['id']);
        }
    }
}
