<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\CanonicalJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\Invoices;
use Varnir\Transactions;

/**
 * The ledger-invoice follow-ups against `invoices-followups.json`, the shared vectors generated from
 * the TypeScript SDK (generate-invoices-followups.ts; copied in by copy-vectors.sh, never edited):
 * the two umids of a signed entry, a tenancy's invoice terms, the member-signed tenancy `create`
 * bytes, and the deposit minimum a create is refused under.
 */
final class InvoiceFollowupVectorsTest extends TestCase
{
    /** Exact counts, so a regenerated or truncated file cannot silently shrink the suite. */
    private const COUNTS = ['entryUmids' => 2, 'invoiceTerms' => 9, 'tenancyCreates' => 2, 'depositMinimums' => 22];

    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        $path = __DIR__ . '/vectors/invoices-followups.json';
        self::assertFileExists($path, 'run ./copy-vectors.sh first');

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    private static function cases(string $group): iterable
    {
        $cases = self::vectors()[$group];
        self::assertCount(self::COUNTS[$group], $cases, "{$group}: every vector is driven; change the count only with the vectors");
        foreach ($cases as $case) {
            yield (string) $case['name'] => [$case];
        }
    }

    public function testEveryGroupIsDrivenAndNoneIsMissing(): void
    {
        $vectors = self::vectors();
        self::assertSame(array_keys(self::COUNTS), array_keys($vectors));
        foreach (self::COUNTS as $group => $count) {
            self::assertCount($count, $vectors[$group], $group);
        }
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function entryUmids(): iterable
    {
        return self::cases('entryUmids');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function invoiceTerms(): iterable
    {
        return self::cases('invoiceTerms');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function tenancyCreates(): iterable
    {
        return self::cases('tenancyCreates');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function depositMinimums(): iterable
    {
        return self::cases('depositMinimums');
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('entryUmids')]
    public function testTheTwoUmidsOfASignedEntry(array $case): void
    {
        $entry = Transactions::fromArray($case['entry']);
        // The bytes hashed are this SDK's own serialisation of the entry, so it must equal the vector's.
        self::assertSame($case['json'], CanonicalJson::encode($entry));
        self::assertSame($case['expected'], Invoices::entryUmidCandidates($entry));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('invoiceTerms')]
    public function testTheTermsATenancyInvoiceSnapshots(array $case): void
    {
        if (array_key_exists('error', $case)) {
            try {
                Invoices::termsFor($case['master'], $case['version'], $case['network'], $case['token']);
                self::fail('expected the ledger\'s reason');
            } catch (\InvalidArgumentException $e) {
                self::assertSame($case['error'], $e->getMessage());
            }

            return;
        }
        self::assertSame($case['expected'], Invoices::termsFor($case['master'], $case['version'], $case['network'], $case['token']));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('tenancyCreates')]
    public function testTheMemberSignedCreateBytesEqualTheVector(array $case): void
    {
        $in = $case['input'];
        $tx = Invoices::createTx(
            $in['contract'],
            $in['creator'],
            $in['wallet'],
            $in['network'],
            $in['token'],
            $in['amount'],
            $in['expires'],
            $in['namespace'],
            $case['expireAt'],
            $in['tenant'],
        );
        $tx->set('$r', CanonicalJson::object()->set('tenant', $in['tenant']['id']));
        self::assertSame($case['json'], CanonicalJson::encode($tx));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('depositMinimums')]
    public function testTheDepositMinimumACreateIsRefusedUnder(array $case): void
    {
        self::assertSame(
            $case['expected'],
            Invoices::depositMinimumProblem($case['ledgerCode'], $case['label'], $case['token'], $case['symbol'], $case['decimals'], $case['amountRaw']),
        );
    }

    public function testTheLabelsAreTheRegistrys(): void
    {
        foreach (self::vectors()['depositMinimums'] as $case) {
            self::assertSame($case['label'], \Varnir\Networks::registryEntry($case['ledgerCode'])['label'] ?? null, $case['name']);
        }
    }
}
