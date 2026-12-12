<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;
use Activeledger\JsonObject;

/**
 * Sends a signed transaction to the ledger and reads from the gateway,
 * walking a list of nodes until one answers.
 */
class Transport extends HttpTransport
{
    /** @param list<string> $nodes tried in order */
    public function __construct(
        private readonly array $nodes,
        int $timeoutSeconds = 30,
        ?HttpClient $http = null,
    ) {
        parent::__construct($timeoutSeconds, $http);
    }

    /** How many hosts a failure walked, for the message that reports it. */
    public function nodeCount(): int
    {
        return count($this->nodes);
    }

    /**
     * The hosts, for the reads that must ask EVERY gateway rather than stop
     * at the first that answers.
     *
     * The usual failover is right for a read every gateway answers
     * identically. A pool claim is not one: each gateway serves its own
     * watchlist, those drift apart, and a gateway with nothing left replies
     * 200 with an error body - so the failover never triggers and the claim
     * fails with wallets sitting on the gateway next door.
     *
     * @return list<string>
     */
    public function hosts(): array
    {
        return $this->nodes;
    }

    /**
     * The same network (and HttpClient) over other hosts with another per-request
     * timeout: the tag-free switch read asks each node with its own shorter wait.
     *
     * @param list<string> $hosts
     */
    public function withHosts(array $hosts, int $timeoutSeconds): self
    {
        return new self($hosts, $timeoutSeconds, $this->http);
    }

    /** One named host, for the callers walking the list themselves. */
    public function getFrom(string $host, string $path): mixed
    {
        $raw = $this->request('GET', rtrim($host, '/') . $path, null);

        return $raw === null ? null : self::decode($raw);
    }

    /**
     * Posts a signed transaction envelope and reports what the ledger did.
     *
     * COMMIT DECIDES SUCCESS, NOT ERRORS. `$summary.errors` can be non-empty
     * on a transaction that committed perfectly well - a node that voted late,
     * or disagreed and lost, still lands in that array. Reading it as the
     * failure test makes a successful payment look failed, and the natural
     * next move is to send it again. That double-send is the exact bug this
     * comment exists to prevent, and every Varnir SDK gates on
     * `$summary.commit > 0` for the same reason.
     *
     * The envelope is serialised with upstream's CanonicalJson, never
     * json_encode: JsonObject is an ordered type and json_encode would not
     * preserve what the signature was taken over. The Go port shipped exactly
     * that mistake for an afternoon - its encoder returned "{}" for the
     * equivalent type - so this is a real hazard, not a hypothetical one.
     *
     * @param list<string>|null $order the nodes to walk instead of the configured order
     * @return array{umid: string, raw: array<mixed>}
     */
    public function submitEnvelope(JsonObject $envelope, ?array $order = null): array
    {
        $body = CanonicalJson::encode($envelope);
        $order ??= $this->nodes;

        $lastError = null;
        $hadTransportFailure = false;
        foreach ($order as $node) {
            $raw = $this->request('POST', rtrim($node, '/') . '/', $body, ['content-type' => 'application/json']);
            if ($raw === null) {
                // Transport failure: try the next node. A node being down is
                // not the ledger's answer. Recorded on whatever rejection a
                // LATER node gives, because that node may be refusing a
                // duplicate of a transaction this one actually committed
                // before losing the reply - a caller must not treat that
                // rejection as a clean refusal safe to edit and retry.
                $lastError = "{$node} did not answer";
                $hadTransportFailure = true;
                continue;
            }

            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                // Unreadable/non-JSON body: also a transport failure. A
                // non-2xx status with a VALID JSON body is not this branch -
                // request() already returns that body regardless of status,
                // so it is read as an answer below, exactly like a 200.
                $lastError = "{$node} returned unreadable JSON";
                $hadTransportFailure = true;
                continue;
            }

            $summary = $decoded['$summary'] ?? [];
            if ((int) ($summary['commit'] ?? 0) > 0) {
                return ['umid' => (string) ($decoded['$umid'] ?? ''), 'raw' => $decoded];
            }

            // Committed nothing. NOW the errors array is the explanation, and
            // the node has given a real answer - so stop walking rather than
            // asking another node and getting the same refusal.
            $errors = $summary['errors'] ?? [];
            $message = is_array($errors) && $errors !== []
                ? implode('; ', array_map('strval', $errors))
                : 'the ledger committed nothing and gave no reason';

            throw Errors::fromRejection($message, $hadTransportFailure);
        }

        throw new VarnirException(
            ErrorCode::NodeUnreachable,
            sprintf(
                'no ledger node answered (tried %d): %s - this is a transport failure, NOT a rejected '
                . 'transaction, and the transaction may or may not have landed',
                count($this->nodes),
                $lastError ?? 'unknown'
            ),
            retryable: true,
        );
    }

    /**
     * submitEnvelope, entering at the node chosen by $label (EntryNode::order):
     * the stream-writing transactions of one tenant family all go through one
     * node, so they do not lock each other out. Failover is submitEnvelope's
     * own, here to the next node in the label's order.
     *
     * A lock refusal ("Busy Locks"/"IBL01") is the one rejection retried: the
     * identical signed bytes are sent again after a jittered wait, at most
     * $attempts sends in all, then the refusal is thrown as it is. Resending
     * is safe: a refused transaction did not commit, and the ledger dedupes a
     * resend of one that did by umid ("Transaction Exists"). That answer on a
     * resend is marked an unknown outcome (afterTransportFailure), never a
     * clean refusal: the first send may have committed after all. A refusal
     * after a transport failure is never retried.
     *
     * @param callable(int): void|null $sleepMs replaces the wait (tests)
     * @param callable(): float|null $random replaces the jitter source (tests), in [0, 1)
     * @return array{umid: string, raw: array<mixed>}
     */
    public function submitEnvelopeAtEntry(
        JsonObject $envelope,
        string $label,
        int $attempts = 4,
        int $baseDelayMs = 250,
        ?callable $sleepMs = null,
        ?callable $random = null,
    ): array {
        $ordered = EntryNode::order($this->nodes, $label);
        $sleepMs ??= static function (int $ms): void {
            usleep($ms * 1000);
        };
        $random ??= static fn (): float => mt_rand() / (mt_getrandmax() + 1);

        for ($attempt = 1;; $attempt++) {
            try {
                return $this->submitEnvelope($envelope, $ordered);
            } catch (VarnirException $e) {
                if ($e->errorCode === ErrorCode::NodeUnreachable) {
                    throw $e;
                }
                $prefix = $e->errorCode->value . ': ';
                $message = str_starts_with($e->getMessage(), $prefix) ? substr($e->getMessage(), strlen($prefix)) : $e->getMessage();
                if ($attempt > 1 && str_contains($message, 'Transaction Exists')) {
                    throw Errors::fromRejection($message, true);
                }
                $retry = !$e->afterTransportFailure && EntryNode::isLockRefusal($message) && $attempt < $attempts;
                if (!$retry) {
                    throw $e;
                }
                $sleepMs(EntryNode::lockRetryDelayMs($attempt, $baseDelayMs, $random()));
            }
        }
    }

    /**
     * POSTs `{"$streams": [...]}` to ONE ledger node's `/a/stream` and reports
     * the status and body, or null when the node produced none. Sends a
     * User-Agent: the testnet nodes sit behind Cloudflare, which refuses a
     * request that carries none (403, error code 1010).
     *
     * @return array{status: int, body: string}|null
     */
    public function postStream(string $host, string $body): ?array
    {
        return $this->requestChecked('POST', rtrim($host, '/') . '/a/stream', $body, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'User-Agent' => NodeRead::USER_AGENT,
        ]);
    }

    /** Largest node reply read; a node streaming more than this is given no answer. */
    public const MAX_STREAM_REPLY_BYTES = 8 * 1024 * 1024;

    /**
     * postStream to EVERY host at once, in $hosts order: per host the status
     * and body, or null when it produced none.
     *
     * With the built-in network (no injected HttpClient) this is curl_multi
     * with CURLOPT_TIMEOUT_MS on each handle: a TOTAL deadline for the whole
     * exchange, body included, so a node that trickles bytes cannot stall
     * past it, and N stalled nodes cost one timeout, not N. A reply over
     * MAX_STREAM_REPLY_BYTES, a redirect or any curl error is "no answer".
     *
     * With an injected HttpClient (tests, a custom stack) the hosts are asked
     * one after another through it: that client owns its own deadline.
     *
     * @param list<string> $hosts
     * @return list<array{status: int, body: string}|null>
     */
    public function postStreamMany(array $hosts, string $body): array
    {
        if ($this->http !== null) {
            $out = [];
            foreach ($hosts as $host) {
                try {
                    $out[] = $this->postStream($host, $body);
                } catch (\Throwable) {
                    $out[] = null;
                }
            }

            return $out;
        }
        if (!extension_loaded('curl')) {
            throw new VarnirException(ErrorCode::Validation, 'Node reads need ext-curl for a total per-node deadline.');
        }

        $ms = max(1, $this->timeoutSeconds * 1000);
        $multi = curl_multi_init();
        $handles = [];
        $received = [];
        foreach ($hosts as $i => $host) {
            $received[$i] = '';
            $ch = curl_init(rtrim($host, '/') . '/a/stream');
            if ($ch === false) {
                $handles[$i] = null;
                continue;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'User-Agent: ' . NodeRead::USER_AGENT,
                ],
                CURLOPT_TIMEOUT_MS => $ms,
                CURLOPT_CONNECTTIMEOUT_MS => $ms,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$received, $i): int {
                    $received[$i] .= $chunk;

                    // Returning less than the chunk aborts the transfer.
                    return strlen($received[$i]) > self::MAX_STREAM_REPLY_BYTES ? 0 : strlen($chunk);
                },
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$i] = $ch;
        }

        // curl enforces CURLOPT_TIMEOUT_MS itself; this is a second wall so a
        // curl that never reports back cannot hold the read past its deadline.
        $wall = microtime(true) + $ms / 1000 + 1.0;
        try {
            do {
                $status = curl_multi_exec($multi, $running);
                if ($running > 0 && $status === CURLM_OK) {
                    curl_multi_select($multi, 0.05);
                }
            } while ($running > 0 && $status === CURLM_OK && microtime(true) < $wall);

            $out = [];
            foreach ($hosts as $i => $_) {
                $ch = $handles[$i];
                if ($ch === null || curl_errno($ch) !== 0 || $running > 0) {
                    $out[] = null;
                    continue;
                }
                $out[] = ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => $received[$i]];
            }

            return $out;
        } finally {
            // Tear the exchange down: removing an unfinished handle and dropping
            // the last reference closes its socket, so an endless-body node
            // holds nothing after the read (curl_close is a no-op since 8.0).
            foreach ($handles as $k => $ch) {
                if ($ch !== null) {
                    curl_multi_remove_handle($multi, $ch);
                }
                $handles[$k] = null;
            }
            unset($ch);
            curl_multi_close($multi);
            $received = [];
        }
    }

    /** The umid alone, for the callers that have nothing to read off the response. */
    public function submit(JsonObject $envelope): string
    {
        return $this->submitEnvelope($envelope)['umid'];
    }

    /**
     * Reads an on-ledger stream document.
     *
     * EVERY stream read goes through here, and that is the point: a
     * `:volatile` id is refused before a request is made, because those
     * documents hold key-share material. The gateway blocks them too, but a
     * bug that fed one into a read must never put a key share on the wire in
     * the first place - so the guard lives where it cannot be forgotten
     * rather than at each of the eight call sites.
     */
    public function getStream(string $streamId): mixed
    {
        if (str_contains($streamId, ':volatile')) {
            throw new VarnirException(
                ErrorCode::Validation,
                'refusing to read a volatile document: it holds key-share material'
            );
        }

        return $this->get('/console/stream/' . rawurlencode($streamId));
    }

    /**
     * Reads a JSON document from the first gateway that answers.
     *
     * Reads walk the same node list as writes, for the same reason: one
     * gateway being down should not present as "this identity does not exist".
     *
     * @return array<mixed>
     */
    public function getJson(string $path): array
    {
        $body = $this->get($path);
        if (!is_array($body)) {
            throw new VarnirException(ErrorCode::Validation, "{$path} returned unreadable JSON");
        }

        return $body;
    }

    /**
     * GETs a path from the first node that answers with SUCCESS - not just
     * an answer. Unlike get()/getJson(), which read whatever the first host
     * replies with as the final word (right for routes that carry their own
     * refusal inside a 200 body), this advances to the NEXT node on ANY
     * non-2xx status too, matching the reference client's gatewayGet
     * exactly.
     *
     * Used only where the STATUS ITSELF is the answer - currently
     * Client::send()'s ledger-routing lookup (GET /wallets/by-address/...),
     * where a 404 means "not a Varnir address" and any other failure must
     * not be read the same way.
     *
     * Once every node has failed, throws GatewayHttpError carrying the LAST
     * status seen when that attempt got an HTTP answer (so a 500-then-404
     * sequence is reported as 404, not-found, never as the 500), or a plain
     * NodeUnreachable VarnirException when the last attempt was a transport
     * failure instead.
     */
    public function getChecked(string $path): mixed
    {
        $lastStatus = null;
        $lastError = null;
        foreach ($this->nodes as $node) {
            $result = $this->requestChecked('GET', rtrim($node, '/') . $path, null);
            if ($result === null) {
                $lastError = "{$node} did not answer";
                $lastStatus = null;
                continue;
            }
            if ($result['status'] >= 200 && $result['status'] < 300) {
                return self::decode($result['body']);
            }
            $lastStatus = $result['status'];
            $lastError = "gateway {$path} responded {$result['status']}";
        }

        if ($lastStatus !== null) {
            throw new GatewayHttpError(
                $lastStatus,
                sprintf(
                    'none of the %d gateways answered %s with success - the last responded %d',
                    count($this->nodes),
                    $path,
                    $lastStatus,
                ),
            );
        }

        throw new VarnirException(
            ErrorCode::NodeUnreachable,
            sprintf('no gateway answered %s (tried %d): %s', $path, count($this->nodes), $lastError ?? 'unknown'),
            retryable: true,
        );
    }

    /**
     * Reads whatever the first gateway that answers replies with - decoded
     * JSON, or the raw string for the routes that answer in bare text.
     *
     * A 5xx is not an answer: it moves on to the next gateway, as a dead
     * socket does. The gateway answers a fast 503 `{error: 'Store
     * unavailable'}` when its store fails, and read as a body that `error`
     * would make a record look missing and an identity stream look empty. A
     * 4xx is still read as the answer, as before. Only GETs walk on a 5xx:
     * postJson() and the ledger submits stay as they are, because a POST the
     * gateway may have acted on must not be sent again.
     */
    public function get(string $path): mixed
    {
        $lastError = null;
        foreach ($this->nodes as $node) {
            $result = $this->requestChecked('GET', rtrim($node, '/') . $path, null);
            if ($result === null) {
                $lastError = "{$node} did not answer";
                continue;
            }
            if ($result['status'] >= 500) {
                $lastError = "{$node} responded {$result['status']}";
                continue;
            }

            return self::decode($result['body']);
        }

        throw new VarnirException(
            ErrorCode::NodeUnreachable,
            sprintf('no gateway answered for %s (tried %d): %s', $path, count($this->nodes), $lastError ?? 'unknown'),
            retryable: true,
        );
    }

    /**
     * POSTs to the first gateway that answers.
     *
     * text/plain, not application/json, and deliberately. In a browser an
     * application/json POST is not a CORS "simple" request, so it triggers a
     * preflight OPTIONS - and the gateways answer no OPTIONS route, so the
     * preflight times out and the real POST is aborted. minigate JSON.parses
     * the body whatever the content type says, so the payload is unchanged.
     * The reference client learned this by silently losing its L1 balance
     * polling to it.
     */
    public function postJson(string $path, string $bodyText): mixed
    {
        $lastError = null;
        foreach ($this->nodes as $node) {
            $raw = $this->request('POST', rtrim($node, '/') . $path, $bodyText, ['content-type' => 'text/plain']);
            if ($raw === null) {
                $lastError = "{$node} did not answer";
                continue;
            }

            return self::decode($raw);
        }

        throw new VarnirException(
            ErrorCode::NodeUnreachable,
            sprintf('no gateway answered for %s (tried %d): %s', $path, count($this->nodes), $lastError ?? 'unknown'),
            retryable: true,
        );
    }

    /**
     * POSTs to EVERY gateway rather than stopping at the first.
     *
     * For the two order routes, where stopping early is wrong: a resting
     * order wants to reach every matcher, and a prune wants every in-memory
     * book to drop the order now. Returns each gateway's decoded answer, or
     * null where it did not answer - the caller decides whether one success
     * is enough.
     *
     * @return list<mixed>
     */
    public function postToAll(string $path, string $bodyText): array
    {
        $answers = [];
        foreach ($this->nodes as $node) {
            $raw = $this->request('POST', rtrim($node, '/') . $path, $bodyText, ['content-type' => 'text/plain']);
            $answers[] = $raw === null ? null : self::decode($raw);
        }

        return $answers;
    }
}
