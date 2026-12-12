<?php

declare(strict_types=1);

namespace Varnir;

/**
 * An HttpClient that can also report the HTTP status, not just the body.
 *
 * Optional: HttpTransport::requestChecked() uses this when the injected
 * HttpClient implements it - needed by a test double that has to simulate a
 * real status (e.g. Client::send()'s routing lookup telling a 404 apart from
 * a 5xx) - and falls back to treating any non-null HttpClient::send() body
 * as a 200 otherwise, which is exactly today's behaviour: nothing outside
 * Transport::getChecked cares about status.
 */
interface CheckedHttpClient extends HttpClient
{
    /**
     * Returns the response status and body, or null for a transport failure
     * - exactly like HttpClient::send().
     *
     * `headers` (lower-cased name => value) is optional; the wallet-check API
     * reads Retry-After from it when it is there.
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers?: array<string, string>}|null
     */
    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array;
}
