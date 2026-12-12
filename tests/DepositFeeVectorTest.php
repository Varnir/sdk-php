<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\TenantTag;

/**
 * Cross-language conformance for the tenant deposit fee.
 *
 * `tests/vectors/deposit-fee.json` is generated FROM `@varnir/chain-client` by
 * `generate-deposit-fee.ts` and copied in by
 * `copy-vectors.sh`.
 */
final class DepositFeeVectorTest extends TestCase
{
    /** @return array{quotes: list<array<string, mixed>>, charged: list<array<string, mixed>>, parses: list<array<string, mixed>>} */
    private static function vectors(): array
    {
        $path = __DIR__ . '/vectors/deposit-fee.json';
        $raw = @file_get_contents($path);
        self::assertNotFalse($raw, "missing {$path} - run copy-vectors.sh first");

        return json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    private static function group(string $name, int $count): iterable
    {
        $cases = self::vectors()[$name];
        self::assertCount($count, $cases, 'every vector is driven: change the count only with the vectors');
        foreach ($cases as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function quotes(): iterable
    {
        return self::group('quotes', 33);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function charged(): iterable
    {
        return self::group('charged', 43);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function parses(): iterable
    {
        return self::group('parses', 32);
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('quotes')]
    public function testQuote(array $case): void
    {
        if (is_array($case['expected'])) {
            $this->expectException(\InvalidArgumentException::class);
        }
        $got = TenantTag::quoteDepositFee($case['rule'], $case['assetKey'], $case['amount'], $case['first']);
        self::assertSame($case['expected'], $got);
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('charged')]
    public function testCharged(array $case): void
    {
        $got = TenantTag::depositFeeCharged($case['wallet'], $case['current'], is_array($case['ceiling']) ? $case['ceiling'] : null, $case['assetKey'], $case['amount']);
        self::assertSame($case['expected'], $got);
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('parses')]
    public function testParse(array $case): void
    {
        self::assertSame($case['expected'], TenantTag::parseDepositFeeRule($case['state']));
    }
}
