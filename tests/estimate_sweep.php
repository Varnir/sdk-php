<?php

declare(strict_types=1);

// Child process for NodeReadEstimateSweepTest, also runnable by hand to see the
// table: php tests/estimate_sweep.php
// For each shape of reply it prints the decoded-size ESTIMATE NodeRead charges
// before a decode and the json_decode PEAK PHP really needed (objects mode, and
// the associative mode used for the returned document), and their ratio.

use Varnir\NodeRead;

require __DIR__ . '/../vendor/autoload.php';

$est = new ReflectionMethod(NodeRead::class, 'estimateTree');
$mark = new ReflectionMethod(NodeRead::class, 'markLoneSurrogates');

function objk(int $k, string $kp = 'k', string $v = '1'): string
{
    $p = [];
    for ($i = 0; $i < $k; $i++) {
        $p[] = '"' . $kp . $i . '":' . $v;
    }

    return '{' . implode(',', $p) . '}';
}

function listk(int $k, string $v = '1'): string
{
    return '[' . implode(',', array_fill(0, $k, $v)) . ']';
}

function rep(string $u, int $n): string
{
    return '[' . implode(',', array_fill(0, $n, $u)) . ']';
}

$shapes = [
    'obj_a1' => rep('{"a":1}', 200000),
    'obj_empty' => rep('{}', 300000),
    'arr_empty' => rep('[]', 300000),
    'arr_1' => rep('[1]', 300000),
    'nest3_1' => rep('[[[1]]]', 100000),
    'nest500' => rep(str_repeat('[', 500) . '1' . str_repeat(']', 500), 600),
    'nestobj500' => rep(str_repeat('{"a":', 500) . '1' . str_repeat('}', 500), 600),
    'ints' => rep('1', 700000),
    'floats' => rep('1.5', 700000),
    'bigint' => rep('123456789012345678901234567890', 200000),
    'lits' => rep('true', 600000),
    'str_empty' => rep('""', 600000),
    'str8' => rep('"abcdefgh"', 300000),
    'str17' => rep('"abcdefghijklmnopq"', 300000),
    'str_long' => rep('"' . str_repeat('x', 100000) . '"', 70),
    'lone_surr' => rep('"\\ud800"', 300000),
    'lone_surr4' => rep("\"\u{10000}x\\udfff\"", 200000),
    'esc_str' => rep('"\\n\\n\\n\\n"', 300000),
    'keys_long' => rep('{"' . str_repeat('k', 200) . '":1}', 30000),
    'dup_keys' => rep('{"a":1,"a":2,"a":3,"a":4,"a":5,"a":6,"a":7,"a":8,"a":9}', 50000),
    'emoji_keys' => rep("{\"\u{1F600}a\":1,\"\u{1F600}b\":2}", 100000),
    'num_keys' => rep('{"0":1,"1":2,"2":3}', 100000),
    'pairs' => rep('["k1",1]', 66000),
];
foreach ([2, 3, 8, 9, 16, 17, 32, 33, 64, 65, 128, 129] as $k) {
    $shapes["objk{$k}"] = rep(objk($k), intdiv(300000, $k));
}
foreach ([8, 9, 16, 17, 32, 33, 64, 65, 128, 129] as $k) {
    $shapes["listk{$k}"] = rep(listk($k), intdiv(400000, $k));
}
foreach ([1 << 14, (1 << 14) + 1, 1 << 17, (1 << 17) + 1, 200000] as $k) {
    $shapes["bigobj{$k}"] = objk($k);
    $shapes["biglist{$k}"] = listk($k);
}
$shapes['bigobj_numkeys'] = '{' . implode(',', array_map(static fn (int $i): string => "\"{$i}\":1", range(0, 131072))) . '}';
$shapes['bigobj_emoji'] = objk(131073, "\u{1F600}");

foreach ($shapes as $name => $json) {
    $text = $mark->invoke(null, $json);
    [$values, $bytes] = $est->invoke(null, $json);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $m0 = memory_get_usage();
    $o = json_decode($text, false, 515, JSON_INVALID_UTF8_SUBSTITUTE);
    $peak = memory_get_peak_usage() - $m0;
    unset($o);
    memory_reset_peak_usage();
    $m0 = memory_get_usage();
    $a = json_decode($text, true, 515, JSON_INVALID_UTF8_SUBSTITUTE);
    $apeak = memory_get_peak_usage() - $m0;
    unset($a);
    echo json_encode(['shape' => $name, 'kb' => strlen($json) >> 10, 'estimate' => $bytes, 'objects' => $peak, 'assoc' => $apeak, 'ratio' => max($peak, $apeak) / $bytes]), "\n";
}
