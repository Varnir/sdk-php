<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\KeyPair as PqKeyPair;
use Activeledger\Secp256k1KeyPair;
use PHPUnit\Framework\TestCase;
use Varnir\Keys;
use Varnir\Signing;

final class SigningTest extends TestCase
{
    public function testSecp256k1RoundTrips(): void
    {
        $pair = Secp256k1KeyPair::generate();
        $payload = ['onboard' => 'probe', 'nonce' => 7];

        $sig = Signing::signPayload($payload, $pair->privateKey());

        $this->assertTrue(
            Signing::verifyPayload($payload, $sig, $pair->publicKey()),
            'a signature this SDK produced does not verify'
        );
        $this->assertFalse(
            Signing::verifyPayload(['onboard' => 'probe', 'nonce' => 8], $sig, $pair->publicKey()),
            'a tampered payload verified'
        );
    }

    public function testMlDsaRoundTrips(): void
    {
        $pair = PqKeyPair::generate();
        // Varnir's tagged encoding. PHP's ML-DSA private key IS the seed, so
        // the "secret half" here is the base64 seed rather than a 4032-byte
        // key - there is no such form in this implementation.
        $priv = Keys::ML_DSA_65 . ':' . $pair->seedBase64() . ':' . $pair->publicKey();
        $pub = Keys::ML_DSA_65 . ':' . $pair->publicKey();

        $payload = ['transfer' => 'probe', 'nonce' => 11];
        $sig = Signing::signPayload($payload, $priv);

        $this->assertTrue(Signing::verifyPayload($payload, $sig, $pub));
        $this->assertFalse(Signing::verifyPayload(['transfer' => 'probe', 'nonce' => 12], $sig, $pub));
    }

    /**
     * The constraint this port ships with.
     *
     * Varnir onboards with Falcon-512 by default and Activeledger's PHP SDK
     * cannot sign with it. Refusing at the call with a message naming the way
     * forward is the whole mitigation - the alternative is a signature the
     * ledger rejects, which says nothing about which of several causes
     * applied.
     */
    public function testFalconIsRefusedWithAnExplanation(): void
    {
        $falconPriv = Keys::FALCON_512 . ':c2VjcmV0:cHVibGlj';

        try {
            Signing::signPayload(['x' => 1], $falconPriv);
            $this->fail('signing with a falcon-512 key succeeded - this SDK cannot do that');
        } catch (\RuntimeException $e) {
            foreach (['falcon-512', 'ml-dsa-65', 'OWNER'] as $needle) {
                $this->assertStringContainsString(
                    $needle,
                    $e->getMessage(),
                    "the refusal does not mention {$needle}, so it does not tell the caller what to do"
                );
            }
        }

        $this->assertFalse(
            Signing::verifyPayload(['x' => 1], 'AAAA', Keys::FALCON_512 . ':cHVibGlj'),
            'verification with a falcon-512 key returned true'
        );
    }

    /**
     * A derived key must be accepted UNCHANGED by the rest of the SDK - a
     * correct key in a shape signPayload rejects would be useless.
     */
    public function testTaggedEncodingIsAcceptedUnchanged(): void
    {
        $pair = PqKeyPair::generate();
        $pub = Keys::ML_DSA_65 . ':' . $pair->publicKey();

        $this->assertSame(Keys::ML_DSA_65, Keys::keyTypeOf($pub));

        [, $onWire] = Keys::onWirePublicKey($pub);
        $this->assertStringNotContainsString(':', $onWire, 'the on-wire public key is still tagged');
        $this->assertSame(64, strlen(Keys::computeIdentity($pub)), 'identity is a sha256 hex digest');
    }

    /**
     * The shared signing vectors, VERIFIED rather than reproduced.
     *
     * They cannot be reproduced here: OpenSSL's ECDSA picks a random k, so
     * the same key over the same message signs differently every time,
     * where the reference uses RFC-6979 and is deterministic. Verifying
     * them is the part that actually matters anyway - it pins the WIRE
     * FORMAT, which is base64 of the DER signature.
     *
     * This test exists because that encoding was wrong and nothing noticed.
     * signPayload returned upstream's raw bytes, so every `$sigs` value and
     * every X-Varnir-Signature header carried binary inside a JSON string.
     * The round-trip test above still passed, because sign and verify were
     * wrong together. A vector from outside this package is the only thing
     * that could have caught it, and now does.
     */
    public function testTheSharedSigningVectorsVerify(): void
    {
        $path = __DIR__ . '/vectors/core.json';
        if (!is_file($path)) {
            $this->fail("golden vectors missing at {$path} - run ./copy-vectors.sh");
        }
        $signing = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)['signing'];

        foreach ($signing['cases'] as $case) {
            $this->assertTrue(
                Signing::verifyPayload($case['message'], $case['signature'], $signing['publicKey']),
                "the reference signature over {$case['message']} does not verify here - the wire format has "
                . 'diverged from every other Varnir SDK'
            );
        }

        // And what this SDK produces must verify by the same route, so the
        // two directions cannot drift apart again.
        $mine = Signing::signPayload('{"a":1}', $signing['privateKey']);
        $this->assertSame($mine, base64_encode((string) base64_decode($mine, true)), 'a signature is not base64');
        $this->assertTrue(Signing::verifyPayload('{"a":1}', $mine, $signing['publicKey']));
    }

    /**
     * A key whose scalar begins with a zero byte must survive unchanged.
     *
     * The '0x' prefix used to be stripped with `ltrim($key, '0x')`, which
     * takes a CHARACTER LIST rather than a prefix - so it ate the scalar's
     * own leading zeros too, and one key in sixteen signed as a different
     * key. The round-trip test above only caught it when it happened to
     * generate such a key, which is how it stayed in.
     */
    public function testAKeyWithLeadingZerosIsNotMangled(): void
    {
        $privateKey = '0x00c6995e998f97a5a0044966f0945389dc9e86dae88c7a8412f4603b6b78690d';
        $publicKey = Signing::publicKeyFor($privateKey);

        $this->assertSame(
            $publicKey,
            Signing::publicKeyFor($privateKey),
            'deriving the same key twice gave two answers'
        );
        $this->assertTrue(
            Signing::verifyPayload(['x' => 1], Signing::signPayload(['x' => 1], $privateKey), $publicKey),
            'a key whose scalar starts with a zero byte does not round-trip'
        );
    }

    /** A malformed signature must return false, never blow up the auth path. */
    public function testAMalformedSignatureIsFalseNotAnException(): void
    {
        $pair = Secp256k1KeyPair::generate();
        $this->assertFalse(Signing::verifyPayload(['x' => 1], 'not-base64-!!', $pair->publicKey()));
        $this->assertFalse(Signing::verifyPayload(['x' => 1], '', $pair->publicKey()));
    }
}
