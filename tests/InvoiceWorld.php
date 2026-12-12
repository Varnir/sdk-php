<?php

declare(strict_types=1);

namespace Varnir\Tests;

use Varnir\CheckedHttpClient;
use Varnir\Client;
use Varnir\Invoices;
use Varnir\Keys;

/**
 * A faithful little ledger, gateway and scanner for the invoice tests, behind the SDK's one HTTP
 * seam (so signing, canonical bytes, node reads, node failover and the scanner calls are the real
 * code):
 *
 *  - `POST <node>/a/stream` answers from ONE shared ledger state, a FRESH copy per read (a held
 *    reference never sees a later commit), with the `:stream` meta every node read needs; an id in
 *    `$unreadable` is "locked" (no answer), an id the ledger does not hold is absent (an agreed
 *    absence); `$lagOwner[wallet]` reads show the wallet WITHOUT its owner (a node that has not
 *    applied the AssignOwner yet).
 *  - `POST <node>/` applies a transaction ONLY WHEN IT COMMITS, under the umid the engine gives it:
 *    sha256 of the `$tx` bytes as sent (network build 51103 or more; `$umidRule = 'entry'`: of the
 *    whole entry as sent, the rule below it). The engine's own duplicate check comes before any
 *    contract runs: the same umid again is refused "Transaction Exists". `create` enforces the contract's own
 *    `INVOICE_AMOUNT_TAKEN <n>` and `INVOICE_WALLET_FULL` (and the wallet's owner) and records the open
 *    entry and the invoice stream; `cancel` closes the invoice and frees the amount; AssignOwner sets
 *    the owner. Scripted refusals (`$refusals`), a dead first node (`$firstNodeDead`: every refusal is
 *    then one that FOLLOWS a transport failure), a lost reply after the commit (`$loseReply`), a commit
 *    followed by another node's refusal (`$commitThenRefuse`), a commit that is refused to the caller
 *    cleanly (`$commitThenCleanRefusal`) and a commit with no `$umid` (`$noUmid`) are all supported.
 *  - the gateway's wallet list (with a switch so a claimed wallet is not listed yet), its pool claim
 *    (each claim a NEW wallet id), and the token registry stream.
 *  - the scanner's `POST /api/invoices` (refusals, and its answer).
 */
final class InvoiceWorld implements CheckedHttpClient
{
    public const ID = '3518a21e0e856e212dd79ab6e381d598388794c9b76f05258845fd2f07b4d256';
    public const KEY = '0xe01fea8a48e2854fdd0255c12b1d704967d9401f11c3f4980006ced8977574dc';
    public const W1 = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';
    public const W2 = 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2';
    public const W3 = 'c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3';
    public const INVOICES = Invoices::TESTNET_CONTRACT;
    public const TRANSFER = '088067b4445fe980865ae3c7fcf20564580abe0ca3f08bf123719c4a75611d1f';
    public const ASSIGN = 'assignowner';
    public const REGISTRY = 'tokenregistry';
    public const USDT = '9b28202c90af764ffa36279857a6d7cd928bb06c';
    public const OTHER = 'f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0';

    /** Ledger state: stream id => document (without `_id`/`_rev`). @var array<string, array<string, mixed>> */
    public array $streams = [];

    /** Every transaction a node PROCESSED, in order: `['host', 'tx', 'sigs', 'raw']`. @var list<array<string, mixed>> */
    public array $sent = [];

    /** One ledger refusal per processed submit, then commit. @var list<string> */
    public array $refusals = [];

    /** How many open invoices a wallet may hold (the contract's default; a test raises it to model a long run). */
    public int $walletLimit = 20;

    /** The first node never answers a submit: every refusal then follows a transport failure. */
    public bool $firstNodeDead = false;

    /** Commit the create and then lose the reply on every node (a timeout after the commit). */
    public int $loseReply = 0;

    /** Commit, lose the reply, and let the NEXT node refuse the duplicate with this message. */
    public ?string $commitThenRefuse = null;

    /** Commit, then refuse the caller cleanly with this message (a node's answer to our own commit). */
    public ?string $commitThenCleanRefusal = null;

    /** Commit but answer without a `$umid`. */
    public bool $noUmid = false;

    /** Called with the decoded transaction before it is processed. @var (\Closure(array<string, mixed>): void)|null */
    public ?\Closure $onSubmit = null;

    /** Wallet / invoice stream ids that cannot be read (locked on every node). @var array<string, bool> */
    public array $unreadable = [];

    /** Reads of these wallets show the document WITHOUT its owner this many more times. @var array<string, int> */
    public array $lagOwner = [];

    /** Every stream id asked of a node, in order (the `:stream` meta ids left out). @var list<string> */
    public array $reads = [];

    /** Which node answered each stream read: `node1`, `node2`... @var list<string> */
    public array $readHosts = [];

    /** What one node holds instead of the shared state: node number => id => document (null: absent). @var array<int, array<string, array<string, mixed>|null>> */
    public array $nodeDocs = [];

    /** The AssignOwner transactions a node processed. @var list<array<string, mixed>> */
    public array $assigns = [];

    /** Every gateway request path. @var list<string> */
    public array $gatewayRequests = [];

    /** What the gateway lists for this identity: `['id', 'network', 'address', 'key_method']` rows. @var list<array<string, string>> */
    public array $listed = [];

    /** A claimed wallet is not in the gateway's list yet (the wallet index is asynchronous). */
    public bool $listLag = false;

    /** Pool wallets the next claims hand out, in order. @var list<string> */
    public array $claimIds = [self::W3, 'c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4c4', 'c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5'];

    /** The chain of each pool claim served. @var list<string> */
    public array $claimed = [];

    /** The address the GATEWAY names for a claimed wallet (default `addr-<first two hex>`). @var array<string, string> */
    public array $claimAddress = [];

    /** Run after an AssignOwner commit, per wallet id: change what the ledger then shows. @var (\Closure(string): void)|null */
    public ?\Closure $afterAssign = null;

    /** The scanner's answers: one refusal each, then the response. @var list<string> */
    public array $apiRefusals = [];

    /** @var array<string, mixed> */
    public array $apiResponse = ['id' => 'x', 'url' => '/pay/x'];

    /** A raw (non-JSON) body for the scanner to answer with. */
    public ?string $apiRaw = null;

    /** The registrations the scanner took: `['body' =>, 'headers' =>]`. @var list<array<string, mixed>> */
    public array $api = [];

    /** The token registry stream, or null for none. @var array<string, mixed>|null */
    public ?array $registry = null;

    /** What the ledger NODES serve as the registry when it differs from the gateway's (`$registry`); null: the same. @var array<string, mixed>|null */
    public ?array $nodeRegistry = null;

    /** Every node is dead to a submit (not just the first). */
    public bool $allNodesDead = false;

    /** False: AssignOwner commits but the ledger never shows the owner. */
    public ?bool $assignApplies = null;

    /** How the engine names a transaction: 'tx' (sha256 of the `$tx` bytes) or 'entry' (of the whole entry). */
    public string $umidRule = 'tx';

    /** The umids of the committed creates and cancels, in order. @var list<string> */
    public array $committed = [];

    /** The body of the last submit, so a NEW call (other bytes) starts with no follow-up. */
    private ?string $lastBody = null;

    /** @var array{mode: string, message: string}|null what the NEXT node does with the transaction just committed */
    private ?array $followUp = null;

    public function __construct()
    {
    }

    /** A client for this world: two ledger nodes, one gateway, the scanner. */
    public function client(
        string $invoicesContract = self::INVOICES,
        int $nodeReadQuorum = 1,
        bool $allowSingleNodeInvoiceReads = false,
        bool $fallback = false,
        int $nodes = 2,
        bool $fast = true,
    ): Client {
        $client = Client::create(
            identity: self::ID,
            privateKey: self::KEY,
            nodes: array_map(static fn (int $n): string => "https://node{$n}.test", range(1, $nodes)),
            gateways: ['https://gateway.test'],
            apiBaseUrl: 'https://scanner.varnir.site',
            tokenRegistryStream: self::REGISTRY,
            assignOwnerContract: self::ASSIGN,
            http: $this,
            nodeReadQuorum: $nodeReadQuorum,
            nodeReadGatewayFallback: $fallback,
            invoicesContract: $invoicesContract,
            allowSingleNodeInvoiceReads: $allowSingleNodeInvoiceReads,
            transferContract: self::TRANSFER,
        );
        if ($fast) {
            self::tune($client, ['invoiceRegisterDelayMs' => 0, 'claimedWalletReadDelaysMs' => [0, 0, 0, 0, 0]]);
        }

        return $client;
    }

    /**
     * Sets private timing / clock fields on a client (the client has no public seam for them).
     *
     * @param array<string, mixed> $values
     */
    public static function tune(Client $client, array $values): void
    {
        foreach ($values as $name => $value) {
            (new \ReflectionProperty(Client::class, $name))->setValue($client, $value);
        }
    }

    // ---- the world --------------------------------------------------------

    /** A wallet stream as the ledger holds it. @return array<string, mixed> */
    public static function walletDoc(string $id, array $extra = []): array
    {
        return array_merge(['owner' => self::ID, 'network' => 'niles', 'address' => 'addr-' . substr($id, 0, 2)], $extra);
    }

    /** Put a wallet stream on the ledger. */
    public function putWallet(string $id, array $extra = []): void
    {
        $this->streams[$id] = self::walletDoc($id, $extra);
    }

    /** List these wallets (ids; address `addr-xx`) as the gateway's wallet list for this identity. */
    public function list(string ...$ids): void
    {
        $this->listed = [];
        foreach ($ids as $id) {
            $this->listed[] = self::row($id);
        }
    }

    /** @return array<string, string> */
    public static function row(string $id, ?string $address = null, string $network = 'TRX-NILE'): array
    {
        return ['id' => $id, 'network' => $network, 'address' => $address ?? 'addr-' . substr($id, 0, 2), 'key_method' => 'standard'];
    }

    /** Open entries of a wallet at far-off expiry (they clash). */
    public function openEntries(string $wallet, int $expires, string ...$amounts): void
    {
        $exp = $expires !== 0 ? $expires : self::nowMs() + 3_600_000;
        foreach ($amounts as $a) {
            $this->streams[$wallet]['openInvoices'][Invoices::indexKey('TRX-NILE', '#native', $a)] = ['invoiceId' => 'i' . $a, 'expires' => $exp];
        }
    }

    /** An open invoice of ANOTHER identity at this amount (what makes the amount taken). */
    public function foreignOpen(string $wallet, string $amount, ?int $expires = null): void
    {
        $exp = $expires ?? self::nowMs() + 3_600_000;
        $iid = 'f0f0f0f0' . str_pad($amount, 56, '0', STR_PAD_LEFT);
        $this->streams[$wallet]['openInvoices'][Invoices::indexKey('TRX-NILE', '#native', $amount)] = ['invoiceId' => $iid, 'expires' => $exp];
        $this->streams[$iid] = [
            'kind' => 'varnir.invoice', 'state' => 'open', 'creator' => str_repeat('e', 64), 'wallet' => $wallet,
            'network' => 'TRX-NILE', 'token' => '#native', 'amount' => $amount, 'expires' => $exp,
        ];
    }

    /** The invoice stream a create made, by its umid. @return array<string, mixed> */
    public function invoiceOf(string $umid): array
    {
        return $this->streams[Invoices::idOf($umid)];
    }

    /** The wallet each processed transaction named, in order. @return list<string> */
    public function wallets(): array
    {
        return array_map(static fn (array $s): string => (string) $s['tx']['$o']['wallet']['$stream'], $this->sent);
    }

    /** The amount each processed create carried, in order. @return list<string> */
    public function amounts(): array
    {
        return array_map(static fn (array $s): string => (string) $s['tx']['$i']['owner']['invoice']['amount'], $this->sent);
    }

    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    // ---- the HTTP seam ----------------------------------------------------

    public function send(string $method, string $url, ?string $body, array $headers): ?string
    {
        $r = $this->sendChecked($method, $url, $body, $headers);

        return $r === null ? null : $r['body'];
    }

    public function sendChecked(string $method, string $url, ?string $body, array $headers): ?array
    {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        $path = (string) ($parts['path'] ?? '/');
        if (preg_match('/^node(\d)\./', $host, $m) === 1) {
            $n = (int) $m[1];

            return $path === '/a/stream' ? $this->nodeRead($n, (string) $body) : $this->nodeSubmit($n, (string) $body);
        }
        if ($host === 'gateway.test') {
            return $this->gateway($path);
        }
        if ($host === 'scanner.varnir.site' && $method === 'POST' && $path === '/api/invoices') {
            return $this->scanner((string) $body, $headers);
        }
        throw new \LogicException("unexpected request {$method} {$url}");
    }

    /** @return array{status: int, body: string} */
    private function json(mixed $value): array
    {
        return ['status' => 200, 'body' => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];
    }

    // ---- node reads -------------------------------------------------------

    /** @return array{status: int, body: string} */
    private function nodeRead(int $node, string $body): array
    {
        $this->readHosts[] = "node{$node}";
        $ids = json_decode($body, true, 512, JSON_THROW_ON_ERROR)['$streams'];
        $reply = [];
        foreach ($ids as $id) {
            if (str_ends_with($id, ':stream')) {
                continue;
            }
            $this->reads[] = $id;
            if (isset($this->unreadable[$id])) {
                $reply[] = ['_id' => $id, 'locked' => true];
                continue;
            }
            if ($id === self::REGISTRY && !isset($this->nodeDocs[$node][$id])) {
                $this->streams[$id] = $this->nodeRegistry ?? $this->registry ?? null;
                if ($this->streams[$id] === null) {
                    unset($this->streams[$id]);
                }
            }
            $held = array_key_exists($id, $this->nodeDocs[$node] ?? []) ? $this->nodeDocs[$node][$id] : ($this->streams[$id] ?? null);
            if ($held === null) {
                continue; // not held: an answer (agreed absence), not a failure
            }
            $doc = json_decode((string) json_encode($held, JSON_THROW_ON_ERROR), true); // a fresh copy per read
            if (($this->lagOwner[$id] ?? 0) > 0) {
                $this->lagOwner[$id]--;
                unset($doc['owner']);
            }
            $reply[] = ['_id' => $id, '_rev' => '1-' . md5((string) json_encode($doc))] + $doc;
            $reply[] = ['_id' => "{$id}:stream", '_rev' => '1-m', 'umid' => 'u-' . substr($id, 0, 8)];
        }

        return $this->json($reply);
    }

    // ---- ledger submits ---------------------------------------------------

    /** @return array{status: int, body: string}|null */
    private function nodeSubmit(int $node, string $body): ?array
    {
        if ($body !== $this->lastBody) {
            $this->followUp = null; // new bytes are a new send: a stale follow-up is not this one's
        }
        $this->lastBody = $body;
        if ($this->followUp !== null && !str_contains($body, self::ASSIGN . '@')) {
            $follow = $this->followUp;
            $this->followUp = null;
            if ($follow['mode'] === 'silent') {
                return null;
            }

            return $this->refusal($follow['message']);
        }
        if ($this->allNodesDead || ($this->firstNodeDead && $node === 1)) {
            return null;
        }
        $envelope = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $tx = $envelope['$tx'];
        if (str_starts_with((string) $tx['$contract'], self::ASSIGN)) {
            $this->assigns[] = ['host' => "node{$node}", 'tx' => $tx];
            $this->commit($tx, 'umid-assign-' . count($this->assigns));

            return $this->json(['$umid' => 'umid-assign-' . count($this->assigns), '$summary' => ['vote' => 3, 'commit' => 1, 'errors' => []]]);
        }
        $this->sent[] = ['host' => "node{$node}", 'tx' => $tx, 'sigs' => $envelope['$sigs'], 'raw' => $body];
        if ($this->onSubmit !== null) {
            ($this->onSubmit)($tx);
        }
        if ($this->refusals !== []) {
            return $this->refusal(array_shift($this->refusals));
        }
        $umid = $this->umidOf($body);
        if (in_array($umid, $this->committed, true)) {
            return $this->refusal("Transaction Exists : {$umid}");
        }
        $refused = $this->enforce($tx);
        if ($refused !== null) {
            return $this->refusal($refused);
        }
        $this->committed[] = $umid;
        $this->commit($tx, $umid);
        if ($this->commitThenRefuse !== null) {
            $this->followUp = ['mode' => 'refuse', 'message' => $this->commitThenRefuse];
            $this->commitThenRefuse = null;

            return null;
        }
        if ($this->commitThenCleanRefusal !== null) {
            $message = $this->commitThenCleanRefusal;
            $this->commitThenCleanRefusal = null;

            return $this->refusal($message);
        }
        if ($this->loseReply > 0) {
            $this->loseReply--;
            $this->followUp = ['mode' => 'silent', 'message' => ''];

            return null;
        }
        if ($this->noUmid) {
            return $this->json(['$summary' => ['vote' => 3, 'commit' => 1]]);
        }

        return $this->json(['$umid' => $umid, '$summary' => ['vote' => 3, 'commit' => 1, 'errors' => []], '$streams' => ['new' => []]]);
    }

    /** The umid of a submitted entry, from the bytes as sent (the client writes `$tx` last). */
    private function umidOf(string $body): string
    {
        if ($this->umidRule === 'entry') {
            return hash('sha256', $body);
        }
        $at = strpos($body, ',"$tx":');
        if ($at === false || !str_ends_with($body, '}')) {
            throw new \LogicException('an entry without $tx');
        }

        return hash('sha256', substr($body, $at + 7, -1));
    }

    /** The umid of the n-th committed create or cancel (1-based). */
    public function umid(int $n = 1): string
    {
        return $this->committed[$n - 1] ?? throw new \LogicException("no commit #{$n}");
    }

    /** @return array{status: int, body: string} */
    private function refusal(string $message): array
    {
        return $this->json(['$summary' => ['vote' => 3, 'commit' => 0, 'errors' => [$message]]]);
    }

    /** The contract's own refusals, so a test cannot sign what the ledger would refuse. @param array<string, mixed> $tx */
    private function enforce(array $tx): ?string
    {
        if (($tx['$entry'] ?? null) !== 'create' || !str_starts_with((string) $tx['$contract'], self::INVOICES)) {
            return null;
        }
        $wid = (string) $tx['$o']['wallet']['$stream'];
        $inv = $tx['$i']['owner']['invoice'];
        $wallet = $this->streams[$wid] ?? null;
        if ($wallet === null) {
            return 'Invoices - $o.wallet is not a wallet';
        }
        if (($wallet['owner'] ?? null) !== self::ID) {
            return 'Invoices - the wallet is not owned by the invoice owner';
        }
        $now = self::nowMs();
        $open = array_filter($wallet['openInvoices'] ?? [], static fn (array $v): bool => $v['expires'] > $now);
        $key = Invoices::indexKey($inv['network'], $inv['token'], $inv['amount']);
        if (isset($open[$key])) {
            $next = \Varnir\Integers::add($inv['amount'], '1');
            while (isset($open[Invoices::indexKey($inv['network'], $inv['token'], $next)])) {
                $next = \Varnir\Integers::add($next, '1');
            }

            return "Invoices - INVOICE_AMOUNT_TAKEN {$next}: an open invoice on this wallet already asks for {$inv['amount']}";
        }
        if (count($open) >= $this->walletLimit) {
            return "Invoices - INVOICE_WALLET_FULL: this wallet already has {$this->walletLimit} open invoices";
        }

        return null;
    }

    /** What the ledger does with a COMMITTED transaction. @param array<string, mixed> $tx */
    private function commit(array $tx, string $umid): void
    {
        $contract = (string) $tx['$contract'];
        if (str_starts_with($contract, self::ASSIGN)) {
            if ($this->assignApplies === false) {
                return;
            }
            foreach ($tx['$o'] as $out) {
                $wid = (string) $out['$stream'];
                $this->streams[$wid]['owner'] = self::ID;
                if ($this->afterAssign !== null) {
                    ($this->afterAssign)($wid);
                }
            }

            return;
        }
        if (($tx['$entry'] ?? null) === 'create') {
            $wid = (string) $tx['$o']['wallet']['$stream'];
            $inv = $tx['$i']['owner']['invoice'];
            $iid = Invoices::idOf($umid);
            $this->streams[$wid]['openInvoices'][Invoices::indexKey($inv['network'], $inv['token'], $inv['amount'])] = [
                'invoiceId' => $iid, 'expires' => $inv['expires'],
            ];
            $this->streams[$iid] = ['kind' => 'varnir.invoice', 'state' => 'open', 'creator' => self::ID, 'wallet' => $wid, 'umid' => $umid] + $inv;

            return;
        }
        if (($tx['$entry'] ?? null) === 'cancel') {
            $iid = (string) $tx['$o']['invoice']['$stream'];
            $wid = (string) $tx['$o']['wallet']['$stream'];
            if (isset($this->streams[$iid])) {
                $this->streams[$iid]['state'] = 'cancelled';
                $this->streams[$iid]['closedUmid'] = $umid;
            }
            foreach ($this->streams[$wid]['openInvoices'] ?? [] as $key => $entry) {
                if ($entry['invoiceId'] === $iid) {
                    unset($this->streams[$wid]['openInvoices'][$key]);
                }
            }
        }
    }

    // ---- the gateway and the scanner --------------------------------------

    /** @return array{status: int, body: string} */
    private function gateway(string $path): array
    {
        $this->gatewayRequests[] = $path;
        if ($path === '/users/' . self::ID . '/wallets') {
            return $this->json($this->listed);
        }
        if (preg_match('#^/pregen-pool/claim/([^/]+)/#', $path, $m) === 1) {
            $id = array_shift($this->claimIds);
            if ($id === null) {
                return $this->json(['error' => 'the pool is empty']);
            }
            $this->claimed[] = $m[1];
            $address = $this->claimAddress[$id] ?? 'addr-' . substr($id, 0, 2);
            // The pool wallet exists on the ledger with no owner until AssignOwner commits.
            $this->streams[$id] = ['network' => 'niles', 'address' => $this->ledgerAddress[$id] ?? $address];
            if (!$this->listLag) {
                $this->listed[] = self::row($id, $address);
            }

            return $this->json(['id' => $id, 'address' => $address, 'key_method' => 'standard']);
        }
        // The signing key's authority listing (listLedgerKeys): this client's key, at `$keyStake`, unless unlisted.
        // Its restrictions are the identity's own stream document (`streams[ID]['restrictions']`).
        $decoded = rawurldecode($path);
        if ($decoded === '/console/stream/' . self::ID . ':stream') {
            [, $onWire] = \Varnir\Keys::onWirePublicKey(self::publicKey());

            return $this->json(['authorities' => $this->keyUnlisted ? [] : [['public' => $onWire, 'type' => 'secp256k1', 'stake' => $this->keyStake]]]);
        }
        if ($decoded === '/console/stream/' . self::ID) {
            return $this->json($this->streams[self::ID] ?? ['notFound' => true]);
        }
        if (str_starts_with($path, '/console/stream/' . self::REGISTRY)) {
            return $this->json($this->registry ?? ['notFound' => true]);
        }

        return ['status' => 404, 'body' => 'not found'];
    }

    /** The signing key's stake in the authority listing. */
    public int $keyStake = 100;

    /** The signing key is not among the identity's authorities. */
    public bool $keyUnlisted = false;

    /** The address the LEDGER holds for a pool wallet, where a test wants it to differ from the gateway's. @var array<string, string> */
    public array $ledgerAddress = [];

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private function scanner(string $body, array $headers): array
    {
        if ($this->apiRefusals !== []) {
            return $this->json(['error' => array_shift($this->apiRefusals)]);
        }
        $this->api[] = ['body' => json_decode($body, true, 512, JSON_THROW_ON_ERROR), 'raw' => $body, 'headers' => $headers];
        if ($this->apiRaw !== null) {
            return ['status' => 200, 'body' => $this->apiRaw];
        }

        return $this->json($this->apiResponse);
    }

    /** The registry with a USDT on Nile and one on Sepolia. */
    public function usdtRegistry(?int $decimals = 6): void
    {
        $entry = ['symbol' => 'USDT'] + ($decimals === null ? [] : ['decimals' => $decimals]);
        $this->registry = ['tokens' => [
            'TRX-NILE' => [self::USDT => $entry],
            'SEP' => ['1c7d4b196cb0c7b01d743fbc6116a902379c7238' => ['symbol' => 'USDT', 'decimals' => 6]],
        ]];
    }

    public static function publicKey(): string
    {
        return \Varnir\Signing::publicKeyFor(self::KEY);
    }

    /** Keep Keys referenced for static analysers: the world signs with a plain secp256k1 key. */
    public static function keyType(): string
    {
        return Keys::keyTypeOf(self::KEY);
    }
}
