<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Varnir\CheckedHttpClient;

/**
 * The network, scripted (the format results.json uses): answers GETs from per-path queues
 * (the next answer, the last one repeats; no entry is a dead gateway), ledger
 * submits from an ordered list (one past the end is a dead node), and records
 * every request, normalised as requests.json normalises them.
 */
final class ScriptedHttp implements CheckedHttpClient
{
    private const IDENTITY = '3518a21e0e856e212dd79ab6e381d598388794c9b76f05258845fd2f07b4d256';
    private const OTHER = '9a1d4c0f7b23e8d6a5c4b3920e1f8d7c6b5a49382716f0e9d8c7b6a5948372f1';

    /** @var list<array<string, mixed>> */
    public array $requests = [];

    /** The request bodies exactly as sent, in order (a decoded body cannot tell {} from []). @var list<string> */
    public array $rawBodies = [];

    /** The URL of every ledger submit, in order (the entry-node routing checks read it). @var list<string> */
    public array $ledgerUrls = [];

    /**
     * @param array<string, list<array<string, mixed>>> $reads path => answers
     * @param list<array<string, mixed>> $ledger answers to the ledger submits, in order
     * @param array<string, array<string, mixed>|list<array<string, mixed>>> $posts path => answer (or a queue of
     *        answers, the last repeating) for a non-ledger POST
     */
    public function __construct(private array $reads, private array $ledger, private array $posts)
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        return $this->sendChecked($method, $url, $body, $headers)['body'] ?? null;
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        $parts = parse_url($url);
        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }
        $pathOnly = $parts['path'] ?? '/';

        if ($body !== null) {
            $this->rawBodies[] = $body;
        }
        $isLedger = $method === 'POST' && $body !== null && str_contains($body, '$tx');
        $entry = [
            'verb' => $method,
            'base' => str_starts_with($pathOnly, '/api/') ? 'api' : ($isLedger ? 'ledger' : 'gateway'),
            'path' => $this->substitute($path),
        ];
        if ($body !== null) {
            $raw = $this->substitute($body);
            $decoded = json_decode($raw, true);
            $entry['body'] = $decoded === null ? $raw : $this->normalise($decoded);
        }
        $this->requests[] = $entry;

        if ($isLedger) {
            $this->ledgerUrls[] = $url;
            $next = array_shift($this->ledger);

            return $next === null ? null : $this->reply(['status' => 200, 'body' => $next]);
        }
        if ($method === 'POST' && isset($this->posts[$pathOnly])) {
            $answer = $this->posts[$pathOnly];
            if (array_is_list($answer)) {
                $answer = count($answer) > 1 ? array_shift($this->posts[$pathOnly]) : $answer[0];
            }

            return $this->reply($answer);
        }
        $queue = $this->reads[$path] ?? [];
        if ($queue === []) {
            return null;
        }
        $answer = count($queue) > 1 ? array_shift($this->reads[$path]) : $queue[0];

        return $this->reply($answer);
    }

    /**
     * @param array<string, mixed> $answer
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function reply(array $answer): array
    {
        return [
            'status' => $answer['status'],
            'body' => array_key_exists('text', $answer) ? $answer['text'] : (string) json_encode($answer['body']),
            'headers' => array_change_key_case($answer['headers'] ?? [], CASE_LOWER),
        ];
    }

    private function substitute(string $text): string
    {
        return str_replace([self::IDENTITY, self::OTHER], ['{identity}', '{other}'], $text);
    }

    private function normalise(mixed $value, ?string $key = null): mixed
    {
        if ($key === '$sigs' && is_array($value)) {
            return array_map(static fn (): string => '{sig}', $value);
        }
        if ($key === '$expire') {
            return '{expire}';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $childKey => $child) {
                $out[$childKey] = $this->normalise($child, (string) $childKey);
            }

            return $out;
        }

        return $value;
    }
}
