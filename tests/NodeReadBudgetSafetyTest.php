<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A hostile node must cost neither unbounded CPU nor a fatal out-of-memory
 * error, whatever else the application is holding. Every case runs in a child
 * PHP, because a fatal error (and a memory_limit) cannot be tested in-process.
 */
final class NodeReadBudgetSafetyTest extends TestCase
{
    /** @return string the child's stdout (the child must exit 0) */
    private function child(string $script, string $arg, string $limit): string
    {
        $cmd = [PHP_BINARY, '-d', "memory_limit={$limit}", __DIR__ . '/' . $script, $arg];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        // A child that runs past 40 s is a scan gone quadratic: kill it and fail.
        $deadline = microtime(true) + 40;
        $out = $err = '';
        while (true) {
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                proc_close($proc);
                self::fail("{$script} {$arg} did not finish in 40 s");
            }
            usleep(5000);
        }
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
        proc_close($proc);
        self::assertSame(0, $status['exitcode'], "{$script} {$arg} at {$limit} exited non-zero: " . substr($err . $out, -600));
        self::assertStringNotContainsString('Fatal error', $err . $out, "{$script} {$arg} at {$limit} died: " . substr($err . $out, -600));
        self::assertNotSame('', $out, "{$script} {$arg} at {$limit} printed nothing: " . substr($err, -600));

        return $out;
    }

    // ---- CPU: no input makes a scan quadratic ---------------------------------

    /** @return array<string, array{string}> */
    public static function slowToScan(): array
    {
        return [
            'unterminated string of \\" x 4M' => ['quote-escapes'],
            '8 MB of \\\\ pairs in an open string' => ['backslash-pairs'],
            'an 8 MB unterminated plain string' => ['plain-unterminated'],
            'an 8 MB digit run' => ['digits'],
            '8 MB of [' => ['brackets'],
            '8 MB of {' => ['braces'],
            '8 MB of "' => ['quotes'],
            'quote backslash quote x 2.7M then a backslash' => ['trailing-backslash'],
            'an open string of 1.4M lone surrogates' => ['surrogates-unterminated'],
            '4M of -1' => ['minus-digit'],
        ];
    }

    /**
     * A pattern that retries a string from every quote rescans to the end each
     * time: 15 s at 256 KB, hours at 8 MB. Four nodes at once must finish in
     * a second or two. Revert the end-of-text alternatives in estimateTree and
     * markLoneSurrogates and these run for minutes.
     */
    #[DataProvider('slowToScan')]
    public function testAnEightMegabyteBodyBuiltToBeSlowToScanIsLinear(string $shape): void
    {
        $r = json_decode($this->child('hostile_body_probe.php', $shape, '128M'), true, 8, JSON_THROW_ON_ERROR);

        self::assertFalse($r['ok']);
        // Under a second a node: the four nodes are read one after another.
        self::assertLessThan(4.0, $r['seconds'], "{$shape}: four nodes took {$r['seconds']} s");
    }

    // ---- memory: the estimate is never below what PHP spends -------------------

    /**
     * 57 shapes: lists and objects of 2 to 200,000 items (including the sizes
     * where a hash table doubles), numeric and emoji keys, 200-character keys,
     * nesting 3 and 500, big ints, lone surrogates. The decode peak must stay
     * under 1/1.5 of the estimate for every one (measured worst: 0.60).
     */
    public function testTheEstimateStaysAtLeastOneAndAHalfTimesAboveTheRealDecodePeak(): void
    {
        if (!function_exists('memory_reset_peak_usage')) {
            self::markTestSkipped('needs PHP 8.2 for memory_reset_peak_usage');
        }
        $lines = array_filter(explode("\n", trim($this->child('estimate_sweep.php', '', '2G'))));
        self::assertGreaterThanOrEqual(55, count($lines));
        foreach ($lines as $line) {
            $row = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
            self::assertLessThanOrEqual(1 / 1.5, $row['ratio'], "{$row['shape']}: decode peak {$row['objects']}/{$row['assoc']} against estimate {$row['estimate']}");
        }
    }

    /**
     * memory_limit is enforced on the chunks PHP has taken, not on the bytes in
     * use; with fragmented memory the two differ by tens of MB. The headroom
     * check must use the chunks (after giving cached ones back). Here the bytes
     * in use say 89 MB are left, the chunks say 52, and the read needs 60: a
     * clean no-answer, where reading the bytes in use would go ahead.
     */
    public function testHeadroomIsMeasuredOnTheChunksPhpHasTakenNotTheBytesInUse(): void
    {
        $r = json_decode($this->child('fragmentation_probe.php', '', '128M'), true, 8, JSON_THROW_ON_ERROR);

        self::assertGreaterThan($r['trueLeft'] + 20, $r['falseLeft'], 'the scenario: in-use bytes show far more room than the chunks');
        self::assertFalse($r['ok']);
        self::assertStringContainsString('not enough memory left to read this reply', $r['reason']);
    }

    /** @return array<string, array{string}> */
    public static function growsWhenPrepared(): array
    {
        return ['8 MB of invalid UTF-8 bytes in a string' => ['expand-invalid'], '2M raw U+10FFFF characters' => ['expand-raw'], '900k lone surrogate escapes' => ['expand-lone']];
    }

    /**
     * The text decoded is not the body: a bad byte becomes 3, a raw U+10FFFF
     * doubles, a lone surrogate escape grows. The memory the read says it needs
     * must cover what it really spends, so it is sized from the grown text. Read
     * once with no limit (the real peak), once under 40M (the need it reports):
     * the reported need must be at least the real peak. Sized from the raw body
     * it falls short (invalid bytes: 88 MB reported for 82 MB spent, under the 1.5x margin).
     */
    #[DataProvider('growsWhenPrepared')]
    public function testTheMemoryANodeReplyIsSaidToNeedCoversTheTextAfterItGrows(string $shape): void
    {
        $free = json_decode($this->child('hostile_body_probe.php', $shape, '-1'), true, 8, JSON_THROW_ON_ERROR);
        $tight = json_decode($this->child('hostile_body_probe.php', $shape, '40M'), true, 8, JSON_THROW_ON_ERROR);

        self::assertFalse($tight['ok']);
        self::assertSame(1, preg_match('/needs about (\d+) MB/', $tight['reason'], $m), $tight['reason']);
        // At least 1.5x what was really spent, the same margin as the estimate sweep.
        self::assertGreaterThanOrEqual(1.5 * $free['peak'] / 1048576, (float) $m[1], "{$shape}: says it needs {$m[1]} MB, spent {$free['peak']} bytes");
    }

    // ---- memory: never a fatal error, whatever the application holds -----------

    /** @return array<string, array{string, string}> */
    public static function sweepShapesAndLimits(): array
    {
        $cases = [];
        foreach (['lists-129', 'emoji-keys', 'numeric-keys', 'objects-65', 'lone-surrogates', 'invalid-utf8', 'lone-escapes-1m', 'raw-10ffff', 'invalid-utf8-many'] as $shape) {
            foreach (['64M', '128M', '256M'] as $limit) {
                $cases["{$shape} at {$limit}"] = [$shape, $limit];
            }
        }

        return $cases;
    }

    /**
     * One hostile node and three honest ones, read again and again while the
     * application holds 2 MB more each time, up to what the limit leaves. At
     * no step may the process die. While there is room the honest nodes must be
     * agreed (the hostile one is ignored or outvoted); once there is none, the
     * answer is a clean no-answer that says it is memory, and it stays that way.
     */
    #[DataProvider('sweepShapesAndLimits')]
    public function testNoBallastLevelEverMakesTheReadDie(string $shape, string $limit): void
    {
        $steps = array_map(
            static fn (string $l): array => json_decode($l, true, 8, JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", trim($this->child('ballast_probe.php', $shape, $limit)))))
        );
        self::assertGreaterThan(10, count($steps), 'the sweep ran');

        self::assertTrue($steps[0]['ok'], 'with room to spare the honest nodes are agreed: ' . $steps[0]['reason']);
        $refused = false;
        foreach ($steps as $s) {
            if ($s['ok']) {
                self::assertFalse($refused, 'once memory runs out an honest read does not come back at a higher ballast (' . $s['ballast'] . ' MB)');
                self::assertSame('1-a', $s['rev'], 'the agreed state is the honest one, never the hostile one');
            } else {
                $refused = true;
                self::assertStringContainsString('not enough memory left to read this reply', $s['reason'], 'at ' . $s['ballast'] . ' MB');
            }
        }
    }
}
