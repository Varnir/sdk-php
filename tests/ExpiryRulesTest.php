<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\LedgerKey;
use Varnir\TransferProposal;

/**
 * The two expiry conventions, which are OPPOSITE and must never be copied
 * onto each other.
 *
 * A PROPOSAL fails CLOSED: no `expiresAt` reads as already expired. It is a
 * pre-authorised payment, and one raised before expiry existed carries no
 * honest deadline to infer - treating it as unbounded is the invoice paid
 * twice.
 *
 * An AUTHORITY fails OPEN: no `expire` means never expires. That is the
 * ENGINE's own rule, not a choice this SDK makes, and almost every key on
 * the network today has no `expire` - failing closed would report every
 * identity as locked out.
 *
 * Getting either backwards reads as "the control does nothing", which is why
 * both directions are pinned here rather than left to a comment.
 */
final class ExpiryRulesTest extends TestCase
{
    private const PAST = '2020-01-01T00:00:00Z';
    private const FUTURE = '2099-01-01T00:00:00Z';

    public function testAProposalWithNoExpiryFailsClosed(): void
    {
        $this->assertTrue(TransferProposal::hasExpired(null), 'a proposal with no expiresAt must read as expired');
        $this->assertTrue(TransferProposal::hasExpired(''), 'an empty expiresAt must read as expired');
        $this->assertTrue(TransferProposal::hasExpired('not a date'), 'an unreadable expiresAt must read as expired');
        $this->assertTrue(TransferProposal::hasExpired(self::PAST));
        $this->assertFalse(TransferProposal::hasExpired(self::FUTURE));
    }

    public function testAnAuthorityWithNoExpiryFailsOpen(): void
    {
        $this->assertFalse(LedgerKey::hasExpired(null), 'a key with no expire must read as NEVER expiring');
        $this->assertFalse(LedgerKey::hasExpired(''), 'an empty expire must read as never expiring');
        $this->assertFalse(LedgerKey::hasExpired('not a date'), 'a corrupt expire must leave the key usable');
        $this->assertTrue(LedgerKey::hasExpired(self::PAST));
        $this->assertFalse(LedgerKey::hasExpired(self::FUTURE));
    }

    /** A proposal read off a stream carries the fail-closed answer with it. */
    public function testAStreamThatIsNotAProposalReadsAsNull(): void
    {
        $this->assertNull(TransferProposal::fromStream('S1', []));
        $this->assertNull(TransferProposal::fromStream('S1', ['requiresTreasury' => false]));
        $this->assertNull(TransferProposal::fromStream('S1', ['requiresTreasury' => true, 'notFound' => true]));

        $proposal = TransferProposal::fromStream('S1', ['requiresTreasury' => true, 'umid' => 'U1']);
        $this->assertNotNull($proposal);
        $this->assertTrue($proposal->isExpired, 'a proposal carrying no expiresAt must come back expired');
    }

    /**
     * Roles are derived from the LABEL first and stake bands underneath.
     *
     * The stake fail-safes are not decoration: authorities attached before
     * the label scheme carry none, and a purely label-driven derivation
     * reports a legacy treasury or read-only key as a plain proposer -
     * understating what it can still do.
     */
    public function testRolesFallBackToStakeWhenAKeyPredatesLabels(): void
    {
        $this->assertSame('owner', LedgerKey::deriveRole(100, null));
        $this->assertSame('owner', LedgerKey::deriveRole(100, 'read'), 'stake 100 is the owner whatever the label says');
        $this->assertSame('offledger', LedgerKey::deriveRole(0, 'offledger'));
        $this->assertSame('dual', LedgerKey::deriveRole(80, 'treasury'));
        $this->assertSame('verifier', LedgerKey::deriveRole(80, 'verifier'));
        $this->assertSame('readonly', LedgerKey::deriveRole(9000, 'read'));
        $this->assertSame('readonly', LedgerKey::deriveRole(9000, null), 'the legacy read key carries stake 9000');
        $this->assertSame('dual', LedgerKey::deriveRole(80, null), 'an unlabelled stake-80 key really can move funds');
        $this->assertSame('proposer', LedgerKey::deriveRole(1, null));
    }

    /**
     * Treasury authority is keyed off ROLE, not a bare stake comparison.
     *
     * A legacy read-only key carries stake 9000, which clears any >= 80
     * test, while the contract refuses it unconditionally before the
     * confirm branch is reached. A stake-only check admits exactly the key
     * the ledger then refuses - which is how a scanner once rendered a
     * Confirm button that always failed.
     */
    public function testAReadOnlyKeyNeverHasTreasuryAuthorityDespiteItsStake(): void
    {
        $readonly = LedgerKey::fromAuthority(['public' => '0xaa', 'stake' => 9000, 'label' => 'read'], []);
        $this->assertSame(9000, $readonly->stake);
        $this->assertFalse($readonly->hasTreasuryAuthority(), 'stake 9000 cleared a >= 80 test it must not clear');
        $this->assertFalse($readonly->isOwner, 'a stake-9000 key is not the owner - the test is === 100, not >=');

        $offledger = LedgerKey::fromAuthority(['public' => '0xbb', 'stake' => 80, 'label' => 'offledger'], []);
        $this->assertFalse($offledger->hasTreasuryAuthority());

        $treasury = LedgerKey::fromAuthority(['public' => '0xcc', 'stake' => 80, 'label' => 'treasury'], []);
        $this->assertTrue($treasury->hasTreasuryAuthority());

        $proposer = LedgerKey::fromAuthority(['public' => '0xdd', 'stake' => 1], []);
        $this->assertFalse($proposer->hasTreasuryAuthority());
    }

    /** Restrictions are keyed by the authority's own hash, falling back to sha256 of the key. */
    public function testRestrictionsResolveByKeyHash(): void
    {
        $restrictions = [
            hash('sha256', '0xaa') => ['scopes' => ['invoices:create'], 'policy' => ['perTx' => '1']],
            'explicit-hash' => ['scopes' => ['webhooks:manage']],
        ];

        $byFallback = LedgerKey::fromAuthority(['public' => '0xaa', 'stake' => 1], $restrictions);
        $this->assertSame(['invoices:create'], $byFallback->scopes);
        $this->assertSame(['perTx' => '1'], $byFallback->policy);

        $byHash = LedgerKey::fromAuthority(['public' => '0xaa', 'hash' => 'explicit-hash', 'stake' => 1], $restrictions);
        $this->assertSame(['webhooks:manage'], $byHash->scopes);
        $this->assertNull($byHash->policy);
    }
}
