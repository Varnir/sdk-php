<?php

declare(strict_types=1);

namespace Varnir;

/**
 * One entry node per tenant family.
 *
 * Several transactions that write the SAME stream, entering through
 * DIFFERENT nodes at once, do not commit: each node locks the stream for its
 * own transaction and votes the others down. Through one node they run in
 * order. So a tenant-tagged transfer (which writes the tenant's shard) enters
 * at the node chosen from the tenant family's label, the same node the tenant
 * gateway and the minigates choose.
 *
 * The choice is rendezvous hashing over the POSITIONS of the configured
 * nodes, not their URLs (the gateways name the same node differently), so
 * every client must list the nodes in the same order: node1, node2, node3,
 * node4. Mirrors the TypeScript SDK's src/entry-node.ts; the shared vectors
 * are in tests/EntryNodeTest.php.
 */
final class EntryNode
{
    /** The label every tenant-scoped write is routed by: the tenant id, lower case. */
    public static function tenantLabel(string $tenantId): string
    {
        return strtolower($tenantId);
    }

    /**
     * $nodes in rendezvous order for $label: the first is the entry node, each
     * next one is where every client goes when the ones before it are
     * unreachable.
     *
     * @param list<string> $nodes
     * @return list<string>
     */
    public static function order(array $nodes, string $label): array
    {
        $scored = [];
        foreach (array_values($nodes) as $i => $node) {
            $scored[] = ['node' => $node, 'i' => $i, 'score' => hash('sha256', "{$label}#{$i}")];
        }
        // Highest score first (a plain comparison of lower-case hex, as the
        // reference's), the earlier position on a tie.
        usort($scored, static fn (array $a, array $b): int => $a['score'] === $b['score']
            ? $a['i'] <=> $b['i']
            : strcmp($b['score'], $a['score']));

        return array_map(static fn (array $s): string => $s['node'], $scored);
    }

    /** A refusal because the stream was locked by another transaction. */
    public static function isLockRefusal(string $message): bool
    {
        return preg_match('/Busy Locks|IBL01/', $message) === 1;
    }

    /** The wait before retry $attempt (1-based): doubling from $baseMs, jittered to 50-100%. */
    public static function lockRetryDelayMs(int $attempt, int $baseMs, float $random): int
    {
        return (int) round($baseMs * (2 ** ($attempt - 1)) * (0.5 + $random / 2));
    }
}
