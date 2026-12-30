<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;
use Activeledger\JsonObject;

/**
 * Acts for exactly one Varnir identity.
 *
 * It holds a private key and an identity, and every write is signed with that
 * key. It cannot be pointed at another identity - construct a second client.
 *
 * TWO BASE URLS, not one, because there are two services:
 *
 *  - the GATEWAY, a list of interchangeable minigate nodes walked until one
 *    answers. Ledger reads and writes; a write carries a signed $sigs
 *    envelope, a read carries nothing.
 *  - the API, scanner-web, a single origin under /api/. The GET reads are
 *    deliberately UNSIGNED so a browser sends them without a CORS preflight;
 *    the four write/settings routes carry signed X-Varnir-* headers.
 *
 * A client constructed without an apiBaseUrl refuses the api methods by
 * name rather than aiming "/api/..." at a gateway that has no such route.
 */
final class Client
{
    use Commerce;
    use Exchange;
    use Holds;
    use LedgerInvoices;
    use OrderApprovals;
    use Proposals;
    use Recovery;
    use Tenancy;
    use WalletChecks;
    use Wallets;

    /**
     * How long an unsubmitted transaction stays valid, and the default for
     * `expireAfterSeconds`.
     *
     * Three minutes, matching the reference's `LEDGER_TX_TTL_MS` and the
     * Python, Go and Rust ports. This port defaulted to fifteen, and nothing
     * caught it: the request vectors normalise `$expire` away, so a
     * transaction that stayed replayable five times longer than every other
     * client intends looked identical in every test.
     */
    public const LEDGER_TX_TTL_SECONDS = 180;

    /**
     * A key deliberately attached in place of the onboarding key - see
     * useApiKey. Null means REST signs with the identity's own key.
     *
     * @var array{0: string, 1: string}|null [privateKey, publicKey]
     */
    private ?array $apiKey = null;

    /** How long a switch-off refusal of a self-added tenancy tag is remembered, in seconds (in memory, per client). */
    public const TAG_FREE_OFF_MEMORY_SECONDS = 300;

    /** @var array{until: float, tm: string|false}|null a remembered switch-off refusal and the `tm` it was seen with */
    private ?array $tagFreeOff = null;

    private function __construct(
        public readonly string $identity,
        private readonly string $privateKey,
        /** Ledger nodes: where a signed transaction goes. */
        private readonly Transport $nodes,
        /** Minigate gateways: where every read goes. */
        private readonly Transport $gateway,
        private readonly ?ApiTransport $api,
        private readonly string $transferContract,
        private readonly string $keysContract,
        private readonly string $swapContract,
        private readonly string $assignOwnerContract,
        private readonly string $tokenRegistryStream,
        private readonly string $namespace,
        private readonly int $expireAfterSeconds,
        /** The ledger nodes again, with the shorter timeout of a node read (POST /a/stream). */
        private readonly Transport $nodeReads,
        private readonly int $nodeReadQuorum,
        private readonly bool $nodeReadGatewayFallback,
        /** Varnir.Recovery - social recovery. Needed only by the recovery methods. */
        private readonly string $recoveryContract = '',
        /** Varnir.Tenants - tenant membership records. Needed only by leaveTenant. */
        private readonly string $tenantsContract = '',
        /** Varnir.Plans and its config stream: what a wallet check signs its credit hold against. */
        private readonly string $plansContract = '',
        private readonly string $plansConfig = '',
        /** Varnir.Invoices - invoices on the ledger. Needed only by createInvoice and cancelInvoice. */
        private readonly string $invoicesContract = '',
        /** Allow invoice reads from one node outside the testnet (a private dev or test ledger only). */
        private readonly bool $allowSingleNodeInvoiceReads = false,
        /** Allow recovery reads from `nodeReadQuorum` nodes even when it is 1 (a private dev or test ledger only). */
        private readonly bool $allowSingleNodeRecoveryReads = false,
    ) {
    }

    /**
     * Builds a client, refusing anything it cannot act correctly with.
     *
     * Falcon-512 is rejected HERE rather than at the first signature: a
     * client that constructs and then fails every write has told the caller
     * nothing useful at the point they could still choose a different key.
     * Every method inherits that one check; none repeats it.
     *
     * The deployment-specific ids - contracts, the token registry stream -
     * are OPTIONS, never constants baked in here. This SDK has no idea which
     * deployment it is pointed at, and a hardcoded registry id would have
     * any other deployment silently reading the wrong registry: wrong
     * decimals, wrong symbols, on the money path. Each is required by the
     * methods that need it, with an error naming the option to set.
     *
     * @param list<string> $nodes ledger nodes, tried in order
     * @param list<string>|null $gateways read gateways; defaults to $nodes,
     *        which is right for a local deployment where one host is both
     *        and wrong for testnet, where they are different hosts
     * @param HttpClient|null $http replaces the network entirely - a
     *        different HTTP stack, or this package's own request vectors
     * @param int $nodeReadQuorum for reads made straight from the ledger
     *        nodes (the tenant master, a sub-tenant's parent and this
     *        identity's membership, for transferOnLedger's `tenant`): how many
     *        nodes must return the same state. A whole number, at least 1; the
     *        default 1 reads from ONE node (the first in `$nodes` order that
     *        answers), 2 or more is strict agreement.
     * @param bool $nodeReadGatewayFallback when a node read reaches no
     *        quorum, read that stream once through the gateways instead.
     *        Off by default: with it off no gateway is contacted on that path.
     * @param int $nodeReadTimeoutSeconds per-node wait for a node read
     * @param string $recoveryContract the Varnir.Recovery contract id, for the
     *        social-recovery methods (setupRecovery ... getRecovery). They send to and
     *        read from `$nodes` only, never the gateways, and their reads need
     *        `max(nodeReadQuorum, 2)` agreeing nodes unless `allowSingleNodeRecoveryReads`
     *        is set
     * @param string $tenantsContract the Varnir.Tenants contract id, for leaveTenant
     * @param string $plansContract the Varnir.Plans contract id, and
     * @param string $plansConfig its config stream (`varnir.plans.config`):
     *        both are needed to place a wallet check's credit hold
     * @param string $invoicesContract the Varnir.Invoices contract id, for createInvoice and
     *        cancelInvoice (invoices on the ledger). Empty: they refuse with VALIDATION and name
     *        createScannerInvoice. The invoice reads (the pay-to address, the next free amount,
     *        the retry lookup) need `max(nodeReadQuorum, 2)` agreeing nodes unless this is the
     *        testnet's id (Invoices::TESTNET_CONTRACT) or `allowSingleNodeInvoiceReads` is set,
     *        and never use the gateway fallback.
     * @param bool $allowSingleNodeInvoiceReads read invoices from the quorum the client was given
     *        (one node by default) for a contract that is not the testnet's: a private dev or
     *        test ledger only
     * @param bool $allowSingleNodeRecoveryReads read the recovery streams (a guardian config, a
     *        record) from `nodeReadQuorum` nodes even when it is 1: a private dev or test ledger only
     */
    public static function create(
        string $identity,
        string $privateKey,
        array $nodes,
        string $transferContract = '',
        string $keysContract = '',
        string $namespace = 'varnir',
        int $expireAfterSeconds = self::LEDGER_TX_TTL_SECONDS,
        ?array $gateways = null,
        string $apiBaseUrl = '',
        string $tokenRegistryStream = '',
        string $swapContract = '',
        string $assignOwnerContract = '',
        ?HttpClient $http = null,
        int $nodeReadQuorum = NodeRead::DEFAULT_QUORUM,
        bool $nodeReadGatewayFallback = false,
        int $nodeReadTimeoutSeconds = 10,
        string $recoveryContract = '',
        string $tenantsContract = '',
        string $plansContract = '',
        string $plansConfig = '',
        string $invoicesContract = '',
        bool $allowSingleNodeInvoiceReads = false,
        bool $allowSingleNodeRecoveryReads = false,
    ): self {
        if ($nodeReadQuorum < 1) {
            throw new VarnirException(
                ErrorCode::Validation,
                "nodeReadQuorum must be a whole number of at least 1 (1 = one node, 2 or more = that many nodes must agree); got {$nodeReadQuorum}."
            );
        }
        if ($http === null && !extension_loaded('curl')) {
            throw new VarnirException(
                ErrorCode::Validation,
                'Reading from the ledger nodes needs ext-curl (a total per-node deadline and concurrent reads); '
                . 'install the curl extension, or pass an $http client that enforces its own total timeout.'
            );
        }
        if ($identity === '') {
            throw new VarnirException(ErrorCode::Validation, 'an identity is required');
        }
        if ($privateKey === '') {
            throw new VarnirException(ErrorCode::Validation, 'a private key is required');
        }
        if (Keys::keyTypeOf($privateKey) === Keys::FALCON_512) {
            throw Keys::falconUnsupported('Client::create');
        }
        if ($nodes === []) {
            throw new VarnirException(ErrorCode::Validation, 'at least one node URL is required');
        }
        if ($gateways === []) {
            throw new VarnirException(ErrorCode::Validation, 'gateways must be a non-empty list, or null to reuse the nodes');
        }

        return new self(
            $identity,
            $privateKey,
            new Transport($nodes, http: $http),
            new Transport($gateways ?? $nodes, http: $http),
            $apiBaseUrl === '' ? null : new ApiTransport($apiBaseUrl, http: $http),
            $transferContract,
            $keysContract,
            $swapContract,
            $assignOwnerContract,
            $tokenRegistryStream,
            $namespace,
            $expireAfterSeconds,
            new Transport($nodes, $nodeReadTimeoutSeconds, $http),
            $nodeReadQuorum,
            $nodeReadGatewayFallback,
            $recoveryContract,
            $tenantsContract,
            $plansContract,
            $plansConfig,
            $invoicesContract,
            $allowSingleNodeInvoiceReads,
            $allowSingleNodeRecoveryReads,
        );
    }

    /**
     * Puts a key on the ledger and hands back a client for the identity it
     * created.
     *
     * SAFE TO CALL AGAIN WITH THE SAME KEY. The identity id is a pure
     * function of the public key - sha256(publicKey + "identity"), the same
     * name the onboard contract gives the stream - so this computes it,
     * asks the ledger whether it already exists, and submits nothing if it
     * does. Onboarding is single-use and, once done, terminal.
     *
     * The key must be ml-dsa-65 or secp256k1; Keys::generateKey() defaults
     * to the former for exactly this reason. Falcon-512 is refused, and
     * that refusal is narrower than it reads: Falcon is Varnir's own default
     * key type, not a ledger requirement, and the transaction below names
     * whichever type the key actually is - so an identity onboarded from
     * here is a full identity, whose owner key this SDK can then use for
     * everything.
     *
     * @param list<string> $nodes
     * @param list<string>|null $gateways
     */
    public static function onboard(
        string $privateKey,
        array $nodes,
        string $onboardContract,
        string $transferContract = '',
        string $keysContract = '',
        string $namespace = 'varnir',
        int $expireAfterSeconds = 900,
        ?array $gateways = null,
        string $apiBaseUrl = '',
        string $tokenRegistryStream = '',
        string $swapContract = '',
        string $assignOwnerContract = '',
        ?HttpClient $http = null,
    ): self {
        if ($onboardContract === '') {
            throw new VarnirException(
                ErrorCode::Validation,
                'onboard needs the onboard contract id for this deployment. Pass onboardContract to Client::onboard().'
            );
        }

        // The UNTAGGED public key and its type, separately - exactly as they
        // go in the $i input, and exactly what the identity hashes over. A
        // falcon-512 key is refused by publicKeyFor before anything else
        // happens.
        [$keyType, $onWire] = Keys::onWirePublicKey(Signing::publicKeyFor($privateKey));
        $identity = Keys::computeIdentity($onWire);

        $client = self::create(
            identity: $identity,
            privateKey: $privateKey,
            nodes: $nodes,
            transferContract: $transferContract,
            keysContract: $keysContract,
            namespace: $namespace,
            expireAfterSeconds: $expireAfterSeconds,
            gateways: $gateways,
            apiBaseUrl: $apiBaseUrl,
            tokenRegistryStream: $tokenRegistryStream,
            swapContract: $swapContract,
            assignOwnerContract: $assignOwnerContract,
            http: $http,
        );

        // Ground truth, not a cache: if the ledger already has it there is
        // nothing to submit and the existing identity is the answer.
        if ($client->identityExists()) {
            return $client;
        }

        $tx = Transactions::onboard(
            $onWire,
            $keyType,
            self::contractRef($onboardContract),
            $namespace,
            $client->expire(),
        );
        $signature = Signing::signPayload(Transactions::canonical($tx), $privateKey);

        try {
            $response = $client->nodes->submitEnvelope(Transactions::onboardEnvelope($tx, $signature));
        } catch (VarnirException $e) {
            // The key was onboarded between the check above and this
            // submission - rare, but the collision is real and its answer is
            // just the computed id. "Deterministic Stream Name Exists"
            // classifies to ALREADY_SETTLED, because onboarding is
            // single-use and, once done, terminal.
            if ($e->errorCode === ErrorCode::AlreadySettled) {
                return $client;
            }
            // Onboarding the same key again returns the identity it already made.
            throw $e->repeatSafe(true);
        }

        // The id is computed rather than read back, which is what made the
        // exists-check above valid in the first place. So if the ledger
        // names a different stream, the derivation and the contract disagree
        // about what this key's identity IS - worth failing loudly over,
        // because every later call would silently address the wrong stream.
        $created = $response['raw']['$streams']['new'] ?? [];
        if (is_array($created) && $created !== []) {
            $ids = array_column($created, 'id');
            if ($ids !== [] && !in_array($identity, $ids, true)) {
                throw new VarnirException(
                    ErrorCode::Validation,
                    sprintf(
                        'onboarding committed but the ledger named %s, not the computed identity %s - '
                        . 'this SDK and the contract disagree about how an identity is derived from a key',
                        implode(', ', array_map('strval', $ids)),
                        $identity,
                    )
                );
            }
        }

        return $client;
    }

    /**
     * The recovery record id and the new identity id a given public key would
     * get, computed locally - no transaction, no network call.
     *
     * @return array{recordId: string, newIdentity: string}
     */
    public static function recoveryIds(string $publicKey): array
    {
        return Keys::recoveryIds($publicKey);
    }

    /** Milliseconds since epoch, stamped as $expire. */
    private function expire(): int
    {
        return (time() + $this->expireAfterSeconds) * 1000;
    }

    /**
     * A contract id as a transaction references it.
     *
     * Activeledger addresses a contract by id AND version, and omitting the
     * version does not default - it fails to resolve. An id that already
     * carries one is left alone, so a caller pinning a specific version can.
     */
    private static function contractRef(string $id): string
    {
        return str_contains($id, '@') ? $id : $id . '@1';
    }

    /** @return non-empty-string */
    private function requireOption(string $value, string $option, string $action): string
    {
        if ($value === '') {
            throw new VarnirException(
                ErrorCode::Validation,
                "{$action} needs the {$option} for this deployment, which this client was not given. "
                . "Pass {$option} to Client::create()."
            );
        }

        return $value;
    }

    /** The scanner API, or a refusal naming the option that would enable it. */
    private function requireApi(string $action): ApiTransport
    {
        if ($this->api === null) {
            throw new VarnirException(
                ErrorCode::Validation,
                "{$action} calls Varnir's own REST API, which needs a base URL this client was not given. "
                . 'Pass apiBaseUrl to Client::create().'
            );
        }

        return $this->api;
    }

    // ---- Reads: the ledger -------------------------------------------------

    /**
     * This identity's on-ledger stream document, exactly as stored.
     *
     * Consensus state, read straight off a gateway rather than through any
     * index - and no key material is or ever will be in here.
     */
    public function getIdentityStream(): array
    {
        return self::asDocument($this->gateway->getStream($this->identity), "the stream for '{$this->identity}'");
    }

    /**
     * Does an identity exist? A ground-truth read of the ledger's own
     * document store, not of an index or a cache. Defaults to this client's
     * own identity.
     *
     * SWALLOWS ERRORS AND RETURNS FALSE, matching the reference. The answer
     * is deliberately a plain bool: callers use it as a branch, and a
     * throwing existence check would turn every gateway hiccup into a
     * failed onboard.
     */
    public function identityExists(?string $identity = null): bool
    {
        try {
            $body = $this->gateway->get('/identity/' . rawurlencode($identity ?? $this->identity) . '/exists');
        } catch (\Throwable) {
            return false;
        }

        return is_array($body) && ($body['exists'] ?? null) === true;
    }

    /**
     * Every token this network credits, from the on-ledger registry.
     *
     * Read straight off the stream rather than through an index, so it is
     * consensus state and not a cache that can drift from what the deposit
     * detector is actually using.
     *
     * @return list<VarnirToken>
     */
    public function listTokens(): array
    {
        $stream = $this->requireOption($this->tokenRegistryStream, 'tokenRegistryStream', 'listTokens');
        $doc = self::asDocument($this->gateway->getStream($stream), 'the token registry');

        return self::tokensOf($doc);
    }

    /**
     * The tokens in a registry document (the one parser for the gateway read and the agreed node read).
     *
     * @param array<string, mixed> $doc
     * @return list<VarnirToken>
     */
    private static function tokensOf(array $doc): array
    {
        $tokens = [];
        foreach (($doc['tokens'] ?? []) as $network => $entries) {
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $address => $meta) {
                $tokens[] = VarnirToken::fromRegistry((string) $network, (string) $address, is_array($meta) ? $meta : []);
            }
        }

        return $tokens;
    }

    /**
     * One token by network and contract address, or null if this network
     * does not credit it. Address matching is case-insensitive and tolerates
     * an 0x or Tron 41 prefix, because callers get addresses from chain data
     * in every spelling.
     */
    public function getToken(string $network, string $address): ?VarnirToken
    {
        $wanted = VarnirToken::normaliseAddress($address);
        foreach ($this->listTokens() as $token) {
            if (strcasecmp($token->network, $network) === 0
                && VarnirToken::normaliseAddress($token->address) === $wanted) {
                return $token;
            }
        }

        return null;
    }

    /**
     * This identity's L2 balances, read straight off its own ledger stream -
     * the running totals Varnir.Deposit maintains as deposits are credited,
     * already summed across however many wallets fed them. One entry per
     * network and token (VarnirBalance): scale and ticker from the on-ledger
     * token registry, then what is reserved by this identity's own open
     * resting orders, then what is held for its approved ones.
     *
     * L2, not L1: this is the ledger's own book-keeping, not a live RPC call
     * against a specific wallet's on-chain balance.
     *
     * Two best-effort reads must not fail the balances themselves, because
     * the raw amounts are exact without them: a registry that cannot be read
     * leaves a token's scale unknown (`amount` and `decimals` null), and a
     * book that cannot be read leaves `reservedKnown` false. An approved
     * order's give is already out of the balance (in its hold), so it is not
     * reserved a second time; a partition that is only held is listed too.
     *
     * @return list<VarnirBalance>
     */
    public function getBalances(): array
    {
        $stream = $this->getIdentityStream();
        // One registry read for the whole set; a failure to read it must not
        // fail the balances.
        try {
            $registry = $this->listTokens();
        } catch (\Throwable) {
            $registry = [];
        }
        try {
            $reservedMap = $this->reservedByPartition(OrderProposals::heldOrderHashes($stream));
        } catch (VarnirException $e) {
            $reservedMap = null;
            $this->warnAdvisory('getBalances', $e);
        }
        $heldMap = OrderProposals::heldByPartition($stream);

        // Every partition with a balance, plus any that is only held.
        /** @var array<string, array<string, array<string, mixed>>> $partitions */
        $partitions = [];
        $layer2 = is_array($stream['layer2'] ?? null) ? $stream['layer2'] : [];
        foreach ($layer2 as $ledgerCode => $tokens) {
            $partitions[(string) $ledgerCode] = is_array($tokens) ? $tokens : [];
        }
        foreach (array_keys($heldMap) as $key) {
            $sep = strpos($key, ':');
            $ledgerCode = substr($key, 0, $sep === false ? null : $sep);
            $token = $sep === false ? '' : substr($key, $sep + 1);
            $partitions[$ledgerCode][$token] ??= ['balance' => '0'];
        }

        $balances = [];
        foreach ($partitions as $ledgerCode => $tokens) {
            $cfg = Networks::chainConfig((string) $ledgerCode);
            // Only an exact ledger-code match names a chain; chainConfig also
            // answers to aliases, which a ledger stream never carries.
            $chain = $cfg !== null && $cfg->ledgerCode === (string) $ledgerCode ? $cfg : null;
            foreach ($tokens as $token => $data) {
                $token = (string) $token;
                $raw = is_array($data) && is_string($data['balance'] ?? null) ? $data['balance'] : '0';
                $key = $ledgerCode . ':' . $token;
                $held = $heldMap[$key] ?? '0';
                $reservedRaw = $reservedMap[$key] ?? '0';
                $rawKnown = Integers::isInteger($raw);
                $available = $rawKnown ? (Integers::cmp($raw, $reservedRaw) > 0 ? Integers::sub($raw, $reservedRaw) : '0') : $raw;
                $reserved = $rawKnown ? $reservedRaw : '0';
                $reservedKnown = $reservedMap !== null && $rawKnown;

                if ($token === '#native') {
                    $balances[] = new VarnirBalance(
                        $chain?->alias,
                        null,
                        $chain?->nativeSymbol ?? (string) $ledgerCode,
                        $raw,
                        $chain !== null ? self::amountOrNull($raw, $chain->nativeDecimals) : null,
                        $chain?->nativeDecimals,
                        $reserved,
                        $available,
                        $reservedKnown,
                        $held,
                    );
                    continue;
                }

                // The registry is the only correct source for a token's scale.
                $meta = null;
                foreach ($registry as $entry) {
                    if (strcasecmp($entry->network, (string) $ledgerCode) === 0
                        && VarnirToken::normaliseAddress($entry->address) === VarnirToken::normaliseAddress($token)) {
                        $meta = $entry;
                        break;
                    }
                }
                $legacy = $meta === null ? (self::LEGACY_SYMBOL_DECIMALS[strtoupper($token)] ?? null) : null;
                $decimals = $meta?->decimals ?? $legacy['decimals'] ?? null;
                $balances[] = new VarnirBalance(
                    $chain?->alias,
                    $token,
                    $meta?->symbol ?? $legacy['symbol'] ?? $token,
                    $raw,
                    $decimals === null ? null : self::amountOrNull($raw, $decimals),
                    $decimals,
                    $reserved,
                    $available,
                    $reservedKnown,
                    $held,
                );
            }
        }

        return $balances;
    }

    /**
     * The ticker and scale of the bare symbols a stream may still be keyed
     * by. Not a token table - anything current is resolved through the
     * on-ledger registry by listTokens().
     */
    private const LEGACY_SYMBOL_DECIMALS = [
        'USDT' => ['symbol' => 'USDT', 'decimals' => 6],
        'TETHER' => ['symbol' => 'USDT', 'decimals' => 6],
    ];

    private static function amountOrNull(string $raw, int $decimals): ?string
    {
        try {
            return Amounts::fromRaw($raw, $decimals);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * An identity's recent transactions: the value movements it took part in
     * (l2 transfers, each leg of a swap, withdrawals, deposits), served by
     * the scanner's D1 activity feed through the gateway's /transactions
     * route — the same store the explorer renders.
     *
     * Defaults to THIS client's identity. It is a filter, not a credential:
     * the feed is public, exactly like the explorer page it backs.
     *
     * The defaults are IN the recorded request, so they are part of the
     * contract rather than a convenience: `?identity=<this>&from=0&limit=25`.
     *
     * @return array<mixed>
     */
    public function listTransactions(int $from = 0, int $limit = 25, ?string $identity = null): array
    {
        $id = $identity ?? $this->identity;
        return $this->gateway->getJson("/transactions?identity={$id}&from={$from}&limit={$limit}");
    }

    /**
     * One submitted transfer's receipt, or null while it is still working
     * its way through the gateway's presign queue.
     *
     * "Not found" and "not finished yet" are the same answer from this
     * route, by design, so both come back as null rather than as an error -
     * including the bare plain-text body it answers with on a 200.
     *
     * Once non-null, CHECK `success`: a refunded, FAILED withdrawal is a
     * receipt too, not the absence of one.
     *
     * @return array<mixed>|null
     */
    public function getTransfer(string $umid): ?array
    {
        try {
            $body = $this->gateway->get('/receipt/' . rawurlencode($umid));
        } catch (VarnirException) {
            return null;
        }

        return is_array($body) ? $body : null;
    }

    /**
     * Every authority attached to this identity, with its role, scopes,
     * policy and expiry.
     *
     * TWO READS, and both are in the vector: the authorities live on the
     * identity's META document (`{identity}:stream`) while the restrictions
     * that scope them live on the stream state. Neither alone describes a
     * key.
     *
     * A node's not-found or error reply is refused rather than read as an
     * identity with no keys at all - the difference between "this key is not
     * attached" and "the gateway hiccuped" decides whether a caller
     * re-provisions.
     *
     * @return list<LedgerKey>
     */
    public function listLedgerKeys(): array
    {
        $meta = self::asDocument(
            $this->gateway->getStream($this->identity . ':stream'),
            "listLedgerKeys: the authorities for '{$this->identity}'"
        );
        $state = self::asDocument(
            $this->gateway->getStream($this->identity),
            "listLedgerKeys: the stream state for '{$this->identity}'"
        );

        $restrictions = is_array($state['restrictions'] ?? null) ? $state['restrictions'] : [];
        $keys = [];
        foreach (($meta['authorities'] ?? []) as $authority) {
            if (!is_array($authority) || !is_string($authority['public'] ?? null)) {
                continue;
            }
            $keys[] = LedgerKey::fromAuthority($authority, $restrictions);
        }

        return $keys;
    }

    /** One attached key by its public half, or null. */
    public function findLedgerKey(string $publicKey): ?LedgerKey
    {
        [, $onWire] = Keys::onWirePublicKey($publicKey);
        foreach ($this->listLedgerKeys() as $key) {
            if (LedgerKey::sameKey($key->publicKey, $onWire)) {
                return $key;
            }
        }

        return null;
    }

    // ---- Writes: money -----------------------------------------------------

    /**
     * Sends `amount` to `to`, choosing where it settles per `$settlement`
     * (default Settlement::Auto):
     *
     *  - `to` is a Varnir identity (self::isIdentityId): always settles on
     *    the ledger via transferOnLedger() - no lookup needed, no L1 gas.
     *  - `to` is an L1 address: Auto/Ledger look it up first with
     *    GET /wallets/by-address/<ledgerCode>/<to>. If it names a Varnir
     *    wallet with a live owner, the transfer settles on the ledger the
     *    same way, carrying wallet/toAddress so the contract can confirm the
     *    wallet's owner still matches before crediting it. If the lookup
     *    finds nothing (404), the wallet has no owner (an unassigned pool
     *    wallet), or Settlement::L1 was passed (skipping the lookup
     *    entirely), it falls back to sendOnL1 - the pre-existing L1
     *    withdrawal path this method used to be. A lookup failure that is
     *    NOT a 404 (an outage, a timeout) also falls back under Auto, since
     *    a lookup being unavailable should never block a payment - but is
     *    rethrown under Ledger, which never silently downgrades to L1.
     *  - The wallet's owner having been recovered to a successor identity
     *    (Varnir.Recovery) refuses the ledger credit outright. Auto falls
     *    back to L1 for this case too - the deposit lands there and is
     *    later swept to the new identity - while Ledger rethrows.
     *  - Settlement::Ledger with no ledger route available throws a
     *    VarnirException (VALIDATION) and sends nothing.
     *
     * Every result carries settledOn so a caller can tell which path was
     * actually taken. See sendOnL1()'s own doc comment for everything about
     * the L1 path itself (presign, native vs token, the co-sign/treasury
     * proposal case) - none of that changed, it just moved there.
     *
     * $speed is the payout speed an L1 withdrawal should go out at
     * (PayoutSpeed, or its string value: 'economy', 'standard', 'instant').
     * Checked FIRST, before anything - the address lookup included - goes
     * out: an unknown value is a VarnirException (VALIDATION) and nothing is
     * sent, whichever route the send would have taken. It applies only to an
     * L1 withdrawal that actually goes out; a ledger settlement or a held
     * transfer ignores it. Payout speeds are not built on the network yet -
     * every withdrawal still goes out immediately at the Standard rate - so
     * the choice is only recorded (see recordWithdrawalSpeed()). It is never
     * part of the signed transaction: it does not change the $tx, the umid
     * or the repeat-payment fingerprint.
     *
     * $maxTenantFee (smallest unit; OPTIONAL, HIGHLY RECOMMENDED) is the most
     * tenancy fee a member agreed to, signed as the fee bound. On the ledger
     * route see transferOnLedger(). An L1 withdrawal by a member names its
     * shard too (W2, member-paid) and the cap bounds the tenancy's
     * `withdrawal` fee, which differs from its `transfer` fee: quote both with
     * quoteTenantFee() and pass the one for the route the send takes (pin
     * $settlement), or the larger when the route is not known. A cap below
     * the fee quoted at build time is refused before signing (VALIDATION) on
     * either route.
     */
    public function send(
        string $chain,
        string $to,
        string $amount,
        ?string $token = null,
        Settlement $settlement = Settlement::Auto,
        ?string $ref = null,
        bool $repeat = false,
        PayoutSpeed|string|null $speed = null,
        ?string $maxTenantFee = null,
    ): SendResult {
        // Checked before anything - including the address lookup - goes out.
        $speed = self::validatePayoutSpeed($speed);
        self::validateRef($ref, 'send');
        // The destination must be a well-formed address for THIS network before
        // the by-address lookup, the ledger or a signature sees it (core
        // contract 5.2). An identity id is a ledger target, not an L1 address,
        // unless the caller pinned L1.
        if ($settlement === Settlement::L1 || !self::isIdentityId($to)) {
            L1Address::assertValid($chain, $to);
        }
        if ($settlement === Settlement::L1) {
            return $this->sendOnL1($chain, $to, $amount, $token, $ref, $repeat, $speed, $maxTenantFee);
        }

        $cfg = Networks::chainConfig($chain)
            ?? throw new VarnirException(ErrorCode::Validation, "unknown chain \"{$chain}\"");

        if (self::isIdentityId($to)) {
            $moved = $this->transferOnLedger($chain, $to, $amount, $token, ref: $ref, repeat: $repeat, maxTenantFee: $maxTenantFee);

            return new SendResult($moved->umid, settled: $moved->settled, held: $moved->held, proposal: $moved->proposal, settledOn: 'ledger', hold: $moved->hold);
        }

        $owner = null;
        $walletId = null;
        try {
            $found = $this->gateway->getChecked(
                '/wallets/by-address/' . rawurlencode($cfg->ledgerCode) . '/' . rawurlencode($to)
            );
            if (is_array($found)) {
                $owner = $found['owner'] ?? null;
                $walletId = $found['id'] ?? null;
            }
        } catch (\Throwable $error) {
            // 404 = not a Varnir address. Any other failure: Auto must not
            // block a payment on a lookup outage, but Ledger must never
            // fall back to L1.
            if ($settlement === Settlement::Ledger && !self::isNotFoundLookup($error)) {
                throw $error;
            }
        }

        if (is_string($owner) && $owner !== '' && is_string($walletId) && $walletId !== '') {
            try {
                $moved = $this->transferOnLedger($chain, $owner, $amount, $token, wallet: $walletId, toAddress: $to, ref: $ref, repeat: $repeat, maxTenantFee: $maxTenantFee);

                return new SendResult($moved->umid, settled: $moved->settled, held: $moved->held, proposal: $moved->proposal, settledOn: 'ledger', hold: $moved->hold);
            } catch (VarnirException $error) {
                // The wallet's owner has been recovered to a new identity.
                // On L1 the deposit lands and is swept to the new identity,
                // so Auto goes there.
                if ($settlement === Settlement::Ledger || !str_contains($error->getMessage(), 'Identity recovered')) {
                    throw $error;
                }

                return $this->sendOnL1($chain, $to, $amount, $token, $ref, $repeat, $speed, $maxTenantFee);
            }
        }

        if ($settlement === Settlement::Ledger) {
            throw new VarnirException(
                ErrorCode::Validation,
                "{$to} is not a Varnir identity or wallet on {$chain}, and settlement 'ledger' does not allow L1"
            );
        }

        return $this->sendOnL1($chain, $to, $amount, $token, $ref, $repeat, $speed, $maxTenantFee);
    }

    /**
     * Withdraws to a Layer-1 address - the pre-existing L1 withdrawal path,
     * called directly when Settlement::L1 is requested, and as the fallback
     * from send()'s ledger-routing logic in every other case.
     *
     * The amount is a human decimal STRING, scaled here against the chain's
     * own decimals. Read the result: settled and held are different outcomes
     * and only one of them moved money.
     *
     * A withdrawal that went out (not held, no proposal) carries $speed, or
     * PayoutSpeed::DEFAULT when none was given; an EXPLICIT $speed is also
     * recorded with the API, best-effort, and speedRecorded says whether it
     * was stored. An omitted speed sends no extra request, so an existing
     * caller's traffic is unchanged.
     *
     * A MEMBER of a tenancy (TenantTag::identityTenancy, the rule
     * transferOnLedger() tags by) names its shard UNSIGNED in `$o.tenant`
     * with the fee bound `$i.owner.tenant = {version, [parentVersion,]
     * [maxFee]}` (TenantTag::buildMemberWithdrawal, W2): with tag-free fees on,
     * the member pays Varnir's price from its own credits and the tenancy's
     * `withdrawal` fee goes to the shard; SendResult::$tenant says how much.
     * With them off the ledger refuses the shard (a switch-off refusal) and
     * the plain withdrawal is sent once more, remembered for
     * TAG_FREE_OFF_MEMORY_SECONDS as for a transfer. $retryOf is set on the
     * one rebuild that names the shard after a remembered switch-off went
     * stale: the refusal that started it, thrown as is (no second send) when
     * the fresh reads find no usable tenancy.
     */
    private function sendOnL1(
        string $chain,
        string $to,
        string $amount,
        ?string $token,
        ?string $ref = null,
        bool $repeat = false,
        ?PayoutSpeed $speed = null,
        ?string $maxTenantFee = null,
        ?VarnirException $retryOf = null,
    ): SendResult {
        $leg = $this->resolveAssetLeg($chain, $token, $amount, 'send');
        $contract = self::contractRef($this->requireOption($this->transferContract, 'transferContract', 'send'));
        // Rebuilt for each send.
        $plain = fn (): JsonObject => Transactions::send(
            $this->identity,
            $leg['network'],
            $leg['token'],
            $leg['amount'],
            $to,
            $contract,
            $this->namespace,
            $this->expire(),
            ref: $ref,
            repeat: $repeat,
        );

        // A member names its shard (W2); everyone else sends the plain withdrawal.
        $own = $this->buildOwnWithdrawal($plain(), $leg['amount'], $maxTenantFee);
        $member = $own['built'];
        if ($retryOf !== null && $member === null) {
            throw $retryOf;
        }
        // Advisory phantom-order guard: a withdrawal must not strand this
        // identity's own open resting orders. Best-effort - see the method.
        // A member's withdrawal also debits the tenancy fee, in the same asset.
        $this->assertWithinAvailable(
            $leg['network'],
            $leg['token'],
            $member !== null ? Integers::add($leg['amount'], $member['quote']['fee']) : $leg['amount'],
            'send'
        );

        $sentMember = $member;
        try {
            // A member's withdrawal writes the tenancy's shard: it enters at
            // the tenant family's node, as a tagged transfer does.
            $result = $member !== null
                ? $this->submitTransfer($member['tx'], 'l1', $member['entryLabel'], 'l1')
                : $this->submitTransfer($plain(), settledOn: 'l1', kind: 'l1');
        } catch (VarnirException $error) {
            // Plain only because a switch-off refusal was remembered, and
            // refused "name its shard": the switch has since been turned on.
            // Forget it and build the withdrawal again, naming the shard
            // (fresh reads), once, in this same call.
            if ($member === null && $own['remembered'] && str_contains($error->getMessage(), TenantTag::NAME_ITS_SHARD)) {
                $this->tagFreeOff = null;
                if ($retryOf !== null || $error->afterTransportFailure) {
                    throw $error;
                }

                return $this->sendOnL1($chain, $to, $amount, $token, $ref, $repeat, $speed, $maxTenantFee, $error);
            }
            // Refused only because tag-free fees are off: the plain
            // withdrawal, once, as before. Never after a transport failure
            // (the first may have committed). Refused again (the switch is
            // on): the first refusal is thrown.
            if ($member === null || $error->afterTransportFailure || !TenantTag::isSwitchOffTagRefusal($error->getMessage())) {
                throw $error;
            }
            try {
                $result = $this->submitTransfer($plain(), settledOn: 'l1', kind: 'l1');
            } catch (VarnirException $second) {
                throw str_contains($second->getMessage(), TenantTag::NAME_ITS_SHARD) ? $error : $second;
            }
            $sentMember = null;
            $this->tagFreeOff = ['until' => microtime(true) + self::TAG_FREE_OFF_MEMORY_SECONDS, 'tm' => $own['tmKey']];
        }
        $tenant = $sentMember !== null ? ['shardId' => $sentMember['shardId'], 'quote' => $sentMember['quote']] : null;

        if ($result->proposal !== null || ($result->held && $result->hold === null)) {
            // Held for co-sign: nothing went out, so there is no payout to
            // speed up and nothing is recorded. The proposal does not carry
            // the speed either.
            return $tenant === null ? $result : new SendResult(
                $result->umid,
                settled: $result->settled,
                held: $result->held,
                proposal: $result->proposal,
                settledOn: $result->settledOn,
                tenant: $tenant,
                hold: $result->hold,
            );
        }

        return new SendResult(
            $result->umid,
            settled: $result->settled,
            held: $result->held,
            proposal: $result->proposal,
            settledOn: $result->settledOn,
            tenant: $tenant,
            speed: $speed ?? PayoutSpeed::DEFAULT,
            // Only an EXPLICIT choice is recorded. A HELD withdrawal (the
            // new-recipient protection) still records it: the debit happened
            // and the presign exists, and the speed applies once the hold is
            // released.
            speedRecorded: $speed === null ? null : $this->recordWithdrawalSpeed($result->umid, $speed),
            hold: $result->hold,
        );
    }

    /**
     * How long recordWithdrawalSpeed() waits before its one retry, in
     * milliseconds. Static and mutable only so this package's tests can
     * shorten it (by reflection); not part of the public API.
     */
    private static int $withdrawalSpeedRetryDelayMs = 2000;

    /** Per-attempt timeout on the speed record, so a hung API cannot hang send(). */
    private const WITHDRAWAL_SPEED_TIMEOUT_SECONDS = 10;

    /**
     * Records the payout speed chosen for an L1 withdrawal that went out:
     * POST {apiBaseUrl}/api/withdrawals/speed, body exactly
     * {"umid":"...","speed":"..."} built once (that string is what is signed
     * and sent), route tag "POST /api/withdrawals/speed". Mirrors the
     * reference client's recordWithdrawalSpeed.
     *
     * BEST-EFFORT, AND NEVER THROWS. It runs after the ledger accepted the
     * withdrawal, so the money has already moved; failing send() here would
     * invite the caller to send again. True on any 2xx (the API keeps the
     * first choice for a umid and answers 200 to a repeat too), false on
     * anything else:
     *  - 503 (the API could not read the identity yet) or a network error /
     *    timeout: retried ONCE after the retry delay (2 s).
     *  - 429, 401, 400, anything else: given up at once.
     *  - no apiBaseUrl configured: false, nothing sent.
     *
     * WHICH KEY SIGNS. The route accepts only the identity's OWN onboarding
     * key - it derives the identity from the signing public key - so this
     * signs with the ledger key that just signed the withdrawal, never with
     * signingKeyForApi(): an attached useApiKey() key is a separate
     * off-ledger authority that hashes to no identity, and the route would
     * refuse it. A client whose key is a secondary ledger authority rather
     * than the onboarding key cannot satisfy the route either; the request is
     * still attempted (the route is the authority on who may record) and
     * reports false.
     */
    private function recordWithdrawalSpeed(string $umid, PayoutSpeed $speed): bool
    {
        try {
            if ($this->api === null) {
                return false;
            }
            $api = $this->api->withTimeout(self::WITHDRAWAL_SPEED_TIMEOUT_SECONDS);
            $publicKey = Signing::publicKeyFor($this->privateKey);
            $bodyText = CanonicalJson::encode(
                CanonicalJson::object()->set('umid', $umid)->set('speed', $speed->value)
            );

            for ($attempt = 0; $attempt < 2; $attempt++) {
                if ($attempt > 0) {
                    usleep(max(0, self::$withdrawalSpeedRetryDelayMs) * 1000);
                }
                try {
                    // Signed per attempt: the timestamp is part of the signed
                    // message and the API refuses one more than 5 minutes off.
                    $status = $api->signedStatus(
                        'POST',
                        '/api/withdrawals/speed',
                        ApiTransport::TAG_WITHDRAWAL_SPEED,
                        $bodyText,
                        $publicKey,
                        $this->privateKey,
                    );
                } catch (\Throwable) {
                    $status = null;
                }
                if ($status !== null && $status >= 200 && $status < 300) {
                    return true;
                }
                if ($status !== null && $status !== 503) {
                    return false;
                }
                // 503 or a network error: fall through to the one retry.
            }
        } catch (\Throwable) {
            // Never fail a send whose money already moved.
        }

        return false;
    }

    /**
     * send()'s $speed, checked: null stays null, a PayoutSpeed passes, a
     * string must be one of PayoutSpeed's values exactly (lowercase).
     */
    private static function validatePayoutSpeed(PayoutSpeed|string|null $speed): ?PayoutSpeed
    {
        if ($speed === null || $speed instanceof PayoutSpeed) {
            return $speed;
        }

        return PayoutSpeed::tryFrom($speed) ?? throw new VarnirException(
            ErrorCode::Validation,
            'send: speed must be one of: '
            . implode(', ', array_map(static fn (PayoutSpeed $s): string => $s->value, PayoutSpeed::cases()))
            . ' (got ' . json_encode($speed) . '). Nothing was sent.'
        );
    }

    /**
     * Moves funds to another Varnir identity - instant, gas-free, and staying
     * inside Varnir. Use instead of send() when the recipient is a Varnir
     * identity rather than an L1 address.
     *
     * With no $tenant (the usual case) this reads the identity's own stream
     * and, when its membership record names a tenancy (`tm.m`) that is live,
     * not stopped, in `membership` signing and still counts it a member
     * (TenantTag::identityTenancy, the ledger's rule), names that tenancy's
     * one valid shard: with $maxTenantFee the tagged form with that cap as
     * `maxFee`, without it the tag-free form (`{version}`, no id, no bound;
     * TenantTag::feeBoundShape). Anyone else sends untagged, as before. A
     * self-added tag the ledger refuses only because tag-free fees are off is
     * sent once more untagged. Own stream unreadable: untagged; tenancy
     * unreadable: TENANT_READ_FAILED.
     *
     * $maxTenantFee (OPTIONAL, HIGHLY RECOMMENDED): the most tenancy fee, in
     * the asset's smallest unit (pass the fee the user saw), signed as
     * `maxFee`; one below the quoted fee is refused before signing
     * (VALIDATION). The ledger: no cap, the send processes (refused if the fee is above 3% of the amount, and refused right after a fee rise until a
     * cap is signed); fee <= cap, it processes; fee > cap, it fails.
     *
     * $wallet and $toAddress let send() raise this on behalf of an
     * address-routed send it already resolved - see
     * Transactions::transferOnLedger's own doc comment for what each writes.
     * Its own result does NOT carry settledOn (that field is optional
     * precisely because this method does not set it) - only send()'s own
     * result is guaranteed to.
     */
    public function transferOnLedger(
        string $chain,
        string $toIdentity,
        string $amount,
        ?string $token = null,
        ?string $wallet = null,
        ?string $toAddress = null,
        ?string $ref = null,
        bool $repeat = false,
        ?array $tenant = null,
        ?string $maxTenantFee = null,
    ): SendResult {
        self::validateRef($ref, 'transferOnLedger');
        $leg = $this->resolveAssetLeg($chain, $token, $amount, 'transferOnLedger');

        if ($tenant !== null) {
            return $this->transferTagged($leg, $toIdentity, $tenant, $wallet, $toAddress, $ref, $repeat, $maxTenantFee);
        }
        // Tag-free tenancy fees (plan B7): a member of a live tenancy names its
        // one valid shard on its own (ownTenancy, the ledger's rule).
        $own = $this->ownTenancy($maxTenantFee === null);
        $remembered = ($own['remembered'] ?? false) === true;
        if ($own !== null && !$remembered) {
            return $this->transferTagged($leg, $toIdentity, ['id' => $own['tenantId']], $wallet, $toAddress, $ref, $repeat, $maxTenantFee, $own);
        }

        $this->assertWithinAvailable($leg['network'], $leg['token'], $leg['amount'], 'transferOnLedger');

        $tx = Transactions::transferOnLedger(
            $this->identity,
            $toIdentity,
            $leg['network'],
            $leg['token'],
            $leg['amount'],
            self::contractRef($this->requireOption($this->transferContract, 'transferContract', 'transferOnLedger')),
            $this->namespace,
            $this->expire(),
            wallet: $wallet,
            toAddress: $toAddress,
            ref: $ref,
            repeat: $repeat,
        );

        try {
            return $this->submitTransfer($tx, kind: 'l2');
        } catch (VarnirException $e) {
            // Untagged only because a switch-off refusal was remembered, and
            // refused "name its shard": the switch has since been turned on.
            // Forget it and build the transfer again, tagged (fresh reads), once.
            if (!$remembered || !str_contains($e->getMessage(), TenantTag::NAME_ITS_SHARD)) {
                throw $e;
            }
            $this->tagFreeOff = null;
            if ($e->afterTransportFailure) {
                throw $e;
            }
            // No usable tenancy on the fresh read: the refusal, with no second send.
            $again = $this->ownTenancy($maxTenantFee === null);
            if ($again === null || ($again['remembered'] ?? false) === true) {
                throw $e;
            }

            return $this->transferTagged($leg, $toIdentity, ['id' => $again['tenantId']], $wallet, $toAddress, $ref, $repeat, $maxTenantFee, $again, $e);
        }
    }

    /**
     * A transfer tagged for a tenant this identity is a MEMBER of, in the
     * tenant's `membership` signing mode (sub-tenancy spec section 4.5).
     * `$tenant['id']` is the tenant's (or sub-tenant's) master stream id, the
     * one the identity joined. The SDK reads that master (and a sub-tenant's
     * parent) and this identity's own `tm` record straight from the ledger
     * nodes, refuses early with a TENANT_* code, builds the tagged transfer
     * exactly as the tenant gateway's /v1/prepare would, signs it with this
     * identity's key alone and sends it to the ledger nodes itself - no
     * tenant gateway, no tenant signature. The tenant fee is charged on top of
     * the amount, in the same asset; SendResult::$tenant says how much.
     *
     * Entry node: the transfer writes the tenant's shard, so it enters at the
     * node chosen from the tenant family's label (EntryNode), the one the
     * tenant gateway uses, with a retry on a lock refusal.
     *
     * @param array{network: string, token: string, amount: string} $leg
     * @param array<mixed> $tenant ['id' => 64 hex]
     */
    private function transferTagged(
        array $leg,
        string $toIdentity,
        array $tenant,
        ?string $wallet,
        ?string $toAddress,
        ?string $ref,
        bool $repeat,
        ?string $maxTenantFee = null,
        ?array $ownDocs = null,
        ?VarnirException $retryOf = null,
    ): SendResult {
        $tenantId = $tenant['id'] ?? null;
        if (!is_string($tenantId) || preg_match('/^[0-9a-f]{64}\z/', $tenantId) !== 1 || array_diff(array_keys($tenant), ['id']) !== []) {
            throw new VarnirException(
                ErrorCode::Validation,
                "tenant.id must be the 64-character hex id of the tenant master this identity joined."
            );
        }

        $first = $ownDocs !== null
            ? [$tenantId => ['doc' => $ownDocs['master'], 'why' => ''], $this->identity => ['doc' => $ownDocs['state'], 'why' => '']]
            : $this->readAgreedStreams([$tenantId, $this->identity]);
        $master = $first[$tenantId];
        $own = $first[$this->identity];
        // An empty read is "not found" or "the nodes did not agree": neither
        // proves "not a member", so neither is reported as one.
        if ($master['doc'] === null) {
            throw new VarnirException(
                ErrorCode::TenantReadFailed,
                "Could not read the tenant master {$tenantId} from the ledger nodes ({$master['why']}). Check the id, or retry."
            );
        }
        if ($own['doc'] === null) {
            throw new VarnirException(
                ErrorCode::TenantReadFailed,
                "Could not read this identity's own stream ({$this->identity}) from the ledger nodes ({$own['why']}), so its membership is unknown. Retry shortly."
            );
        }
        $parentId = is_string($master['doc']['parentId'] ?? null) ? $master['doc']['parentId'] : null;
        $parent = $ownDocs['parent'] ?? null;
        if ($parentId !== null && $ownDocs === null) {
            $parentRead = $this->readAgreedStreams([$parentId])[$parentId];
            if ($parentRead['doc'] === null) {
                throw new VarnirException(
                    ErrorCode::TenantReadFailed,
                    "Could not read the sub-tenant's parent master {$parentId} from the ledger nodes ({$parentRead['why']}). Retry shortly."
                );
            }
            $parent = $parentRead['doc'];
        }

        $ownerExtra = [];
        if ($toAddress !== null && $toAddress !== '') {
            $ownerExtra['toAddress'] = $toAddress;
        }
        if ($ref !== null && $ref !== '') {
            $ownerExtra['ref'] = $ref;
        }
        if ($repeat) {
            $ownerExtra['repeat'] = true;
        }
        $plain = fn () => Transactions::transferOnLedger(
                    $this->identity,
                    $toIdentity,
                    $leg['network'],
                    $leg['token'],
                    $leg['amount'],
                    self::contractRef($this->requireOption($this->transferContract, 'transferContract', 'transferOnLedger')),
                    $this->namespace,
                    $this->expire(),
                    wallet: $wallet,
                    toAddress: $toAddress,
                    ref: $ref,
                    repeat: $repeat,
                );
        try {
            $built = TenantTag::buildMembershipTransfer(
            cryptoTransferId: $this->requireOption($this->transferContract, 'transferContract', 'transferOnLedger'),
            namespace: $this->namespace,
            from: $this->identity,
            to: $toIdentity,
            network: $leg['network'],
            token: $leg['token'],
            amount: $leg['amount'],
            tenantId: $tenantId,
            master: $master['doc'],
            parent: $parent,
            senderState: $own['doc'],
            expire: $this->expire(),
            nowMs: (int) floor(microtime(true) * 1000),
            ownerExtra: $ownerExtra,
            toExtra: $wallet !== null && $wallet !== '' ? ['wallet' => $wallet] : [],
            );
        } catch (VarnirException $unbuildable) {
            // A tenancy the ledger counts this identity a member of but whose
            // config the builder cannot use is sent untagged (the ledger decides).
            if ($ownDocs === null) {
                throw $unbuildable;
            }
            // Not on the one tagged rebuild after a stale memory: no second send.
            if ($retryOf !== null) {
                throw $retryOf;
            }
            $this->assertWithinAvailable($leg['network'], $leg['token'], $leg['amount'], 'transferOnLedger');

            return $this->submitTransfer($plain(), kind: 'l2');
        }

        // The tenant fee is debited in the same asset, so the balance check
        // covers amount + fee.
        $this->assertWithinAvailable($leg['network'], $leg['token'], $built->quote['total'], 'transferOnLedger');

        // A self-added tag carries the caller's cap as maxFee (refused here
        // below the quote), or with no cap the tag-free form (feeBoundShape).
        $tx = $ownDocs !== null || $maxTenantFee !== null
            ? TenantTag::feeBoundShape($built->tx, $built->quote['fee'], $maxTenantFee)
            : $built->tx;
        try {
            $result = $this->submitTransfer($tx, null, $built->entryLabel, 'l2');
        } catch (VarnirException $first) {
            // Refused only because tag-free fees are off: the same transfer
            // untagged, once (a tag this SDK added on its own only).
            if ($ownDocs === null || $first->afterTransportFailure || !TenantTag::isSwitchOffTagRefusal($first->getMessage())) {
                throw $first;
            }
            try {
                $untagged = $this->submitTransfer($plain(), kind: 'l2');
                // The switch is off: skip self-tagging for a while (in memory only).
                $this->tagFreeOff = ['until' => microtime(true) + self::TAG_FREE_OFF_MEMORY_SECONDS, 'tm' => $ownDocs['tmKey']];

                return $untagged;
            } catch (VarnirException $second) {
                if (str_contains($second->getMessage(), TenantTag::NAME_ITS_SHARD)) {
                    throw $first;
                }
                throw $second;
            }
        }

        return new SendResult(
            $result->umid,
            $result->settled,
            $result->held,
            $result->proposal,
            tenant: ['shardId' => $built->shardId, 'quote' => $built->quote],
            hold: $result->hold,
        );
    }

    /**
     * The tenancy this identity's own record makes it a member of
     * (TenantTag::identityTenancy) and the documents the tag is built from, or
     * null (untagged). Own stream unreadable or absent: null (the ledger
     * decides). The tenancy unreadable: TENANT_READ_FAILED. `['remembered' =>
     * true]`: untagged only because a switch-off refusal is remembered for
     * this record.
     *
     * $useMemory: whether a remembered switch-off refusal applies (a transfer
     * without a cap, every withdrawal; not a quote, not a capped transfer).
     * $kind ('transfer', 'withdrawal' or 'send') only words the
     * TENANT_READ_FAILED message.
     *
     * @return array{tenantId: string, master: array<string, mixed>|null, parent: array<string, mixed>|null, state: array<string, mixed>|null, tmKey: string|false}|array{remembered: true}|null
     */
    private function ownTenancy(bool $useMemory = true, string $kind = 'transfer'): ?array
    {
        try {
            $state = $this->readAgreedStreams([$this->identity])[$this->identity]['doc'];
        } catch (\Throwable) {
            return null;
        }
        $tenantId = TenantTag::membershipTenancyId($state);
        if ($tenantId === null) {
            return null;
        }
        // A switch-off refusal remembered for this same membership record:
        // send untagged without reading the tenancy (in memory, per client).
        $tmKey = json_encode($state['tm'] ?? null, JSON_UNESCAPED_SLASHES);
        // Not for a capped transfer: the capped form names the tenancy id,
        // which the ledger accepts with the switch off too. (A capped
        // withdrawal names no id, so the memory applies to it.)
        if ($this->tagFreeOff !== null && $useMemory) {
            if (microtime(true) < $this->tagFreeOff['until'] && $this->tagFreeOff['tm'] === $tmKey) {
                return ['remembered' => true];
            }
            $this->tagFreeOff = null;
        }
        $readOrNull = function (string $id, string $what) use ($kind): ?array {
            $r = $this->readAgreedStreams([$id])[$id];
            if ($r['doc'] !== null) {
                return $r['doc'];
            }
            if (str_starts_with($r['why'], 'not found')) {
                return null;
            }
            throw new VarnirException(
                ErrorCode::TenantReadFailed,
                "Could not read {$what} {$id} from the ledger nodes ({$r['why']}), so whether this {$kind} carries its tenancy fee is unknown. Nothing was signed. Retry shortly."
            );
        };
        $master = $readOrNull($tenantId, "this identity's tenancy");
        $parentId = is_string($master['parentId'] ?? null) && $master['parentId'] !== '' ? $master['parentId'] : null;
        $parent = $parentId !== null ? $readOrNull($parentId, "this identity's tenancy's parent") : null;
        if (TenantTag::identityTenancy($this->identity, $state, $master, $parent) === null) {
            return null;
        }
        return ['tenantId' => $tenantId, 'master' => $master, 'parent' => $parent, 'state' => $state, 'tmKey' => $tmKey];
    }

    /**
     * sendOnL1()'s member-paid withdrawal (W2) for the tenancy this identity's
     * own record names: `built` null to send the plain withdrawal (not a
     * member the ledger counts, a remembered switch-off refusal for the same
     * record - `remembered` -, or a tenancy whose config the builder cannot
     * use: the ledger decides). The memory applies with a cap too (the capped
     * form names no id either). The caller's own cap, below the quote or
     * malformed, is refused: nothing signed.
     *
     * @return array{built: array{tx: JsonObject, shardId: string, quote: array{fee: string, total: string, base?: string, overlay?: string}, entryLabel: string}|null, tmKey: string|false|null, remembered: bool}
     */
    private function buildOwnWithdrawal(JsonObject $tx, string $amountRaw, ?string $maxFee): array
    {
        $own = $this->ownTenancy(true, 'withdrawal');
        if ($own === null || ($own['remembered'] ?? false) === true) {
            return ['built' => null, 'tmKey' => null, 'remembered' => $own !== null];
        }
        try {
            $built = TenantTag::buildMemberWithdrawal([
                'tx' => $tx,
                'from' => $this->identity,
                'amount' => $amountRaw,
                'tenantId' => $own['tenantId'],
                'master' => $own['master'] ?? [],
                'parent' => $own['parent'],
                'senderState' => $own['state'],
                'maxFee' => $maxFee,
            ]);
        } catch (VarnirException $e) {
            $message = substr($e->getMessage(), strlen($e->errorCode->value . ': '));
            if (preg_match("/^(amount must|maxTenantFee must|This identity's tenancy now charges)/", $message) === 1) {
                throw $e;
            }

            return ['built' => null, 'tmKey' => $own['tmKey'], 'remembered' => false];
        }

        return ['built' => $built, 'tmKey' => $own['tmKey'], 'remembered' => false];
    }

    /**
     * Whether tag-free tenancy fees (`tenantFeeFromIdentity`) are on, as more
     * than half of this client's ledger nodes serve Varnir.CryptoTransfer's
     * (transferContract) contract data (TagFreeSwitch::readOnFromNodes).
     * Cached a few minutes; never throws; anything it cannot read is false
     * (OFF). `$fresh` asks the nodes now (the last check before signing); it
     * still fails closed. Reads only; signs nothing.
     */
    public function readTagFreeFeesOn(bool $fresh = false): bool
    {
        return TagFreeSwitch::readOnFromNodes($this->nodeReads, $this->transferContract, $fresh);
    }

    /**
     * The tenancy fee a send of $amountRaw (smallest unit of the asset sent)
     * from this identity would carry, for the review a wallet shows before
     * signing, or null when this identity sends as the hub (no membership
     * record, a record without `m`, revoked, a stopped or `live` tenancy:
     * TenantTag::identityTenancy, the rule send() tags by). Priced with the
     * functions the send is built with (TenantTag::quoteMemberFee) from the
     * master's current fee config: `transfer` for a send that settles on the
     * ledger, `withdrawal` for an L1 withdrawal (W2). Pass the one shown to
     * send() as $maxTenantFee, so a fee that rose in between is refused
     * before signing.
     *
     * Reads only (this identity's stream, its tenancy and a sub-tenancy's
     * parent, from the ledger nodes); signs nothing. TENANT_READ_FAILED when
     * the tenancy cannot be read; VALIDATION for an amount that is not a
     * whole-number string (checked before any read) or a fee config the quote
     * cannot use.
     *
     * @return array{tenantId: string, shardId: string, transfer: array{fee: string, base?: string, overlay?: string}, withdrawal: array{fee: string, base?: string, overlay?: string}}|null
     */
    public function quoteTenantFee(string $amountRaw): ?array
    {
        if (preg_match('/^[0-9]{1,40}\z/', $amountRaw) !== 1) {
            throw new VarnirException(
                ErrorCode::Validation,
                'amountRaw must be a whole-number string in the smallest unit of the asset sent.'
            );
        }
        $own = $this->ownTenancy(false, 'send');
        if ($own === null || ($own['remembered'] ?? false) === true) {
            return null;
        }
        $master = $own['master'] ?? [];
        try {
            return [
                'tenantId' => $own['tenantId'],
                'shardId' => TenantTag::shardStreamId(
                    $own['tenantId'],
                    TenantTag::shardIndexFor($this->identity, is_array($master['feeConfig'] ?? null) ? $master['feeConfig'] : null)
                ),
                'transfer' => TenantTag::quoteMemberFee($master, $own['parent'], 'transfer', $amountRaw),
                'withdrawal' => TenantTag::quoteMemberFee($master, $own['parent'], 'withdrawal', $amountRaw),
            ];
        } catch (\InvalidArgumentException $e) {
            $why = $e->getMessage();
        } catch (VarnirException $e) {
            $why = substr($e->getMessage(), strlen($e->errorCode->value . ': '));
        }
        throw new VarnirException(ErrorCode::Validation, "This identity's tenancy fee cannot be quoted: {$why}", previous: $e);
    }

    /**
     * Stream documents read straight from the ledger nodes with the
     * configured quorum agreeing (NodeRead): per id, the agreed document, or
     * null with `why` (not found on a quorum, or no quorum). Only with
     * nodeReadGatewayFallback is a stream that reached no quorum read through
     * the gateways instead.
     *
     * `$quorum` and `$gatewayFallback` override the client's settings for one
     * call: the invoice reads (the pay-to address, the next free amount, the
     * retry lookup) take their own quorum and NEVER the gateway fallback.
     *
     * @param list<string> $ids
     * @return array<string, array{doc: array<string, mixed>|null, why: string}>
     */
    private function readAgreedStreams(array $ids, ?int $quorum = null, ?bool $gatewayFallback = null): array
    {
        $quorum ??= $this->nodeReadQuorum;
        $gatewayFallback ??= $this->nodeReadGatewayFallback;
        $reads = $this->nodeReadStandIn !== null
            ? ($this->nodeReadStandIn)($ids, $quorum)
            : NodeRead::read($this->nodeReads, $ids, $quorum);
        $out = [];
        foreach ($ids as $id) {
            $r = $reads[$id];
            if ($r['ok']) {
                $out[$id] = [
                    'doc' => $r['doc'],
                    'why' => $r['doc'] !== null ? '' : ($quorum === 1
                        ? 'not found on the ledger node read'
                        : "not found on {$quorum} agreeing nodes"),
                ];
            } elseif ($gatewayFallback) {
                $out[$id] = [
                    'doc' => $this->readStreamThroughGateway($id),
                    'why' => ($r['reason'] ?? '') . '; the gateway fallback found nothing either',
                ];
            } else {
                $out[$id] = ['doc' => null, 'why' => $r['reason'] ?? 'no quorum'];
            }
        }

        return $out;
    }

    /**
     * One stream's document off the gateways, or null for a not-found/error
     * body or a gateway that answered nothing.
     *
     * @return array<string, mixed>|null
     */
    private function readStreamThroughGateway(string $id): ?array
    {
        try {
            $doc = $this->gateway->getStream($id);
        } catch (VarnirException) {
            return null;
        }
        if (!is_array($doc) || ($doc['notFound'] ?? false) || isset($doc['error'])) {
            return null;
        }

        return $doc;
    }

    /**
     * Fails fast, before any request, on a $ref outside 1-256 characters. A
     * null $ref means omitted, so it is not validated.
     */
    private static function validateRef(?string $ref, string $method): void
    {
        if ($ref !== null && (strlen($ref) < 1 || strlen($ref) > 256)) {
            throw new VarnirException(ErrorCode::Validation, "{$method}: ref must be 1-256 characters");
        }
    }

    /**
     * A Varnir identity id - exactly 64 lowercase hex characters, no `0x` -
     * as opposed to an L1 address. send() uses this to decide whether `to`
     * names an identity directly (settle on the ledger, no lookup needed) or
     * might instead be an address of a Varnir wallet (needs a
     * GET /wallets/by-address/... lookup to find out).
     */
    public static function isIdentityId(string $value): bool
    {
        return preg_match('/^[0-9a-f]{64}\z/', $value) === 1;
    }

    /**
     * Whether $error is Transport::getChecked reporting an HTTP 404 - "not a
     * Varnir address" for send()'s routing lookup, as opposed to any other
     * failure (a genuine outage, a timeout, a 5xx). See GatewayHttpError.
     */
    private static function isNotFoundLookup(\Throwable $error): bool
    {
        return $error instanceof GatewayHttpError && $error->status === 404;
    }

    // ---- Writes: keys ------------------------------------------------------

    /**
     * Registers another key against this identity and gives it a role - the
     * setup step the whole propose/confirm flow rests on, and the reason a
     * process can be given spending powers without being given the identity.
     *
     * Must be called with the identity's own stake-100 key: Varnir.Keys
     * rejects a key change signed by anything else, so no key can widen its
     * own authority or mint a peer.
     *
     * Adding a `verifier` or `dual` key is the act that arms approval for the
     * whole identity - it sets both the confirming key and the threshold at
     * once, because an identity with a threshold and nobody able to confirm
     * would be one that cannot spend at all.
     *
     * Read the result back with listLedgerKeys(), which returns every
     * authority on this identity along with its type/role/scopes/policy.
     *
     * @param string $publicKey the new key's public half, as Keys::generateKey() reports it
     * @param string|null $keyType an assertion: if given, must equal the type inferred from
     *        the key (secp256k1 or ml-dsa-65), else VALIDATION. Falcon-512 is refused: it can
     *        be attached on the ledger, but this SDK could never then sign with it.
     * @param KeyRole|string $role offledger | proposer | verifier | dual | readonly
     * @param list<string>|null $scopes off-ledger REST scopes, written into restrictions.scopes
     *        (invoices:create, webhooks:manage, payments:send, treasury:approve)
     * @param array<string, mixed>|null $policy on-ledger spend policy, written into
     *        restrictions.policy: `version` 1, `coSignOver`?, `rules`? keyed
     *        '<network>:<token>' (`perTxMax`, `periodCap` + `windowMs`, `coSignOver`),
     *        `recipients`?, `assetsAllowlisted`?. On an offledger key it is stored but
     *        INERT: the money contracts refuse offledger keys any fund movement.
     * @param string|array<string, string>|null $approvalThreshold `verifier` and `dual` only:
     *        when approval becomes required. '0' (the default) requires it for every send,
     *        '-1' never does, any other raw amount requires it above that; an array keyed
     *        '<network>.<token>' sets it per asset. Always sent as strings.
     * @param string|null $expire a lifetime: the ABSOLUTE ISO 8601 instant the key stops being
     *        able to sign, with an explicit zone ('2027-01-01T00:00:00Z'). NOT a TTL. Omitting it
     *        means the key NEVER expires. The identity's own owner key and its last key with no
     *        expiry cannot carry one (VALIDATION).
     */
    public function addKey(
        string $publicKey,
        ?string $keyType = null,
        KeyRole|string $role = KeyRole::Proposer,
        ?array $scopes = null,
        ?array $policy = null,
        string|array|null $approvalThreshold = null,
        ?string $expire = null,
    ): string {
        // The authority the ledger stores carries the untagged public key and
        // its type separately, exactly like the onboard `$i` input - so a
        // post-quantum key added as an authority is verified with the right
        // primitive later. A plain '0x'-hex key resolves to secp256k1.
        [$type, $onWire] = Keys::onWirePublicKey($publicKey);
        if ($type === Keys::FALCON_512 || $keyType === Keys::FALCON_512) {
            // Adding one is fine on the ledger, but this SDK could never then
            // sign with it - so say so now rather than let the caller find out.
            throw Keys::falconUnsupported('addKey');
        }
        if ($keyType !== null && $keyType !== $type) {
            throw new VarnirException(
                ErrorCode::Validation,
                "addKey: the type '{$keyType}' does not match the key's actual type '{$type}'."
            );
        }
        $roleName = $role instanceof KeyRole ? $role : (KeyRole::tryFrom($role) ?? throw new VarnirException(
            ErrorCode::Validation,
            "addKey: unknown key role '{$role}'. Roles: " . implode(', ', array_map(static fn (KeyRole $r): string => $r->value, KeyRole::cases())) . '.'
        ));

        $add = ['public' => $onWire, 'type' => $type];
        // A lifetime for the key (Activeledger 4.8.0+). Refused client-side
        // first so the common mistakes come back as VALIDATION rather than as
        // a ledger rejection; Varnir.Keys re-checks every one of them and
        // stays the authority. Absent means the key never expires.
        if ($expire !== null) {
            $this->checkKeyExpire($expire, $onWire);
            $add['expire'] = $expire;
        }
        // Adding a key that is already attached REPLACES it. Only the owner
        // key can sign a key change, so the key signing this one is the
        // owner's too.
        if (
            Keys::computeIdentity($onWire) === $this->identity
            || LedgerKey::sameKey(Keys::onWirePublicKey(Signing::publicKeyFor($this->privateKey))[1], $onWire)
        ) {
            throw new VarnirException(
                ErrorCode::Validation,
                "addKey: that is this identity's own stake-100 owner key. Adding it would replace it with a lesser key, "
                . 'and nothing could re-key the identity again.'
            );
        }
        // `periodCap` without `windowMs` is a cap with no window to be a cap
        // OVER. The contract stores restrictions verbatim, so such a rule is
        // written on-ledger and then never rate-limits anything - a spend
        // policy that reads as enforcing and is not. Refuse it here.
        foreach (is_array($policy['rules'] ?? null) ? $policy['rules'] : [] as $asset => $rule) {
            if (is_array($rule) && array_key_exists('periodCap', $rule) && !array_key_exists('windowMs', $rule)) {
                throw new VarnirException(
                    ErrorCode::Validation,
                    "addKey: policy rule '{$asset}' sets periodCap without windowMs. A rolling-window cap needs its window length, "
                    . 'or the rule is stored on-ledger and never limits anything.'
                );
            }
        }
        // The restrictions object the contract writes verbatim. Present only
        // when there is something to carry.
        $restrictions = null;
        if ($scopes !== null || $policy !== null) {
            $restrictions = ['version' => 1];
            if ($scopes !== null) {
                $restrictions['scopes'] = array_values($scopes);
            }
            if ($policy !== null) {
                // An empty `rules` is an empty OBJECT on the ledger, not a list.
                if (array_key_exists('rules', $policy) && $policy['rules'] === []) {
                    $policy['rules'] = CanonicalJson::object();
                }
                $restrictions['policy'] = $policy;
            }
        }

        $owner = ['$stream' => $this->identity];
        switch ($roleName) {
            case KeyRole::Offledger:
                if ($approvalThreshold !== null) {
                    throw new VarnirException(ErrorCode::Validation, 'approvalThreshold applies to a confirming key (verifier or dual), not an offledger key.');
                }
                $owner += ['add' => $add, 'offledger' => true, 'scopes' => array_values($scopes ?? [])];
                break;
            case KeyRole::Dual:
            case KeyRole::Verifier:
                // Always a string: Varnir.Keys gates on the value's
                // truthiness, so a numeric 0 is silently ignored and leaves
                // the identity ungated - the exact opposite of what asking
                // for a zero threshold means. The label is what separates
                // confirming from confirming-and-raising.
                $owner['treasury'] = self::normaliseThreshold($approvalThreshold ?? '0');
                if ($roleName === KeyRole::Verifier) {
                    $owner['verifyOnly'] = true;
                }
                $owner['add'] = $add;
                break;
            case KeyRole::Readonly:
                $owner += ['read' => true, 'add' => $add];
                break;
            case KeyRole::Proposer:
                if ($approvalThreshold !== null) {
                    throw new VarnirException(
                        ErrorCode::Validation,
                        'approvalThreshold applies to a key that can confirm (verifier or dual), not a proposer. '
                        . 'The threshold is a property of the identity, set when a confirming key is added.'
                    );
                }
                $owner['add'] = $add;
                break;
        }
        if ($restrictions !== null) {
            $owner['restrictions'] = $restrictions;
        }

        return $this->submit($this->buildTx(
            $this->requireOption($this->keysContract, 'keysContract', 'addKey'),
            null,
            ['$i' => ['owner' => $owner]],
        ));
    }

    /**
     * A threshold as the ledger wants it: a string, or a map of strings.
     *
     * @param string|array<string, mixed> $threshold
     * @return string|array<string, string>
     */
    private static function normaliseThreshold(string|array $threshold): string|array
    {
        return is_array($threshold)
            ? array_map(static fn (mixed $each): string => (string) $each, $threshold)
            : $threshold;
    }

    /**
     * Client-side fail-fast for addKey's `expire`, mirroring Varnir.Keys' own
     * `checkKeyExpire`. A CONVENIENCE, NOT THE ENFORCEMENT: the contract
     * re-checks all four refusals against its consensus clock and its own
     * read of the authorities. This exists so the ordinary mistakes come back
     * as a VALIDATION error naming the problem, instead of a ledger rejection.
     *
     * NOT PINNED by a vector (the request recorder normalises `expire` away).
     */
    private function checkKeyExpire(string $expire, string $onWirePublicKey): void
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(\.\d{1,3})?(Z|[+-]\d{2}:\d{2})\z/', $expire, $m) !== 1) {
            throw new VarnirException(
                ErrorCode::Validation,
                "addKey: expire must be an absolute ISO 8601 instant with an explicit zone, e.g. '2030-01-01T00:00:00Z' - got "
                . json_encode($expire) . ". It is a deadline, not a TTL, and a zone-less value would be read as each node's own local time."
            );
        }
        $at = WithdrawalHold::parseInstant($expire);
        if ($at === null || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            throw new VarnirException(ErrorCode::Validation, "addKey: expire '{$expire}' is ISO-shaped but not a real date.");
        }
        // Wall clock here, consensus clock in the contract. A key dated within
        // the gap between the two is refused by whichever notices first.
        if ($at <= WithdrawalHold::nowMs()) {
            throw new VarnirException(
                ErrorCode::Validation,
                "addKey: expire '{$expire}' is already in the past. A key that expires on arrival can never sign anything."
            );
        }
        // The owner key. Recomputing the identity from the key is the precise
        // test for the stake-100 authority and needs no network read.
        if (Keys::computeIdentity($onWirePublicKey) === $this->identity) {
            throw new VarnirException(
                ErrorCode::Validation,
                "addKey: that is this identity's own stake-100 owner key, which cannot be given an expiry. "
                . 'Re-keying is owner-signed, so once the owner key lapsed nothing could ever re-key the identity.'
            );
        }

        // The lockout invariant: at least one authority must keep NO `expire`
        // field at all. Costs one gateway read, and only on this path.
        try {
            $keys = $this->listLedgerKeys();
        } catch (\Throwable) {
            // A gateway that could not answer is not evidence of a lockout;
            // the contract makes this same check against its own read.
            return;
        }
        // An empty list is a read that told us nothing, not an identity with no keys.
        if ($keys === []) {
            return;
        }
        // An add whose key is already attached REPLACES that authority, so
        // the surviving authorities are the only place a permanent key can
        // come from. PERMANENT means `expire` is absent entirely; a
        // far-future expiry does not count.
        foreach ($keys as $key) {
            if (!LedgerKey::sameKey($key->publicKey, $onWirePublicKey) && $key->expire === null) {
                return;
            }
        }
        throw new VarnirException(
            ErrorCode::Validation,
            "addKey: this is the only key on '{$this->identity}' with no expiry, so giving it one would leave every "
            . 'authority expiring and lock the identity out on a timer. At least one key must have no expiry at all - '
            . 'a far-future date does not count.'
        );
    }

    /**
     * Detaches an authority, and its restrictions with it.
     *
     * Refuses the identity's OWN owner key up front, because the contract
     * refuses it by doing NOTHING: Varnir.Keys' remove branch only matches
     * authorities with stake !== 100, so passing the owner key deletes
     * nothing and the transaction still resolves. Without this guard the
     * caller gets a real umid for a transaction that changed no state and
     * believes the owner key is gone.
     */
    public function removeKey(string $publicKey): string
    {
        [, $onWire] = Keys::onWirePublicKey($publicKey);
        if (Keys::computeIdentity($onWire) === $this->identity) {
            throw new VarnirException(
                ErrorCode::Validation,
                "removeKey: that is this identity's own stake-100 owner key, which Varnir.Keys will not remove - "
                . 'the transaction would resolve without changing anything. An identity cannot remove the key that owns it.'
            );
        }

        $tx = Transactions::removeKey(
            $this->identity,
            $onWire,
            self::contractRef($this->requireOption($this->keysContract, 'keysContract', 'removeKey')),
            $this->namespace,
            $this->expire(),
        );

        return $this->submit($tx);
    }

    /**
     * Changes when a co-signature is required, leaving the treasury key
     * itself alone. '-1' suspends approval without removing the key, so it
     * can be armed again with one call rather than re-provisioned.
     *
     * A map sets a threshold PER ASSET partition. Note the trap that goes
     * with it: an older contract does not fail closed on a per-asset map -
     * dropping the global field there silently disarms the threshold
     * entirely.
     *
     * @param string|array<string, string> $threshold
     */
    public function setApprovalThreshold(string|array $threshold): string
    {
        // Thresholds go to the ledger as STRINGS. Varnir.Keys gates the whole
        // write on `if ($i.owner.treasury)`, so a numeric 0 - the natural way
        // to write "approve everything" - is falsy and silently writes
        // nothing, leaving the identity ungated.
        $value = is_array($threshold)
            ? array_map(static fn (mixed $each): string => (string) $each, $threshold)
            : $threshold;

        $tx = Transactions::setApprovalThreshold(
            $this->identity,
            $value,
            self::contractRef($this->requireOption($this->keysContract, 'keysContract', 'setApprovalThreshold')),
            $this->namespace,
            $this->expire(),
        );

        return $this->submit($tx);
    }

    // ---- REST signing key --------------------------------------------------

    /**
     * Signs REST calls with an already-attached key instead of this
     * identity's own onboarding key.
     *
     * Attach the key once with addKey, keep the private half yourself, and
     * pass both halves back here every time you construct a client. Nothing
     * is generated or registered by this call; it only chooses which key
     * signs.
     *
     * THAT CUTS BOTH WAYS. The attached key is scoped - that is the point of
     * it - so every LATER call on this client is scoped too, including ones
     * that have nothing to do with why you attached it. Call useOwnKey() to
     * switch back.
     */
    public function useApiKey(string $privateKey, string $publicKey): void
    {
        if ($privateKey === '' || $publicKey === '') {
            // The unvalidated version reached the state useOwnKey refuses to
            // create: a client with no signing key at all and no way back.
            throw new VarnirException(ErrorCode::Validation, 'useApiKey needs both halves of the key pair');
        }
        $this->apiKey = [$privateKey, $publicKey];
    }

    /** Signs REST calls with this identity's own key again. */
    public function useOwnKey(): void
    {
        $this->apiKey = null;
    }

    /**
     * The key pair a REST call signs with: an explicitly attached one if
     * there is one, since that is a deliberate choice, otherwise this
     * identity's own - which the server recognises directly.
     *
     * @return array{0: string, 1: string} [privateKey, publicKey]
     */
    private function signingKeyForApi(): array
    {
        return $this->apiKey ?? [$this->privateKey, Signing::publicKeyFor($this->privateKey)];
    }

    // ---- Shared internals --------------------------------------------------

    /**
     * Resolves a chain, an optional token and a human amount to what the
     * ledger stores: its network code, the L2 PARTITION key, and the raw
     * smallest-unit amount.
     *
     * The token key is the normalised CONTRACT ADDRESS, never a ticker:
     * "USDT" names a different contract on every chain, and a symbol here
     * would debit a partition that does not exist. An unknown token is
     * refused rather than scaled by a guess.
     *
     * @return array{network: string, token: string, amount: string}
     */
    private function resolveAssetLeg(string $chain, ?string $token, string $amount, string $action): array
    {
        $cfg = Networks::chainConfig($chain)
            ?? throw new VarnirException(ErrorCode::Validation, "unknown chain \"{$chain}\"");

        $tokenKey = '#native';
        $decimals = $cfg->nativeDecimals;
        if ($token !== null) {
            $normalised = VarnirToken::normaliseAddress($token);
            $described = $this->getToken($cfg->ledgerCode, $normalised)
                ?? throw new VarnirException(
                    ErrorCode::Validation,
                    "{$action}: {$token} is not in the token registry for {$chain}, so its decimals are unknown "
                    . 'and the amount cannot be scaled safely'
                );
            $tokenKey = $normalised;
            $decimals = $described->decimals;
        }

        return [
            'network' => $cfg->ledgerCode,
            'token' => $tokenKey,
            'amount' => Amounts::toRaw($amount, $decimals),
        ];
    }

    /**
     * A gateway answer that must be a real document.
     *
     * minigate's not-found and error paths reply with a bare plain-text
     * string (even on a 200), or with a {notFound}/{error} object. Reading a
     * field off either yields null, which would make a transient node
     * failure indistinguishable from "this identity has nothing".
     *
     * @return array<mixed>
     */
    private static function asDocument(mixed $doc, string $what): array
    {
        if (!is_array($doc)) {
            throw new VarnirException(ErrorCode::NotFound, "{$what} could not be read: the gateway answered in plain text");
        }
        if (($doc['notFound'] ?? false) === true || isset($doc['error'])) {
            throw new VarnirException(
                ErrorCode::NotFound,
                "{$what} could not be read: " . (is_string($doc['error'] ?? null) ? $doc['error'] : 'the gateway reported it as not found')
            );
        }

        return $doc;
    }

    /**
     * @param 'l1'|'l2' $kind which hold a created stream would be: an on-chain
     *        withdrawal's `l1.presign`, or a ledger transfer's `l2.hold`
     */
    private function submitTransfer(JsonObject $tx, ?string $settledOn = null, ?string $entryLabel = null, string $kind = 'l2'): SendResult
    {
        try {
            $response = $this->signAndSubmit($tx, $entryLabel);
        } catch (VarnirException $e) {
            // A co-sign hold is NOT an error: the ledger accepted the
            // transaction and recorded a proposal. Reporting it as a failure
            // would be as wrong as reporting it as sent - both leave the
            // caller with a false picture of where the money is.
            if ($e->errorCode === ErrorCode::PolicyCosignRequired) {
                return new SendResult('', settled: false, held: true, settledOn: $settledOn);
            }
            throw $e;
        }

        // A treasury-gated transfer SUCCEEDS without sending: the contract
        // returns before it ever reaches the commit, having written the
        // request to a new stream instead. From out here the two outcomes are
        // indistinguishable - same shape of success, same umid - so the only
        // way to tell is to look at what was created. The same look finds a
        // payment held by the new-recipient protection (its `hold` block).
        [$proposal, $hold] = $this->inspectCreated($response, $kind);
        if ($proposal === null && $hold !== null) {
            $this->rememberHold($response['umid'], $hold);
        }

        return new SendResult(
            $response['umid'],
            settled: $proposal === null,
            held: $proposal !== null,
            proposal: $proposal,
            settledOn: $settledOn,
            hold: $hold,
        );
    }

    /**
     * What a committed transfer created: the proposal it was held as (nothing
     * moved, a treasury key must confirm), and/or the new-recipient hold on
     * it.
     *
     * The hold is read from `$responses` first (no extra request). Otherwise
     * each stream the transaction created is read ONCE and checked for both,
     * so a send with no hold makes exactly the reads it made before the hold
     * existed - one per created stream, stopping at a proposal.
     *
     * @param array{umid: string, raw: array<mixed>} $response
     * @return array{0: TransferProposal|null, 1: TransferHold|null}
     */
    private function inspectCreated(array $response, string $kind): array
    {
        $fromResponses = WithdrawalHold::fromResponses($response['raw']['$responses'] ?? null, $kind);
        $created = $response['raw']['$streams']['new'] ?? [];
        if (!is_array($created) || $created === []) {
            return [null, $fromResponses];
        }
        $hold = $fromResponses;
        // EVERY created stream is read until visible, not just the first:
        // reads go to whichever gateway answers, so a failover between two
        // reads can land on a node that has not written this commit yet.
        foreach ($created as $stream) {
            $id = is_array($stream) ? ($stream['id'] ?? null) : null;
            if (!is_string($id) || $id === '') {
                continue;
            }
            $doc = $this->readCreatedStream($id, $response['umid']);
            $proposal = TransferProposal::fromStream($id, $doc);
            if ($proposal !== null) {
                return [$proposal, null];
            }
            // The hold lives on the new `l1.presign` or `l2.hold` stream as a
            // `hold` block (Varnir.CryptoTransfer's holdBlock).
            if ($hold === null && is_array($doc['hold'] ?? null)) {
                $hold = WithdrawalHold::parse($doc['hold'], ['id' => $id, 'kind' => $kind]);
            }
        }

        return [null, $hold];
    }

    /**
     * Serialises once, signs those exact bytes, and sends them.
     *
     * Serialising twice is the trap: re-serialising is not guaranteed to
     * reproduce the same bytes, and a caller who signs one serialisation and
     * sends another has built a transaction the ledger refuses for reasons
     * that look like anything but that.
     */
    private function submit(JsonObject $tx): string
    {
        return $this->signAndSubmit($tx)['umid'];
    }

    /**
     * A transaction in the shape every Varnir contract call shares:
     * `$contract` (with its @1 version), `$namespace`, the optional `$entry`,
     * then the parts in the order given, and `$expire` LAST.
     *
     * @param array<string, mixed> $parts `$i`, `$o`, `$r` ... in signing order
     */
    private function buildTx(string $contract, ?string $entry, array $parts): JsonObject
    {
        $tx = CanonicalJson::object()
            ->set('$contract', self::contractRef($contract))
            ->set('$namespace', $this->namespace);
        if ($entry !== null) {
            $tx->set('$entry', $entry);
        }
        foreach ($parts as $key => $value) {
            $tx->set((string) $key, Transactions::deep($value));
        }

        return $tx->set('$expire', $this->expire());
    }

    /**
     * Signs, submits, and insists on a transaction id to track it by.
     *
     * @return array{umid: string, raw: array<mixed>}
     */
    private function submitTx(JsonObject $tx, string $action, ?string $entryLabel = null): array
    {
        $response = $this->signAndSubmit($tx, $entryLabel);
        if ($response['umid'] === '') {
            throw new VarnirException(
                ErrorCode::OutcomeUnknown,
                "The ledger accepted the {$action} but returned no transaction id to track it by."
            );
        }

        return $response;
    }

    /** @return array{umid: string, raw: array<mixed>} */
    private function signAndSubmit(JsonObject $tx, ?string $entryLabel = null): array
    {
        return $this->submitSigned($this->signEnvelope($tx), $entryLabel);
    }

    /** The signed entry `{$sigs, $tx}`: `$tx` signed with this identity's key, `$sigs` keyed by the identity. */
    private function signEnvelope(JsonObject $tx): JsonObject
    {
        return Transactions::envelope($tx, $this->identity, Signing::signPayload(Transactions::canonical($tx), $this->privateKey));
    }

    /**
     * Send a signed entry to the ledger nodes; `$entryLabel` (a tenant id) routes a tenancy write to its family's node.
     *
     * @return array{umid: string, raw: array<mixed>}
     */
    private function submitSigned(JsonObject $envelope, ?string $entryLabel = null): array
    {
        return $entryLabel === null
            ? $this->nodes->submitEnvelope($envelope)
            : $this->nodes->submitEnvelopeAtEntry($envelope, EntryNode::tenantLabel($entryLabel));
    }
}
