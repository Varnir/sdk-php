<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Spec rule 8: the 8 MB byte cap does not bound the PARSED tree
 * (`1,1,1,...` is 2 bytes a value and 16 to 100 bytes decoded). Each shape runs
 * in a child PHP with a memory_limit, four nodes sending the same hostile
 * body: without the value budget the decode of 4 million values times four
 * nodes is over a gigabyte and the child dies of the limit.
 */
final class NodeReadAmplificationTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function hostileShapes(): array
    {
        return ['1,1,...' => ['ints'], '[],[],...' => ['arrays'], '{},{},...' => ['objects'], '600k tiny keys' => ['keys']];
    }

    /** @return array{ok: bool, reason: string, bytes: int, peak: int} */
    private function probe(string $shape, string $limit = '128M'): array
    {
        $cmd = [PHP_BINARY, '-d', "memory_limit={$limit}",__DIR__ . '/amplification_probe.php', $shape];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, "probe for {$shape} died (memory limit?): {$err}{$out}");
        $r = json_decode($out, true, 8, JSON_THROW_ON_ERROR);

        return $r;
    }

    #[DataProvider('hostileShapes')]
    public function testAnEightMegabyteBodyGivesNoAnswerAndBoundedMemory(string $shape): void
    {
        $r = $this->probe($shape);

        self::assertGreaterThan(5 * 1024 * 1024, $r['bytes'], 'the probe body is meant to be near the 8 MB cap');
        self::assertFalse($r['ok'], 'four nodes sending the same oversized reply must not be agreed');
        self::assertStringContainsString('reply holds more than 1000000 values', $r['reason']);
        // Loose bound: 4 x (the budget's tree + the body); the budget stops the decode, so far less is used.
        self::assertLessThan(4 * (100 * 1024 * 1024 + 8 * 1024 * 1024), $r['peak']);
        self::assertLessThan(64 * 1024 * 1024, $r['peak'], 'no decode ran, so only the body and its scan are held');
    }

    /** @return array<string, array{string}> */
    public static function inBudgetButTooBigForPhp(): array
    {
        return ['{"a":1} x 333k' => ['kobjs'], '1 x 999k' => ['ints9'], 'lone surrogates x 800k' => ['strs']];
    }

    /**
     * Under 1,000,000 values and far under the 8 MB cap, yet PHP would spend
     * 100 to 500 MB decoding them: with the plain value count alone the child
     * died of 'Allowed memory size exhausted' inside json_decode (a fatal error
     * no catch stops). They must give a clean no answer instead.
     */
    #[DataProvider('inBudgetButTooBigForPhp')]
    public function testAnInBudgetBodyPhpCannotHoldGivesACleanNoAnswerNotAFatalError(string $shape): void
    {
        $r = $this->probe($shape);

        self::assertFalse($r['ok']);
        self::assertStringContainsString('reply is too large to hold in memory', $r['reason']);
        self::assertLessThan(64 * 1024 * 1024, $r['peak']);
    }

    /** @return array<string, array{string}> */
    public static function largestReadable(): array
    {
        return ['{"a":1} x 39k' => ['kobjs-max'], '1 x 450k' => ['ints-max'], '"abcdefgh" x 190k' => ['strs-max'], '150k keys' => ['keys-max']];
    }

    /** The biggest replies that ARE decoded still fit under a 128M memory_limit and are agreed. */
    #[DataProvider('largestReadable')]
    public function testTheLargestReplyPhpDecodesFitsAndIsAgreed(string $shape): void
    {
        $r = $this->probe($shape);

        self::assertTrue($r['ok'], $r['reason']);
        self::assertLessThan(100 * 1024 * 1024, $r['peak']);
    }

    /** A reply that fits PHP's own cap but not the memory this process has left is refused before the decode, not fatal. */
    public function testALowMemoryLimitRefusesBeforeTheDecodeInsteadOfDying(): void
    {
        $r = $this->probe('kobjs-max', '32M');

        self::assertFalse($r['ok']);
        self::assertStringContainsString('not enough memory left to read this reply', $r['reason']);
    }

    public function testAnHonestStateOfTwoHundredThousandValuesIsStillAgreed(): void
    {
        $r = $this->probe('honest');

        self::assertTrue($r['ok'], $r['reason']);
        self::assertLessThan(128 * 1024 * 1024, $r['peak']);
    }
}
