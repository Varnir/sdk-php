<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Varnir\Client;
use Varnir\ErrorCode;
use Varnir\HttpClient;
use Varnir\Keys;
use Varnir\OrderLeg;
use Varnir\VarnirException;

/** Answers every read with an empty document and loses every POST. */
final class LostPosts implements HttpClient
{
    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        return $method === 'GET' ? '{}' : null;
    }
}

/** node0 refuses the order; node1 gives $second (null: no answer). */
final class MixedOrderAnswers implements HttpClient
{
    /** @var list<array<string, mixed>> the transactions sent, answered with $ledger */
    public array $transactions = [];

    /** @var list<string> the signature of every order posted */
    public array $posted = [];

    public function __construct(private readonly string $refusal, private readonly ?string $second, private readonly string $ledger = '{}')
    {
    }

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        if ($method === 'GET') {
            return '{}';
        }
        $sent = json_decode((string) $body, true);
        if (isset($sent['$tx'])) {
            $this->transactions[] = $sent['$tx'];

            return $this->ledger;
        }
        $this->posted[] = $sent['sig'];

        return str_starts_with($url, 'http://node0.') ? $this->refusal : $this->second;
    }
}

/**
 * `retryable` when nobody answers. A read is safe to call again. A submitted
 * write is not: a node may have committed it and lost the reply, and calling
 * again signs a NEW transaction, which can pay twice. The code stays
 * NODE_UNREACHABLE either way. The calls whose repeat the SDK makes safe
 * itself (onboard, leaveTenant, createInvoice with a retry token) stay
 * retryable.
 */
final class UnansweredWriteTest extends TestCase
{
    private const OTHER = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

    private static function client(HttpClient $http = new LostPosts()): Client
    {
        $pair = Keys::generateKey();

        return Client::create(
            identity: $pair->identity(),
            privateKey: $pair->privateKey,
            nodes: ['http://node0.invalid', 'http://node1.invalid'],
            swapContract: 'swapcontract',
            tenantsContract: 'tenantscontract',
            apiBaseUrl: 'http://api.invalid',
            http: $http,
        );
    }

    /** @return iterable<string, array{callable(): mixed, bool}> */
    public static function writes(): iterable
    {
        yield 'cancelOrder' => [static fn () => self::client()->cancelOrder(self::OTHER), false];
        yield 'fillOrder' => [static function () {
            $order = self::client()->createOrder(new OrderLeg('sep', '1'), new OrderLeg('niles', '1'), 9999999999999);

            return self::client()->fillOrder($order);
        }, false];
        yield 'postOrder' => [static fn () => self::client()->postOrder(
            self::client()->createOrder(new OrderLeg('sep', '1'), new OrderLeg('niles', '1'), 9999999999999),
        ), false];
        yield 'createScannerInvoice' => [static fn () => self::client()->createScannerInvoice([self::OTHER], 'x', '1'), false];
        yield 'leaveTenant' => [static fn () => self::client()->leaveTenant(), true];
        yield 'onboard' => [static fn () => Client::onboard(
            Keys::generateKey()->privateKey,
            ['http://node0.invalid', 'http://node1.invalid'],
            'onboardcontract',
            http: new LostPosts(),
        ), true];
    }

    /** @param callable(): mixed $call */
    #[DataProvider('writes')]
    public function testOnlyACallThatIsSafeToRepeatIsRetryable(callable $call, bool $retryable): void
    {
        try {
            $call();
            self::fail('expected a VarnirException');
        } catch (VarnirException $e) {
            self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode, $e->getMessage());
            self::assertSame($retryable, $e->retryable);
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function mixedAnswers(): iterable
    {
        $refusals = [
            'a refusal' => '{"status":"fail","error":"Malformed order"}',
            'a plan cap' => '{"status":"fail","code":"plan_limit","limit":"openOrders","planId":"free","count":5,"cap":5}',
            'an approval refusal' => '{"status":"fail","code":"APPROVAL_REQUIRED","error":"Order needs approval"}',
        ];
        foreach ($refusals as $name => $refusal) {
            yield "{$name} and no answer" => [$refusal, null];
            yield "{$name} and a proxy's error page" => [$refusal, '<html>bad gateway</html>'];
            yield "{$name} and a JSON error" => [$refusal, '{"error":"upstream"}'];
        }
    }

    /** The gateway that did not answer may have booked the order, so the other one's refusal does not settle it. */
    #[DataProvider('mixedAnswers')]
    public function testARefusalAndAnUnansweredGatewayIsAnUnknownOutcome(string $refusal, ?string $second): void
    {
        $order = self::client()->createOrder(new OrderLeg('sep', '1'), new OrderLeg('niles', '1'), 9999999999999);
        try {
            self::client(new MixedOrderAnswers($refusal, $second))->postOrder($order);
            self::fail('expected a VarnirException');
        } catch (VarnirException $e) {
            self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode, $e->getMessage());
            self::assertFalse($e->retryable);
            self::assertStringContainsString('may be resting', $e->getMessage());
            // The plan cap and the approval gate stay visible, without deciding the outcome.
            $named = $e->getPrevious();
            self::assertSame(
                match (true) {
                    str_contains($refusal, 'plan_limit') => ErrorCode::PlanLimit,
                    str_contains($refusal, 'APPROVAL_REQUIRED') => ErrorCode::TreasuryGated,
                    default => null,
                },
                $named instanceof VarnirException ? $named->errorCode : null,
            );
        }
    }

    /** The proposal names the same order; a refused one leaves the outcome unknown. */
    public function testAnOrderOneGatewayGatesAndAnotherLosesIsProposed(): void
    {
        $gate = '{"status":"fail","code":"APPROVAL_REQUIRED","error":"Order needs approval"}';
        $http = new MixedOrderAnswers($gate, null, '{"$umid":"U","$summary":{"commit":1},"$responses":[{"proposal":"PROP1"}]}');
        $placed = self::client($http)->placeOrder(new OrderLeg('sep', '1'), new OrderLeg('niles', '1'), 9999999999999);
        self::assertSame('PROP1', $placed->proposal);
        self::assertCount(1, $http->transactions);
        self::assertSame('proposeOrder', $http->transactions[0]['$entry']);
        self::assertSame($http->posted[0], $http->transactions[0]['$i']['maker']['sig']);

        $refused = new MixedOrderAnswers($gate, null, '{"$umid":"U","$summary":{"commit":0,"errors":["Order already filled or cancelled"]}}');
        try {
            self::client($refused)->placeOrder(new OrderLeg('sep', '1'), new OrderLeg('niles', '1'), 9999999999999);
            self::fail('expected a VarnirException');
        } catch (VarnirException $e) {
            self::assertSame(ErrorCode::NodeUnreachable, $e->errorCode, $e->getMessage());
            self::assertStringContainsString('may be resting', $e->getMessage());
        }
    }
}
