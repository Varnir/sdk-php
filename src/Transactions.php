<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;
use Activeledger\JsonObject;

/**
 * Every transaction shape Varnir signs.
 *
 * FIELD ORDER IS THE CONTRACT. The signature is over the exact bytes of the
 * serialised transaction, so a field in the wrong place is a different
 * message - and the ledger's answer is "1220 Signature Incorrect", which says
 * nothing about serialisation. Every shape below is built with upstream's
 * JsonObject, whose set() preserves insertion order.
 *
 * PHP arrays would have worked for ordering, and that is exactly the trap: an
 * associative array looks ordered right up until someone merges, filters or
 * json_encodes it with a flag that reorders. Using the ordered type the
 * serialiser expects keeps the guarantee where it can be seen.
 *
 * Three rules a port gets wrong by being reasonable, each learned in an
 * earlier port:
 *
 *  - $expire is appended LAST. In the TypeScript reference it is assigned onto
 *    an already-built object, which in JavaScript appends.
 *  - onboard and key-change OMIT $entry entirely - absent, not empty.
 *  - an unsupplied optional field is ABSENT, never present-and-empty.
 *    {"to":""} and an omitted "to" are different bytes, so two peers
 *    disagreeing about which to send disagree about what the payment is.
 *
 * The serialisation itself is upstream's CanonicalJson, checked against the
 * shared golden vectors. This class builds the shape; it does not serialise.
 */
final class Transactions
{
    /**
     * The transaction that mints an identity from its first key.
     *
     * Note "otk" as the $i key: no identity exists yet to key by, which is the
     * one case where $sigs is not keyed by a stream id.
     */
    public static function onboard(
        string $publicKey,
        string $keyType,
        string $contract,
        string $namespace,
        int $expire,
    ): JsonObject {
        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            ->set('$i', CanonicalJson::object()->set('otk', CanonicalJson::object()
                ->set('publicKey', $publicKey)
                ->set('type', $keyType)))
            ->set('$expire', $expire);
    }

    /**
     * A withdrawal out to Layer 1.
     *
     * $to === null means OMITTED, not empty - the field is left out of the
     * transaction entirely, which is a different signed message from one
     * carrying "".
     *
     * $ref and $repeat are the repeat-payment guard's fields, appended LAST
     * inside $i.owner - after $to - and $repeat only when true. null/false
     * MEANS OMITTED: a caller that sets neither signs exactly the same bytes
     * as before. Matches the TypeScript reference's repeatFields wire order.
     */
    public static function send(
        string $identity,
        string $network,
        string $token,
        string $amount,
        ?string $to,
        string $contract,
        string $namespace,
        int $expire,
        ?string $ref = null,
        bool $repeat = false,
    ): JsonObject {
        $owner = CanonicalJson::object()
            ->set('$stream', $identity)
            ->set('network', $network)
            ->set('token', $token)
            ->set('amount', $amount);
        if ($to !== null && $to !== '') {
            $owner->set('to', $to);
        }
        if ($ref !== null && $ref !== '') {
            $owner->set('ref', $ref);
        }
        if ($repeat) {
            $owner->set('repeat', true);
        }

        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            ->set('$entry', 'sign')
            ->set('$i', CanonicalJson::object()->set('owner', $owner))
            ->set('$r', CanonicalJson::object())
            ->set('$expire', $expire);
    }

    /**
     * An instant, gas-free transfer to another Varnir identity.
     *
     * $wallet and $toAddress are both optional and independent, set only for
     * a transfer Client::send() raised on behalf of an address-routed send
     * it already resolved:
     *  - $wallet is the recipient's own WALLET stream id, written as
     *    $o.to.wallet, right after $stream. The contract checks it against
     *    that wallet's own on-ledger owner and refuses the credit if they no
     *    longer match (e.g. the wallet's owner identity was since recovered
     *    to a successor).
     *  - $toAddress is the L1 address this transfer stands in for, written
     *    as $i.owner.toAddress, LAST inside owner (after amount). Recorded
     *    for audit/display only: the contract still credits $toIdentity (and
     *    checks it against $wallet), never this string.
     * Both null means omitted, not empty - see this class's own doc comment.
     *
     * $ref and $repeat are the repeat-payment guard's fields, appended LAST
     * inside $i.owner - after $toAddress - and $repeat only when true.
     * null/false MEANS OMITTED. Matches the TypeScript reference's
     * repeatFields wire order.
     */
    public static function transferOnLedger(
        string $identity,
        string $toIdentity,
        string $network,
        string $token,
        string $amount,
        string $contract,
        string $namespace,
        int $expire,
        ?string $wallet = null,
        ?string $toAddress = null,
        ?string $ref = null,
        bool $repeat = false,
    ): JsonObject {
        $owner = CanonicalJson::object()
            ->set('$stream', $identity)
            ->set('network', $network)
            ->set('token', $token)
            ->set('amount', $amount);
        if ($toAddress !== null && $toAddress !== '') {
            $owner->set('toAddress', $toAddress);
        }
        if ($ref !== null && $ref !== '') {
            $owner->set('ref', $ref);
        }
        if ($repeat) {
            $owner->set('repeat', true);
        }

        $to = CanonicalJson::object()->set('$stream', $toIdentity);
        if ($wallet !== null && $wallet !== '') {
            $to->set('wallet', $wallet);
        }

        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            ->set('$entry', 'transfer')
            ->set('$i', CanonicalJson::object()->set('owner', $owner))
            ->set('$o', CanonicalJson::object()->set('to', $to))
            ->set('$expire', $expire);
    }

    /** The key-change transaction that attaches an authority. No $entry. */
    public static function addKey(
        string $identity,
        string $publicKey,
        string $keyType,
        string $contract,
        string $namespace,
        int $expire,
    ): JsonObject {
        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            ->set('$i', CanonicalJson::object()->set('owner', CanonicalJson::object()
                ->set('$stream', $identity)
                ->set('add', CanonicalJson::object()
                    ->set('public', $publicKey)
                    ->set('type', $keyType))))
            ->set('$expire', $expire);
    }

    /** The key-change transaction that detaches an authority. No $entry. */
    public static function removeKey(
        string $identity,
        string $publicKey,
        string $contract,
        string $namespace,
        int $expire,
    ): JsonObject {
        return self::keyChange($identity, 'remove', $publicKey, $contract, $namespace, $expire);
    }

    /**
     * The key-change transaction that moves the co-sign threshold. No $entry.
     *
     * $threshold is a decimal string for one global threshold, or a map of
     * partition to threshold for per-asset ones. '-1' suspends approval
     * without removing the verifier key.
     *
     * @param string|array<string, string> $threshold
     */
    public static function setApprovalThreshold(
        string $identity,
        string|array $threshold,
        string $contract,
        string $namespace,
        int $expire,
    ): JsonObject {
        return self::keyChange(
            $identity,
            'treasury',
            is_array($threshold) ? self::fromArray($threshold) : $threshold,
            $contract,
            $namespace,
            $expire,
        );
    }

    /**
     * The common Varnir.Keys shape: the identity is the INPUT, because the
     * contract requires a stake-100 signature on it - so an identity
     * authorises its own key changes and no other role can.
     */
    private static function keyChange(
        string $identity,
        string $field,
        mixed $value,
        string $contract,
        string $namespace,
        int $expire,
    ): JsonObject {
        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            ->set('$i', CanonicalJson::object()->set('owner', CanonicalJson::object()
                ->set('$stream', $identity)
                ->set($field, $value)))
            ->set('$expire', $expire);
    }

    /**
     * Claims pregenerated pool wallets for an identity, one or several in a
     * single transaction (the contract assigns every $o stream).
     *
     * The owner is an INPUT, not an output: Varnir.AssignOwner's vote() reads
     * $i.owner, so the owner's own signature is what establishes ownership.
     * Nothing server-side decides who owns what.
     *
     * The first wallet keeps the original `wallet` label; more get wallet2,
     * wallet3...
     *
     * NOT PINNED BY requests.json. The recorded run never got past the pool
     * claim, so this shape comes from the reference client
     * (the TypeScript SDK's `src/varnir-client.ts`, `createWallet`) rather
     * than from a captured request.
     *
     * @param string|non-empty-list<string> $walletStreams
     */
    public static function assignOwner(
        string $identity,
        string|array $walletStreams,
        string $contract,
        string $namespace,
        int $expire,
    ): JsonObject {
        $outputs = CanonicalJson::object();
        foreach (array_values((array) $walletStreams) as $i => $walletStream) {
            $outputs->set($i === 0 ? 'wallet' : 'wallet' . ($i + 1), CanonicalJson::object()
                ->set('$stream', (string) $walletStream));
        }

        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            ->set('$i', CanonicalJson::object()->set('owner', CanonicalJson::object()
                ->set('$stream', $identity)
                ->set('personal', true)))
            ->set('$o', $outputs)
            ->set('$expire', $expire);
    }

    /**
     * Executes a held treasury proposal on the terms the LEDGER stored.
     *
     * Every value in $i.owner is replaced by the stored request before the
     * contract acts on it - they are sent because the shape needs them, not
     * because they are honoured. $o.approved carries {$stream: id}, not a
     * bare id: Activeledger resolves the streams a transaction names, and an
     * unresolvable output comes back as "Stream(s) not found", which reads
     * like the proposal does not exist rather than like a malformed
     * reference.
     *
     * NOT PINNED BY requests.json. The recorder only captured the proposal
     * READ, because the write never happened - the recorded stream was not a
     * proposal, so the method refused before building anything. This shape
     * comes from the reference client's `confirmTransfer`.
     *
     * $recipientStream is the proposal's stored recipient for an on-ledger
     * transfer (null for a withdrawal). It is named on $o.to in the {$stream}
     * form: the contract credits that stream, only a stream the transaction
     * names is loaded for writing, and the contract refuses a confirm naming
     * any other one. Pinned by requests.json's confirmTransfer.heldTransfer.
     *
     * @param array<string, mixed> $request the proposal's own stored request
     */
    public static function confirmTransfer(
        string $identity,
        array $request,
        string $proposalId,
        string $contract,
        string $namespace,
        int $expire,
        ?string $recipientStream = null,
    ): JsonObject {
        $outputs = CanonicalJson::object()->set('approved', CanonicalJson::object()->set('$stream', $proposalId));
        if ($recipientStream !== null) {
            $outputs->set('to', CanonicalJson::object()->set('$stream', $recipientStream));
        }

        $owner = CanonicalJson::object()->set('$stream', $identity);
        // Absent, never present-and-null. The reference assigns
        // `proposal.request.x` straight in, and JSON.stringify DROPS an
        // undefined value - so a proposal missing one of these produces a
        // transaction without that field, not one carrying null.
        foreach (['network', 'token', 'amount', 'to'] as $field) {
            if (isset($request[$field])) {
                $owner->set($field, $request[$field]);
            }
        }

        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            // Overwritten by the contract from the proposal's own stored
            // entry - sent only because a transaction needs one.
            ->set('$entry', 'sign')
            ->set('$i', CanonicalJson::object()->set('owner', $owner))
            ->set('$o', $outputs)
            ->set('$r', CanonicalJson::object())
            ->set('$expire', $expire);
    }

    /**
     * Retires a held proposal without executing it.
     *
     * Named on $o.proposal, NOT $o.approved - that slot is what the confirm
     * machinery reads, and a void deliberately stays out of it so no path can
     * read one operation as the other. Carries no amount, network, token or
     * destination: a void has none, and the contract never reads them for
     * this entry.
     *
     * NOT PINNED BY requests.json, for the same reason as confirmTransfer
     * above - from the reference client's `voidTransfer`.
     */
    public static function voidTransfer(
        string $identity,
        string $proposalId,
        string $contract,
        string $namespace,
        int $expire,
    ): JsonObject {
        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            ->set('$entry', 'void')
            ->set('$i', CanonicalJson::object()->set('owner', CanonicalJson::object()
                ->set('$stream', $identity)))
            ->set('$o', CanonicalJson::object()->set('proposal', CanonicalJson::object()
                ->set('$stream', $proposalId)))
            ->set('$r', CanonicalJson::object())
            ->set('$expire', $expire);
    }

    /**
     * A RESTING ORDER, signed off-ledger - not a transaction.
     *
     * Its field order is its own, distinct from any transaction's, because
     * the contract re-stringifies this exact object to verify the signature
     * and recompute the hash: maker, give, want, expire, salt, domain.
     *
     * `domain` is the replay guard. Varnir.Swap rejects an order whose domain
     * does not match its own namespace and contract, so an order signed for
     * one deployment cannot be filled on another.
     */
    public static function order(
        string $maker,
        JsonObject $give,
        JsonObject $want,
        int $expireMs,
        string $salt,
        string $namespace,
        string $swapContract,
    ): JsonObject {
        return CanonicalJson::object()
            ->set('maker', $maker)
            ->set('give', $give)
            ->set('want', $want)
            ->set('expire', $expireMs)
            ->set('salt', $salt)
            ->set('domain', CanonicalJson::object()
                ->set('namespace', $namespace)
                ->set('contract', $swapContract));
    }

    /**
     * An asset leg: where it comes from, and how much of what.
     *
     * $stream is omitted for the legs that name no party (an order's give and
     * want describe assets, not accounts).
     */
    public static function assetLeg(?string $stream, string $network, string $token, string $amount): JsonObject
    {
        $leg = CanonicalJson::object();
        if ($stream !== null) {
            $leg->set('$stream', $stream);
        }

        return $leg
            ->set('network', $network)
            ->set('token', $token)
            ->set('amount', $amount);
    }

    /**
     * A taker filling a maker's resting order.
     *
     * The taker GIVES the order's want leg and signs, so it is an input. The
     * maker rides in $o - writable without the maker signing - carrying the
     * whole signed order and its signature, which the contract verifies
     * in-contract against the maker's own stream authorities. That is what
     * lets a maker be offline and still not be stolen from.
     */
    public static function fill(
        JsonObject $taker,
        string $makerIdentity,
        JsonObject $order,
        string $orderSig,
        string $contract,
        string $namespace,
        int $expire,
    ): JsonObject {
        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            ->set('$entry', 'fill')
            ->set('$i', CanonicalJson::object()->set('taker', $taker))
            ->set('$o', CanonicalJson::object()->set('maker', CanonicalJson::object()
                ->set('$stream', $makerIdentity)
                ->set('order', $order)
                ->set('sig', $orderSig)))
            ->set('$expire', $expire);
    }

    /**
     * Two resting orders settled against each other by a neutral submitter.
     *
     * BOTH parties ride in $o because neither is live - each signed its order
     * off-ledger - and the contract verifies both order signatures itself.
     * The submitter is the only input: it authorises the SUBMISSION and is
     * neither debited nor credited, which is what keeps a matcher
     * from moving funds. Note $i.submitter carries a stream and nothing else - no
     * amount, because it moves none.
     */
    public static function matchOrders(
        string $submitter,
        string $aMaker,
        JsonObject $aOrder,
        string $aSig,
        string $bMaker,
        JsonObject $bOrder,
        string $bSig,
        string $contract,
        string $namespace,
        int $expire,
    ): JsonObject {
        $side = static fn (string $maker, JsonObject $order, string $sig): JsonObject => CanonicalJson::object()
            ->set('$stream', $maker)
            ->set('order', $order)
            ->set('sig', $sig);

        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            ->set('$entry', 'match')
            ->set('$i', CanonicalJson::object()->set('submitter', CanonicalJson::object()
                ->set('$stream', $submitter)))
            ->set('$o', CanonicalJson::object()
                ->set('a', $side($aMaker, $aOrder, $aSig))
                ->set('b', $side($bMaker, $bOrder, $bSig)))
            ->set('$expire', $expire);
    }

    /** A maker retiring its own resting order. The maker signs, so it is an input. */
    public static function cancelOrder(
        string $maker,
        string $orderHash,
        string $contract,
        string $namespace,
        int $expire,
    ): JsonObject {
        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            ->set('$entry', 'cancel')
            ->set('$i', CanonicalJson::object()->set('maker', CanonicalJson::object()
                ->set('$stream', $maker)
                ->set('orderHash', $orderHash)))
            ->set('$expire', $expire);
    }

    /**
     * An atomic two-leg swap: both legs settle or neither does.
     *
     * Both parties are INPUTS, so both must sign before this can be
     * submitted - see SwapTx, which is what keeps that from being skipped.
     */
    public static function swap(
        JsonObject $maker,
        JsonObject $taker,
        string $contract,
        string $namespace,
        int $expire,
    ): JsonObject {
        return CanonicalJson::object()
            ->set('$contract', $contract)
            ->set('$namespace', $namespace)
            ->set('$entry', 'swap')
            ->set('$i', CanonicalJson::object()
                ->set('maker', $maker)
                ->set('taker', $taker))
            ->set('$expire', $expire);
    }

    /**
     * Rebuilds an ordered object from a decoded JSON structure, KEEPING the
     * order it arrived in.
     *
     * PHP arrays preserve insertion order and json_decode fills them in
     * document order, so a maker's order read back off the book still
     * serialises to the bytes that maker signed. Rebuilding it field by field
     * from a known field list would NOT be safe: it would silently "correct"
     * an order whose maker wrote them in another order, and the correction
     * would invalidate the signature.
     */
    public static function fromArray(array $value): JsonObject
    {
        return self::deep($value, true);
    }

    /**
     * Converts a PHP structure to its canonical form, keeping every key's
     * order: an associative array becomes an ordered object at any depth
     * (including inside lists); a list stays a list.
     *
     * An EMPTY array is ambiguous in PHP and stays a list ([]); pass
     * CanonicalJson::object() where an empty object is meant. The one
     * exception is $forceObject, for a value that is known to be an object.
     */
    public static function deep(mixed $value, bool $forceObject = false): mixed
    {
        if ($value instanceof JsonObject || !is_array($value)) {
            return $value;
        }
        if (!$forceObject && array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::deep($item), $value);
        }
        $object = CanonicalJson::object();
        foreach ($value as $key => $item) {
            $object->set((string) $key, self::deep($item));
        }

        return $object;
    }

    /**
     * Serialises a transaction to the exact bytes that get signed.
     *
     * Upstream's, not ours. Serialise ONCE and sign THOSE bytes -
     * re-serialising is not guaranteed to reproduce them, and a caller who
     * signs one serialisation and sends another has built a transaction the
     * ledger refuses for reasons that look like anything but that.
     */
    public static function canonical(JsonObject $tx): string
    {
        return CanonicalJson::encode($tx);
    }

    /**
     * Wraps a transaction with its signature, ready to submit.
     *
     * $sigs is keyed by the STREAM ID being signed for, never by the $i object
     * key. Keying it "owner" fails with "Input Signature Incorrect". Onboard
     * is the one exception, using the literal "otk", because no identity
     * exists yet.
     *
     * $sigs comes FIRST. The signature covers $tx alone, so the envelope's
     * own order cannot affect validity - but the recorded envelopes in
     * requests.json are in this order, and matching them lets the vector test
     * compare bytes rather than semantics. A test that has to normalise
     * before it can compare is a test that stops catching reorderings.
     *
     * @param array<string, string> $sigs stream id => signature
     */
    public static function envelopeWith(JsonObject $tx, array $sigs): JsonObject
    {
        $signatures = CanonicalJson::object();
        foreach ($sigs as $key => $signature) {
            $signatures->set((string) $key, $signature);
        }

        return CanonicalJson::object()
            ->set('$sigs', $signatures)
            ->set('$tx', $tx);
    }

    /** The single-signer case - every transaction but a swap. */
    public static function envelope(JsonObject $tx, string $sigKey, string $signature): JsonObject
    {
        return self::envelopeWith($tx, [$sigKey => $signature]);
    }

    /**
     * The onboard envelope, which is the one that signs for itself.
     *
     * $selfsign: true is what tells the ledger to verify the signature
     * against the public key carried INSIDE the transaction, because nothing
     * on the ledger vouches for this key yet - there is no authority to look
     * up. Without it the node looks for an authority that does not exist and
     * answers with a signature failure.
     *
     * $sigs is keyed by the literal "otk", the $i LABEL, and this is the one
     * transaction where that is right: every other shape keys by the stream
     * id being signed for, and here there is no stream yet.
     *
     * NOT PINNED BY core.json, which vectors the $tx only - the envelope
     * comes from the reference client's own `onboard`. Its field order is
     * not signed (the signature covers $tx alone); it matches the reference
     * so the two can be diffed.
     */
    public static function onboardEnvelope(JsonObject $tx, string $signature): JsonObject
    {
        return CanonicalJson::object()
            ->set('$selfsign', true)
            ->set('$sigs', CanonicalJson::object()->set('otk', $signature))
            ->set('$tx', $tx);
    }
}
