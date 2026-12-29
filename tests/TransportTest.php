<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Activeledger\CanonicalJson;
use PHPUnit\Framework\TestCase;
use Varnir\ErrorCode;
use Varnir\Errors;
use Varnir\Transport;
use Varnir\VarnirException;

/** A transport with the network replaced, so the rules can be tested offline. */
final class FakeTransport extends Transport
{
    public ?string $sentBody = null;

    /** @param list<string> $responses one per node, null meaning "did not answer" */
    public function __construct(private array $responses)
    {
        parent::__construct(array_fill(0, count($responses), 'http://node.invalid'));
    }

    protected function request(string $method, string $url, ?string $body, array $headers = []): ?string
    {
        $this->sentBody = $body;

        return array_shift($this->responses) ?: null;
    }
}

final class TransportTest extends TestCase
{
    /**
     * The most important test in this package.
     *
     * `$summary.errors` can be non-empty on a transaction that committed - a
     * node that voted late or disagreed and lost still lands there. An SDK
     * reading it as the failure test reports a successful payment as failed,
     * and the caller's natural next move is to send it again. This asserts
     * the money case: commit > 0 WITH errors present is a SUCCESS.
     */
    public function testCommitDecidesSuccessNotErrors(): void
    {
        $t = new FakeTransport(['{"$summary":{"commit":1,"errors":["node 3 voted late"]},"$umid":"UMID-OK"}']);

        $umid = $t->submit(CanonicalJson::object()->set('x', 1));

        $this->assertSame('UMID-OK', $umid, 'a committed transaction was reported as failed - the double-send bug');
    }

    public function testNoCommitIsARejectionCarryingTheReason(): void
    {
        $t = new FakeTransport(['{"$summary":{"commit":0,"errors":["Vote Failure - \"POLICY_PER_TX_EXCEEDED\""]}}']);

        try {
            $t->submit(CanonicalJson::object()->set('x', 1));
            $this->fail('a transaction that committed nothing was reported as success');
        } catch (VarnirException $e) {
            $this->assertSame(ErrorCode::PolicyPerTxExceeded, $e->errorCode);
            $this->assertTrue($e->isPolicy(), 'a spend-policy refusal is not flagged as one');
        }
    }

    /** A dead node must not look like a rejected transaction. */
    public function testAnUnreachableNodeIsNotARejection(): void
    {
        $t = new FakeTransport(['']);

        try {
            $t->submit(CanonicalJson::object()->set('x', 1));
            $this->fail('expected a transport failure');
        } catch (VarnirException $e) {
            $this->assertSame(ErrorCode::NodeUnreachable, $e->errorCode);
            $this->assertFalse($e->retryable, 'it may have committed, and calling again signs a new transaction');
        }
    }

    /** Failover: the first node being down must not decide the outcome. */
    public function testItWalksToTheNextNode(): void
    {
        $t = new FakeTransport(['', '{"$summary":{"commit":1,"errors":[]},"$umid":"UMID-SECOND"}']);

        $this->assertSame('UMID-SECOND', $t->submit(CanonicalJson::object()->set('x', 1)));
    }

    /**
     * The envelope must go out as canonical JSON, not json_encode.
     *
     * The Go port shipped this wrong for an afternoon: its standard encoder
     * returned "{}" for the equivalent ordered type, so every transaction
     * would have been submitted empty. The transport tests there passed
     * because they only checked the RESPONSE. This one checks what was SENT.
     */
    public function testTheEnvelopeIsActuallySerialised(): void
    {
        $t = new FakeTransport(['{"$summary":{"commit":1,"errors":[]},"$umid":"U"}']);
        $t->submit(CanonicalJson::object()->set('$tx', CanonicalJson::object()->set('amount', '1500000')));

        $this->assertNotSame('{}', $t->sentBody, 'the envelope serialised to an empty object');
        $this->assertStringContainsString('"amount":"1500000"', (string) $t->sentBody);
    }

    /**
     * The classifier's ORDER is load-bearing; these are the orderings paid
     * for in the other ports.
     */
    public function testClassifierOrderingConstraints(): void
    {
        $cases = [
            ['Approval mismatched', ErrorCode::TreasuryGated,
                'must beat ALREADY_SETTLED - an authority problem, not a settled state'],
            ['Signature Expired', ErrorCode::Expired,
                'must beat NOT_OWNER - the key IS theirs; they must re-date, not re-provision'],
            ['Balance to low', ErrorCode::InsufficientBalance,
                "the contract's own typo, matched as written"],
            ['Stream name exists', ErrorCode::AlreadySettled,
                'onboard is idempotent - an existing stream is a success'],
            ['Vote Failure - "POLICY_COSIGN_REQUIRED"', ErrorCode::PolicyCosignRequired,
                'policy codes arrive verbatim'],
            ['something nobody has seen', ErrorCode::ContractRejected,
                'unrecognised must be the honest fallback, not a guess'],
        ];

        foreach ($cases as [$message, $want, $why]) {
            $this->assertSame($want, Errors::classifyRejection($message), "{$message} — {$why}");
        }
    }
}
