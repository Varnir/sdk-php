<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\KeyPair as PqKeyPair;
use Activeledger\Secp256k1KeyPair;
use InvalidArgumentException;

/**
 * Signing and verification, delegated entirely.
 *
 * This class implements no cryptography. It dispatches on the key's own tag
 * and hands the work to Activeledger's Secp256k1KeyPair or KeyPair - the same
 * code path whose signatures the nodes verify. A caller never chooses an
 * algorithm.
 */
final class Signing
{
    /**
     * Signs a payload the way the ledger verifies it.
     *
     * The message is the value's JSON (or the string itself), and the
     * signature is BASE64. Serialise ONCE and sign THOSE bytes:
     * re-serialising is not guaranteed to reproduce them.
     *
     * The base64 is not cosmetic, and it is applied HERE rather than by the
     * callers. Upstream's KeyPair::sign returns raw DER/ML-DSA bytes and
     * upstream's own TransactionBuilder base64-encodes them on the way into
     * `$sigs`; an earlier version of this method returned those raw bytes,
     * which put binary inside a JSON string - an unparseable envelope on the
     * wire and an unusable X-Varnir-Signature header. Nothing caught it,
     * because sign and verify agreed with each other and the tests asserted
     * the round trip rather than the bytes. The shared signing vectors are
     * base64; so is this.
     */
    public static function signPayload(mixed $payload, string $privateKey): string
    {
        $message = self::message($payload);
        $type = Keys::keyTypeOf($privateKey);

        if ($type === Keys::FALCON_512) {
            throw Keys::falconUnsupported('signPayload');
        }

        if ($type === Keys::ML_DSA_65) {
            [$secret] = self::pqHalves($privateKey, $type);

            // PHP's ML-DSA private key IS a 32-byte seed - paragonie's
            // pqcrypto_compat implements FIPS 204 keygen from a seed but has
            // no skEncode/skDecode, so there is no 4032-byte form to load.
            // fromSeedBase64 is therefore the only route in, and it is why
            // upstream's seed work is what makes a PHP port possible at all.
            return base64_encode(PqKeyPair::fromSeedBase64($secret)->sign($message));
        }

        return base64_encode(
            Secp256k1KeyPair::fromKeys(self::publicFromPrivate($privateKey), $privateKey)->sign($message)
        );
    }

    /**
     * Verifies a signature against a public key.
     *
     * PERMISSIVE ABOUT HIGH-S, deliberately. The ledger verifies through
     * OpenSSL, which accepts either form, and it PRODUCES high-S signatures
     * freely - so a stricter check here would refuse signatures the chain
     * itself honours, and would do it for only about half of a given caller's
     * requests. Intermittent auth failure is the worst presentation of a
     * signature-format mismatch, and @varnir/chain-client shipped exactly
     * that bug once.
     *
     * Returns false rather than throwing: an exception is never a valid auth
     * result, and an uncaught one on the auth path would surface as a 500
     * rather than a clean rejection.
     */
    public static function verifyPayload(mixed $payload, string $signature, string $publicKey): bool
    {
        try {
            $message = self::message($payload);
            $type = Keys::keyTypeOf($publicKey);

            if ($type === Keys::FALCON_512) {
                return false;
            }

            // The wire form is base64, so it is decoded here - upstream's
            // verify takes the raw bytes. Strict, because a signature that
            // is not valid base64 is not a signature, and silently
            // verifying whatever the lenient decoder salvaged would be the
            // worst possible reading of a malformed one.
            $raw = base64_decode($signature, true);
            if ($raw === false || $raw === '') {
                return false;
            }

            [, $onWire] = Keys::onWirePublicKey($publicKey);

            if ($type === Keys::ML_DSA_65) {
                return PqKeyPair::fromPublicKeyBase64($onWire)->verify($message, $raw);
            }

            return Secp256k1KeyPair::fromPublicKey($onWire)->verify($message, $raw);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The public key that goes with a private one, in the SAME encoding the
     * rest of this SDK uses.
     *
     * TAGGED for a post-quantum key ('<type>:<base64>'), plain '0x'-hex for
     * secp256k1 - because that is what the scanner's X-Varnir-Api-Key header
     * carries. Stripping the tag there would leave the server verifying a
     * post-quantum signature with the classical primitive, and the refusal
     * looks like a bad key rather than a bad encoding.
     */
    public static function publicKeyFor(string $privateKey): string
    {
        $type = Keys::keyTypeOf($privateKey);

        if ($type === Keys::FALCON_512) {
            throw Keys::falconUnsupported('publicKeyFor');
        }

        if ($type === Keys::ML_DSA_65) {
            [, $public] = self::pqHalves($privateKey, $type);

            return $type . ':' . $public;
        }

        return self::publicFromPrivate($privateKey);
    }

    /**
     * Splits Varnir's "<type>:<b64 sk>:<b64 pk>" private encoding.
     *
     * @return array{0: string, 1: string} [secret, public]
     */
    private static function pqHalves(string $privateKey, string $type): array
    {
        $parts = explode(':', substr($privateKey, strlen($type) + 1));
        if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
            throw new InvalidArgumentException(
                "a {$type} private key must be encoded '{$type}:<base64 secretKey>:<base64 publicKey>' - "
                . 'got a value carrying only one half, which may be a public key or an older encoding'
            );
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * Derives a compressed secp256k1 public key.
     *
     * Upstream's, not ours: Secp256k1KeyPair::fromSeed takes the private
     * scalar as its seed and fills in the public point. Worth noting how it
     * does it - PHP has neither gmp nor bcmath in this build, so upstream
     * hands OpenSSL a SEC1 private key with the public field omitted and lets
     * OpenSSL complete it. There is no other scalar-to-point route available,
     * which is precisely why this is not something to attempt here.
     */
    private static function publicFromPrivate(string $privateKey): string
    {
        // NOT ltrim($key, '0x'): that takes a CHARACTER LIST, so it eats the
        // leading zeros of the scalar itself as well as the prefix. One key
        // in sixteen starts '0x0', and each one produced an odd-length hex
        // string, a PHP warning, and a DIFFERENT key - about six per cent of
        // generated identities, silently.
        $hex = trim($privateKey);
        if (str_starts_with(strtolower($hex), '0x')) {
            $hex = substr($hex, 2);
        }
        if (preg_match('/^[0-9a-fA-F]+\z/', $hex) !== 1 || strlen($hex) % 2 !== 0) {
            throw new InvalidArgumentException(
                'a secp256k1 private key must be an even-length hex string, optionally 0x-prefixed'
            );
        }
        $scalar = hex2bin($hex);
        if ($scalar === false) {
            throw new InvalidArgumentException('a secp256k1 private key must be hex');
        }

        return Secp256k1KeyPair::fromSeed($scalar)->publicKey();
    }

    /**
     * The exact message the ledger hashes: a string is signed as itself,
     * anything else as its JSON.
     */
    private static function message(mixed $payload): string
    {
        if (is_string($payload)) {
            return $payload;
        }

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
