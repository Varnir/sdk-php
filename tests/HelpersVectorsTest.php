<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\AddressLookalike;
use Varnir\Client;
use Varnir\Errors;
use Varnir\MarketsAccess;
use Varnir\Networks;
use Varnir\OrderProposals;
use Varnir\PayoutStatus;
use Varnir\PlanLimits;
use Varnir\SignedMessage;
use Varnir\TenantMembership;
use Varnir\WithdrawalHold;

/**
 * The deterministic helpers pinned by the shared core.json (SDK parity wave
 * 1, group G6, plus the hold parsers of G2 and the error taxonomy). Every
 * section is read from the file and every case driven; an empty section is a
 * failure, not a pass.
 */
final class HelpersVectorsTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $core = null;

    /** @return array<mixed> */
    private function section(string ...$path): array
    {
        if (self::$core === null) {
            $file = __DIR__ . '/vectors/core.json';
            if (!is_file($file)) {
                $this->fail("golden vectors missing at {$file} - run ./copy-vectors.sh");
            }
            self::$core = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        }
        $node = self::$core;
        foreach ($path as $key) {
            $this->assertArrayHasKey($key, $node, 'core.json has no section ' . implode('.', $path));
            $node = $node[$key];
        }
        $this->assertNotEmpty($node, 'core.json section ' . implode('.', $path) . ' is empty');

        return $node;
    }

    public function testClassifyRejectionMessageMatchesTheReference(): void
    {
        foreach ($this->section('classifyRejectionMessage') as $case) {
            $this->assertSame($case['expected'], Errors::classifyRejection($case['message'])->value, $case['message']);
        }
    }

    public function testTheHoldRefusalsAreClassifiedBeforeTheBroaderBuckets(): void
    {
        // Wording from Varnir.CryptoTransfer (both contract trees), pinned in
        // the reference by test/withdrawal-hold.test.ts. NOT in core.json.
        $cases = [
            'WITHDRAWAL_HELD: withdrawal held until 2099-01-01T00:00:00.000Z' => 'WITHDRAWAL_HELD',
            'WITHDRAWAL_HELD: transfer held until 2099-01-01T00:00:00.000Z' => 'WITHDRAWAL_HELD',
            'HOLD_NOT_ACTIVE: hold was cancelled - nothing to do' => 'HOLD_NOT_ACTIVE',
            'HOLD_NOT_ACTIVE: hold already cancelled' => 'HOLD_NOT_ACTIVE',
            'HOLD_NOT_ACTIVE: hold already released' => 'HOLD_NOT_ACTIVE',
            'HOLD_CODE_INVALID: invalid speed-up code' => 'HOLD_CODE_INVALID',
            'HOLD_CODE_INVALID: no speed-up code has been issued for this hold' => 'HOLD_CODE_INVALID',
            'HOLD_SPEEDUP_LOCKED: speed-up locked after 5 wrong codes' => 'HOLD_SPEEDUP_LOCKED',
            'HOLD_OWNER_KEY_REQUIRED: speed-up needs the owner key' => 'HOLD_OWNER_KEY_REQUIRED',
            'HOLD_OWNER_KEY_REQUIRED: turning the protection off needs the owner key' => 'HOLD_OWNER_KEY_REQUIRED',
        ];
        foreach ($cases as $message => $code) {
            $this->assertSame($code, Errors::classifyRejection($message)->value, $message);
        }
        $held = Errors::fromRejection('WITHDRAWAL_HELD: withdrawal held until 2099-01-01T00:00:00.000Z');
        $this->assertSame('2099-01-01T00:00:00.000Z', $held->holdUntil);

        $successor = str_repeat('ab', 32);
        $recovered = Errors::fromRejection("Identity recovered - new identity is {$successor}");
        $this->assertSame('IDENTITY_RECOVERED', $recovered->errorCode->value);
        $this->assertSame($successor, $recovered->newIdentity);
    }

    public function testSignedMessagesMatchTheReference(): void
    {
        $section = $this->section('signedMessages');
        $this->assertSame($section['prefix'], SignedMessage::PREFIX);
        $this->assertSame($section['maxBytes'], SignedMessage::MAX_BYTES);

        foreach ($section['sign'] as $case) {
            $this->assertSame($case['text'], SignedMessage::text($case['message']));
            // The reference's signature is RFC 6979-deterministic; Activeledger's PHP
            // secp256k1 signs through OpenSSL, which draws a fresh nonce, so the bytes
            // cannot be compared. What can: the reference's signature verifies here, and
            // ours verifies and is not the reference's text signed raw.
            $this->assertTrue(SignedMessage::verify($case['message'], $case['signature'], $section['publicKey']));
            $own = SignedMessage::sign($case['message'], $section['privateKey']);
            $this->assertTrue(SignedMessage::verify($case['message'], $own, $section['publicKey']));
            $this->assertFalse(\Varnir\Signing::verifyPayload($case['message'], $own, $section['publicKey']));
        }
        foreach ($section['refuse'] as $case) {
            $this->assertSame($case['problem'], SignedMessage::problem($case['message']));
            try {
                SignedMessage::sign($case['message'], $section['privateKey']);
                $this->fail('a refused message was signed');
            } catch (\Varnir\VarnirException $e) {
                $this->assertStringContainsString($case['problem'], $e->getMessage());
            }
        }
        foreach ($section['verify'] as $case) {
            $this->assertSame(
                $case['expected'],
                SignedMessage::verify($case['message'], $case['signature'], $case['publicKey']),
                json_encode($case, JSON_UNESCAPED_SLASHES)
            );
        }
    }

    public function testASignedMessageDoesNotParseAsATransaction(): void
    {
        $text = SignedMessage::text('{"$tx":{}}');
        $this->assertSame("\x19", $text[0]);
        $this->assertStringStartsNotWith('{', $text);
    }

    public function testFindLookalikeMatchesTheReference(): void
    {
        foreach ($this->section('findLookalike') as $case) {
            $this->assertSame(
                $case['expected'],
                AddressLookalike::find($case['network'], $case['candidate'], $case['trusted']),
                $case['name']
            );
        }
    }

    public function testPayoutStatusMatchesTheReference(): void
    {
        foreach ($this->section('payoutStatus') as $case) {
            $this->assertSame($case['expected'], PayoutStatus::of($case['input']), json_encode($case['input']));
        }
    }

    public function testParsePlanLimitMatchesTheReference(): void
    {
        foreach ($this->section('parsePlanLimit') as $case) {
            $this->assertEquals($case['expected'], PlanLimits::parse($case['body']), json_encode($case['body']));
        }
    }

    public function testAdvancedOfferedOnMatchesTheReference(): void
    {
        foreach ($this->section('advancedOfferedOn') as $case) {
            $this->assertSame(
                $case['expected'],
                Networks::advancedOfferedOn($case['network'], $case['environment']),
                "{$case['network']} {$case['environment']}"
            );
        }
    }

    public function testMarketsAccessMessageMatchesTheReference(): void
    {
        foreach ($this->section('marketsAccessMessage') as $case) {
            $this->assertSame($case['expected'], MarketsAccess::message($case['fields'], $case['action']));
        }
    }

    public function testMembershipMasterOfMatchesTheReference(): void
    {
        foreach ($this->section('membershipMasterOf') as $case) {
            $this->assertSame($case['expected'], TenantMembership::masterOf($case['tm']), json_encode($case['tm']));
        }
    }

    public function testOrderNeedsApprovalMatchesTheReference(): void
    {
        foreach ($this->section('orderNeedsApproval') as $case) {
            $this->assertSame(
                $case['expected'],
                OrderProposals::needsApproval($case['state'], $case['key'], $case['give']),
                $case['name']
            );
        }
    }

    public function testRecoveryIdsMatchTheReference(): void
    {
        foreach ($this->section('recoveryIds') as $case) {
            $this->assertSame(
                ['recordId' => $case['recordId'], 'newIdentity' => $case['newIdentity']],
                Client::recoveryIds($case['publicKey']),
                $case['publicKey']
            );
        }
    }

    public function testWithdrawalHoldHelpersMatchTheReference(): void
    {
        $hold = $this->section('withdrawalHold');
        $now = WithdrawalHold::parseInstant($hold['now']);
        $this->assertNotNull($now);

        $constants = $hold['constants'];
        $this->assertSame($constants['holdMs'], WithdrawalHold::HOLD_MS);
        $this->assertSame($constants['disableDelayMs'], WithdrawalHold::DISABLE_DELAY_MS);
        $this->assertSame($constants['maxAttempts'], WithdrawalHold::MAX_ATTEMPTS);
        // The pattern is a JS regexp source in the vector, ours a PCRE one: compare the character class.
        $this->assertStringContainsString(substr($constants['codePattern'], 1, -1), WithdrawalHold::CODE_PATTERN);

        foreach ($hold['withdrawalHoldKey'] as $case) {
            $this->assertSame($case['expected'], WithdrawalHold::key($case['network'], $case['address']));
        }
        foreach ($hold['ledgerHoldKey'] as $case) {
            $this->assertSame($case['expected'], WithdrawalHold::ledgerKey($case['identity']));
        }
        foreach ($hold['holdKeyNetwork'] as $case) {
            $this->assertSame($case['expected'], WithdrawalHold::keyNetwork($case['network']));
        }
        foreach ($hold['code'] as $case) {
            $this->assertSame($case['normalised'], WithdrawalHold::normaliseCode($case['code']));
            $this->assertSame($case['plausible'], WithdrawalHold::isPlausibleCode($case['code']));
        }
        foreach ($hold['holdKindOfDoc'] as $case) {
            $this->assertSame($case['expected'], WithdrawalHold::kindOfDoc($case['doc']), json_encode($case['doc']));
        }
        foreach ($hold['parseTransferHold'] as $case) {
            $parsed = WithdrawalHold::parse($case['raw'], $case['fallback'], $now);
            $this->assertSame($case['expected'], $parsed?->toArray(), $case['name']);
        }
        foreach ($hold['holdFromResponses'] as $case) {
            $parsed = WithdrawalHold::fromResponses($case['responses'], $case['kind'], $now);
            $this->assertSame($case['expected'], $parsed?->toArray(), $case['name']);
        }
        foreach ($hold['readWithdrawalHoldSetting'] as $case) {
            $this->assertSame($case['expected'], WithdrawalHold::readSetting($case['stream'], $now)->toArray(), $case['name']);
        }
    }
}
