<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Signed messages: a person signs a short text with one of their identity's
 * keys, off-ledger, to prove they hold it. The scanner's Verified Signatures
 * page checks and publishes them.
 *
 * Modelled on EIP-191's `personal_sign` ("\x19Ethereum Signed Message:\n" +
 * length + message), with Varnir's name in the prefix. The prefix is the
 * point: nothing a wallet signs as a message can ever also parse as a ledger
 * transaction (always starting with '{') or as an API request (starting with
 * an HTTP verb), so a signature collected here cannot be replayed as either.
 *
 * The length is the message's UTF-8 BYTE length, as EIP-191's is, so two
 * implementations cannot disagree on a message with non-ASCII in it (PHP's
 * strlen is already a byte count).
 *
 * This implements no cryptography: signing and verifying go through
 * Signing::signPayload / verifyPayload, which are Activeledger's. Pinned by
 * the `signedMessages` section of tests/vectors/core.json (secp256k1, whose
 * signatures are deterministic).
 */
final class SignedMessage
{
    public const PREFIX = "\x19Varnir Signed Message:\n";

    /** A message is something a person reads before signing; this keeps it readable, and bounded. */
    public const MAX_BYTES = 2048;

    /** The exact text a signed message's signature covers. */
    public static function text(string $message): string
    {
        return self::PREFIX . strlen($message) . $message;
    }

    /** Why a message cannot be signed, or null when it can. */
    public static function problem(mixed $message): ?string
    {
        if (!is_string($message) || trim($message) === '') {
            return 'Enter a message to sign.';
        }
        if (strlen($message) > self::MAX_BYTES) {
            return 'A signed message can be at most ' . self::MAX_BYTES . ' bytes.';
        }

        return null;
    }

    /** Signs `$message` as a Varnir signed message. Returns the base64 signature. */
    public static function sign(string $message, string $privateKey): string
    {
        $problem = self::problem($message);
        if ($problem !== null) {
            throw new VarnirException(ErrorCode::Validation, $problem);
        }

        return Signing::signPayload(self::text($message), $privateKey);
    }

    /**
     * True when `$signatureBase64` is a Varnir signed-message signature over
     * `$message` by `$publicKey`. Never throws: anything malformed is false.
     *
     * This says the key signed the message, nothing more. Which identity the
     * key belongs to is a ledger question (the identity's authorities).
     */
    public static function verify(string $message, string $signatureBase64, string $publicKey): bool
    {
        if (self::problem($message) !== null) {
            return false;
        }

        return Signing::verifyPayload(self::text($message), trim($signatureBase64), trim($publicKey));
    }
}
