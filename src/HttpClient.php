<?php

declare(strict_types=1);

namespace Varnir;

/**
 * The network, behind one method.
 *
 * Supply one to Client::create() to put this SDK on a different HTTP stack -
 * curl, a PSR-18 client, an instrumented wrapper - or, in this package's own
 * tests, to capture what was SENT rather than asserting on a fabricated
 * response. The request vectors exist because three bugs this year passed
 * tests that only checked responses, and a single seam is what makes
 * capturing every one of them possible.
 */
interface HttpClient
{
    /**
     * Returns the response body, or NULL for a transport failure - the
     * connection produced no body at all. That is distinct from a host that
     * answered with a refusal, which is a body and must be returned so it
     * can be read and classified.
     *
     * @param array<string, string> $headers
     */
    public function send(string $method, string $url, ?string $body, array $headers): ?string;
}
