<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\Integers;
use Varnir\VarnirException;

/**
 * The arithmetic the order maths rests on.
 *
 * This is the one place this SDK implements something upstream does not, and
 * it exists because the values are too big for PHP: 10 ETH in wei is past
 * PHP_INT_MAX before any multiplication, and the fill rule multiplies two
 * such amounts. There is no bcmath and no gmp in the builds this package
 * supports, so it is digits by hand - and hand-written arithmetic on the
 * money path is worth checking against something that is not itself.
 */
final class IntegersTest extends TestCase
{
    /**
     * Cross-checked against PHP's own 64-bit integers over random inputs
     * small enough for both. A hand-rolled algorithm agreeing with itself
     * proves nothing; this is the same argument as the golden vectors, one
     * scale down.
     */
    public function testItAgreesWithNativeArithmeticWhereNativeStillWorks(): void
    {
        mt_srand(20260921); // deterministic, so a failure is reproducible
        for ($i = 0; $i < 500; $i++) {
            $a = (string) mt_rand(0, 99999999);
            $b = (string) mt_rand(1, 999999);

            $this->assertSame((string) ((int) $a + (int) $b), Integers::add($a, $b), "add {$a} {$b}");
            $this->assertSame((string) ((int) $a * (int) $b), Integers::mul($a, $b), "mul {$a} {$b}");
            $this->assertSame((string) intdiv((int) $a, (int) $b), Integers::div($a, $b), "div {$a} {$b}");
            $this->assertSame((string) ((int) $a % (int) $b), Integers::mod($a, $b), "mod {$a} {$b}");
            $this->assertSame((int) $a <=> (int) $b, Integers::cmp($a, $b), "cmp {$a} {$b}");
            if ((int) $a >= (int) $b) {
                $this->assertSame((string) ((int) $a - (int) $b), Integers::sub($a, $b), "sub {$a} {$b}");
            }
        }
    }

    /**
     * Past 2^63, where a native integer silently becomes a float and the
     * rounding error is whole tokens.
     */
    public function testItIsExactWellPastWhatAnIntegerHolds(): void
    {
        $this->assertSame(
            '121932631137021795226185032733622923332237463801111263526900',
            Integers::mul('123456789012345678901234567890', '987654321098765432109876543210'),
        );
        // 10 ETH in wei, doubled - the first amount PHP_INT_MAX cannot hold.
        $this->assertSame('20000000000000000000', Integers::add('10000000000000000000', '10000000000000000000'));
        $this->assertSame(1, Integers::cmp('10000000000000000001', '10000000000000000000'));
        $this->assertSame('1', Integers::sub('10000000000000000001', '10000000000000000000'));
    }

    /** The carry out of an inner multiply round can exceed one digit. */
    public function testALargeCarryPropagatesRatherThanBeingDropped(): void
    {
        $this->assertSame(
            '98765432098765432098765432001111111111234567901234567900123456790',
            Integers::mul('999999999999999999999999999', '98765432098765432098765432099876543210'),
        );
        $this->assertSame(
            '12193263113702179522618381340768862978204773814967266',
            Integers::mul('99999999999999999999999', '121932631137021795226185032734'),
        );
    }

    /** The step size a dust-free partial fill is built from. */
    public function testGcdAndTheFillStep(): void
    {
        $this->assertSame('750000', Integers::gcd('1500000', '2250000'));
        $this->assertSame('1', Integers::gcd('7', '1500000'));
        $this->assertSame('1500000', Integers::gcd('1500000', '0'));
    }

    /** A malformed amount is refused, never coerced - the reference treats one as no evidence at all. */
    public function testAMalformedAmountIsRefusedRatherThanCoerced(): void
    {
        foreach (['', ' ', '1.5', '-1', '0x10', '1e9', 'abc'] as $bad) {
            try {
                Integers::add($bad, '1');
                $this->fail("\"{$bad}\" was accepted as a smallest-unit integer");
            } catch (VarnirException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testANegativeResultIsRefusedRatherThanWrappingRound(): void
    {
        $this->expectException(VarnirException::class);
        Integers::sub('1', '2');
    }

    public function testDivisionByZeroIsRefused(): void
    {
        $this->expectException(VarnirException::class);
        Integers::div('1', '0');
    }

    /** Leading zeros are a real input shape, and must not change the value. */
    public function testLeadingZerosAreNormalisedAway(): void
    {
        $this->assertSame(0, Integers::cmp('007', '7'));
        $this->assertSame('7', Integers::add('007', '0'));
        $this->assertTrue(Integers::isZero('0000'));
    }
}
