<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\Client;
use Varnir\SendResult;
use Varnir\TransferHold;
use Varnir\VarnirBalance;
use Varnir\VarnirException;
use Varnir\WalletCheckException;

/**
 * The RESULT vectors: what a method RETURNS or throws for scripted gateway and
 * ledger answers, and every request it made on the way
 * (`tests/vectors/results.json`, generated FROM the TypeScript reference by
 * generate-results.ts).
 *
 * requests.json pins what a method SENDS, but its recorder refuses every
 * request, so nothing after the first refused one is reached and no return
 * value is ever seen. This is the other half: the balances a stream turns into,
 * the hold a send reports, whether a speed-up released the payment, how each
 * wallet-check refusal maps to an error.
 *
 * Per case: build the client the case names, answer every GET from `reads`
 * (queue semantics: the next answer, the last one repeats; no entry = a dead
 * gateway), answer ledger submits from `ledger` in order (one past the end is a
 * dead node), call `method` with `args`, and compare the requests issued
 * (COUNT INCLUDED - they are not deduplicated: a failover walk is one request
 * per gateway, so the client here has the reference's four gateways and four
 * nodes) and the result or the error's code (plus retry, serverCode, status,
 * retryAfterMs and reasons where present). Error messages are not compared.
 */
final class ResultsVectorsTest extends TestCase
{
    private const IDENTITY = '3518a21e0e856e212dd79ab6e381d598388794c9b76f05258845fd2f07b4d256';
    private const OTHER = '9a1d4c0f7b23e8d6a5c4b3920e1f8d7c6b5a49382716f0e9d8c7b6a5948372f1';
    private const TRANSFER_CONTRACT = '088067b4445fe980865ae3c7fcf20564580abe0ca3f08bf123719c4a75611d1f';
    private const KEYS_CONTRACT = 'b6270b7200a7deefdd568a2cb174f5658af5756b021adc67a6dd7e958e8994c1';
    private const TOKEN_REGISTRY = 'cfc6d4133fbe5ea99762c7b8dd9925074b158bf3ad24dc88cd2c5113f2dc02c0';
    private const RECOVERY_CONTRACT = '23e033bbba208de4a7ce51f27a23ee299909847ff0f5f4f4eb5445c379f2ce79';
    private const PLANS_CONTRACT = '76f193e869e21934868647c20411a7bf168eda74da82e4635e677e479ec35420';
    private const PLANS_CONFIG = '838429b38548b2847e0cc8e2f574c7cff0ef3af065e9289dc928851384dc08ab';

    /** @var array<string, mixed>|null */
    private static ?array $results = null;

    /** @return array<string, mixed> */
    private static function results(): array
    {
        if (self::$results === null) {
            $path = __DIR__ . '/vectors/results.json';
            if (!is_file($path)) {
                throw new \RuntimeException("result vectors missing at {$path} - run ./copy-vectors.sh");
            }
            self::$results = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        }

        return self::$results;
    }

    /** @return iterable<string, array{0: int}> */
    public static function cases(): iterable
    {
        $cases = self::results()['cases'] ?? [];
        if ($cases === []) {
            throw new \RuntimeException('the result vectors loaded but have no cases');
        }
        foreach ($cases as $index => $case) {
            yield $case['name'] => [$index];
        }
    }

    /** Every method the result vectors cover has a driver below: a new one in the file is a failure, not silence. */
    public function testEveryRecordedMethodHasADriver(): void
    {
        $drivers = array_keys($this->drivers(new ScriptedHttp([], [], []), $this->clientFor(new ScriptedHttp([], [], []), false)));
        foreach (self::results()['cases'] as $case) {
            $this->assertContains($case['method'], $drivers, "results.json covers {$case['method']} and nothing here drives it");
        }
    }

    #[DataProvider('cases')]
    public function testTheResultAndTheRequestsMatchTheReference(int $index): void
    {
        $case = self::results()['cases'][$index];
        $http = new ScriptedHttp($this->unplaceholder($case['reads']), $this->unplaceholder($case['ledger']), $this->unplaceholder($case['posts'] ?? []));
        $client = $this->clientFor($http, ($case['client'] ?? 'default') === 'tenants');

        $created = new \ReflectionProperty(Client::class, 'createdStreamRetryDelaysMs');
        $speed = new \ReflectionProperty(Client::class, 'withdrawalSpeedRetryDelayMs');
        $savedCreated = $created->getValue();
        $savedSpeed = $speed->getValue();
        $created->setValue(null, [0, 0, 0, 0, 0]);
        $speed->setValue(null, 0);
        try {
            $this->runCase($case, $http, $client);
        } finally {
            $created->setValue(null, $savedCreated);
            $speed->setValue(null, $savedSpeed);
        }
    }

    /** @param array<string, mixed> $case */
    private function runCase(array $case, ScriptedHttp $http, Client $client): void
    {
        $driver = $this->drivers($http, $client)[$case['method']];
        $args = $this->unplaceholder($case['args']);
        $outcome = null;
        $error = null;
        // The advisory guard logs to the PHP error log when it cannot read the book; keep the run quiet.
        $log = ini_set('error_log', '/dev/null');
        try {
            $outcome = $driver(...$args);
        } catch (\Throwable $e) {
            $error = $e;
        } finally {
            ini_set('error_log', $log === false ? '' : $log);
        }

        // ---- the requests, count included -----------------------------------
        $this->assertSame(
            $this->canonical($case['requests']),
            $this->canonical($http->requests),
            "{$case['name']}: the requests issued"
        );

        // ---- the result, or the error ---------------------------------------
        if (array_key_exists('error', $case)) {
            $this->assertNotNull($error, "{$case['name']}: expected the error {$case['error']['code']} but the call returned");
            $this->assertInstanceOf(VarnirException::class, $error, "{$case['name']}: " . $error::class . ': ' . $error->getMessage());
            $this->assertSame($case['error']['code'], $error->errorCode->value, "{$case['name']}: error code ({$error->getMessage()})");
            $this->assertSame(
                $this->canonical($this->extras($case['error'])),
                $this->canonical($this->extras($this->errorFacts($error))),
                "{$case['name']}: the error's guidance"
            );

            return;
        }
        $this->assertNull($error, "{$case['name']}: the call threw " . ($error === null ? '' : $error::class . ': ' . $error->getMessage()));
        $this->assertSame($this->canonical($this->unplaceholder($case['result'])), $this->canonical($outcome), "{$case['name']}: the result");
    }

    // ---- the client under test and its drivers ---------------------------------

    private function clientFor(ScriptedHttp $http, bool $tenants): Client
    {
        $nodes = array_map(static fn (int $n): string => "https://node{$n}.test", [1, 2, 3, 4]);
        $gateways = array_map(static fn (int $n): string => "https://gate{$n}.test", [1, 2, 3, 4]);

        return Client::create(
            identity: self::IDENTITY,
            privateKey: self::results()['privateKey'],
            nodes: $nodes,
            transferContract: self::TRANSFER_CONTRACT,
            keysContract: self::KEYS_CONTRACT,
            gateways: $gateways,
            apiBaseUrl: 'https://api.test',
            tokenRegistryStream: self::TOKEN_REGISTRY,
            http: $http,
            recoveryContract: self::RECOVERY_CONTRACT,
            tenantsContract: $tenants ? self::results()['tenantsContract'] : '',
            plansContract: self::PLANS_CONTRACT,
            plansConfig: self::PLANS_CONFIG,
        );
    }

    /**
     * One driver per covered method: it takes the case's JSON arguments, in
     * order, calls the client, and returns what the reference's result looks
     * like as JSON.
     *
     * @return array<string, callable>
     */
    private function drivers(ScriptedHttp $http, Client $c): array
    {
        $hold = static fn (?TransferHold $h): ?array => $h?->toArray();
        // The reference's VarnirTransfer: what is set on it, and nothing else.
        $transfer = static function (SendResult $r): array {
            $out = ['umid' => $r->umid];
            if ($r->settledOn !== null) {
                $out['settledOn'] = $r->settledOn;
            }
            if ($r->speed !== null) {
                $out['speed'] = $r->speed->value;
            }
            if ($r->hold !== null) {
                $out['hold'] = $r->hold->toArray();
            }

            return $out;
        };

        return [
            'getBalances' => static fn () => array_map(static fn (VarnirBalance $b): array => $b->toArray(), $c->getBalances()),
            'send' => static fn (array $o) => $transfer($c->send($o['chain'], $o['to'], $o['amount'])),
            'transferOnLedger' => static fn (array $o) => $transfer($c->transferOnLedger($o['chain'], $o['to'], $o['amount'])),
            'getTransferHold' => static fn (string $id) => $hold($c->getTransferHold($id)),
            'getWithdrawalHoldSetting' => static fn () => $c->getWithdrawalHoldSetting()->toArray(),
            'speedUpTransfer' => static fn (string $id, string $code) => $c->speedUpTransfer($id, $code),
            'cancelHeldTransfer' => static fn (string $id) => $c->cancelHeldTransfer($id),
            'setWithdrawalHold' => static fn (bool $enabled) => $c->setWithdrawalHold($enabled),
            'learnKnownAddresses' => static fn (array $signs, array $options = []) => $c->learnKnownAddresses($signs, $options['ledgerTransferUmids'] ?? []),
            'waitForTransfer' => static fn (string|array $t, array $options = []) => $c->waitForTransfer($t, intervalMs: $options['intervalMs'] ?? 2000),
            'quoteWalletCheck' => static fn () => $c->quoteWalletCheck(),
            'listWalletChecks' => static fn (array $o = []) => $c->listWalletChecks($o['limit'] ?? 20, $o['cursor'] ?? null),
            'getWalletCheck' => static fn (string $id) => $c->getWalletCheck($id),
            'shareWalletCheck' => static fn (string $id) => $c->shareWalletCheck($id),
            'revokeWalletCheckShare' => static fn (string $id) => $c->revokeWalletCheckShare($id),
            'leaveTenant' => static fn (array $o = []) => $c->leaveTenant($o['tenantId'] ?? null),
        ];
    }

    // ---- comparison -------------------------------------------------------------

    /** The case's identity placeholders turned into the real identities (keys too: a read is keyed by path). */
    private function unplaceholder(mixed $value): mixed
    {
        if (is_string($value)) {
            return str_replace(['{identity}', '{other}'], [self::IDENTITY, self::OTHER], $value);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[is_string($key) ? $this->unplaceholder($key) : $key] = $this->unplaceholder($item);
            }

            return $out;
        }

        return $value;
    }

    /**
     * A value in one canonical JSON form: object keys sorted, whole floats as
     * integers, and nothing coerced - so a null is never equal to a 0 and a
     * string never to a number.
     */
    private function canonical(mixed $value): string
    {
        $walk = function (mixed $v) use (&$walk): mixed {
            if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) < 1e15) {
                return (int) $v;
            }
            if (is_array($v)) {
                $mapped = array_map($walk, $v);
                if (!array_is_list($mapped)) {
                    ksort($mapped);
                }

                return $mapped;
            }

            return $v;
        };

        return (string) json_encode($walk($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * What an exception tells a caller to DO, in the fields results.json
     * carries.
     *
     * @return array<string, mixed>
     */
    private function errorFacts(\Throwable $e): array
    {
        if (!$e instanceof WalletCheckException) {
            return [];
        }

        return [
            'retry' => $e->retry,
            'serverCode' => $e->serverCode,
            'status' => $e->status,
            'retryAfterMs' => $e->retryAfterMs,
            'reasons' => $e->reasons === [] ? null : $e->reasons,
        ];
    }

    /**
     * @param array<string, mixed> $error
     * @return array<string, mixed>
     */
    private function extras(array $error): array
    {
        $out = [];
        foreach (['retry', 'serverCode', 'status', 'retryAfterMs', 'reasons'] as $key) {
            if (($error[$key] ?? null) !== null) {
                $out[$key] = $error[$key];
            }
        }

        return $out;
    }
}
