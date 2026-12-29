<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;

/**
 * The exchange: resting orders, fills, matches and atomic swaps.
 *
 * Composed into Client. What keeps funds in the traders' control is that a maker's
 * SIGNED ORDER travels with the transaction that fills it: Varnir.Swap
 * verifies that signature in-contract against the maker's own stream
 * authorities, so a matcher carrying the order can neither alter the terms
 * nor take the funds. Nothing here ever holds both sides.
 *
 * All the arithmetic goes through Integers. These are smallest-unit amounts
 * that routinely exceed 64 bits, and the products below exceed them by a
 * lot; a float would round, and the rounding shows up as dust rather than
 * as an error.
 */
trait Exchange
{
    /** Default market-order slippage floor: 50 bps = 0.5%. */
    private const MARKET_SLIPPAGE_BPS = 50;

    private const BPS_DENOMINATOR = '10000';

    /**
     * The resting order book, as the gateway currently sees it (expired
     * orders already filtered out gateway-side).
     *
     * @return list<array<string, mixed>>
     */
    public function getOrderBook(): array
    {
        // /book/orders first: on 2026-10-20 the one-segment /orders answered
        // the ledger's LEVEL_NOT_FOUND without reaching the gateway's
        // handler. An older gateway has no /book/orders, so fall back to
        // /orders when the answer is not a list (or the read fails).
        try {
            $book = $this->gateway->getChecked('/book/orders');
        } catch (\Throwable) {
            // Every failure of the first read falls back, as the reference's .catch(() => null) does.
            $book = null;
        }
        if (!is_array($book) || !array_is_list($book)) {
            try {
                $book = $this->gateway->getChecked('/orders');
            } catch (GatewayHttpError $e) {
                // Callers (the advisory guard) catch VarnirException only.
                throw new VarnirException(ErrorCode::NodeUnreachable, $e->getMessage(), retryable: true);
            }
        }
        if (!is_array($book) || !array_is_list($book)) {
            return [];
        }

        return array_values(array_filter($book, 'is_array'));
    }

    /**
     * Signs a RESTING ORDER off-ledger. No ledger transaction: the maker
     * commits to giving `give` for `want` until it expires, and a taker
     * fills it later while the maker is offline.
     *
     * The one request this makes - the order book, for the advisory guard -
     * is NON-FATAL. A gateway that cannot be reached must not stop a maker
     * signing an order, because nothing has been committed to yet.
     *
     * A caller-supplied salt is the idempotency handle: the same salt
     * reproduces the same signed bytes and therefore the same orderHash, so
     * a retry does not create a second order.
     */
    public function createOrder(OrderLeg $give, OrderLeg $want, int $expireMs, ?string $salt = null): SignedOrder
    {
        $swapContract = $this->requireOption($this->swapContract, 'swapContract', 'createOrder');
        $giveLeg = $this->resolveAssetLeg($give->chain, $give->token, $give->amount, 'createOrder give');
        $wantLeg = $this->resolveAssetLeg($want->chain, $want->token, $want->amount, 'createOrder want');

        // A new order's give cannot exceed what is still AVAILABLE, or one
        // of this identity's own orders is left unfillable. Best-effort.
        $this->assertWithinAvailable($giveLeg['network'], $giveLeg['token'], $giveLeg['amount'], 'createOrder');

        if ($salt !== null && preg_match('/^(0x)?[0-9a-fA-F]+\z/', $salt) !== 1) {
            throw new VarnirException(ErrorCode::Validation, 'createOrder: salt must be a hex string when supplied');
        }

        $order = Transactions::order(
            $this->identity,
            Transactions::assetLeg(null, $giveLeg['network'], $giveLeg['token'], $giveLeg['amount']),
            Transactions::assetLeg(null, $wantLeg['network'], $wantLeg['token'], $wantLeg['amount']),
            $expireMs,
            $salt ?? bin2hex(random_bytes(32)),
            $this->namespace,
            $swapContract,
        );

        // Serialised ONCE: the same bytes are signed, hashed, and later sent
        // inside a taker's fill. The contract re-stringifies this exact
        // object to verify both.
        $message = Transactions::canonical($order);

        return new SignedOrder(
            $order,
            Signing::signPayload($message, $this->privateKey),
            // Exactly as Varnir.Swap computes it: hex sha256 of the order's
            // own bytes. It is the stable id for cancelling the order and
            // for detecting that it was filled.
            hash('sha256', $message),
        );
    }

    /**
     * Posts a signed resting order to EVERY gateway's matcher, so whichever
     * one ends up pairing it already has it.
     *
     * A plain JSON post, NOT a signed envelope - the order carries its own
     * signature and the contract, not the gateway, is the authority on it.
     * Succeeds if at least one gateway accepts: a matcher that is down, or
     * has matching disabled, simply does not count.
     */
    public function postOrder(SignedOrder $signed): void
    {
        $body = CanonicalJson::object()
            ->set('order', $signed->order)
            ->set('sig', $signed->sig)
            ->set('orderHash', $signed->orderHash);

        $accepted = false;
        $unanswered = false;
        $reasons = [];
        $planLimit = null;
        $gated = null;
        foreach ($this->gateway->postToAll('/order', CanonicalJson::encode($body)) as $answer) {
            if ($answer === null) {
                $unanswered = true;
                $reasons[] = 'a gateway did not answer';
                continue;
            }
            $status = is_array($answer) ? ($answer['status'] ?? null) : null;
            if ($status === 'fail') {
                // The gateway's open-orders plan cap: the account's, not this
                // gateway's, so every gateway would say the same.
                $refusal = PlanLimits::parse($answer);
                if ($refusal !== null) {
                    $planLimit ??= $refusal;
                    $reasons[] = $refusal['error'];
                    continue;
                }
                // The gateway's approval gate (treasury trading 5.13): this
                // order needs a second key's approval before it can rest.
                // See placeOrder.
                if (($answer['code'] ?? null) === 'APPROVAL_REQUIRED') {
                    $gated ??= is_string($answer['error'] ?? null) && $answer['error'] !== '' ? $answer['error'] : 'Order needs approval';
                    $reasons[] = $gated;
                    continue;
                }
                $reasons[] = (string) ($answer['error'] ?? 'order rejected');
                continue;
            }
            if ($status !== 'ok') {
                // A proxy's error page, say: the gateway behind it may have booked the order.
                $unanswered = true;
                $reasons[] = 'a gateway gave no readable answer';
                continue;
            }
            $accepted = true;
        }

        if (!$accepted) {
            if ($reasons === []) {
                throw new VarnirException(ErrorCode::NodeUnreachable, 'no gateway to post the order to', retryable: true);
            }
            $refusal = match (true) {
                $planLimit !== null => new VarnirException(ErrorCode::PlanLimit, $planLimit['error'], planLimit: $planLimit),
                $gated !== null => new VarnirException(ErrorCode::TreasuryGated, $gated),
                default => null,
            };
            if ($unanswered) {
                // One of them may have booked it, whatever the others said; placing it again signs a second order.
                throw new VarnirException(
                    ErrorCode::NodeUnreachable,
                    'the order may be resting: not every gateway answered. Check your open orders before placing it again. ' . implode('; ', $reasons),
                    previous: $refusal,
                );
            }
            throw $refusal ?? new VarnirException(
                ErrorCode::ContractRejected,
                'no gateway accepted the order. ' . implode('; ', $reasons),
            );
        }
    }

    /**
     * Fills a maker's resting order. THIS client is the taker: it gives the
     * order's want leg, carries the maker and the maker's signed order in
     * $o, signs the transaction, and submits it. One ledger transaction
     * settles both legs or neither.
     *
     * A MAKER CANNOT FILL ITS OWN ORDER. The contract rejects that
     * self-trade; this refuses it up front, because the alternative is
     * paying for a transaction to be told so.
     *
     * PARTIAL FILLS: $fillAmount takes part of the order's want, in
     * smallest units, and the maker's give is pro-rata AT THE ORDER'S OWN
     * SIGNED RATE. It must divide evenly - a fill that would leave a
     * fractional smallest unit is refused here and by the contract, so no
     * dust is ever created. The fill amount is NOT part of the maker's
     * signature, so a partial fill needs no new signature from them.
     *
     * $minReceive is this taker's own floor, in the order's GIVE asset. A
     * fill always settles at the maker's signed rate, never worse for the
     * taker, so this only ever rejects a fill paying out below the floor -
     * it never changes the rate. Omit it and the signed bytes are identical
     * to a fill from before the option existed.
     */
    public function fillOrder(SignedOrder $signed, ?string $fillAmount = null, ?string $minReceive = null): string
    {
        $swapContract = $this->requireOption($this->swapContract, 'swapContract', 'fillOrder');
        if ($signed->maker() === $this->identity) {
            throw new VarnirException(
                ErrorCode::Validation,
                'you cannot fill your own order (maker and taker are the same identity)'
            );
        }

        $want = $signed->want();
        $give = $signed->give();
        $fillWant = $fillAmount ?? $want['amount'];
        if (!Integers::isInteger($fillWant)) {
            throw new VarnirException(ErrorCode::Validation, 'fillAmount must be a decimal integer string in smallest units');
        }
        if (Integers::isZero($fillWant)) {
            throw new VarnirException(ErrorCode::Validation, 'fillAmount must be greater than 0');
        }
        if (Integers::cmp($fillWant, $want['amount']) > 0) {
            throw new VarnirException(
                ErrorCode::Validation,
                "fillAmount {$fillWant} exceeds the order's want of {$want['amount']}"
            );
        }
        if (!Integers::isZero(Integers::mod(Integers::mul($give['amount'], $fillWant), $want['amount']))) {
            throw new VarnirException(
                ErrorCode::Validation,
                "a partial fill of {$fillWant} does not divide the order evenly (give {$give['amount']} / want "
                . "{$want['amount']}) - it would leave fractional-unit dust. Pick a fill amount where give x fill "
                . 'is divisible by want.'
            );
        }

        $taker = Transactions::assetLeg($this->identity, $want['network'], $want['token'], $fillWant);
        if ($minReceive !== null) {
            if (!Integers::isInteger($minReceive) || Integers::isZero($minReceive)) {
                throw new VarnirException(
                    ErrorCode::Validation,
                    'minReceive must be a decimal integer string in smallest units, greater than 0'
                );
            }
            // Appended rather than built into the leg above, so an omitted
            // minReceive leaves the signed bytes unchanged from a fill made
            // before this option existed.
            $taker->set('minReceive', $minReceive);
        }

        $umid = $this->submit(Transactions::fill(
            $taker,
            $signed->maker(),
            $signed->order,
            $signed->sig,
            self::contractRef($swapContract),
            $this->namespace,
            $this->expire(),
        ));
        if ($umid === '') {
            throw new VarnirException(ErrorCode::OutcomeUnknown, 'The ledger accepted the fill but returned no transaction id to track it by.');
        }

        return $umid;
    }

    /**
     * Settles two resting orders against each other with THIS client as the
     * neutral submitter.
     *
     * Neither party is live, so both ride in $o and the contract verifies
     * BOTH signatures itself. Funds move only by those two verified
     * signatures; this client authorises the submission and nothing else,
     * which is what keeps a matcher from moving funds.
     *
     * CHECKED FAIL-FAST: the two must be opposite counterparts on the same
     * pair - a.give and b.want the same asset, a.want and b.give the same
     * asset - at the SAME RATE, compared by cross-multiplication so there
     * is no division and no rounding. Amounts may differ; the contract
     * fills the smaller open side and rests the remainder, and it stays the
     * authority on both rules.
     */
    public function matchOrders(SignedOrder $a, SignedOrder $b): string
    {
        $swapContract = $this->requireOption($this->swapContract, 'swapContract', 'matchOrders');
        if ($a->maker() === $b->maker()) {
            throw new VarnirException(ErrorCode::Validation, 'cannot match two orders from the same identity (self-trade)');
        }

        $sameAsset = static fn (array $x, array $y): bool => $x['network'] === $y['network']
            && $x['token'] === $y['token'];

        if (!$sameAsset($a->give(), $b->want()) || !$sameAsset($a->want(), $b->give())) {
            throw new VarnirException(
                ErrorCode::Validation,
                'orders do not match: a.give/b.want and a.want/b.give must be the same assets'
            );
        }
        if (Integers::cmp(
            Integers::mul($a->want()['amount'], $b->want()['amount']),
            Integers::mul($a->give()['amount'], $b->give()['amount']),
        ) !== 0) {
            throw new VarnirException(
                ErrorCode::Validation,
                'orders do not match: different price (only same-rate orders match)'
            );
        }

        return $this->submit(Transactions::matchOrders(
            $this->identity,
            $a->maker(),
            $a->order,
            $a->sig,
            $b->maker(),
            $b->order,
            $b->sig,
            self::contractRef($swapContract),
            $this->namespace,
            $this->expire(),
        ));
    }

    /**
     * Cancels one of this identity's resting orders - an instant, provable
     * cancel independent of the order's own expiry. Marks the order hash
     * consumed on this maker's state, so any later fill carrying that order
     * is rejected. Safe after a fill: the contract leaves a completed
     * fill's marker alone.
     */
    public function cancelOrder(string $orderHash): string
    {
        $swapContract = $this->requireOption($this->swapContract, 'swapContract', 'cancelOrder');

        $umid = $this->submit(Transactions::cancelOrder(
            $this->identity,
            $orderHash,
            self::contractRef($swapContract),
            $this->namespace,
            $this->expire(),
        ));

        // Best-effort fan-out AFTER the cancel has committed. The order can
        // never be filled from here on regardless - this only tells every
        // gateway to drop it from its in-memory book now rather than at its
        // next sweep. A gateway that is down does not fail the cancel.
        try {
            $this->pruneOrder($orderHash);
        } catch (VarnirException) {
            // non-fatal, see above
        }

        return $umid;
    }

    /**
     * Asks every gateway to re-check one order's on-ledger marker now and
     * drop it if the ledger confirms it terminal.
     *
     * A plain JSON post, not an envelope. Fire-safe by construction on the
     * gateway side: it only ever prunes a LEDGER-CONFIRMED terminal order,
     * never a live one. Failures are ignored - each gateway's own periodic
     * sweep is the backstop.
     */
    public function pruneOrder(string $orderHash): void
    {
        $this->gateway->postToAll(
            '/order/prune',
            CanonicalJson::encode(CanonicalJson::object()->set('orderHash', $orderHash))
        );
    }

    /**
     * Builds an UNSIGNED atomic swap. The maker gives one leg, the taker the
     * other; BOTH are inputs, so both must sign before it can be submitted.
     *
     * Because the assets never leave L2, the two legs can be on DIFFERENT
     * chains: Tron USDT one way and Sepolia ETH the other is the same
     * operation twice, not a bridge.
     *
     * Flow: maker builds, maker signs, taker signs, either submits.
     */
    public function buildSwap(
        string $makerIdentity,
        OrderLeg $makerGives,
        string $takerIdentity,
        OrderLeg $takerGives,
    ): SwapTx {
        $swapContract = $this->requireOption($this->swapContract, 'swapContract', 'buildSwap');
        if ($makerIdentity === '' || $takerIdentity === '') {
            throw new VarnirException(ErrorCode::Validation, 'a swap leg is missing its identity');
        }
        if ($makerIdentity === $takerIdentity) {
            throw new VarnirException(ErrorCode::Validation, 'a swap needs two different identities');
        }

        $maker = $this->resolveAssetLeg($makerGives->chain, $makerGives->token, $makerGives->amount, 'swap maker');
        $taker = $this->resolveAssetLeg($takerGives->chain, $takerGives->token, $takerGives->amount, 'swap taker');

        // The advisory guard applies only when the maker is THIS identity:
        // reserved is computed from this identity's own resting orders, so
        // a taker building the swap has no business gating the maker's leg.
        if ($makerIdentity === $this->identity) {
            $this->assertWithinAvailable($maker['network'], $maker['token'], $maker['amount'], 'buildSwap');
        }

        return new SwapTx(Transactions::swap(
            Transactions::assetLeg($makerIdentity, $maker['network'], $maker['token'], $maker['amount']),
            Transactions::assetLeg($takerIdentity, $taker['network'], $taker['token'], $taker['amount']),
            self::contractRef($swapContract),
            $this->namespace,
            $this->expire(),
        ));
    }

    /**
     * Adds THIS client's signature to a swap. Each party signs on their own
     * client; issues no request of its own.
     */
    public function signSwap(SwapTx $swap): SwapTx
    {
        return $swap->sign($this->identity, Signing::signPayload(Transactions::canonical($swap->tx), $this->privateKey));
    }

    /**
     * Submits a swap both parties have signed.
     *
     * REFUSES AN UNSIGNED ONE. Submitting a swap nobody signed sends an
     * empty $sigs, which the ledger rejects in a way that reads like a key
     * problem rather than like a forgotten step - so the forgotten step is
     * named here instead.
     */
    public function submitSwap(SwapTx $swap): string
    {
        if (!$swap->isSigned()) {
            throw new VarnirException(
                ErrorCode::Validation,
                'submitSwap: this swap carries no signatures, so it would go out with an empty $sigs and be '
                . 'refused as a signature failure. Both parties must signSwap() it first - the maker and the taker '
                . 'are both inputs.'
            );
        }

        return $this->nodes->submit(Transactions::envelopeWith($swap->tx, $swap->sigs()));
    }

    /**
     * Fills immediately against the best-priced resting order that crosses
     * this taker, instead of resting a new order and waiting.
     *
     * CROSSING: a market taker sets NO floor on what it wants back, so every
     * resting order on the matching asset pair crosses it - only the RATE
     * differs, which is what the ranking is for. Best rate first (most
     * received per unit spent, cross-multiplied so there is no division),
     * ties broken by the earliest receivedAt, which is the matcher's own
     * price-time priority.
     *
     * ONE ORDER PER CALL, deliberately. Walking the book across several
     * makers means N separate ledger transactions and a slippage floor split
     * across differing rates - more failure surface for a benefit the caller
     * gets anyway by calling again against the refreshed book. Whatever is
     * left unfilled is reported rather than swept into a second order.
     *
     * The slippage floor is computed from the CHOSEN order's own exact fill
     * and carried into the fill as minReceive, so the CONTRACT - not this
     * client - is what rejects an unacceptable one.
     *
     * Throws when nothing crosses, when the crossing orders carry no maker
     * signature (an older gateway), and when they are all too small
     * relative to their own rate to take a dust-free fill. Three distinct
     * messages, because the answer to each is different.
     *
     * @return array{fills: list<array{umid: string, orderHash: string}>, spentGive: string, receivedWant: string, unfilledGive: string}
     */
    public function marketOrder(
        OrderLeg $give,
        string $wantNetwork,
        ?string $wantToken = null,
        int $maxSlippageBps = self::MARKET_SLIPPAGE_BPS,
    ): array {
        $this->requireOption($this->swapContract, 'swapContract', 'marketOrder');
        if ($maxSlippageBps < 0 || $maxSlippageBps >= 10000) {
            throw new VarnirException(
                ErrorCode::Validation,
                'maxSlippageBps must be in [0, 10000) - basis points, where 10000 is 100%'
            );
        }

        $giveLeg = $this->resolveAssetLeg($give->chain, $give->token, $give->amount, 'marketOrder give');
        $wantCode = Networks::toLedgerCode($wantNetwork);
        $wantKey = $wantToken !== null ? VarnirToken::normaliseAddress($wantToken) : '#native';
        $budget = $giveLeg['amount'];

        $nowMs = (int) round(microtime(true) * 1000);
        $candidates = [];
        foreach ($this->getOrderBook() as $entry) {
            $order = $entry['order'] ?? null;
            if (!is_array($order) || ($order['maker'] ?? null) === $this->identity) {
                continue; // no self-trade, mirroring fillOrder
            }
            // Defensive: the gateway is expected to have filtered these out.
            if ((int) ($order['expire'] ?? 0) <= $nowMs) {
                continue;
            }
            if (($order['want']['network'] ?? null) !== $giveLeg['network']
                || ($order['want']['token'] ?? null) !== $giveLeg['token']
                || ($order['give']['network'] ?? null) !== $wantCode
                || ($order['give']['token'] ?? null) !== $wantKey) {
                continue;
            }
            $candidates[] = $entry;
        }

        if ($candidates === []) {
            throw new VarnirException(
                ErrorCode::NotFound,
                "no crossing liquidity: no resting order gives {$wantCode}/{$wantKey} for "
                . "{$giveLeg['network']}/{$giveLeg['token']}"
            );
        }

        usort($candidates, static function (array $x, array $y): int {
            $cross = Integers::cmp(
                Integers::mul((string) $x['order']['give']['amount'], (string) $y['order']['want']['amount']),
                Integers::mul((string) $y['order']['give']['amount'], (string) $x['order']['want']['amount']),
            );

            return $cross !== 0 ? -$cross : ((int) ($x['receivedAt'] ?? 0) <=> (int) ($y['receivedAt'] ?? 0));
        });

        $sawUnsigned = false;
        $sawRaced = false;
        foreach ($candidates as $candidate) {
            if (!is_string($candidate['sig'] ?? null) || $candidate['sig'] === '') {
                $sawUnsigned = true;
                continue;
            }
            $orderGive = (string) $candidate['order']['give']['amount'];
            $orderWant = (string) $candidate['order']['want']['amount'];
            // The smallest step that always divides evenly, so no fill ever
            // leaves a fractional smallest unit.
            $step = Integers::div($orderWant, Integers::gcd($orderGive, $orderWant));
            $capped = Integers::cmp($budget, $orderWant) < 0 ? $budget : $orderWant;
            $fillWant = Integers::mul(Integers::div($capped, $step), $step);
            if (Integers::isZero($fillWant)) {
                continue; // too little budget for this rate without dust
            }

            // Exact, because fillWant is a multiple of the step.
            $fillGive = Integers::div(Integers::mul($orderGive, $fillWant), $orderWant);
            $minReceive = Integers::div(
                Integers::mul($fillGive, Integers::sub(self::BPS_DENOMINATOR, (string) $maxSlippageBps)),
                self::BPS_DENOMINATOR,
            );

            try {
                $umid = $this->fillOrder(SignedOrder::fromArray($candidate), $fillWant, $minReceive);
            } catch (VarnirException $e) {
                // The chosen order was filled, cancelled or matched out from
                // under us between the book read and this fill - the book
                // can lag the on-ledger marker. Branch on the stable code
                // rather than on the message text; any other error is real.
                // After a lost reply it can be OUR fill that settled the
                // order, so the next one would be a second payment: rethrow.
                if ($e->errorCode === ErrorCode::AlreadySettled && !$e->afterTransportFailure) {
                    $sawRaced = true;
                    continue;
                }
                throw $e;
            }

            return [
                'fills' => [['umid' => $umid, 'orderHash' => (string) ($candidate['orderHash'] ?? '')]],
                'spentGive' => $fillWant,
                'receivedWant' => $fillGive,
                'unfilledGive' => Integers::sub($budget, $fillWant),
            ];
        }

        if ($sawRaced) {
            throw new VarnirException(
                ErrorCode::AlreadySettled,
                "crossing liquidity for {$wantCode}/{$wantKey} existed, but every fillable order was consumed "
                . 'before this market order could take it - the book raced us. Retry against the refreshed book.'
            );
        }
        if ($sawUnsigned) {
            throw new VarnirException(
                ErrorCode::NotFound,
                "crossing liquidity exists for {$wantCode}/{$wantKey}, but the gateway's book carried no maker "
                . 'signature for any of it, so it cannot be filled directly'
            );
        }

        throw new VarnirException(
            ErrorCode::Validation,
            "crossing orders exist for {$wantCode}/{$wantKey}, but none can accept a fill of {$giveLeg['amount']} "
            . 'without leaving fractional-unit dust'
        );
    }

    /**
     * What THIS identity has committed to its own open resting orders, per
     * asset partition.
     *
     * @param array<string, true> $held the order hashes this identity holds funds
     *        for (OrderProposals::heldOrderHashes)
     * @return array<string, string> "network:token" => raw amount
     */
    private function reservedByPartition(array $held = []): array
    {
        $reserved = [];
        foreach ($this->getOrderBook() as $entry) {
            $order = $entry['order'] ?? null;
            if (!is_array($order) || ($order['maker'] ?? null) !== $this->identity) {
                continue;
            }
            // An approved order's give already left the balance (it is in
            // `orderHold`), so counting it here too would subtract the same
            // funds twice.
            if (is_string($entry['orderHash'] ?? null) && $entry['orderHash'] !== '' && isset($held[$entry['orderHash']])) {
                continue;
            }
            $give = $order['give'] ?? null;
            if (!is_array($give) || !is_string($give['amount'] ?? null) || !Integers::isInteger($give['amount'])) {
                continue; // a malformed row is not evidence of a reservation
            }
            $key = ($give['network'] ?? '') . ':' . ($give['token'] ?? '');
            $reserved[$key] = Integers::add($reserved[$key] ?? '0', $give['amount']);
        }

        return $reserved;
    }

    /**
     * ADVISORY, BEST-EFFORT phantom-order guard.
     *
     * Throws only when it can POSITIVELY prove the debit would strand one of
     * this identity's OWN open resting orders. Fund safety is guaranteed by
     * the contract regardless - it re-checks the balance at fill - so this
     * is deliberately conservative: any failure reading the book leaves the
     * operation to PROCEED rather than hard-blocking a send on a flaky
     * gateway.
     *
     * It reads the identity's balance only when something IS reserved on
     * this partition, so a caller with no open orders pays for nothing.
     */
    private function assertWithinAvailable(string $network, string $tokenKey, string $amountRaw, string $action): void
    {
        try {
            $reserved = $this->reservedByPartition()[$network . ':' . $tokenKey] ?? '0';
        } catch (VarnirException $e) {
            $this->warnAdvisory($action, $e);

            return;
        }
        if (Integers::isZero($reserved)) {
            return; // nothing committed, nothing to strand
        }

        try {
            $stream = $this->getIdentityStream();
            // The same read names the approved orders, whose give is already
            // out of the balance (in a hold) and so reserves nothing more.
            $held = OrderProposals::heldOrderHashes($stream);
            if ($held !== []) {
                $reserved = $this->reservedByPartition($held)[$network . ':' . $tokenKey] ?? '0';
                if (Integers::isZero($reserved)) {
                    return;
                }
            }
        } catch (VarnirException $e) {
            $this->warnAdvisory($action, $e);

            return;
        }

        $total = $stream['layer2'][$network][$tokenKey]['balance'] ?? '0';
        if (!is_string($total) || !Integers::isInteger($total)) {
            return; // an unreadable balance cannot prove anything
        }

        $available = Integers::cmp($total, $reserved) > 0 ? Integers::sub($total, $reserved) : '0';
        if (Integers::cmp($amountRaw, $available) > 0) {
            throw new VarnirException(
                ErrorCode::InsufficientBalance,
                "{$action}: {$amountRaw} exceeds the available balance of {$available} on {$network}/{$tokenKey}. "
                . "Your total is {$total}, but {$reserved} is committed to your own open resting orders, which "
                . 'would be left unfillable. Cancel an order or reduce the amount. (Advisory: the Swap contract '
                . 'still guarantees fund safety regardless.)'
            );
        }
    }

    /**
     * Reports a best-effort guard stepping aside without failing the
     * operation.
     *
     * error_log, not trigger_error: an advisory notice must never become an
     * exception in a caller that promotes warnings, which would turn the
     * conservative path into the failure it exists to avoid.
     */
    private function warnAdvisory(string $action, VarnirException $error): void
    {
        error_log(
            "[varnir] {$action}: could not read open orders for the advisory reserved/available guard; "
            . 'proceeding without it (fund safety is enforced by the contract). ' . $error->getMessage()
        );
    }
}
