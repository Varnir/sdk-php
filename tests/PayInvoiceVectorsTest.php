<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\CanonicalJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\Invoices;

/**
 * Paying a ledger invoice from a balance against `pay-invoice.json`, the shared vectors generated
 * from the TypeScript SDK (copied in by copy-vectors.sh, never edited; see
 * the Python SDK's tests/vectors/README-pay-invoice.md). The built bytes must equal the vector's
 * `json`; the refusals, their messages and the fields must match exactly.
 */
final class PayInvoiceVectorsTest extends TestCase
{
    /** Exact counts, so a regenerated or truncated file cannot silently shrink the suite. */
    private const COUNTS = ['builds' => 3, 'checks' => 41];

    /** @return iterable<string, array{0: array<string, mixed>}> */
    private static function cases(string $group): iterable
    {
        $path = __DIR__ . '/vectors/pay-invoice.json';
        self::assertFileExists($path, 'run ./copy-vectors.sh first');
        $cases = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)[$group];
        self::assertCount(self::COUNTS[$group], $cases, "{$group}: every vector is driven; change the count only with the vectors");
        foreach ($cases as $case) {
            yield (string) $case['name'] => [$case];
        }
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function builds(): iterable
    {
        return self::cases('builds');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function checks(): iterable
    {
        return self::cases('checks');
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('builds')]
    public function testPayTxBytesEqualTheVector(array $case): void
    {
        $in = $case['input'];
        $tx = Invoices::payTx(
            $in['contract'],
            $in['payer'],
            $in['invoice'],
            $in['wallet'],
            $in['creator'],
            $in['network'],
            $in['token'],
            $in['amount'],
            $in['namespace'],
            $case['expireAt'],
        );
        self::assertSame($case['json'], CanonicalJson::encode($tx));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('checks')]
    public function testRefusals(array $case): void
    {
        $problem = Invoices::payDocProblem($case['invoiceId'], $case['payer'], $case['invoice'], $case['now']);
        if (isset($problem['error'])) {
            self::assertSame($case['expected'], $problem['error']);
            self::assertNull($case['expectedFields']);

            return;
        }
        $fields = $problem['fields'];
        self::assertSame($case['expectedFields'], array_intersect_key($fields, array_flip(['wallet', 'creator', 'network', 'token', 'amount'])));
        self::assertSame($case['expected'], Invoices::payFundsProblem($case['invoiceId'], $fields, $case['wallet'], $case['payerDoc']));
    }
}
