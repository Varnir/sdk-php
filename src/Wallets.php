<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;

/**
 * Wallets and deposits - the L1 edge of an identity.
 *
 * Composed into Client. Kept out of that file because the wallet surface is
 * a self-contained subject and Client is already the widest file here; every
 * method still lands on the one client object, the way the reference has it.
 */
trait Wallets
{
    /**
     * Every wallet currently assigned to this identity.
     *
     * A row naming a network this SDK does not know is SKIPPED rather than
     * guessed at: an unknown chain has unknown decimals, and an amount
     * scaled by a guess is a wrong payment.
     *
     * @return list<VarnirWallet>
     */
    public function listWallets(): array
    {
        $rows = $this->gateway
            ->getJson('/users/' . rawurlencode($this->identity) . '/wallets');
        if (!is_array($rows)) {
            throw new VarnirException(ErrorCode::Validation, 'the wallet index answered with something that is not a list');
        }

        $wallets = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $wallet = VarnirWallet::fromRow($row);
            if ($wallet !== null) {
                $wallets[] = $wallet;
            }
        }

        return $wallets;
    }

    /**
     * This identity's wallet on a chain - the existing one if it has one, a
     * freshly claimed and assigned one if not. The usual entry point:
     * calling it repeatedly is safe and cheap.
     */
    public function getWallet(string $chain, string $keyMethod = 'standard'): VarnirWallet
    {
        $alias = $this->chainAlias($chain);
        foreach ($this->listWallets() as $wallet) {
            if ($wallet->chain === $alias) {
                return $wallet;
            }
        }

        return $this->createWallet($chain, $keyMethod);
    }

    /**
     * Claims a pregenerated L1 wallet from the pool and assigns it to this
     * identity on-chain - the two halves that used to be a caller's problem,
     * in one call.
     *
     * THE GATEWAY ONLY SAYS WHICH WALLET IS FREE; IT NEVER SIGNS THE
     * ASSIGNMENT. Ownership is established by a Varnir.AssignOwner
     * transaction signed with this identity's own key, so nothing
     * server-side decides who owns what. AssignOwner's own vote() rejects an
     * already-owned wallet, which turns a race against another caller into
     * an error to retry rather than a reservation layer to build.
     *
     * The claim walks every gateway rather than stopping at the first that
     * answers - see Transport::hosts for why that is not the same read.
     *
     * Only the CLAIM is pinned by requests.json: the recorded run never got
     * a wallet back, so the assignment below comes from the reference
     * client's own `createWallet`.
     */
    public function createWallet(string $chain, string $keyMethod = 'standard', bool $waitForIndex = true): VarnirWallet
    {
        [$wallet] = $this->claimAndAssign([[$chain, $keyMethod]]);

        if ($waitForIndex) {
            // Varnir's own wallet index, not the ledger. Invoice creation
            // checks ownership against that index, which the gateway feeds
            // asynchronously - so a live ledger read would come back true
            // seconds before an invoice against this wallet stops failing.
            $this->waitForWalletIndex([$wallet->id]);
        }

        return $wallet;
    }

    /**
     * Claims one pool wallet per spec and assigns them all to this identity
     * in ONE AssignOwner transaction (the contract assigns every $o stream),
     * so several wallets cost one ledger round and lock this identity once
     * rather than once per wallet.
     *
     * Read-after-write (v5 audit §4.2 #3), tolerates lag: a gateway marks a
     * pool wallet assigned only when the AssignOwner event reaches it, so a
     * claim can pick one another caller just took. The contract refuses the
     * whole transaction ("Key already assigned"); nothing is assigned twice.
     * The gateway leases a wallet it hands out, so claiming again gets a
     * different one: that refusal is retried with fresh claims, up to three
     * attempts in all.
     *
     * @param non-empty-list<array{0: string, 1: string}> $specs [chain, keyMethod] pairs
     * @return list<VarnirWallet> in spec order
     */
    private function claimAndAssign(array $specs): array
    {
        $configs = [];
        foreach ($specs as [$chain]) {
            $configs[] = Networks::chainConfig($chain)
                ?? throw new VarnirException(ErrorCode::Validation, "unknown chain \"{$chain}\"");
        }
        $contract = self::contractRef($this->requireOption($this->assignOwnerContract, 'assignOwnerContract', 'createWallet'));

        $attempts = 3;
        for ($attempt = 1; ; $attempt++) {
            $claims = [];
            foreach ($specs as $i => [, $keyMethod]) {
                $claims[] = $this->claimFromAnyGateway($configs[$i], $keyMethod);
            }

            // The owner is the INPUT (see Transactions::assignOwner). The
            // signature is keyed by the STREAM ID being signed for, not by
            // the $i object key - keying it 'owner' fails with a real "Input
            // Signature Incorrect" - and $expire is stamped before signing.
            $tx = Transactions::assignOwner(
                $this->identity,
                array_map(static fn (array $claim): string => (string) $claim['id'], $claims),
                $contract,
                $this->namespace,
                $this->expire(),
            );
            try {
                $this->submit($tx);
            } catch (VarnirException $e) {
                if ($attempt < $attempts && preg_match('/key already assigned/i', $e->getMessage()) === 1) {
                    continue;
                }
                throw $e;
            }

            $wallets = [];
            foreach ($claims as $i => $claim) {
                $wallets[] = new VarnirWallet(
                    (string) $claim['id'],
                    (string) $claim['address'],
                    $configs[$i]->alias,
                    is_string($claim['key_method'] ?? null) ? $claim['key_method'] : $specs[$i][1],
                );
            }

            return $wallets;
        }
    }

    /**
     * Real on-chain native balances for every wallet this identity owns on
     * one chain, read fresh every time.
     *
     * DISTINCT FROM getBalances, and the distinction decides sends: that
     * reads the identity's pooled L2 book-keeping, summed across all its
     * wallets. This reads what each wallet's own L1 address actually holds.
     * The pool can say 100 while no single wallet holds more than 20.
     *
     * A wallet no provider could answer for comes back with a null raw
     * rather than '0', so "we don't know" is never mistaken for "empty".
     *
     * @return list<array{wallet: VarnirWallet, raw: string|null, amount: string|null}>
     */
    public function getWalletL1Balances(string $chain): array
    {
        $cfg = Networks::chainConfig($chain)
            ?? throw new VarnirException(ErrorCode::Validation, "unknown chain \"{$chain}\"");

        $wallets = array_values(array_filter(
            $this->listWallets(),
            static fn (VarnirWallet $wallet): bool => $wallet->chain === $cfg->alias,
        ));
        if ($wallets === []) {
            return [];
        }

        $body = CanonicalJson::object()
            ->set('network', $cfg->alias)
            ->set('addresses', array_map(static fn (VarnirWallet $w): string => $w->address, $wallets));
        $response = $this->gateway->postJson('/l1-native-balance', CanonicalJson::encode($body));
        if (!is_array($response) || ($response['status'] ?? null) !== 'ok') {
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                is_array($response) && is_string($response['error'] ?? null)
                    ? $response['error']
                    : 'reading L1 wallet balances failed',
            );
        }

        $balances = [];
        foreach ($wallets as $wallet) {
            $raw = $response['balances'][$wallet->address] ?? null;
            $balances[] = [
                'wallet' => $wallet,
                'raw' => is_string($raw) ? $raw : null,
                'amount' => is_string($raw) ? Amounts::fromRaw($raw, $cfg->nativeDecimals) : null,
            ];
        }

        return $balances;
    }

    /**
     * One L1 deposit's status, from TWO independent best-effort signals and
     * therefore two requests:
     *
     *  - has VARNIR credited it? `/d/{txHash}` only resolves once the
     *    deposit contract's commit has actually run.
     *  - has the CHAIN even seen it? `/pull-verify/{chain}/{txHash}`, an
     *    independent RPC cross-check at the same trust level as any other
     *    public chain read.
     *
     * 'unknown' rather than a hard "not found" when neither answers yes. No
     * pull provider may cover this chain, or none could find it right now -
     * treating that as "never arrived" is how a real deposit gets told it
     * does not exist.
     */
    public function getDeposit(string $chain, string $txHash): DepositStatus
    {
        $cfg = Networks::chainConfig($chain)
            ?? throw new VarnirException(ErrorCode::Validation, "unknown chain \"{$chain}\"");

        foreach ($this->gateway->hosts() as $host) {
            $doc = $this->gateway->getFrom($host, '/d/' . rawurlencode($txHash));
            $umid = is_array($doc) ? ($doc['umid']['$umid'] ?? null) : null;
            if (is_string($umid) && $umid !== '') {
                $userStream = $doc['umid']['$tx']['$i']['admin']['multi'][0]['userStream'] ?? null;

                return new DepositStatus(
                    $cfg->alias,
                    $txHash,
                    DepositStatus::CONFIRMED,
                    $umid,
                    is_string($userStream) ? $userStream : null,
                    null,
                );
            }
        }

        $l1 = null;
        try {
            $result = $this->gateway->getJson(
                '/pull-verify/' . rawurlencode($cfg->alias) . '/' . rawurlencode($txHash)
            );
            if (isset($result['lookup']) && is_array($result['lookup'])) {
                $l1 = [
                    'provider' => $result['provider'] ?? null,
                    'blockNumber' => $result['lookup']['blockNumber'] ?? null,
                    'status' => $result['lookup']['status'] ?? null,
                ];
            }
        } catch (VarnirException) {
            // No configured pull provider covers this chain, or none could
            // find it right now - which is 'unknown', not "not found".
        }

        return new DepositStatus(
            $cfg->alias,
            $txHash,
            $l1 === null ? DepositStatus::UNKNOWN : DepositStatus::PENDING,
            null,
            null,
            $l1,
        );
    }

    /**
     * @return array<string, mixed> the claim, guaranteed to carry id and address
     */
    private function claimFromAnyGateway(Chain $cfg, string $keyMethod): array
    {
        $path = '/pregen-pool/claim/'
            . rawurlencode($cfg->alias) . '/'
            . rawurlencode($cfg->poolSymbol) . '/'
            . rawurlencode($keyMethod)
            // ?identity= lets the gateway refuse an account already past its wallet cap.
            . '?identity=' . rawurlencode($this->identity);

        $lastError = null;
        foreach ($this->gateway->hosts() as $host) {
            $claim = $this->gateway->getFrom($host, $path);
            if (!is_array($claim)) {
                $lastError = "{$host} did not answer";
                continue;
            }
            if (($claim['code'] ?? null) === 'plan_limit') {
                // The account's refusal, not this gateway's: every gateway would say the same.
                throw new VarnirException(ErrorCode::PlanLimit, (string) ($claim['error'] ?? 'plan limit reached'));
            }
            if (isset($claim['error'])) {
                // A 200 carrying an error: this gateway's own pool is empty,
                // which is a node-local answer rather than a network-wide
                // truth - so the next one is worth asking.
                $lastError = (string) $claim['error'];
                continue;
            }
            if (!empty($claim['id']) && !empty($claim['address'])) {
                return $claim;
            }
            $lastError = "{$host} returned no wallet for {$cfg->alias}";
        }

        throw new VarnirException(
            ErrorCode::NotFound,
            sprintf(
                'no %s wallet could be claimed from any of the %d gateways. Last answer: %s',
                $cfg->alias,
                count($this->gateway->hosts()),
                $lastError ?? 'none',
            ),
        );
    }

    /** How long waitForWalletIndex waits. Private, so tests shorten it by reflection. */
    private int $walletIndexTimeoutSeconds = 30;

    /**
     * Polls the index the invoice route itself checks, not something that resolves sooner.
     *
     * The assignment has committed by now, so a timeout is never retryable: the same call again
     * would claim another wallet. It names the wallets instead.
     *
     * @param non-empty-list<string> $walletIds
     */
    private function waitForWalletIndex(array $walletIds): void
    {
        $deadline = time() + $this->walletIndexTimeoutSeconds;
        while (time() < $deadline) {
            try {
                $indexed = array_map(static fn (VarnirWallet $wallet): string => $wallet->id, $this->listWallets());
                if (array_diff($walletIds, $indexed) === []) {
                    return;
                }
            } catch (VarnirException) {
                // A failed poll is not an answer; keep polling until the
                // deadline decides.
            }
            sleep(1);
        }

        throw new VarnirException(
            ErrorCode::NodeUnreachable,
            'wallet ' . implode(', ', $walletIds) . " was assigned on-chain but has not reached Varnir's wallet index after "
            . "{$this->walletIndexTimeoutSeconds}s - the assignment committed, so this is an indexing delay, not a lost "
            . 'wallet: use it, do not claim another',
            retryable: false,
            walletId: $walletIds[0],
        );
    }

    /** The chain alias ('niles'), from either an alias or a ledger code. */
    private function chainAlias(string $chain): string
    {
        return (Networks::chainConfig($chain)
            ?? throw new VarnirException(ErrorCode::Validation, "unknown chain \"{$chain}\""))->alias;
    }
}
