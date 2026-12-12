<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\CanonicalJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\InvoiceTenancy;
use Varnir\Invoices;

/**
 * Paying a TENANCY invoice, or paying as a tenancy member, against `pay-invoice-tenancy.json`: the shared
 * vectors generated from the TypeScript SDK (copied in by copy-vectors.sh, never edited; see
 * the Python SDK's tests/vectors/README-pay-invoice.md). The built bytes must equal the vector's
 * `json`; the refusals, their messages and the fields must match exactly. `pay-invoice.json` (3 builds,
 * 41 checks) is still pinned by PayInvoiceVectorsTest.
 */
final class PayInvoiceTenancyVectorsTest extends TestCase
{
    /** Exact counts, so a regenerated or truncated file cannot silently shrink the suite. */
    private const COUNTS = [
        'builds' => 5,
        'docChecks' => 9,
        'funds' => 4,
        'payerTenancy' => 20,
        'memberHere' => 5,
        'approvals' => 18,
        'creatorShard' => 8,
        'unpriceable' => 12,
    ];

    /** @return iterable<string, array{0: array<string, mixed>}> */
    private static function cases(string $group): iterable
    {
        $path = __DIR__ . '/vectors/pay-invoice-tenancy.json';
        self::assertFileExists($path, 'run ./copy-vectors.sh first');
        $all = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(array_keys(self::COUNTS), array_keys($all), 'every group of the file is driven');
        $cases = $all[$group];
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
    public static function docChecks(): iterable
    {
        return self::cases('docChecks');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function funds(): iterable
    {
        return self::cases('funds');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function payerTenancy(): iterable
    {
        return self::cases('payerTenancy');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function memberHere(): iterable
    {
        return self::cases('memberHere');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function approvals(): iterable
    {
        return self::cases('approvals');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function creatorShard(): iterable
    {
        return self::cases('creatorShard');
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function unpriceable(): iterable
    {
        return self::cases('unpriceable');
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('builds')]
    public function testBuildsEqualTheVector(array $case): void
    {
        $in = $case['input'];
        if (!isset($in['tenantId'])) {
            $tx = Invoices::payTx(
                $in['contract'], $in['payer'], $in['invoice'], $in['wallet'], $in['creator'], $in['network'],
                $in['token'], $in['amount'], $in['namespace'], $case['expireAt'], $in['invoiceTenant'] ?? null,
            );
        } else {
            $built = Invoices::memberPayTx(
                $in['contract'], $in['payer'], $in['invoice'], $in['wallet'], $in['creator'], $in['network'],
                $in['token'], $in['amount'], $in['namespace'], $in['tenantId'], $in['master'], $in['parent'] ?? null,
                $in['payerState'], $case['expireAt'], $case['now'], $in['invoiceTenant'] ?? null,
            );
            $tx = $built->tx;
            self::assertSame($case['payerFee'], $built->quote['fee']);
            self::assertSame($case['payerShard'], $built->shardId);
            self::assertSame($case['entryLabel'], $built->entryLabel);
        }
        // The key order IS the signed bytes.
        self::assertSame($case['json'], CanonicalJson::encode($tx));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('docChecks')]
    public function testDocChecks(array $case): void
    {
        $problem = Invoices::payDocProblem($case['invoiceId'], $case['payer'], $case['invoice'], $case['now'], true);
        if ($case['expected'] !== null) {
            self::assertSame(['error' => $case['expected']], $problem);
            self::assertNull($case['expectedFields']);

            return;
        }
        self::assertSame($case['expectedFields'], array_intersect_key($problem['fields'], $case['expectedFields']));
        // Without the tenancy option a tenancy invoice is still refused (the form the hub-only callers use).
        $hubOnly = Invoices::payDocProblem($case['invoiceId'], $case['payer'], $case['invoice'], $case['now']);
        if ($case['expectedFields']['kind'] === 'hub') {
            self::assertArrayHasKey('fields', $hubOnly);
        } else {
            self::assertSame('VALIDATION', $hubOnly['error']['code']);
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('funds')]
    public function testFunds(array $case): void
    {
        self::assertSame(
            $case['expected'],
            Invoices::payFundsProblem($case['invoiceId'], $case['fields'], $case['wallet'], $case['payerDoc'], $case['payerFee']),
        );
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('payerTenancy')]
    public function testPayerTenancy(array $case): void
    {
        $given = array_key_exists('recordMaster', $case);
        $got = Invoices::payPayerTenancy($case['invoice'], $case['payer'], $case['payerDoc'], $case['at'], $case['named'], $given, $given ? $case['recordMaster'] : null);
        self::assertSame($case['expected'], $got);
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('memberHere')]
    public function testMemberHere(array $case): void
    {
        self::assertSame($case['expected'], Invoices::payMemberHereProblem($case['payerDoc'], $case['at']));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('approvals')]
    public function testApprovals(array $case): void
    {
        self::assertSame(
            $case['expected'],
            Invoices::payApprovalProblem($case['payerDoc'], $case['key'], $case['give'], $case['tagged'], $case['tenancyInvoice']),
        );
    }

    public function testAnEmptyPolicyObjectIsStillAPolicyForATaggedPayment(): void
    {
        $give = ['network' => 'n', 'token' => 't', 'amount' => '1'];
        $viaKey = Invoices::payApprovalProblem([], ['hash' => 'h1', 'stake' => 100, 'policy' => new \stdClass()], $give, true, false);
        $viaRestriction = Invoices::payApprovalProblem(['restrictions' => ['h1' => ['policy' => new \stdClass()]]], ['hash' => 'h1', 'stake' => 100, 'policy' => null], $give, true, false);
        foreach ([$viaKey, $viaRestriction] as $got) {
            self::assertSame('VALIDATION', $got['code']);
            self::assertStringContainsString('a key with a spending policy cannot send a payment tagged', $got['message']);
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('creatorShard')]
    public function testCreatorShard(array $case): void
    {
        $streams = $case['streams'];
        try {
            $got = ['id' => InvoiceTenancy::creatorShard($case['tenantId'], $case['creator'], static fn (string $id): mixed => $streams[$id] ?? null)['id']];
        } catch (\RuntimeException $e) {
            $got = ['error' => $e->getMessage()];
        }
        self::assertSame($case['expected'], $got);
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('unpriceable')]
    public function testUnpriceable(array $case): void
    {
        self::assertSame($case['expected'], InvoiceTenancy::unpriceable($case['state'], $case['tenantId'], $case['now']));
    }
}
