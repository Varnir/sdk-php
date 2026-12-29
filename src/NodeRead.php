<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;
use Activeledger\JsonObject;

/**
 * Stream reads straight from the public ledger nodes, with no gateway,
 * by default from one node, or (opt-in) accepted only when enough nodes agree.
 *
 * Mirrors the TypeScript SDK's src/node-read.ts (spec:
 * the tenant-tag and node-reads port spec, sections 1 and 2).
 *
 * THE REQUEST. Every Activeledger node serves `POST /a/stream` with
 * `{"$streams": [id, ...]}`; `GET /a/stream/<id>` is 403. The reply is a JSON
 * array in no promised order: the state document (`_id` = the stream id,
 * `_rev`, contract fields), the `<id>:stream` meta (`umid` = the last
 * transaction that wrote it), or `{"_id": id, "locked": true}` for a stream a
 * transaction is writing right now. An id the node does not hold has no
 * element. Any `:volatile` id makes the whole request 403, so only bare ids
 * are accepted here.
 *
 * THE RULE. Each id is read with its `:stream` meta on every node. A node's
 * answer is its STATE: the state `_rev`, the meta `umid`, and the state
 * document itself (canonical JSON, keys sorted); two answers agree only when
 * all three are equal. "Not held" is an answer too. The read succeeds when
 * the largest group of agreeing nodes has at least `quorum` members and no
 * other group is as large (strict mode). A node that does not answer, refuses, sends
 * something that is not an array or reports the stream locked gives no answer
 * for that id.
 *
 * SINGLE NODE (quorum 1, the default): the nodes are asked ONE AT A TIME in
 * the configured order; the first request names every id, later ones only the
 * ids still unanswered. A node's usable answer (state or "not held") is
 * believed as sent. A node with no answer (transport failure, timeout,
 * non-2xx, over the caps, not a JSON array; per id: locked, no string _rev,
 * uncanonicalisable) falls through to the next. All failing is
 * "none of the <n> ledger nodes gave a usable answer (...)". Why one node is
 * enough: the ledger re-reads the tenant, shard, fee and membership when it
 * runs the transaction and refuses a fee above the signed maxFee, so a wrong
 * read costs a refusal, never funds.
 *
 * STRICT (quorum >= 2): nodes are asked all at once (Transport::postStreamMany: curl_multi, a TOTAL
 * per-node deadline covering the body), so the worst case is one timeout. An
 * injected HttpClient is asked one after another and owns its own deadline.
 * Each node's whole answer (decode, canonical form, compare key) is guarded:
 * any failure, including JSON nested deeper than DECODE_DEPTH, is "no answer"
 * from that node. The result does not depend on the order.
 */
final class NodeRead
{
    /** 1 = read from ONE node, falling down the list only when a node gives no answer; 2 or more = strict agreement. */
    public const DEFAULT_QUORUM = 1;

    /** Deepest value level accepted from a node (spec rule 3); anything deeper gives no answer for that id. */
    public const MAX_LEVEL = 512;

    /**
     * The json_decode depth that lets level 513 through to the level check, so
     * that "too deep" silences one id (per-id rule) rather than the whole
     * reply. The state document is level 1 and sits inside the reply array, so
     * a container at level L has nesting L + 1, and PHP wants depth above the
     * nesting: 513 + 1 + 1. A reply nested past that is unparseable here and
     * silences every id from that node (see the report: a known divergence).
     */
    public const DECODE_DEPTH = 515;

    /**
     * Most values (scalars, containers and object keys together) one node's
     * reply may hold (spec rule 8). The 8 MB byte cap alone does not bound the
     * parsed tree: `1,1,1,...` is 2 bytes a value but 16 to 100 bytes once
     * decoded. Counted by a token scan BEFORE json_decode runs, because PHP
     * cannot stop a decode half way.
     */
    public const MAX_VALUES = 1_000_000;

    /**
     * PHP-specific (a documented divergence from the spec's flat value count):
     * what a decoded value really costs here, measured on PHP 8.5 by
     * json_decode peak (tests/estimate_sweep.php prints the table: 60 shapes,
     * lists and objects of 8 to 200,000 items incl. the 2^k+1 sizes where a hash
     * table doubles, numeric and emoji keys, long keys, nesting 3 and 500,
     * big ints, lone surrogates). Worst measured: an object with 1 key 490, 9
     * keys 1052, a list of 129 scalars 58 per scalar, a key with its slot about
     * 110. Charged, each at least 1.5x the worst measured peak/estimate:
     * list 400, object 600, string or key 170, other scalar 100, plus twice the
     * text length for characters. Measured peak/estimate is at most 0.64 over
     * the table (1.5x margin), and the headroom check doubles the estimate again.
     */
    public const BYTES_PER_LIST = 400;
    public const BYTES_PER_OBJECT = 600;
    public const BYTES_PER_STRING = 170;
    public const BYTES_PER_SCALAR = 100;
    public const MAX_TREE_BYTES = 96 * 1048576;

    /** U+10FFFF: escapes a lone-surrogate marker (see markLoneSurrogates). */
    private const MARK = "\u{10FFFF}";

    /** Sent on every node read: Cloudflare refuses a request with no agent (error 1010). */
    public const USER_AGENT = 'varnir-sdk-php/1.0 (+https://varnir.site)';

    /**
     * Reads $ids (bare stream ids) from every host of $nodes and returns, per
     * id, `['ok' => true, 'doc' => array|null]` (null: the quorum agrees the
     * stream does not exist) or `['ok' => false, 'reason' => string]`.
     * Never throws for a node failure; throws VALIDATION for a bad id or quorum.
     *
     * @param list<string> $ids
     * @return array<string, array{ok: bool, doc?: array<string, mixed>|null, reason?: string}>
     */
    public static function read(Transport $nodes, array $ids, int $quorum = self::DEFAULT_QUORUM): array
    {
        if ($quorum < 1) {
            throw new VarnirException(
                ErrorCode::Validation,
                "nodeReadQuorum must be a whole number of at least 1 (1 = one node, 2 or more = that many nodes must agree); got {$quorum}."
            );
        }
        foreach ($ids as $id) {
            if (!is_string($id) || $id === '' || str_contains($id, ':')) {
                throw new VarnirException(
                    ErrorCode::Validation,
                    "A node read takes bare stream ids (no ':' suffix); got '" . (is_string($id) ? $id : get_debug_type($id)) . "'."
                );
            }
        }

        $bodyFor = static function (array $want): string {
            $streams = [];
            foreach ($want as $id) {
                $streams[] = $id;
                $streams[] = "{$id}:stream";
            }

            return json_encode(['$streams' => $streams], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        };

        $hosts = $nodes->hosts();
        if ($quorum === 1) {
            return self::readFromOneNode($nodes, $hosts, $ids, $bodyFor);
        }
        $body = $bodyFor($ids);
        try {
            $raw = $nodes->postStreamMany($hosts, $body);
        } catch (VarnirException $e) {
            throw $e;
        } catch (\Throwable) {
            $raw = array_fill(0, count($hosts), null);
        }
        // One node at a time: its parsed tree is dropped as soon as its answers
        // are taken, so a node's tree is never held beside another's (spec
        // rule 8: the memory of four hostile replies must not add up). Only the
        // small per-id answers stay (a state is kept as a SHA-256 of its
        // canonical form, not as a copy); the document handed back is decoded
        // again, once, from the winning node's body.
        /** @var array<string, list<array<string, mixed>>> $answersById */
        $answersById = [];
        foreach ($hosts as $i => $_) {
            $reply = self::parse($raw[$i] ?? null);
            foreach ($ids as $id) {
                $answersById[$id][] = self::answerFor($i, $reply, $id);
            }
            unset($reply);
        }

        $results = [];
        foreach ($ids as $id) {
            $answers = $answersById[$id];

            /** @var array<string, list<array{node: int, key: string, label: string, doc: array<string, mixed>|null}>> $groups */
            $groups = [];
            foreach ($answers as $a) {
                if (isset($a['key'])) {
                    $groups[$a['key']][] = $a;
                }
            }
            $sizes = array_map('count', $groups);
            rsort($sizes);
            $best = $sizes[0] ?? 0;
            $second = $sizes[1] ?? 0;
            if ($best >= $quorum && $second < $best) {
                foreach ($groups as $group) {
                    if (count($group) === $best) {
                        $results[$id] = ['ok' => true, 'winner' => $group[0]];
                        continue 2;
                    }
                }
            }

            $seen = implode('; ', array_map(
                static fn (array $a): string => 'node ' . ($a['node'] + 1) . ': ' . ($a['label'] ?? $a['none']),
                $answers
            ));
            $results[$id] = [
                'ok' => false,
                'reason' => "{$quorum} of " . count($hosts) . " ledger nodes must return the same state, and they did not ({$seen})",
            ];
        }

        // Only the winning nodes' bodies are still needed (to decode the
        // returned document); let the others go before any more memory is used.
        $needed = [];
        foreach ($results as $r) {
            if (isset($r['winner'])) {
                $needed[$r['winner']['node']] = true;
            }
        }
        foreach (array_keys($raw) as $i) {
            if (!isset($needed[$i])) {
                $raw[$i] = null;
            }
        }
        foreach ($results as $id => $r) {
            if (!isset($r['winner'])) {
                continue;
            }
            $first = $r['winner'];
            try {
                $doc = $first['at'] === null ? null : self::documentOf((string) ($raw[$first['node']]['body'] ?? ''), $first['at']);
                $results[$id] = ['ok' => true, 'doc' => $doc];
            } catch (\Throwable $e) {
                $results[$id] = ['ok' => false, 'reason' => "the nodes agree on this state but it cannot be returned: {$e->getMessage()}"];
            }
        }

        return $results;
    }

    /**
     * Single-node mode (quorum 1): nodes one at a time in order; the first
     * request names every id, later ones only the ids still unanswered. A
     * node's usable answer (state, or "not held") is believed as sent and no
     * other node is asked about that id; no answer falls through.
     *
     * @param list<string> $hosts
     * @param list<string> $ids
     * @param callable(list<string>): string $bodyFor
     * @return array<string, array{ok: bool, doc?: array<string, mixed>|null, reason?: string}>
     */
    private static function readFromOneNode(Transport $nodes, array $hosts, array $ids, callable $bodyFor): array
    {
        $results = [];
        /** @var array<string, list<string>> $seen */
        $seen = [];
        foreach ($ids as $id) {
            $seen[$id] = [];
        }
        $pending = array_values($ids);
        foreach ($hosts as $i => $host) {
            if ($pending === []) {
                break;
            }
            $body = $bodyFor($pending);
            try {
                $raw = $nodes->postStreamMany([$host], $body);
            } catch (VarnirException $e) {
                throw $e;
            } catch (\Throwable) {
                $raw = [null];
            }
            $reply = self::parse($raw[0] ?? null);
            foreach ($pending as $id) {
                $a = self::answerFor($i, $reply, $id);
                if (isset($a['key'])) {
                    try {
                        $doc = $a['at'] === null ? null : self::documentOf((string) ($raw[0]['body'] ?? ''), $a['at']);
                        $results[$id] = ['ok' => true, 'doc' => $doc];
                        continue;
                    } catch (\Throwable) {
                        $a = ['node' => $i, 'none' => 'unreadable'];
                    }
                }
                $seen[$id][] = 'node ' . ($i + 1) . ': ' . $a['none'];
            }
            unset($reply, $raw);
            $pending = array_values(array_filter($pending, static fn (string $id): bool => !isset($results[$id])));
        }
        foreach ($pending as $id) {
            $results[$id] = [
                'ok' => false,
                'reason' => 'none of the ' . count($hosts) . ' ledger nodes gave a usable answer (' . implode('; ', $seen[$id]) . ')',
            ];
        }

        return $results;
    }

    /**
     * One node's reply: the decoded array twice (objects as stdClass, so an
     * empty object stays distinct from an empty list when compared; and as
     * associative arrays, for the document handed back), or the reason it
     * gave none.
     *
     * @return array{objects: list<mixed>}|string
     */
    private static function parse(?array $answer): array|string
    {
        if ($answer === null) {
            return 'unreachable or timed out';
        }
        if ($answer['status'] < 200 || $answer['status'] >= 300) {
            return 'HTTP ' . $answer['status'];
        }
        try {
            // Count BEFORE anything is copied or decoded: a decode cannot be
            // stopped half way, and running out of memory is a fatal error.
            $refusal = self::refuseBeforeDecode($answer['body']);
            if ($refusal !== null) {
                return $refusal;
            }
            $text = self::markLoneSurrogates($answer['body']);
            // One decode, as objects (an empty object stays distinct from an
            // empty list). The document handed back is made from the one
            // agreed state later, not from a second tree of the whole reply.
            $objects = json_decode($text, false, self::DECODE_DEPTH, JSON_INVALID_UTF8_SUBSTITUTE);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return 'unreadable';
            }
        } catch (\Throwable) {
            return 'unreadable';
        }
        if (!is_array($objects) || !array_is_list($objects)) {
            return 'not an array';
        }

        return ['objects' => $objects];
    }

    /**
     * The reason this text must not be decoded, or null when it may be. Done
     * BEFORE json_decode: a decode cannot be stopped half way, and running out
     * of memory is a fatal error no catch can stop, so the cost has to be known
     * first. Two checks, both from a token scan (see estimateTreeBytes):
     * the spec's value count, and the bytes PHP would really spend, against
     * both MAX_TREE_BYTES and the memory this process has left.
     */
    private static function refuseBeforeDecode(string $text): ?string
    {
        // What is decoded is NOT this body but markLoneSurrogates() of it, and the
        // parser substitutes U+FFFD for bad UTF-8: a lone surrogate escape grows
        // by a byte or more, a raw U+10FFFF doubles (4 to 8 bytes) and every
        // invalid byte becomes 3. Size from that expanded length, and charge the
        // characters three times (not twice) when the body is not valid UTF-8.
        $marks = substr_count($text, "\xF4\x8F\xBF\xBF");
        $escapes = preg_match_all('/\\\\u[dD][89a-fA-F]/', $text);
        if ($escapes === false) {
            throw new \RuntimeException('reply could not be scanned');
        }
        $length = strlen($text) + 4 * $marks + 2 * $escapes;
        $valid = mb_check_encoding($text, 'UTF-8');
        [$values, $bytes] = self::estimateTree($text, ($valid ? 2 : 4) * $length);
        if ($values > self::MAX_VALUES) {
            return 'reply holds more than ' . self::MAX_VALUES . ' values';
        }
        if ($bytes > self::MAX_TREE_BYTES) {
            return 'reply is too large to hold in memory (about ' . intdiv($bytes, 1048576) . ' MB decoded, over the ' . intdiv(self::MAX_TREE_BYTES, 1048576) . ' MB PHP allows)';
        }
        $left = self::memoryLeft();
        // Twice the estimated tree (the weights already carry margin; this is
        // the safety factor on top), plus the temporaries around it: the
        // lone-surrogate rewrite of the text (a copy), the canonical form
        // (grown by appends, so up to two copies) and its sort and implode
        // copies, about four times the text in all; plus slack.
        $need = 2 * $bytes + 6 * $length * ($valid ? 1 : 3) + 8 * 1048576;
        if ($left !== null && $need > $left) {
            return 'not enough memory left to read this reply (needs about ' . intdiv($need, 1048576) . ' MB, ' . intdiv(max(0, $left), 1048576) . ' MB left under memory_limit)';
        }

        return null;
    }

    /** Bytes still available under memory_limit, or null when there is no limit. */
    private static function memoryLeft(): ?int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return null;
        }
        $n = (int) $raw;
        $unit = strtolower(substr($raw, -1));
        $limit = match ($unit) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };

        // Memory in use, not the pages the allocator merely keeps cached (those
        // are reused by the next allocation), so one big reply does not make the
        // next honest node look like it has no room.
        gc_mem_caches();

        // PHP enforces memory_limit against the chunks it has really taken from
        // the system, which can exceed the bytes in use when memory is
        // fragmented: so the larger reading, and only after the cached chunks
        // are given back.
        return $limit <= 0 ? null : $limit - max(memory_get_usage(true), memory_get_usage(false));
    }

    /**
     * [values, estimated decoded bytes] for $text. Values count every string
     * (a value or an object key), number, literal and opening bracket. Regex
     * token scans that store nothing (no match array is requested), so their
     * memory is constant. Text that is not JSON is left to json_decode: this
     * only has to never count LOW on text that does decode.
     *
     * @return array{int, int}
     */
    private static function estimateTree(string $text, ?int $chars = null): array
    {
        // LINEAR on any input. A string is `"` ... `"`, or `"` ... to the end of
        // the text when it is never closed (a lone trailing backslash too), so a
        // body of unterminated strings is read once, not once from every quote.
        // Everything else is a single token, tried at one position each, and
        // numbers are possessive. A string that is only being skipped is
        // consumed by (*SKIP)(*FAIL), so brackets and digits inside strings are
        // not counted.
        $string = '"(?:[^"\\\\]++|\\\\.|\\\\\z)*+(?:"|\z)';
        $strings = preg_match_all("/{$string}/s", $text);
        $lists = preg_match_all("/{$string}(*SKIP)(*FAIL)|\\[/s", $text);
        $objects = preg_match_all("/{$string}(*SKIP)(*FAIL)|\\{/s", $text);
        $scalars = preg_match_all("/{$string}(*SKIP)(*FAIL)|-?[0-9][0-9eE.+\\-]*+|true|false|null/s", $text);
        if ($strings === false || $lists === false || $objects === false || $scalars === false) {
            throw new \RuntimeException('reply could not be scanned');
        }

        return [
            $strings + $lists + $objects + $scalars,
            // Twice the text length stands for the characters of every string and key (a decoded string never has more than the text did; the parser's own buffer is the second copy).
            ($chars ?? 2 * strlen($text)) + $lists * self::BYTES_PER_LIST + $objects * self::BYTES_PER_OBJECT + $strings * self::BYTES_PER_STRING + $scalars * self::BYTES_PER_SCALAR,
        ];
    }

    /**
     * The agreed state at $at of a reply, as an associative array (an empty
     * object is an empty array), decoded from the body again: the first pass
     * kept only a hash of each state, so no node's tree outlives its own turn.
     * Marker characters are put back in place (restoreInPlace), no second copy.
     *
     * @return array<string, mixed>|null
     */
    private static function documentOf(string $body, int $at): ?array
    {
        $refusal = self::refuseBeforeDecode($body);
        if ($refusal !== null) {
            throw new \RuntimeException($refusal);
        }
        $text = self::markLoneSurrogates($body);
        $docs = json_decode($text, true, self::DECODE_DEPTH, JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_array($docs) || !is_array($docs[$at] ?? null)) {
            return null;
        }
        $doc = $docs[$at];
        unset($docs);
        self::restoreInPlace($doc);

        return $doc;
    }

    /** restoreMarks without the copy: strings, keys and big integers fixed where they sit. */
    private static function restoreInPlace(mixed &$value): void
    {
        if (is_string($value)) {
            $value = self::restoreString($value);

            return;
        }
        if (is_int($value)) {
            if ($value >= 9007199254740992 || $value <= -9007199254740992) {
                $value = (float) $value;
            }

            return;
        }
        if (!is_array($value)) {
            return;
        }
        $renamed = [];
        foreach ($value as $k => &$v) {
            self::restoreInPlace($v);
            if (is_string($k) && str_contains($k, self::MARK)) {
                $renamed[] = $k;
            }
        }
        unset($v);
        if ($renamed !== []) {
            $rebuilt = [];
            foreach ($value as $k => $v) {
                $rebuilt[is_string($k) ? self::restoreString($k) : $k] = $v;
            }
            $value = $rebuilt;
        }
    }

    /**
     * Decodes a JSON text the way JSON.parse does, for the cases PHP's parser
     * refuses: a lone surrogate escape ("\ud800") is accepted, not an error.
     * Returns associative arrays; a lone surrogate (which a PHP string cannot
     * hold as valid UTF-8) comes back as U+FFFD. Throws on anything that is
     * not a JSON text or nests past $depth. Used by the conformance tests.
     */
    public static function decodeText(string $text, int $depth = 4096): mixed
    {
        $value = json_decode(self::markLoneSurrogates($text), true, $depth, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        return self::restoreMarks($value);
    }

    /**
     * PHP refuses a lone surrogate escape (JSON_ERROR_UTF16) which would
     * silence the whole reply where JSON.parse keeps the string. So each lone
     * surrogate escape is rewritten, before parsing, to the marker U+10FFFF
     * followed by U+E000 + (surrogate - 0xD800), and a genuine U+10FFFF is
     * doubled. That mapping is one-to-one, so two strings agree after it
     * exactly when they agreed before it: `\ud800` and `\ud801` still differ,
     * and a hostile node cannot make a surrogate look like a real character.
     */
    private static function markLoneSurrogates(string $text): string
    {
        if (!preg_match('/\\\\u[dD][89a-fA-F]|\xF4\x8F\xBF\xBF/', $text)) {
            return $text;
        }
        $mark = self::MARK;
        // ONE linear pass over the whole text, no string tokenising (a pattern
        // that retries a string from every quote is quadratic on an unterminated
        // one). In JSON a backslash occurs only inside a string and starts an
        // escape, so scanning left to right keeps escapes aligned: every escape
        // that is not a surrogate is consumed by (*SKIP)(*FAIL) without a
        // callback, and a raw U+10FFFF is doubled wherever it is.
        $out = preg_replace_callback(
            '/\\\\(?!u[dD][89a-fA-F][0-9a-fA-F]{2})(?s:.)(*SKIP)(*FAIL)'
            . '|\\\\u([dD][89abAB][0-9a-fA-F]{2})(?:\\\\u([dD][c-fC-F][0-9a-fA-F]{2}))?'
            . '|\\\\u([dD][c-fC-F][0-9a-fA-F]{2})'
            . '|\xF4\x8F\xBF\xBF/',
            static function (array $e) use ($mark): string {
                if ($e[0] === $mark) {
                    return $mark . $mark;
                }
                $high = $e[1] ?? '';
                $low = $e[2] ?? '';
                $lone = $e[3] ?? '';
                if ($high !== '' && $low !== '') {
                    // A real pair: only U+10FFFF itself needs doubling.
                    return strtolower($high) === 'dbff' && strtolower($low) === 'dfff' ? $mark . $mark : $e[0];
                }
                $unit = $high !== '' ? $high : $lone;

                return $mark . mb_chr(0xE000 + hexdec($unit) - 0xD800, 'UTF-8');
            },
            $text
        );
        if ($out === null) {
            throw new \RuntimeException('reply could not be scanned');
        }

        return $out;
    }

    /** The inverse of markLoneSurrogates for a document handed back: a lone surrogate becomes U+FFFD, a doubled marker one marker. */
    private static function restoreMarks(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::restoreString($value);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[is_string($k) ? self::restoreString($k) : $k] = self::restoreMarks($v);
            }

            return $out;
        }

        if (is_int($value) && ($value >= 9007199254740992 || $value <= -9007199254740992)) {
            // The agreement key compares one double; the document handed back
            // must be that same double, not the exact int64 one node sent.
            return (float) $value;
        }

        return $value;
    }

    private static function restoreString(string $s): string
    {
        if (!str_contains($s, self::MARK)) {
            return $s;
        }

        return (string) preg_replace_callback(
            '/\x{10FFFF}(\x{10FFFF}|[\x{E000}-\x{E7FF}])/u',
            static fn (array $m): string => $m[1] === self::MARK ? self::MARK : "\u{FFFD}",
            $s
        );
    }

    /**
     * The canonical form of a decoded state, appended to $out, and the spec
     * rule 3 level check in the same walk: every value is at a level of at most
     * MAX_LEVEL (the state itself is level 1). Recursion is at most MAX_LEVEL
     * + 1 frames (json_decode has already bounded the nesting), memory is
     * the output string and one object's key list, never a copy of the tree.
     * Same bytes as canonicalJson() of the same value.
     *
     * @throws \RangeException when a value sits deeper
     */
    private static function writeCanonical(string &$out, mixed $value, int $level): void
    {
        if ($level > self::MAX_LEVEL) {
            throw new \RangeException('nested too deeply');
        }
        if ($value instanceof \stdClass) {
            $entries = (array) $value;
            if ($entries === []) {
                $out .= '{}';

                return;
            }
            $keys = array_keys($entries);
            self::sortKeys($keys);
            $out .= '{';
            $first = true;
            foreach ($keys as $key) {
                $out .= ($first ? '' : ',') . CanonicalJson::encode((string) $key) . ':';
                $first = false;
                self::writeCanonical($out, $entries[$key], $level + 1);
            }
            $out .= '}';

            return;
        }
        if (is_array($value)) {
            $out .= '[';
            $first = true;
            foreach ($value as $item) {
                $out .= $first ? '' : ',';
                $first = false;
                self::writeCanonical($out, $item, $level + 1);
            }
            $out .= ']';

            return;
        }
        // As the double JSON.parse gives: the encoder refuses an int past 2^53 that a double cannot hold.
        $out .= CanonicalJson::encode(is_int($value) ? (float) $value : $value);
    }

    /**
     * Sorts object keys by UTF-16 code unit. Without a 4-byte UTF-8 character
     * among them (lead byte F0 or more) byte order IS that order, and the native
     * sort does it; with one, each key is sorted by its UTF-16BE bytes.
     *
     * @param list<int|string> $keys
     */
    private static function sortKeys(array &$keys): void
    {
        if (count($keys) < 2) {
            return;
        }
        if (preg_match('/[\xF0-\xFF]/', implode('', $keys)) !== 1) {
            sort($keys, SORT_STRING);

            return;
        }
        $byUnits = [];
        foreach ($keys as $key) {
            $byUnits[self::utf16((string) $key)] = $key;
        }
        ksort($byUnits, SORT_STRING);
        $keys = array_values($byUnits);
    }

    /**
     * What one node's reply says about one id.
     *
     * @param array{objects: list<mixed>}|string $reply
     * @return array{node: int, none: string}|array{node: int, key: string, label: string, at: int|null}
     */
    private static function answerFor(int $node, array|string $reply, string $id): array
    {
        try {
            return self::answerForUnguarded($node, $reply, $id);
        } catch (\Throwable) {
            return ['node' => $node, 'none' => 'unreadable'];
        }
    }

    /**
     * @param array{objects: list<mixed>}|string $reply
     * @return array{node: int, none: string}|array{node: int, key: string, label: string, at: int|null}
     */
    private static function answerForUnguarded(int $node, array|string $reply, string $id): array
    {
        if (is_string($reply)) {
            return ['node' => $node, 'none' => $reply];
        }
        $stateAt = null;
        $metaAt = null;
        foreach ($reply['objects'] as $at => $element) {
            if (!($element instanceof \stdClass) || !isset($element->_id) || !is_string($element->_id)) {
                continue;
            }
            if ($stateAt === null && $element->_id === $id) {
                $stateAt = $at;
            }
            if ($metaAt === null && $element->_id === "{$id}:stream") {
                $metaAt = $at;
            }
        }
        $state = $stateAt === null ? null : $reply['objects'][$stateAt];
        $meta = $metaAt === null ? null : $reply['objects'][$metaAt];

        $isLocked = static fn (?\stdClass $d): bool => $d !== null && ($d->locked ?? null) === true && !property_exists($d, '_rev');
        if ($isLocked($state) || $isLocked($meta)) {
            return ['node' => $node, 'none' => 'locked'];
        }
        if ($state === null) {
            return ['node' => $node, 'key' => 'absent', 'label' => 'not found', 'at' => null];
        }
        if (!is_string($state->_rev ?? null)) {
            return ['node' => $node, 'none' => 'no _rev'];
        }
        $umid = $meta !== null && is_string($meta->umid ?? null) ? $meta->umid : null;

        // [_rev, umid, state] in canonical form, written straight from the
        // tree; the level check is part of the walk. Only its hash is kept.
        $canonical = '[' . CanonicalJson::encode($state->_rev) . ',' . CanonicalJson::encode($umid) . ',';
        self::writeCanonical($canonical, $state, 1);
        $canonical .= ']';

        return [
            'node' => $node,
            'key' => hash('sha256', $canonical),
            'label' => "_rev {$state->_rev} umid " . ($umid ?? 'none'),
            'at' => $stateAt,
        ];
    }

    /**
     * JSON with object keys sorted (by UTF-16 code unit) at every level,
     * arrays kept in order, no whitespace, scalars as JSON.stringify writes
     * them (an integer past 2^53 as the nearest double). Takes an ordered JsonObject, a stdClass (a decoded object), a
     * list, or an associative array; an EMPTY array is a list, so decode with
     * objects when `{}` must stay `{}`.
     */
    public static function canonicalJson(mixed $value): string
    {
        return CanonicalJson::encode(self::sorted($value));
    }

    private static function sorted(mixed $value): mixed
    {
        if ($value instanceof JsonObject) {
            $entries = $value->entries();
        } elseif ($value instanceof \stdClass) {
            $entries = (array) $value;
        } elseif (is_array($value)) {
            if (array_is_list($value)) {
                return array_map(static fn (mixed $v): mixed => self::sorted($v), $value);
            }
            $entries = $value;
        } else {
            // As in writeCanonical: an integer is written as the double JSON.parse gives.
            return is_int($value) ? (float) $value : $value;
        }

        if ($entries === []) {
            // One shared empty object: a hostile `{},{},...` would otherwise cost one per value.
            static $empty = null;

            return $empty ??= CanonicalJson::object();
        }

        $keys = array_map('strval', array_keys($entries));
        usort($keys, static fn (string $a, string $b): int => strcmp(self::utf16($a), self::utf16($b)));
        $out = CanonicalJson::object();
        foreach ($keys as $key) {
            $out->set($key, self::sorted($entries[$key]));
        }

        return $out;
    }

    /** UTF-16BE bytes: comparing them byte-wise is JavaScript's code-unit order. */
    private static function utf16(string $s): string
    {
        return mb_convert_encoding($s, 'UTF-16BE', 'UTF-8');
    }
}
