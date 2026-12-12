<?php

declare(strict_types=1);

// Child process for NodeReadBudgetSafetyTest: the application has fragmented
// memory (many small strings, every other one freed), so the bytes IN USE are
// about half the chunks PHP has TAKEN. memory_limit is enforced on the chunks,
// so a headroom check that reads the bytes in use sees room that is not there.
// Prints {"falseLeft":MB,"trueLeft":MB,"ok":bool,"reason":string}.

use Varnir\CheckedHttpClient;
use Varnir\NodeRead;
use Varnir\Transport;

require __DIR__ . '/../vendor/autoload.php';

$id = str_repeat('b', 64);
$body = '[{"_id":"' . $id . '","_rev":"9-z","x":[' . str_repeat('1,', 250000) . '1]},{"_id":"' . $id . ':stream","umid":"u"}]';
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

$limit = (int) ini_get('memory_limit') * 1048576;
$held = [];
for ($i = 0; $i < 24000; $i++) {
    $held[$i] = str_pad((string) $i, 3000, 'x');
}
for ($i = 1; $i < 24000; $i += 2) {
    unset($held[$i]);
}
gc_mem_caches();

$falseLeft = $limit - memory_get_usage(false);
$trueLeft = $limit - memory_get_usage(true);
$r = NodeRead::read($transport, [$id], 2)[$id];

echo json_encode([
    'falseLeft' => intdiv($falseLeft, 1048576),
    'trueLeft' => intdiv($trueLeft, 1048576),
    'ok' => $r['ok'],
    'reason' => substr($r['reason'] ?? '', 0, 400),
]);
