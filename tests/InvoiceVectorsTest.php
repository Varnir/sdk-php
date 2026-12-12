<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\CanonicalJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\Invoices;

/**
 * The pure invoice helpers against `invoices.json`, the shared vectors generated from
 * the TypeScript SDK's `src/invoices.ts` (copied in by copy-vectors.sh, never edited): the
 * signed bytes must equal the vector's `json` string, key order and escaping included.
 */
final class InvoiceVectorsTest extends TestCase
{
    public function testOpenOfKeepsAReservedEntryPastItsExpiryAndNamesTheHold(): void
    {
        $hold = str_repeat('d', 64);
        $k = static fn (string $a): string => Invoices::indexKey('TRX-NILE', '#native', $a);
        $wallet = ['openInvoices' => [
            $k('100') => ['invoiceId' => 'a', 'expires' => 2000, 'reserved' => $hold],
            $k('101') => ['invoiceId' => 'b', 'expires' => 2000],
            $k('102') => ['invoiceId' => 'c', 'expires' => 5000],
        ]];
        self::assertSame([
            ['key' => $k('100'), 'invoiceId' => 'a', 'expires' => 2000, 'reserved' => $hold],
            ['key' => $k('102'), 'invoiceId' => 'c', 'expires' => 5000],
        ], Invoices::openOf($wallet, 3000));
        self::assertCount(3, Invoices::openOf($wallet, 1000));
    }

    /** Exact counts, so a regenerated or truncated file cannot silently shrink the suite. */
    private const COUNTS = ['ids' => 3, 'indexKeys' => 11, 'nextFree' => 16, 'creates' => 3, 'cancels' => 1, 'refusals' => 8];

    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        $path = __DIR__ . '/vectors/invoices.json';
        self::assertFileExists($path, 'run ./copy-vectors.sh first');

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    private static function cases(string $group): iterable
    {
        $cases = self::vectors()[$group];
        self::assertCount(self::COUNTS[$group], $cases, "{$group}: every vector is driven; change the count only with the vectors");
        foreach ($cases as $case) {
            yield (string) ($case['name'] ?? $case['message'] ?? $case['umid'] ?? json_encode($case)) => [$case];
        }
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function ids(): iterable
    {
        return self::cases('ids');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function indexKeys(): iterable
    {
        return self::cases('indexKeys');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function nextFree(): iterable
    {
        return self::cases('nextFree');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function creates(): iterable
    {
        return self::cases('creates');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function cancels(): iterable
    {
        return self::cases('cancels');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function refusals(): iterable
    {
        return self::cases('refusals');
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('ids')]
    public function testInvoiceIdOfAUmid(array $case): void
    {
        self::assertSame($case['expected'], Invoices::idOf($case['umid']));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('indexKeys')]
    public function testIndexKey(array $case): void
    {
        self::assertSame($case['expected'], Invoices::indexKey($case['network'], $case['token'] ?? null, $case['amount']));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('nextFree')]
    public function testNextFreeAmount(array $case): void
    {
        self::assertSame(
            $case['expected'],
            Invoices::nextFreeAmount($case['wallet'], $case['network'], $case['token'] ?? null, $case['amount'], $case['now']),
        );
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('creates')]
    public function testCreateTxBytesEqualTheVector(array $case): void
    {
        $in = $case['input'];
        $tx = Invoices::createTx(
            $in['contract'],
            $in['creator'],
            $in['wallet'],
            $in['network'],
            $in['token'] ?? '#native',
            $in['amount'],
            $in['expires'],
            $in['namespace'],
            $case['expireAt'],
        );
        self::assertSame($case['json'], CanonicalJson::encode($tx));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('cancels')]
    public function testCancelTxBytesEqualTheVector(array $case): void
    {
        $in = $case['input'];
        $tx = Invoices::cancelTx($in['contract'], $in['creator'], $in['invoice'], $in['wallet'], $in['namespace'], $case['expireAt']);
        self::assertSame($case['json'], CanonicalJson::encode($tx));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('refusals')]
    public function testTheNumberAClashRefusalNames(array $case): void
    {
        self::assertSame($case['expected'], Invoices::parseAmountTaken($case['message']));
    }

    public function testATokenIsCaseFoldedOnlyWhenItIsWholeHex(): void
    {
        self::assertSame("0xAB\n", Invoices::token("0xAB\n"), 'the whole string is matched, a trailing newline is not hex');
        self::assertSame('0xab', Invoices::token('0xAB'));
        self::assertSame('#native', Invoices::token(null));
        self::assertSame('TXyz', Invoices::token('TXyz'));
    }

    public function testTheAmountsOf2Pow128AreExactStrings(): void
    {
        $max = '340282366920938463463374607431768211455';
        $key = Invoices::indexKey('TRX-NILE', '#native', $max);
        $wallet = ['openInvoices' => [$key => ['invoiceId' => 'i', 'expires' => 10]]];
        self::assertSame('340282366920938463463374607431768211456', Invoices::nextFreeAmount($wallet, 'TRX-NILE', '#native', $max, 1));
    }
}
