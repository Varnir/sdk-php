<?php

declare(strict_types=1);

namespace Varnir;

/**
 * The one place this SDK touches the network.
 *
 * Both transports - the gateway node list and the scanner API - go through
 * this single `request` seam, so a test can capture the verb, URL, body and
 * header names of EVERY call the client makes with one fake. That is not
 * tidiness: `tests/VectorsRequestTest.php` asserts what was SENT, and it can
 * only do that if there is nowhere else to send from.
 */
abstract class HttpTransport
{
    public function __construct(
        protected readonly int $timeoutSeconds = 30,
        /** Replaces the network entirely when supplied - see HttpClient. */
        protected readonly ?HttpClient $http = null,
    ) {
    }

    /**
     * Performs one HTTP request. Returns null on a TRANSPORT failure - the
     * connection never produced a body - which callers treat as "this host
     * did not answer", distinct from a host that answered with a refusal.
     *
     * Overridden in tests. A 4xx body is still a body: `ignore_errors` is on
     * so a refusal can be read and classified, where a dead socket cannot.
     *
     * A thin wrapper over requestChecked() - see that method for the actual
     * seam. Kept as its own method (rather than inlined at every call site)
     * because most reads here only ever want the body: minigate's own
     * refusals live inside a 200 body, not in the status, so the status is
     * dead weight almost everywhere this SDK reads.
     *
     * @param array<string, string> $headers sent verbatim, names included -
     *        the scanner verifies a signature keyed by header name
     */
    protected function request(string $method, string $url, ?string $body, array $headers = []): ?string
    {
        $result = $this->requestChecked($method, $url, $body, $headers);

        return $result === null ? null : $result['body'];
    }

    /**
     * Like request(), but also reports the HTTP status - the actual network
     * seam both transports touch. Needed only where the status ITSELF is
     * the answer (currently Client::send()'s routing lookup, via
     * Transport::getChecked): every other read stays on request()/get(),
     * which read whatever the first host answers with as the final word
     * regardless of status, because minigate's own routes report their
     * refusals inside a 200 body rather than in the status line.
     *
     * Returns null on a TRANSPORT failure, exactly like request().
     * Overridden in tests that need to simulate a real status.
     *
     * `headers` (lower-cased name => value) is present when the transport
     * could read them; only the wallet-check API reads one (Retry-After).
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers?: array<string, string>}|null
     */
    protected function requestChecked(string $method, string $url, ?string $body, array $headers = []): ?array
    {
        if ($this->http !== null) {
            if ($this->http instanceof CheckedHttpClient) {
                return $this->http->sendChecked($method, $url, $body, $headers);
            }

            // A plain HttpClient cannot report a status - treat any body as
            // a 200, exactly today's behaviour, since nothing outside
            // getChecked cares about status.
            $raw = $this->http->send($method, $url, $body, $headers);

            return $raw === null ? null : ['status' => 200, 'body' => $raw];
        }

        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= "{$name}: {$value}\r\n";
        }

        $http = [
            'method' => $method,
            'timeout' => $this->timeoutSeconds,
            'ignore_errors' => true,
        ];
        if ($lines !== '') {
            $http['header'] = $lines;
        }
        if ($body !== null) {
            $http['content'] = $body;
        }

        $raw = @file_get_contents($url, false, stream_context_create(['http' => $http]));
        if ($raw === false) {
            return null;
        }

        $status = 0;
        $responseHeaders = [];
        foreach ($http_response_header ?? [] as $line) {
            // The LAST status line wins, so a 100-continue or a redirect
            // hop does not shadow the final response's own status - and its
            // headers replace the earlier hop's.
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
                $responseHeaders = [];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
        }

        return ['status' => $status, 'body' => $raw, 'headers' => $responseHeaders];
    }

    /**
     * Decodes a gateway/API response the way minigate actually answers.
     *
     * Some routes reply with a bare, unquoted plain-text string even on a
     * 200 - `/receipt/{umid}` says "Invalid UMID" that way. Parsing failure
     * is therefore not an error here; the raw string IS the answer, and the
     * caller decides what a non-JSON answer means.
     */
    protected static function decode(string $raw): mixed
    {
        $decoded = json_decode($raw, true);

        return $decoded === null && trim($raw) !== 'null' ? $raw : $decoded;
    }
}
