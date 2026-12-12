<?php

declare(strict_types=1);

namespace Varnir;

/**
 * A key pair in VARNIR'S OWN ENCODING - both halves, as every other method
 * here accepts them.
 *
 * A post-quantum private key carries BOTH halves
 * ("<type>:<base64 secret>:<base64 public>") because the public half of an
 * ML-DSA key is not cheaply re-derivable from the secret, so a private key
 * that dropped it would be a key nothing could name an identity for. A
 * secp256k1 key needs no such thing: the public point is one multiplication
 * away, so it stays plain '0x'-hex on both halves, exactly as before.
 *
 * SHARE THE SEED, NEVER AN EXPANDED KEY. In PHP an ML-DSA-65 private key IS
 * its 32-byte seed - paragonie's pqcrypto_compat implements FIPS 204 key
 * generation from a seed and has no skEncode/skDecode, so the 4032-byte
 * expanded form does not exist here at all. The derivation runs one way: a
 * seed opens the same identity in every Activeledger SDK, and an expanded
 * key from another SDK can neither be loaded here nor turned back into the
 * seed it came from. Keeping only the expanded key is a decision that
 * cannot be undone later.
 */
final class VarnirKeyPair
{
    public function __construct(
        /** One of Keys::SECP256K1 or Keys::ML_DSA_65. */
        public readonly string $type,
        /** Feed straight to Client::create() or Client::onboard(). */
        public readonly string $privateKey,
        /** Tagged '<type>:<base64>' for a post-quantum key, '0x'-hex for secp256k1. */
        public readonly string $publicKey,
    ) {
    }

    /**
     * The identity this key onboards to, computed locally.
     *
     * No network call: sha256(onWirePublicKey + "identity") is a pure
     * function of the key, which is what makes onboarding idempotent and
     * recovery a local computation.
     */
    public function identity(): string
    {
        return Keys::computeIdentity($this->publicKey);
    }

    /** Never print key material, not even truncated. */
    public function __toString(): string
    {
        return "VarnirKeyPair({$this->type}, both halves held)";
    }
}
