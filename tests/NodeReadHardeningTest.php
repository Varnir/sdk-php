<?php

declare(strict_types=1);

namespace Varnir\Tests;

use PHPUnit\Framework\TestCase;
use Varnir\CheckedHttpClient;
use Varnir\NodeRead;
use Varnir\TenantTag;
use Varnir\Transport;

/**
 * Node reads against hostile or slow nodes: a total per-node deadline,
 * all nodes at once, and hostile JSON giving no answer rather than an error.
 */
final class NodeReadHardeningTest extends TestCase
{
    private const ID = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @var list<resource> */
    private array $procs = [];

    private string $router = '';

    private string $log = '';

    protected function tearDown(): void
    {
        foreach ($this->procs as $p) {
            proc_terminate($p);
            proc_close($p);
        }
        if ($this->router !== '') {
            @unlink($this->router);
            @unlink($this->log);
        }
    }

    /** @return list<string> base URLs of $n local servers behaving as $mode ('stall' | 'trickle' | 'forever') */
    private function servers(int $n, string $mode): array
    {
        $this->router = tempnam(sys_get_temp_dir(), 'nr') ?: '';
        $id = self::ID;
        file_put_contents($this->router, <<<PHP
        <?php
        \$mode = getenv('NR_MODE');
        header('Content-Type: application/json');
        if (\$mode === 'stall') {
            sleep(1);
            echo '[{"_id":"{$id}","_rev":"1-a"},{"_id":"{$id}:stream","umid":"u"}]';
            return;
        }
        // Every request that ends, however it ends, is logged: a script that
        // is still running after the client left has not been torn down.
        register_shutdown_function(static function () { file_put_contents(getenv('NR_LOG'), "ended\\n", FILE_APPEND); });
        file_put_contents(getenv('NR_LOG'), "started\\n", FILE_APPEND);
        ignore_user_abort(false);
        if (\$mode === 'forever') {
            // As many bytes as the socket takes, until the client goes away.
            \$chunk = str_repeat(' ', 65536);
            echo '[';
            while (!connection_aborted()) { echo \$chunk; flush(); }
            return;
        }
        // trickle: headers out at once, then one byte every 200 ms for 20 s.
        header('Content-Length: 100000');
        echo '[';
        for (\$i = 0; \$i < 100; \$i++) { echo ' '; flush(); usleep(200000); }
        PHP);
        $this->log = $this->router . '.log';
        @unlink($this->log);
        $urls = [];
        for ($i = 0; $i < $n; $i++) {
            $sock = stream_socket_server('tcp://127.0.0.1:0');
            $port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
            fclose($sock);
            $proc = proc_open(
                [PHP_BINARY, '-S', "127.0.0.1:{$port}", $this->router],
                [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
                null,
                ['NR_MODE' => $mode, 'NR_LOG' => $this->log, 'PATH' => (string) getenv('PATH')],
            );
            $this->procs[] = $proc;
            $urls[] = "http://127.0.0.1:{$port}";
        }
        foreach ($urls as $u) {
            $deadline = microtime(true) + 5;
            while (@fsockopen('127.0.0.1', (int) parse_url($u, PHP_URL_PORT)) === false) {
                self::assertLessThan($deadline, microtime(true), 'test server did not start');
                usleep(50000);
            }
        }

        return $urls;
    }

    public function testStalledNodesAreAskedAtOnce(): void
    {
        // php -S is single-threaded, so 4 servers are 4 independent processes.
        $nodes = new Transport($this->servers(4, 'stall'), 10);
        $t = microtime(true);
        $result = NodeRead::read($nodes, [self::ID], 2);
        $elapsed = microtime(true) - $t;

        self::assertTrue($result[self::ID]['ok']);
        self::assertGreaterThan(0.9, $elapsed, 'each node really stalled 1 s');
        self::assertLessThan(2.5, $elapsed, "four 1 s stalls must overlap (took {$elapsed} s)");
    }

    public function testTricklingNodeIsCutOffByATotalDeadline(): void
    {
        $nodes = new Transport($this->servers(4, 'trickle'), 1);
        $t = microtime(true);
        $result = NodeRead::read($nodes, [self::ID], 2);
        $elapsed = microtime(true) - $t;

        self::assertFalse($result[self::ID]['ok']);
        self::assertLessThan(2.5, $elapsed, "an idle timeout never fires on a trickle; the total one must (took {$elapsed} s)");
    }


    private function endedRequests(): int
    {
        return is_file($this->log) ? count(array_keys(file($this->log, FILE_IGNORE_NEW_LINES) ?: [], 'ended')) : 0;
    }

    private function startedRequests(): int
    {
        return is_file($this->log) ? count(array_keys(file($this->log, FILE_IGNORE_NEW_LINES) ?: [], 'started')) : 0;
    }

    private function openDescriptors(): int
    {
        return count(glob('/proc/self/fd/*') ?: []);
    }

    /**
     * Spec rule 2: a node that never finishes its body must not leave anything
     * behind. 50 reads in a row, each cut off at the 1 s deadline; afterwards
     * the client holds no more memory or descriptors than before, every read
     * returned inside the deadline, and the SERVER saw every connection close
     * (its script ended for each request, which only happens when the socket
     * was torn down).
     */
    public function testTricklingNodeLeavesNothingBehindAcrossFiftyReads(): void
    {
        $nodes = new Transport($this->servers(1, 'trickle'), 1);
        NodeRead::read($nodes, [self::ID], 2); // warm up (autoload, curl init)
        $fdsBefore = $this->openDescriptors();
        $memBefore = memory_get_usage();
        $slowest = 0.0;
        for ($n = 0; $n < 50; $n++) {
            $t = microtime(true);
            $result = NodeRead::read($nodes, [self::ID], 2);
            $slowest = max($slowest, microtime(true) - $t);
            self::assertFalse($result[self::ID]['ok']);
        }

        self::assertLessThan(2.0, $slowest, 'every read ends within the 1 s deadline plus a margin');
        self::assertLessThanOrEqual($fdsBefore + 2, $this->openDescriptors(), 'no socket is left open');
        self::assertLessThan(1_000_000, memory_get_usage() - $memBefore, 'memory does not grow with the number of reads');
        // The server notices a closed socket on its next write (200 ms).
        $deadline = microtime(true) + 10;
        while ($this->endedRequests() < $this->startedRequests() && microtime(true) < $deadline) {
            usleep(100000);
        }
        // php -S serves one request at a time and silently drops queued connections the client already closed,
        // so only a few requests ever run; at most the one in flight may still be unwinding.
        self::assertLessThanOrEqual(1, $this->startedRequests() - $this->endedRequests(), 'requests the server ran ended: their sockets were closed by the client');
        self::assertGreaterThan(0, $this->startedRequests());
    }

    /** Spec rule 2, the cap half: an endless fast body is cut at 8 MB, not buffered. */
    public function testEndlessBodyIsCutAtTheCapAcrossFiftyReads(): void
    {
        $nodes = new Transport($this->servers(1, 'forever'), 5);
        NodeRead::read($nodes, [self::ID], 2);
        $fdsBefore = $this->openDescriptors();
        // Measured from here: what the suite loaded before this test (the shared vector files) is not this read's
        // memory. memory_reset_peak_usage needs PHP 8.2; on PHP 8.1 the whole-process peak is checked, as before.
        $memBase = 0;
        if (function_exists('memory_reset_peak_usage')) {
            $memBase = memory_get_usage();
            memory_reset_peak_usage();
        }
        $slowest = 0.0;
        for ($n = 0; $n < 50; $n++) {
            $t = microtime(true);
            $result = NodeRead::read($nodes, [self::ID], 2);
            $slowest = max($slowest, microtime(true) - $t);
            self::assertFalse($result[self::ID]['ok'], 'a body past the cap is no answer');
        }

        self::assertLessThan(6.0, $slowest);
        self::assertLessThanOrEqual($fdsBefore + 2, $this->openDescriptors());
        // One reply is at most the cap plus the chunk that crossed it.
        self::assertLessThan(4 * Transport::MAX_STREAM_REPLY_BYTES, memory_get_peak_usage() - $memBase, 'peak memory stays near the cap, not the stream');
        $deadline = microtime(true) + 10;
        while ($this->endedRequests() < $this->startedRequests() && microtime(true) < $deadline) {
            usleep(100000);
        }
        // php -S serves one request at a time and silently drops queued connections the client already closed,
        // so only a few requests ever run; at most the one in flight may still be unwinding.
        self::assertLessThanOrEqual(1, $this->startedRequests() - $this->endedRequests(), 'requests the server ran ended: their sockets were closed by the client');
        self::assertGreaterThan(0, $this->startedRequests());
    }

    /** @param list<string> $bodies one reply body per node */
    private function transportReplying(array $bodies): Transport
    {
        $http = new class ($bodies) implements CheckedHttpClient {
            /** @param list<string> $bodies */
            public function __construct(private readonly array $bodies)
            {
            }

            public function send(string $method, string $url, ?string $body, array $headers): ?string
            {
                return $this->sendChecked($method, $url, $body, $headers)['body'] ?? null;
            }

            public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
            {
                $n = (int) preg_replace('/\D/', '', (string) parse_url($url, PHP_URL_HOST)) - 1;

                return ['status' => 200, 'body' => $this->bodies[$n]];
            }
        };

        return new Transport(array_map(static fn (int $n): string => "https://node{$n}.invalid", [1, 2, 3, 4]), http: $http);
    }

    public function testJsonNestedPastTheDepthLimitGivesNoAnswer(): void
    {
        $id = self::ID;
        $good = '[{"_id":"' . $id . '","_rev":"1-a"}]';
        $deep = '[{"_id":"' . $id . '","_rev":"1-a","x":' . str_repeat('[', 600) . str_repeat(']', 600) . '}]';
        // Two honest nodes agree; two hostile ones agree with each other on the deep document.
        // Were the deep ones accepted they would tie the honest pair and the read would fail.
        $result = NodeRead::read($this->transportReplying([$good, $good, $deep, $deep]), [$id], 2);

        self::assertTrue($result[$id]['ok']);
        self::assertSame(NodeRead::canonicalJson(['_id' => $id, '_rev' => '1-a']), NodeRead::canonicalJson($result[$id]['doc']));
    }


    private static function reply(string $id, string $extra): string
    {
        return '[{"_id":"' . $id . '","_rev":"1-a"' . $extra . '},{"_id":"' . $id . ':stream","umid":"u"}]';
    }

    /** Two nodes send $a, two send $b: true when the read agrees (so the bodies mean the same state). */
    private function agrees(string $a, string $b): bool
    {
        return NodeRead::read($this->transportReplying([$a, $a, $b, $b]), [self::ID], 2)[self::ID]['ok'];
    }

    public function testNumbersAreOneDoubleEvenBeyondInt64AndTwoToThe53(): void
    {
        $r = static fn (string $n): string => self::reply(self::ID, ',"n":' . $n);
        self::assertTrue($this->agrees($r('9007199254740993'), $r('9007199254740992')), '2^53+1 and 2^53 are one double');
        self::assertTrue($this->agrees($r('18446744073709551617'), $r('18446744073709551616')), 'past int64 too');
        self::assertTrue($this->agrees($r('-0'), $r('0')), '-0 and 0');
        self::assertTrue($this->agrees($r('1.0'), $r('1e0')));
        self::assertFalse($this->agrees($r('9007199254740994'), $r('9007199254740992')), 'different doubles stay different');
    }

    public function testCanonicalJsonWritesAnIntegerAsTheComparisonDoes(): void
    {
        $write = new \ReflectionMethod(NodeRead::class, 'writeCanonical');
        foreach ([0, -7, 9007199254740991, 9007199254740993, -9007199254740993, PHP_INT_MAX] as $int) {
            $state = (object) ['n' => $int, 'list' => [$int]];
            $out = '';
            $write->invokeArgs(null, [&$out, $state, 1]);
            self::assertSame($out, NodeRead::canonicalJson($state));
        }
        self::assertSame('9007199254740992', NodeRead::canonicalJson(9007199254740993));
    }

    public function testReturnedDocumentCarriesTheAgreedDouble(): void
    {
        $r = static fn (string $n): string => self::reply(self::ID, ',"n":' . $n);
        $first = $r('9007199254740993');
        $second = $r('9007199254740992');
        $result = NodeRead::read($this->transportReplying([$first, $second, $second, $second]), [self::ID], 2);

        self::assertTrue($result[self::ID]['ok']);
        self::assertSame(9007199254740992.0, $result[self::ID]['doc']['n'], 'the doc holds the double the quorum agreed on, not node 1 exact int64');
    }

    public function testOverflowSilencesOneIdAndNotTheOtherId(): void
    {
        $other = str_repeat('c', 64);
        $bad = '[{"_id":"' . self::ID . '","_rev":"1-a","n":1e999},{"_id":"' . self::ID . ':stream","umid":"u"},'
            . '{"_id":"' . $other . '","_rev":"1-a"},{"_id":"' . $other . ':stream","umid":"u"}]';
        $r = NodeRead::read($this->transportReplying([$bad, $bad, $bad, $bad]), [self::ID, $other], 2);

        self::assertFalse($r[self::ID]['ok'], 'Infinity is never written as null: no answer for that id');
        self::assertTrue($r[$other]['ok'], 'the sibling id is still answered');
    }

    public function testLoneSurrogatesAreKeptAndStayDistinct(): void
    {
        $r = static fn (string $s): string => self::reply(self::ID, ',"s":"' . $s . '"');
        self::assertTrue($this->agrees($r('a\ud800b'), $r('a\uD800b')), 'hex case does not matter');
        self::assertFalse($this->agrees($r('\ud800'), $r('\ud801')));
        self::assertFalse($this->agrees($r('\ud800'), $r('\udc00')), 'high and low lone surrogates differ');
        self::assertTrue($this->agrees($r('😀'), $r('😀')), 'a real pair is the character');
        // Nothing a node can write passes for a surrogate: the marker character itself is doubled.
        self::assertFalse($this->agrees($r('\ud800'), $r("\u{10FFFF}\u{E000}")));
        self::assertFalse($this->agrees($r('\ud800'), $r('􏿿')));
        self::assertFalse($this->agrees($r('\\\\ud800'), $r('\ud800')), 'an escaped backslash then text is not an escape');
        $result = NodeRead::read($this->transportReplying([$r('\ud800'), $r('\ud800'), $r('\ud800'), $r('\ud800')]), [self::ID], 2);
        self::assertTrue($result[self::ID]['ok'], 'a lone surrogate never silences the reply');
    }

    /**
     * The stand-in for a lone surrogate is U+10FFFF then U+E000+n. U+10FFFF
     * reached by ANY route (raw, or an escaped pair) must be doubled, so no
     * node can forge text identical to a stand-in: the escaped pair for
     * U+10FFFF followed by U+E3FF has the same scalars as the stand-in of a
     * lone \udbff. Un-double the escaped pair in markLoneSurrogates and (a)
     * fails. Escapes are built at run time (esc()) because a source file that
     * holds the pair literally can be normalised to the raw character by an
     * editor, which would quietly turn this into a raw-character test.
     */
    public function testEscapedPairForTheMarkerCannotForgeALoneSurrogateStandIn(): void
    {
        $r = static fn (string $s): string => self::reply(self::ID, ',"s":"' . $s . '"');
        $esc = static fn (string $hex): string => chr(92) . 'u' . $hex;
        $pair = $esc('dbff') . $esc('dfff');
        $pairUpper = $esc('DBFF') . $esc('DFFF');
        $lone = $esc('dbff');
        $scalar = "\u{E3FF}"; // the scalar a lone \udbff maps to after the marker
        $raw = "\u{10FFFF}";

        // (a) The forgery: the pair for U+10FFFF, then the offset scalar, against a lone \udbff.
        self::assertFalse($this->agrees($r($lone), $r($pair . $scalar)));
        self::assertFalse($this->agrees($r($lone), $r($pairUpper . $scalar)), 'hex case');
        self::assertFalse($this->agrees($r($lone), $r($pair . $esc('e3ff'))), 'offset scalar escaped');
        self::assertFalse($this->agrees($r('a' . $lone . 'b'), $r('a' . $pair . $scalar . 'b')));
        self::assertFalse($this->agrees($r($lone), $r($raw . $scalar)), 'the raw character then the scalar');
        // Lone surrogate then the raw offset scalar, against the pair then two of them.
        self::assertFalse($this->agrees($r($lone . $scalar), $r($pair . $scalar . $scalar)));
        self::assertFalse($this->agrees($r($lone . $scalar), $r($raw . $raw . $scalar)));

        // (b) The escaped pair for U+10FFFF IS U+10FFFF: it agrees with the raw character.
        self::assertTrue($this->agrees($r($pair), $r($raw)));
        self::assertTrue($this->agrees($r($pair . $scalar), $r($raw . $scalar)));
        self::assertTrue($this->agrees($r('x' . $pairUpper . 'y'), $r('x' . $raw . 'y')));
        // A real offset scalar from real text is just that scalar, and is not a lone surrogate.
        self::assertTrue($this->agrees($r($esc('e3ff')), $r($scalar)));
        self::assertFalse($this->agrees($r($esc('e3ff')), $r($lone)));
    }

    public function testDuplicateKeyLastWins(): void
    {
        $dup = self::reply(self::ID, ',"k":1,"k":2');
        self::assertTrue($this->agrees($dup, self::reply(self::ID, ',"k":2')));
        self::assertFalse($this->agrees($dup, self::reply(self::ID, ',"k":1')));
    }

    public function testNonJsonLiteralsSilenceTheWholeReply(): void
    {
        $other = str_repeat('c', 64);
        $good = '[{"_id":"' . self::ID . '","_rev":"1-a"},{"_id":"' . self::ID . ':stream","umid":"u"},'
            . '{"_id":"' . $other . '","_rev":"1-a"},{"_id":"' . $other . ':stream","umid":"u"}]';
        foreach (['NaN', 'Infinity', '-Infinity', '+1', '.5', '1.', '01'] as $lit) {
            $bad = str_replace('"_rev":"1-a"}', '"_rev":"1-a","n":' . $lit . '}', $good);
            // The sibling id loses the bad nodes too: with 1 good node it has no quorum.
            $r = NodeRead::read($this->transportReplying([$good, $bad, $bad, $bad]), [self::ID, $other], 2);
            self::assertFalse($r[$other]['ok'], "{$lit}: the whole reply is unparseable, so the sibling id loses that node as well");
            self::assertFalse($r[self::ID]['ok'], $lit);
        }
    }

    public function testLevelNumberingMatchesTheSpec(): void
    {
        $nest = static fn (int $containers, string $leaf): string => str_repeat('[', $containers) . $leaf . str_repeat(']', $containers);
        // d is level 2; a scalar at level L sits inside L-2 containers.
        $accepted = [
            self::reply(self::ID, ',"d":' . $nest(510, '1')),
            self::reply(self::ID, ',"d":' . $nest(510, '[]')),
        ];
        $silent = [
            self::reply(self::ID, ',"d":' . $nest(511, '1')),
            self::reply(self::ID, ',"d":' . $nest(511, '[]')),
        ];
        foreach ($accepted as $ok) {
            self::assertTrue(NodeRead::read($this->transportReplying([$ok, $ok, $ok, $ok]), [self::ID], 2)[self::ID]['ok']);
        }
        foreach ($silent as $no) {
            self::assertFalse(NodeRead::read($this->transportReplying([$no, $no, $no, $no]), [self::ID], 2)[self::ID]['ok']);
        }
    }

    public function testAHundredThousandLevelsGivesNoAnswerWithoutCrashing(): void
    {
        $deep = self::reply(self::ID, ',"d":' . str_repeat('[', 100000) . str_repeat(']', 100000));
        $r = NodeRead::read($this->transportReplying([$deep, $deep, $deep, $deep]), [self::ID], 2);
        self::assertFalse($r[self::ID]['ok']);
    }

    public function testIdentityAndIntegerChecksRefuseATrailingNewline(): void
    {
        self::assertTrue(\Varnir\Client::isIdentityId(str_repeat('a', 64)));
        self::assertFalse(\Varnir\Client::isIdentityId(str_repeat('a', 64) . "\n"));
        self::assertTrue(\Varnir\Integers::isInteger('123'));
        self::assertFalse(\Varnir\Integers::isInteger("123\n"));
    }

    public function testShardsSyncedRefusesAJsonObjectAsTheSyncedList(): void
    {
        $now = 1_000_000;
        $master = [
            'copySeq' => 1,
            'copyEpoch' => TenantTag::COPY_EPOCH,
            'copyValidUntil' => $now + TenantTag::COPY_LEASE_MARGIN_MS + 1000,
            'shardsCreated' => 2,
            'copySynced' => [0, 1],
        ];
        self::assertTrue(TenantTag::shardsSynced($master, $now), 'the list form is accepted');

        $master['copySynced'] = ['a' => 0, 'b' => 1];
        self::assertFalse(TenantTag::shardsSynced($master, $now), 'a JSON object is not a list');
    }
}
