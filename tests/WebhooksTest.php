<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\Webhooks;

/**
 * Webhooks::verifySignature / verifyRequest - the receiver's half of the
 * X-Varnir-Signature scheme. Ported from the reference's
 * the TypeScript SDK's test/webhook-verify.test.ts.
 *
 * THE EXPECTED SIGNATURES ARE NOT PRODUCED BY THE CODE UNDER TEST. They were
 * computed once with Python's hmac module and hard-coded below, and GOOD was
 * cross-checked with `openssl dgst -sha256 -hmac` - neither of which is
 * PHP's hash_hmac(), which the verifier uses. A verifier that agreed only
 * with itself would prove nothing:
 *
 *     hmac.new(SECRET, f"{ts}.".encode() + body, hashlib.sha256).hexdigest()
 */
final class WebhooksTest extends TestCase
{
    private const SECRET = 'whsec_3f9a1c2e7b4d6a8f0e1d2c3b4a5f6e7d';
    private const NOW_MS = 1_767_225_600_000; // 2026-01-01T00:00:00Z
    private const TIMESTAMP = '1767225600';
    // Non-ASCII on purpose: the message is BYTES, and a UTF-8 slip shows up here.
    private const BODY = '{"event":"invoice.paid","invoiceId":"inv_42","amount":"1.5","memo":"café ☕"}';

    /** HMAC of TIMESTAMP + "." + BODY (Python hmac; openssl agrees). */
    private const GOOD_HEX = 'f829d9ba9182c3277dcab44d9f2fefe9ce3e6d56e7fa8e3b61b355d289e3c065';
    private const GOOD = 'v1=' . self::GOOD_HEX;

    /** HMAC of (TIMESTAMP + offset) + "." + BODY, keyed by offset in seconds (Python hmac). */
    private const AT_OFFSET = [
        -300 => '942346097358a77ce11f958d7bbefac4b2f64507e676c5d7f3563ceb83988f9a',
        300 => '5513fa0b680bb4dda05c26335e1cdfd64462cff9567cd47c4667ff93764f2d66',
        -301 => '030072f64df07c8fe4454744c06ca7efcf503c8a865943e95850c031997dbafa',
        301 => '0a9b25c5576886a300b559c112d839acb9a5ff889e87f0fd50a2c03024a4a13f',
        -600 => '0975d5da5fbf197cd29b00a892c22a065d5861ef535b7799801d6afbf94d0d2e',
        -10 => '701c90bc3643cef94b5f29e7b872b8598bf6b96a9b9d891846260f2c0acdba96',
    ];

    /** Bytes that are not valid UTF-8: "\x7b\xff\xfe\x00\x7d". */
    private const RAW_BYTES = "\x7b\xff\xfe\x00\x7d";
    /** HMAC of TIMESTAMP + "." + RAW_BYTES (Python hmac). */
    private const RAW_HEX = '5f2694c19543b21bc9de52fae563d0bcf8bc1a6bb2202b7544599a7f681aa2ce';

    private static function verify(
        ?string $secret = self::SECRET,
        string $body = self::BODY,
        ?string $timestamp = self::TIMESTAMP,
        ?string $signature = self::GOOD,
        int $tolerance = Webhooks::TOLERANCE_SECONDS,
        ?int $nowMs = self::NOW_MS,
    ): bool {
        return Webhooks::verifySignature((string) $secret, $body, $timestamp, $signature, $tolerance, $nowMs);
    }

    private static function at(int $offset, int $tolerance = Webhooks::TOLERANCE_SECONDS): bool
    {
        return self::verify(
            timestamp: (string) ((int) self::TIMESTAMP + $offset),
            signature: 'v1=' . self::AT_OFFSET[$offset],
            tolerance: $tolerance,
        );
    }

    public function testConstantsMatchTheSender(): void
    {
        $this->assertSame('x-varnir-timestamp', Webhooks::TIMESTAMP_HEADER);
        $this->assertSame('x-varnir-signature', Webhooks::SIGNATURE_HEADER);
        $this->assertSame(300, Webhooks::TOLERANCE_SECONDS);
    }

    public function testAnIndependentVectorVerifies(): void
    {
        $this->assertTrue(self::verify());
        $this->assertTrue(self::verify(signature: 'v1=' . strtoupper(self::GOOD_HEX)), 'uppercase hex from a lenient sender still verifies');
    }

    public function testTamperingFails(): void
    {
        $this->assertFalse(self::verify(body: str_replace('1.5', '15', self::BODY)), 'tampered body');
        $this->assertFalse(self::verify(body: self::BODY . "\n"), 'trailing newline - raw bytes, exactly');
        $this->assertFalse(
            self::verify(body: json_encode(json_decode(self::BODY, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)),
            're-serialised JSON'
        );
        $this->assertFalse(self::verify(timestamp: (string) ((int) self::TIMESTAMP + 1)), 'tampered timestamp, still in tolerance');
        $flipped = substr(self::GOOD, 0, -1) . (str_ends_with(self::GOOD, '0') ? '1' : '0');
        $this->assertFalse(self::verify(signature: $flipped), 'one hex digit changed');
        $this->assertFalse(self::verify(secret: self::SECRET . 'x'), 'wrong secret');
        $this->assertFalse(self::verify(secret: ''), 'empty secret');
    }

    public function testToleranceBothWaysWithInclusiveBoundary(): void
    {
        $this->assertTrue(self::at(-300), 'exactly 300 s old');
        $this->assertTrue(self::at(300), 'exactly 300 s ahead');
        $this->assertFalse(self::at(-301), '301 s old (stale)');
        $this->assertFalse(self::at(301), '301 s ahead (future)');
        $this->assertFalse(self::verify(nowMs: self::NOW_MS + 86_400_000), 'a day old');
        $this->assertFalse(self::at(-600), '600 s old under the default');
        $this->assertTrue(self::at(-600, tolerance: 900), 'a wider tolerance admits it');
        $this->assertTrue(self::at(-10), '10 s old under the default');
        $this->assertFalse(self::at(-10, tolerance: 5), 'a narrower tolerance refuses it');
    }

    public function testTheDefaultClockIsTheRealOne(): void
    {
        // The vector is stamped 2026-01-01, long past: with no $nowMs it must
        // be judged against the wall clock and refused as stale, which a
        // verifier defaulting to 0 or to the stamp itself would not do.
        $this->assertLessThan(time() - 300, (int) self::TIMESTAMP);
        $this->assertFalse(Webhooks::verifySignature(self::SECRET, self::BODY, self::TIMESTAMP, self::GOOD));
    }

    public function testMalformedHeadersAreFalse(): void
    {
        $this->assertFalse(self::verify(signature: self::GOOD_HEX), 'bare hex without v1= (the old scheme)');
        $this->assertFalse(self::verify(signature: 'v2=' . self::GOOD_HEX), 'v2= prefix');
        $this->assertFalse(self::verify(signature: null), 'missing signature');
        $this->assertFalse(self::verify(timestamp: null), 'missing timestamp');
        $this->assertFalse(self::verify(signature: substr(self::GOOD, 0, 20)), 'truncated signature');
        $this->assertFalse(self::verify(signature: self::GOOD . 'ab'), 'overlong signature');
        $this->assertFalse(self::verify(signature: self::GOOD . "\nx"), 'trailing junk after a newline');
    }

    /** @return iterable<string, array{string}> */
    public static function badTimestamps(): iterable
    {
        foreach (['', 'abc', '1767225600.5', '-1767225600', '1.7672256e9', ' ', '0x69559b00', "1767225600\n1", '+1767225600'] as $ts) {
            yield json_encode($ts) => [$ts];
        }
    }

    #[DataProvider('badTimestamps')]
    public function testANonIntegerTimestampIsFalse(string $timestamp): void
    {
        $this->assertFalse(self::verify(timestamp: $timestamp));
    }

    public function testBytesAreUsedAsIsNeverDecoded(): void
    {
        $this->assertTrue(self::verify(body: self::RAW_BYTES, signature: 'v1=' . self::RAW_HEX), 'non-UTF-8 body verifies byte for byte');
        $this->assertFalse(self::verify(body: "\x7b\xff\xfe\x01\x7d", signature: 'v1=' . self::RAW_HEX), 'one flipped byte fails');
    }

    public function testVerifyRequestReadsHeadersCaseInsensitively(): void
    {
        $now = self::NOW_MS;
        $this->assertTrue(Webhooks::verifyRequest(self::SECRET, self::BODY, ['X-Varnir-Timestamp' => self::TIMESTAMP, 'X-Varnir-Signature' => self::GOOD], nowMs: $now), 'getallheaders() casing');
        $this->assertTrue(Webhooks::verifyRequest(self::SECRET, self::BODY, ['x-varnir-timestamp' => self::TIMESTAMP, 'x-varnir-signature' => self::GOOD, 'host' => 'example.test'], nowMs: $now), 'lowercase');
        $this->assertTrue(Webhooks::verifyRequest(self::SECRET, self::BODY, ['X-VARNIR-TIMESTAMP' => self::TIMESTAMP, 'X-Varnir-Signature' => self::GOOD], nowMs: $now), 'mixed case');
        $this->assertTrue(Webhooks::verifyRequest(self::SECRET, self::BODY, ['x-varnir-timestamp' => [self::TIMESTAMP], 'x-varnir-signature' => [self::GOOD]], nowMs: $now), 'PSR-7 getHeaders() lists');
        $this->assertTrue(Webhooks::verifyRequest(self::SECRET, self::BODY, ['HTTP_X_VARNIR_TIMESTAMP' => self::TIMESTAMP, 'HTTP_X_VARNIR_SIGNATURE' => self::GOOD, 'REQUEST_METHOD' => 'POST'], nowMs: $now), '$_SERVER keys');

        $psr = new class ([self::TIMESTAMP], [self::GOOD]) {
            /** @param list<string> $ts @param list<string> $sig */
            public function __construct(private array $ts, private array $sig)
            {
            }

            /** @return list<string> */
            public function getHeader(string $name): array
            {
                return match (strtolower($name)) {
                    'x-varnir-timestamp' => $this->ts,
                    'x-varnir-signature' => $this->sig,
                    default => [],
                };
            }
        };
        $this->assertTrue(Webhooks::verifyRequest(self::SECRET, self::BODY, $psr, nowMs: $now), 'a PSR-7 request object');
    }

    public function testVerifyRequestRefusesMissingOrRepeatedHeaders(): void
    {
        $now = self::NOW_MS;
        $this->assertFalse(Webhooks::verifyRequest(self::SECRET, self::BODY, ['x-varnir-timestamp' => self::TIMESTAMP, 'x-varnir-signature' => [self::GOOD, self::GOOD]], nowMs: $now), 'sent twice as a list');
        $this->assertFalse(Webhooks::verifyRequest(self::SECRET, self::BODY, ['x-varnir-timestamp' => self::TIMESTAMP, 'X-Varnir-Signature' => self::GOOD, 'x-varnir-signature' => self::GOOD], nowMs: $now), 'sent twice under two casings');
        $this->assertFalse(Webhooks::verifyRequest(self::SECRET, self::BODY, ['x-varnir-signature' => self::GOOD], nowMs: $now), 'missing timestamp header');
        $this->assertFalse(Webhooks::verifyRequest(self::SECRET, self::BODY, [], nowMs: $now), 'no headers');
        $this->assertFalse(Webhooks::verifyRequest(self::SECRET, self::BODY, ['x-varnir-timestamp' => 1767225600, 'x-varnir-signature' => self::GOOD], nowMs: $now), 'a non-string value');
        $this->assertFalse(Webhooks::verifyRequest(self::SECRET, self::BODY, new \stdClass(), nowMs: $now), 'an object with no getHeader');
        $this->assertFalse(Webhooks::verifyRequest(self::SECRET, self::BODY, ['x-varnir-timestamp' => self::TIMESTAMP, 'x-varnir-signature' => self::GOOD], nowMs: $now + 301_000), 'stale');
    }
}
