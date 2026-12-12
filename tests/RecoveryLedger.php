<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Varnir\CheckedHttpClient;

/**
 * The fake ledger (README-recovery.md, `flows[]`): a node read answers
 * `perNode[node]` when named, else `docs` ("down" = HTTP 500), filtered to the
 * requested ids; any other POST to a node is a transaction, recorded and
 * answered `txReply`. Anything else - a gateway request - is a fault.
 */
final class RecoveryLedger implements CheckedHttpClient
{
    /** @var list<string> every stream id read, first-seen order */
    public array $reads = [];

    /** @var list<string> "<node>/ <body>" */
    public array $posts = [];

    /** @var list<string> */
    public array $gateway = [];

    /**
     * @param list<string> $nodes
     * @param mixed $docs decoded with objects kept (stdClass), or "down"
     * @param \stdClass $perNode node URL => documents or "down"
     */
    public function __construct(
        private readonly array $nodes,
        private readonly mixed $docs,
        private readonly \stdClass $perNode,
        private readonly string $txReply,
    ) {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        return $this->sendChecked($method, $url, $body, $headers)['body'] ?? null;
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        $parts = parse_url($url);
        $host = ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '');
        $path = $parts['path'] ?? '/';
        if (!in_array($host, $this->nodes, true) || $method !== 'POST' || $body === null) {
            $this->gateway[] = "{$method} {$url}";

            return null;
        }
        if ($path === '/a/stream') {
            $want = json_decode($body, true, 512, JSON_THROW_ON_ERROR)['$streams'];
            foreach ($want as $id) {
                if (!in_array($id, $this->reads, true)) {
                    $this->reads[] = $id;
                }
            }
            $served = property_exists($this->perNode, $host) ? $this->perNode->{$host} : $this->docs;
            if ($served === 'down') {
                return ['status' => 500, 'body' => 'down'];
            }
            $out = array_values(array_filter($served, static fn ($d) => in_array($d->_id, $want, true)));

            return ['status' => 200, 'body' => json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
        }
        if ($path === '/') {
            $this->posts[] = "{$host}/ {$body}";

            return ['status' => 200, 'body' => $this->txReply];
        }
        $this->gateway[] = "{$method} {$url}";

        return null;
    }
}
