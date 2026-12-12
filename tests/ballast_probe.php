<?php

declare(strict_types=1);

// Child process for NodeReadBallastTest: one hostile node and three honest
// ones, read again and again while the "application" holds a growing amount of
// memory (ballast), 2 MB at a time, up to what memory_limit leaves. A fatal
// error anywhere ends this process with a non-zero exit, which fails the test.
// Prints one JSON line per step: {"ballast":MB,"ok":bool,"rev":string|null,"reason":string}.

use Varnir\CheckedHttpClient;
use Varnir\NodeRead;
use Varnir\Transport;

require __DIR__ . '/../vendor/autoload.php';

$shape = $argv[1] ?? '';
$id = str_repeat('b', 64);
$honest = '[{"_id":"' . $id . '","_rev":"1-a","n":1},{"_id":"' . $id . ':stream","umid":"u"}]';

$wrap = static fn (string $x): string => '[{"_id":"' . $id . '","_rev":"9-z","x":' . $x . '},{"_id":"' . $id . ':stream","umid":"u"}]';
$list129 = '[' . implode(',', array_fill(0, 129, '1')) . ']';
$object65 = '{' . implode(',', array_map(static fn (int $i): string => '"k' . $i . '":1', range(0, 64))) . '}';
$hostile = match ($shape) {
    'lists-129' => $wrap('[' . implode(',', array_fill(0, 5480, $list129)) . ']'),
    'emoji-keys' => $wrap('{' . implode(',', array_map(static fn (int $i): string => "\"\u{1F600}{$i}\":1", range(0, 131072))) . '}'),
    'numeric-keys' => $wrap('{' . implode(',', array_map(static fn (int $i): string => "\"{$i}\":1", range(0, 131072))) . '}'),
    'objects-65' => $wrap('[' . implode(',', array_fill(0, 4000, $object65)) . ']'),
    'lone-surrogates' => $wrap('[' . implode(',', array_fill(0, 300000, '"\\ud800"')) . ']'),
    // Bodies that GROW when they are prepared for the decode (spec rule 8 sizing must use the grown text).
    'invalid-utf8' => $wrap('"' . str_repeat("\xFF", 7000000) . '"'),
    'lone-escapes-1m' => $wrap('"' . str_repeat('\\ud800', 1000000) . '"'),
    'raw-10ffff' => $wrap('"' . str_repeat("\xF4\x8F\xBF\xBF", 1900000) . '"'),
    'invalid-utf8-many' => $wrap('[' . str_repeat("\"\xFF\xFF\xFF\",", 400000) . '1]'),
    default => throw new RuntimeException('unknown shape'),
};

$bodies = ['https://node1.invalid' => $hostile, 'https://node2.invalid' => $honest, 'https://node3.invalid' => $honest, 'https://node4.invalid' => $honest];
$http = new class ($bodies) implements CheckedHttpClient {
    /** @param array<string, string> $bodies */
    public function __construct(private readonly array $bodies)
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        return null;
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        foreach ($this->bodies as $host => $b) {
            if (str_starts_with($url, $host)) {
                return ['status' => 200, 'body' => $b];
            }
        }

        return null;
    }
};
$transport = new Transport(array_keys($bodies), http: $http);

$limit = trim((string) ini_get('memory_limit'));
$limitMb = (int) $limit;
$ballast = '';
$chunks = [];
// Memory is plentiful until the last ~80 MB, so the sweep starts there and walks
// to the end in 2 MB steps; a limit under 80 MB is swept from zero.
$mb = 0;
while ($mb < $limitMb - 80) {
    $chunks[] = str_repeat('z', 2 * 1048576);
    $mb += 2;
}
for (; ; $mb += 2) {
    if ($mb > 0 && count($chunks) * 2 < $mb) {
        if (memory_get_usage(true) + 4 * 1048576 > $limitMb * 1048576) {
            break;
        }
        $chunks[] = str_repeat('z', 2 * 1048576);
    }
    $r = NodeRead::read($transport, [$id], 2)[$id];
    echo json_encode([
        'ballast' => $mb,
        'ok' => $r['ok'],
        'rev' => $r['ok'] ? ($r['doc']['_rev'] ?? null) : null,
        'reason' => substr($r['reason'] ?? '', 0, 600),
    ]), "\n";
}
