<?php

declare(strict_types=1);

namespace Varnir;

/**
 * One authority attached to an identity, as the ledger stores it.
 */
final class LedgerKey
{
    /** Stake >= 80 is what Varnir.CryptoTransfer gates a co-sign confirm on. */
    public const TREASURY_STAKE = 80;

    public function __construct(
        /** The UNTAGGED public key, exactly as the ledger stores it. */
        public readonly string $publicKey,
        public readonly string $type,
        public readonly int $stake,
        public readonly ?string $label,
        public readonly ?string $umid,
        /** owner | dual | verifier | readonly | offledger | proposer */
        public readonly string $role,
        public readonly bool $isOwner,
        /** Off-ledger REST scopes from this key's restrictions. @var list<string> */
        public readonly array $scopes,
        /** On-ledger spend policy from this key's restrictions, or null. @var array<string, mixed>|null */
        public readonly ?array $policy,
        /** NULL MEANS NEVER EXPIRES - read isExpired before treating it as anything else. */
        public readonly ?string $expire,
        public readonly bool $isExpired,
    ) {
    }

    /**
     * @param array<string, mixed> $authority one entry from the meta doc
     * @param array<string, mixed> $restrictions the stream's restrictions map, keyed by key hash
     */
    public static function fromAuthority(array $authority, array $restrictions): self
    {
        $publicKey = (string) ($authority['public'] ?? '');
        $stake = is_int($authority['stake'] ?? null) ? $authority['stake'] : 0;
        $label = is_string($authority['label'] ?? null) && $authority['label'] !== ''
            ? $authority['label']
            : null;
        $umid = is_string($authority['umid'] ?? null) && $authority['umid'] !== '' && $authority['umid'] !== $publicKey
            ? $authority['umid']
            : null;
        $restriction = $restrictions[self::hashOf($authority)] ?? [];
        $expire = is_string($authority['expire'] ?? null) && $authority['expire'] !== ''
            ? $authority['expire']
            : null;

        return new self(
            $publicKey,
            is_string($authority['type'] ?? null) ? $authority['type'] : 'unknown',
            $stake,
            $label,
            $umid,
            self::deriveRole($stake, $label),
            // EXACTLY 100, never >=. Varnir.Keys' own vote() tests
            // `authority.stake === 100`, and the contract deliberately
            // writes the customer-service read role at stake 9000 - so a
            // >= comparison would call every read-only key the owner.
            $stake === 100,
            is_array($restriction['scopes'] ?? null) ? array_values($restriction['scopes']) : [],
            is_array($restriction['policy'] ?? null) ? $restriction['policy'] : null,
            $expire,
            self::hasExpired($expire),
        );
    }

    /**
     * The key hash restrictions are written under.
     *
     * Prefers the authority's own `hash` - real ledger authorities carry one
     * and Varnir.Keys already keys signatures on it - and falls back to
     * sha256 of the public key, which is what ActiveCrypto's default hash
     * produces. Live-verified equal on testnet, so the two paths resolve to
     * the same slot.
     *
     * @param array<string, mixed> $authority
     */
    public static function hashOf(array $authority): string
    {
        if (is_string($authority['hash'] ?? null) && $authority['hash'] !== '') {
            return $authority['hash'];
        }

        return hash('sha256', (string) ($authority['public'] ?? ''));
    }

    /**
     * A key's role: label first, stake bands underneath as a fail-safe.
     *
     * Authorities attached before the label scheme carry no label, so a
     * purely label-driven derivation would report a legacy treasury
     * (stake 80) or read-only (stake 9000) key as a plain non-signing
     * proposer - understating what it can still do.
     */
    public static function deriveRole(int $stake, ?string $label): string
    {
        if ($stake === 100) {
            return 'owner';
        }

        return match ($label) {
            'offledger' => 'offledger',
            'treasury' => 'dual',
            'verifier' => 'verifier',
            'read' => 'readonly',
            // The legacy read key, and the co-sign threshold the contract
            // still gates on. An unlabelled stake-80 key really can move
            // funds; it reads as 'dual' rather than 'verifier' because
            // without a label nothing narrows it to confirm-only.
            default => $stake >= 9000 ? 'readonly' : ($stake >= self::TREASURY_STAKE ? 'dual' : 'proposer'),
        };
    }

    /**
     * Whether this key could CONFIRM a treasury proposal.
     *
     * Keyed off ROLE, not a bare stake comparison: a legacy read-only key
     * still carries stake 9000, which is >= 80, and Varnir.CryptoTransfer's
     * vote() refuses a read-only or off-ledger key unconditionally before
     * the confirm branch is ever reached. A stake-only check admits exactly
     * the key the ledger then refuses - which is how a scanner once rendered
     * a Confirm button that always failed.
     */
    public function hasTreasuryAuthority(): bool
    {
        return $this->stake >= self::TREASURY_STAKE
            && $this->role !== 'readonly'
            && $this->role !== 'offledger';
    }

    /**
     * FAILS OPEN: an authority with no `expire` NEVER EXPIRES, and an
     * unparseable one leaves the key usable.
     *
     * A transcription of the engine's own `isAuthorityExpired`, which is
     * what actually decides whether the key can sign - so it must not
     * diverge. Almost every key on the network today carries no `expire`,
     * and failing closed here would report every identity as locked out.
     *
     * THIS IS THE OPPOSITE OF TransferProposal::hasExpired. See that method
     * for why each convention is right where it is.
     */
    public static function hasExpired(?string $expire, ?int $nowMs = null): bool
    {
        if ($expire === null || $expire === '') {
            return false;
        }
        $at = strtotime($expire);
        if ($at === false) {
            return false;
        }

        // >= not >, because the engine's own comparison makes an authority
        // expiring exactly now already expired.
        return ($nowMs ?? (int) round(microtime(true) * 1000)) >= $at * 1000;
    }

    /**
     * Compares two public keys the way a caller supplies them - either may
     * carry an 0x prefix, and hex case is not significant.
     */
    public static function sameKey(string $a, string $b): bool
    {
        $x = trim($a);
        $y = trim($b);
        if ($x === '' || $y === '') {
            return false;
        }
        if ($x === $y) {
            return true;
        }
        $hx = str_starts_with(strtolower($x), '0x') ? substr($x, 2) : $x;
        $hy = str_starts_with(strtolower($y), '0x') ? substr($y, 2) : $y;
        if (preg_match('/^[0-9a-fA-F]+\z/', $hx) !== 1 || preg_match('/^[0-9a-fA-F]+\z/', $hy) !== 1) {
            return false;
        }

        return strtolower($hx) === strtolower($hy);
    }
}
