<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Verifying a Varnir webhook delivery - for the RECEIVER, which holds only
 * the webhook signing secret (Client::getWebhookSettings()), not a client or
 * a key. Nothing here needs a Client.
 *
 * The scheme (the sender is scanner-web's webhook-security):
 *
 *   X-Varnir-Timestamp: <unix seconds>
 *   X-Varnir-Signature: v1=<lowercase hex HMAC-SHA256>
 *
 * The HMAC is over the bytes of "<timestamp>.<raw body>", keyed with the
 * secret's UTF-8 bytes. Signing the timestamp is what stops replay: a
 * captured delivery re-sent later has a stale timestamp, and changing the
 * timestamp breaks the signature. Receivers allow TOLERANCE_SECONDS either
 * side of their own clock.
 *
 * `v1=` versions the scheme. The pre-timestamp scheme sent a bare hex HMAC of
 * the body alone; this verifier refuses it rather than accept an unstamped
 * (replayable) delivery.
 *
 * HMAC-SHA256 is PHP's own hash_hmac(), and the comparison is hash_equals()
 * - constant-time. Varnir implements no cryptography here.
 *
 * VERIFY THE RAW BODY, BEFORE PARSING JSON:
 *
 *     $raw = file_get_contents('php://input');
 *     if (!Webhooks::verifyRequest($secret, $raw, getallheaders())) {
 *         http_response_code(401);
 *         exit;
 *     }
 *     $event = json_decode($raw, true);
 */
final class Webhooks
{
    /** The delivery's unix-seconds timestamp header (lowercase; HTTP header names are case-insensitive). */
    public const TIMESTAMP_HEADER = 'x-varnir-timestamp';

    /** The delivery's `v1=<hex>` signature header (lowercase; HTTP header names are case-insensitive). */
    public const SIGNATURE_HEADER = 'x-varnir-signature';

    /** How far, in seconds, a delivery's timestamp may be from the receiver's clock, either way. */
    public const TOLERANCE_SECONDS = 300;

    private const SIGNATURE_PREFIX = 'v1=';

    private function __construct()
    {
    }

    /**
     * Whether a webhook delivery really came from Varnir, recently. Pass the
     * RAW body exactly as received (php://input, or your framework's raw
     * content) BEFORE any JSON parsing - a re-serialised parse will not
     * match - and reject the delivery, without processing it, on false.
     *
     * A PHP string is bytes, so $body is used as-is, never re-encoded.
     *
     * Returns false, never throws, for: an empty secret, a missing timestamp
     * or signature, a signature without the `v1=` prefix, a timestamp that
     * is not a whole number of unix SECONDS (digits only), a timestamp more
     * than $toleranceSeconds in the past OR the future (the boundary itself
     * is accepted), and a signature that does not match. Uppercase hex in
     * the signature is accepted.
     *
     * @param string $secret the webhook signing secret, exactly as Varnir issued it
     * @param string $body the raw request body
     * @param string|null $timestamp the X-Varnir-Timestamp header value
     * @param string|null $signature the X-Varnir-Signature header value
     * @param int $toleranceSeconds allowed clock difference either way
     * @param int|null $nowMs the receiver's time in ms since the epoch; default now (for tests)
     */
    public static function verifySignature(
        string $secret,
        string $body,
        ?string $timestamp,
        ?string $signature,
        int $toleranceSeconds = self::TOLERANCE_SECONDS,
        ?int $nowMs = null,
    ): bool {
        try {
            if ($secret === '' || $timestamp === null || $signature === null) {
                return false;
            }

            $stamp = trim($timestamp);
            // /D: without it `$` would also match before a trailing newline.
            if (preg_match('/^[0-9]{1,15}$/D', $stamp) !== 1) {
                return false;
            }
            $nowSeconds = intdiv($nowMs ?? (int) floor(microtime(true) * 1000), 1000);
            if (abs($nowSeconds - (int) $stamp) > $toleranceSeconds) {
                return false;
            }

            $presented = trim($signature);
            if (!str_starts_with($presented, self::SIGNATURE_PREFIX)) {
                return false;
            }
            $presentedHex = strtolower(substr($presented, strlen(self::SIGNATURE_PREFIX)));
            if (preg_match('/^[0-9a-f]{64}$/D', $presentedHex) !== 1) {
                return false;
            }

            $expectedHex = hash_hmac('sha256', $stamp . '.' . $body, $secret);

            return hash_equals($expectedHex, $presentedHex);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * verifySignature(), reading X-Varnir-Timestamp and X-Varnir-Signature
     * out of the request's headers case-insensitively. Takes:
     *
     *  - a name => value array, as getallheaders() returns, or name =>
     *    list-of-values as a PSR-7 getHeaders() / Symfony's
     *    `$request->headers->all()` return (a one-element list is its value);
     *  - $_SERVER itself, whose HTTP_X_VARNIR_TIMESTAMP-style keys are
     *    recognised too;
     *  - a PSR-7 request (anything with getHeader(string): string[]).
     *
     * A header that arrives more than once is treated as missing. Same rules
     * otherwise: pass the RAW body exactly as received, before JSON parsing,
     * and reject the delivery on false. Never throws.
     *
     * @param array<string, mixed>|object $headers
     */
    public static function verifyRequest(
        string $secret,
        string $rawBody,
        array|object $headers,
        int $toleranceSeconds = self::TOLERANCE_SECONDS,
        ?int $nowMs = null,
    ): bool {
        try {
            return self::verifySignature(
                $secret,
                $rawBody,
                self::headerValue($headers, self::TIMESTAMP_HEADER),
                self::headerValue($headers, self::SIGNATURE_HEADER),
                $toleranceSeconds,
                $nowMs,
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * One header's value, looked up case-insensitively; null when absent or
     * sent more than once.
     *
     * @param array<string, mixed>|object $headers
     */
    private static function headerValue(array|object $headers, string $name): ?string
    {
        if (is_object($headers)) {
            if (!method_exists($headers, 'getHeader')) {
                return null;
            }

            return self::single($headers->getHeader($name));
        }

        // $_SERVER spells X-Varnir-Timestamp as HTTP_X_VARNIR_TIMESTAMP.
        $serverKey = 'http_' . str_replace('-', '_', $name);
        $found = [];
        foreach ($headers as $key => $value) {
            $lower = strtolower((string) $key);
            if ($lower === $name || $lower === $serverKey) {
                $found[] = $value;
            }
        }

        return count($found) === 1 ? self::single($found[0]) : null;
    }

    private static function single(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_array($value) && count($value) === 1) {
            $only = reset($value);

            return is_string($only) ? $only : null;
        }

        return null;
    }
}
