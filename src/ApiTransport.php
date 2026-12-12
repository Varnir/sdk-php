<?php

declare(strict_types=1);

namespace Varnir;

/**
 * The scanner's REST surface - the SECOND base URL, and a different animal
 * from the gateway.
 *
 * The gateway is a list of interchangeable nodes walked until one answers.
 * This is a single origin with nothing to fail over to, so there is no node
 * list here and pretending a one-element one is failover would only hide
 * that.
 *
 * Two rules carry over from the transaction path, for the same reason:
 *
 *  - THE BODY IS SIGNED AND SENT AS THE SAME STRING. Re-serialising a parsed
 *    object is not guaranteed to round-trip identically - a different key
 *    order is a different signature - so the caller builds the string once
 *    and that exact string is both signed and sent. A mismatch is a 401 that
 *    looks like a bad key.
 *  - An unsupplied optional field is ABSENT, never present-and-null.
 */
final class ApiTransport extends HttpTransport
{
    /**
     * The route tags, verbatim.
     *
     * A FIXED LITERAL matching the server's own constant, never derived from
     * the URL - that is precisely what stops a signature captured from one
     * route being replayed against another. Note ':id', not the identity: the
     * server signs the ROUTE, not the instance.
     */
    public const TAG_CREATE_INVOICE = 'POST /api/invoices';
    public const TAG_LIST_INVOICES = 'GET /api/users/:id/invoices';
    public const TAG_GET_WEBHOOK = 'GET /api/users/:id/webhook';
    public const TAG_PUT_WEBHOOK = 'PUT /api/users/:id/webhook';
    public const TAG_DELETE_WEBHOOK = 'DELETE /api/users/:id/webhook';
    public const TAG_WITHDRAWAL_SPEED = 'POST /api/withdrawals/speed';

    private readonly string $baseUrl;

    public function __construct(string $baseUrl, int $timeoutSeconds = 15, ?HttpClient $http = null)
    {
        parent::__construct($timeoutSeconds, $http);
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * This transport with a different per-request timeout - same origin,
     * same HttpClient. For a call that must not hold its caller up as long
     * as the default allows (Client::send()'s speed record).
     */
    public function withTimeout(int $timeoutSeconds): self
    {
        return new self($this->baseUrl, $timeoutSeconds, $this->http);
    }

    /**
     * An UNSIGNED read.
     *
     * Deliberately no request headers at all. These routes have to stay CORS
     * "simple requests" so a browser sends them without a preflight, and
     * adding so much as a content-type would trigger one. They are public
     * reads; nothing here is worth a signature.
     */
    public function getJson(string $path): mixed
    {
        $raw = $this->request('GET', $this->baseUrl . $path, null);
        if ($raw === null) {
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                "GET {$path} did not answer",
                retryable: true,
            );
        }

        return self::decode($raw);
    }

    /**
     * A signed call to one of the authenticated routes.
     *
     * The signature covers "<routeTag>\n<timestamp>\n<bodyText>", and
     * $bodyText is the exact string that goes on the wire - for a GET or a
     * DELETE, the empty string.
     *
     * The refusal is CLASSIFIED rather than raised as a generic failure:
     * these routes are scope-gated, so a key missing a permission has to
     * surface as SCOPE_DENIED, which is a caller's problem to fix rather
     * than an outage to retry.
     */
    public function signed(
        string $method,
        string $path,
        string $routeTag,
        ?string $bodyText,
        string $publicKey,
        string $privateKey,
    ): mixed {
        $headers = self::authHeaders($routeTag, $bodyText ?? '', $publicKey, $privateKey);
        if ($bodyText !== null) {
            $headers['content-type'] = 'application/json';
        }

        $raw = $this->request($method, $this->baseUrl . $path, $bodyText, $headers);
        if ($raw === null) {
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                "{$routeTag} did not answer",
                retryable: true,
            );
        }

        $body = self::decode($raw);
        if (is_array($body) && isset($body['error']) && is_string($body['error'])) {
            throw Errors::fromRejection($body['error']);
        }

        return $body;
    }

    /**
     * A signed call where only the HTTP STATUS matters - the body is not
     * read or classified. Returns the status, or null for a transport
     * failure (the connection produced no answer). Signed and sent exactly
     * like signed(): "<routeTag>\n<timestamp>\n<bodyText>", and $bodyText
     * is the exact string on the wire.
     *
     * A plain HttpClient (one that is not a CheckedHttpClient) cannot report
     * a status, so any answer from one reads as 200 - see
     * HttpTransport::requestChecked().
     */
    public function signedStatus(
        string $method,
        string $path,
        string $routeTag,
        string $bodyText,
        string $publicKey,
        string $privateKey,
    ): ?int {
        $headers = self::authHeaders($routeTag, $bodyText, $publicKey, $privateKey);
        $headers['content-type'] = 'application/json';

        $result = $this->requestChecked($method, $this->baseUrl . $path, $bodyText, $headers);

        return $result === null ? null : $result['status'];
    }

    /**
     * A signed call where the STATUS and the body are both the answer - the
     * wallet-check routes, whose refusals are typed by status and `error`
     * code (WalletCheck::failure).
     *
     * Signed like signed(): "<routeTag>\n<timestamp>\n<bodyText>", the body
     * the exact string on the wire, a content-type only when there is a body.
     * Returns null on a transport failure. `body` is the decoded JSON, or null
     * when the answer was not JSON; `retryAfterMs` is the Retry-After header
     * (whole seconds) when it is there and positive.
     *
     * @return array{status: int, body: mixed, retryAfterMs: int|null}|null
     */
    public function signedChecked(
        string $method,
        string $path,
        string $routeTag,
        ?string $bodyText,
        string $publicKey,
        string $privateKey,
    ): ?array {
        $headers = self::authHeaders($routeTag, $bodyText ?? '', $publicKey, $privateKey);
        if ($bodyText !== null) {
            $headers['content-type'] = 'application/json';
        }

        $result = $this->requestChecked($method, $this->baseUrl . $path, $bodyText, $headers);
        if ($result === null) {
            return null;
        }
        $retryAfter = $result['headers']['retry-after'] ?? null;
        $seconds = is_string($retryAfter) && is_numeric($retryAfter) ? (float) $retryAfter : 0.0;

        return [
            'status' => $result['status'],
            'body' => json_decode($result['body'], true),
            'retryAfterMs' => $seconds > 0 ? (int) round($seconds * 1000) : null,
        ];
    }

    /**
     * An unsigned GET of an ABSOLUTE url, reporting the status. For reading
     * an upstream chain API (TronGrid) from this host's own IP, which is the
     * point of a wallet check; nothing of Varnir's is sent along.
     *
     * @return array{status: int, body: string}|null null on a transport failure
     */
    public function getAbsolute(string $url): ?array
    {
        $result = $this->requestChecked('GET', $url, null);

        return $result === null ? null : ['status' => $result['status'], 'body' => $result['body']];
    }

    /**
     * The X-Varnir-* headers scanner-web's authenticated routes expect.
     *
     * The public key goes on the wire UNCHANGED - '0x...' for secp256k1,
     * '<type>:<base64>' for ML-DSA-65 - because the server resolves the key
     * type from the header itself. Stripping the tag would leave it
     * verifying a post-quantum signature with the classical primitive.
     *
     * @return array<string, string>
     */
    public static function authHeaders(
        string $routeTag,
        string $bodyText,
        string $publicKey,
        string $privateKey,
    ): array {
        $timestamp = (string) (int) round(microtime(true) * 1000);

        return [
            'X-Varnir-Api-Key' => $publicKey,
            'X-Varnir-Timestamp' => $timestamp,
            'X-Varnir-Signature' => Signing::signPayload(
                "{$routeTag}\n{$timestamp}\n{$bodyText}",
                $privateKey
            ),
        ];
    }
}
