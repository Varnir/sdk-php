<?php

declare(strict_types=1);

// Child process for NodeReadAmplificationTest: reads ONE shape of reply from
// four identical nodes and prints {"ok":bool,"reason":string,"peak":bytes}.
// Run under a memory_limit, so a missing value budget is a fatal error here
// rather than a slow test.

use Varnir\CheckedHttpClient;
use Varnir\NodeRead;
use Varnir\Transport;

require __DIR__ . '/../vendor/autoload.php';

$shape = $argv[1] ?? '';
$id = str_repeat('b', 64);
$cap = 8 * 1024 * 1024;

$inside = match ($shape) {
    'ints' => '[' . str_repeat('1,', intdiv($cap - 200, 2)) . '1]',
    'arrays' => '[' . str_repeat('[],', intdiv($cap - 200, 3)) . '[]]',
    'objects' => '[' . str_repeat('{},', intdiv($cap - 200, 3)) . '{}]',
    'keys' => '{' . implode(',', array_map(static fn (int $i): string => '"' . dechex($i) . '":1', range(0, 599999))) . '}',
    // In the 1,000,000-value budget but over what PHP can hold: ~1M values in 2 to 3 MB of text.
    'kobjs' => '[' . str_repeat('{"a":1},', 333320) . '{"a":1}]',
    'ints9' => '[' . str_repeat('1,', 999000) . '1]',
    'strs' => '[' . str_repeat('"\\ud800",', 800000) . '1]',
    // Just under MAX_TREE_BYTES: the biggest replies that are decoded, which must still fit.
    'kobjs-max' => '[' . str_repeat('{"a":1},', 39000) . '{"a":1}]',
    'ints-max' => '[' . str_repeat('1,', 450000) . '1]',
    'strs-max' => '[' . str_repeat('"abcdefgh",', 190000) . '1]',
    'keys-max' => '{' . implode(',', array_map(static fn (int $i): string => '"' . dechex($i) . '":1', range(0, 150000))) . '}',
    'honest' =>'[' . str_repeat('1,', 199997) . '1]',
    default => throw new RuntimeException('unknown shape'),
};
$body = '[{"_id":"' . $id . '","_rev":"1-a","x":' . $inside . '},{"_id":"' . $id . ':stream","umid":"u"}]';
if (strlen($body) > $cap) {
    throw new RuntimeException('probe body is over the cap: ' . strlen($body));
}

$http = new class ($body) implements CheckedHttpClient {
    public function __construct(private readonly string $body)
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        return $this->body;
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        return ['status' => 200, 'body' => $this->body];
    }
};
$transport = new Transport(array_map(static fn (int $n): string => "https://node{$n}.invalid", [1, 2, 3, 4]), http: $http);
$r = NodeRead::read($transport, [$id], 2)[$id];

echo json_encode([
    'ok' => $r['ok'],
    'reason' => $r['reason'] ?? '',
    'bytes' => strlen($body),
    'peak' => memory_get_peak_usage(),
]);
