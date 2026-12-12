<?php

declare(strict_types=1);

// Child process for NodeReadHostileBodyTest: four nodes send the same 8 MB
// body, which is not a JSON reply at all but a string built to make a scanner
// do quadratic work. Prints {"ok":bool,"reason":string,"seconds":float,"peak":int}.

use Varnir\CheckedHttpClient;
use Varnir\NodeRead;
use Varnir\Transport;

require __DIR__ . '/../vendor/autoload.php';

function expandBody(string $value): string
{
    $id = str_repeat('b', 64);

    return '[{"_id":"' . $id . '","_rev":"9-z","x":' . $value . '},{"_id":"' . $id . ':stream","umid":"u"}]';
}

$shape = $argv[1] ?? '';
$cap = 8 * 1024 * 1024;
$body = match ($shape) {
    'quote-escapes' => '"' . str_repeat('\\"', intdiv($cap - 1, 2)),          // " then \" x 4M, never closed
    'backslash-pairs' => '["' . str_repeat('\\\\', intdiv($cap - 2, 2)),       // an open string of escaped backslashes
    'plain-unterminated' => '"' . str_repeat('a', $cap - 1),
    'digits' => str_repeat('1', $cap),
    'brackets' => str_repeat('[', $cap),
    'braces' => str_repeat('{', $cap),
    'quotes' => str_repeat('"', $cap),
    'trailing-backslash' => str_repeat('"\\"', intdiv($cap, 3)) . '\\',
    'surrogates-unterminated' => '"' . str_repeat('\\ud800', intdiv($cap - 1, 6)),
    'minus-digit' => str_repeat('-1', intdiv($cap, 2)),
    // Valid replies whose prepared text is BIGGER than the body: bad UTF-8 bytes become 3-byte U+FFFD, a raw U+10FFFF doubles, a lone surrogate escape grows.
    'expand-invalid' => expandBody('"' . str_repeat("\xFF", $cap - 300) . '"'),
    'expand-raw' => expandBody('"' . str_repeat("\xF4\x8F\xBF\xBF", intdiv($cap - 300, 4)) . '"'),
    'expand-lone' => expandBody('"' . str_repeat('\\ud800', 900000) . '"'),
    default => throw new RuntimeException('unknown shape'),
};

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
$id = str_repeat('b', 64);
$transport = new Transport(array_map(static fn (int $n): string => "https://node{$n}.invalid", [1, 2, 3, 4]), http: $http);
$t = microtime(true);
$r = NodeRead::read($transport, [$id], 2)[$id];

echo json_encode([
    'ok' => $r['ok'],
    'reason' => substr($r['reason'] ?? '', 0, 400),
    'seconds' => microtime(true) - $t,
    'peak' => memory_get_peak_usage(),
]);
