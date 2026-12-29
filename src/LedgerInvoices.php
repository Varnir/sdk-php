<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;
use Activeledger\JsonObject;

/**
 * Invoices ON THE LEDGER: createInvoice, cancelInvoice, registerInvoice.
 *
 * Ported from the Python reference (varnir/_commerce.py), with the read
 * hardening of the Go port, and the SDK ledger-invoices design
 * section 6b (retry safety) in particular. The behaviour, the error codes and
 * the retry rules are the plan's; only the names are PHP's.
 *
 * Composed into Client. The signing, submitting, node reads, wallet listing
 * and claiming, token registry and scanner calls are Client's own helpers
 * (signAndSubmit, readAgreedStreams, listWallets, createWallet, getToken,
 * ApiTransport::signed): none is duplicated here.
 *
 * Amounts are decimal STRINGS up to 30 digits and are compared and stepped with
 * Integers (PHP integers are 64-bit; never a float).
 */
trait LedgerInvoices
{
    /** registerInvoice: how many times a registration the scanner refused only as "not yet" is retried. */
    private int $invoiceRegisterRetries = 8;

    /** ... and the pause before each retry (ms). */
    private int $invoiceRegisterDelayMs = 1500;

    /** createInvoice: how many `create` transactions one call may sign for one wallet while it follows the clash answers. */
    private int $invoiceCreateAttempts = 4;

    /**
     * Backoff (ms) between reads of a wallet this call has just claimed: AssignOwner returns when
     * it commits, before every node has applied it.
     *
     * @var list<int>
     */
    private array $claimedWalletReadDelaysMs = [250, 500, 1000, 2000, 4000];

    /** The clock the invoice logic reads (ms since the epoch); null is the system clock. */
    private ?\Closure $invoiceClock = null;

    /**
     * Stands in for NodeRead::read in readAgreedStreams (tests: an agreed read's exact outcome, as the shared
     * vectors name it); null reads the nodes.
     */
    private ?\Closure $nodeReadStandIn = null;

    /**
     * Create an invoice ON THE LEDGER (`Varnir.Invoices` `create`).
     *
     * This identity builds and signs the `create` locally with its own owner key and sends it to
     * the ledger nodes; the ledger decides, and from then on the ledger alone decides which
     * payment pays it. Then it registers the display copy with the scanner (registerInvoice).
     * The scanner holds no key and creates nothing. Needs `invoicesContract` and `apiBaseUrl`.
     *
     * WHAT THE LEDGER HOLDS is only the wallet, `network`, `token`, `amount` and the expiry.
     * `name`, `description`, `reference` and `callbackUrl` (the webhook) are the scanner's display
     * copy and stay there. `name` is required for that copy.
     *
     * `amount` is a human decimal ("25.50"), scaled to raw units at the token's decimals.
     * `currency` is "native", a token address from the registry, or its symbol ("USDT", which must
     * be unambiguous on the chain; a registry entry with no decimals is refused).
     *
     * WALLET. One invoice is paid to ONE wallet, on one chain, in one asset. By default this
     * reuses a wallet the account already owns on `chain` (the same address carries invoice after
     * invoice): the first one that is usable and not full, and only if there is none, or every one
     * was read and found unusable or full, is one claimed (as createWallet). `walletId` names a
     * wallet yourself (`chain` is then read from it). `newWallet: true` always claims a fresh
     * address; it counts towards the plan's wallet allowance. The pay-to address is always the
     * LEDGER's address of the wallet (agreed read, owner is this identity, network is the chain's),
     * never the gateway's listing.
     *
     * SAME AMOUNT TWICE. The ledger refuses a second open invoice for the same amount and asset on
     * a wallet. By default (`onAmountTaken: 'refuse'`, decision 2026-11-25 #4: declined, never
     * adjusted) this throws, and `nextFreeAmount` on the exception is the free one, computed HERE
     * from an agreed read (never a number a node wrote). `'next_free'` is an explicit opt-in: it
     * uses that amount (at most 50 units above the asked one) and `amountAdjusted` says so, so the
     * payer must pay the returned `amount`, not the one asked for.
     *
     * EXPIRY. `expiresAt` (ms since the epoch) or `expiresIn` (seconds from now), at most 30 days on
     * the ledger's own clock; the default leaves a margin under that.
     *
     * TENANCY MEMBERS. A member whose tenancy is in membership signing and allows member-signed
     * invoices (`invoiceFee.memberSigned: true`) signs a tenancy invoice itself (see memberTenancy);
     * `tenant` on the result names it. An amount below the asset's deposit minimum is VALIDATION
     * before a wallet is listed or claimed and before anything is signed (a named wallet id and the token registry are read first) (Invoices::depositMinimumProblem).
     *
     * ERRORS. VALIDATION for any other tenancy member (its tenancy does not allow member-signed
     * invoices; every invoice is member-signed, there is no gateway path), NOT_OWNER when the key is not the identity's own owner key (stake 100), and the ledger's
     * own refusal, as CONTRACT_REJECTED, for anything else (INVOICE_WALLET_FULL, a wallet that cannot
     * take invoices...). No `invoicesContract`: VALIDATION naming createScannerInvoice.
     *
     * RETRYING AFTER A LOST REPLY. `fixedExpireAt` (ms, a few minutes ahead, at most 30) is the RETRY
     * TOKEN, and it IS the expiry: with it `expiresAt` is refused and the invoice's expiry is derived
     * from it, so only calls with the same token are the same logical request. If a call fails with
     * NODE_UNREACHABLE or OUTCOME_UNKNOWN the create MAY have committed: call again with the SAME
     * arguments and mode (the same `chain` or `walletId`; `newWallet: true` is refused with a token)
     * and the SAME token. Before signing anything the SDK then scans ALL open entries of every
     * candidate wallet for this network and asset, one wallet at a time, for this account's own open
     * invoice with that expiry, whatever amount it was signed at, and returns (and registers) it
     * instead of creating another. A call with a token NEVER claims a wallet (the first call may have
     * claimed one the wallet list does not show yet): with no usable wallet it throws VALIDATION
     * ("claim one with createWallet() and pass walletId"); a failure after a claim carries the id as
     * `walletId` on the exception. An unreadable wallet or invoice is OUTCOME_UNKNOWN, never "not
     * ours". A post-quantum signature is randomised, so a resend is NEVER matched by its signature,
     * only by that scan and by the `$tx` bytes: an identical rebuilt create (same token, wallet and
     * amount) is the same `$tx`, which the ledger refuses as "Transaction Exists" (classical keys at
     * any build, every key at Activeledger build 51103 or more), and its umid names the first call's
     * invoice (open: returned; paid, cancelled or expired meanwhile: ALREADY_SETTLED with `invoiceId`).
     * Below 51103 with a post-quantum key, or when the retry picks another wallet or amount, a second
     * invoice is possible. Without a token there is no lookup: two calls are two invoices (or a clash), and a
     * refusal after a node that timed out is OUTCOME_UNKNOWN. A call that may need a retry should
     * pass `fixedExpireAt` from the start.
     *
     * THE TOKEN MUST BE UNIQUE PER LOGICAL REQUEST (a bare timestamp is not: add random
     * milliseconds). Two different requests that share a token would be taken for each other: a hit
     * at another amount than asked (lower, or any different in refuse mode) is refused with
     * VALIDATION, but one at an equal or higher amount in next_free mode cannot be told from an
     * adjustment, and the display copy of the invoice found is registered again (last write wins). A
     * retry with a different `walletId`, `expiresIn`, mode or amount is a NEW request.
     *
     * A node that timed out can still commit the first transaction until 25 minutes after the token
     * (a node's contract run timeout plus 5 minutes; plus a minute for clock skew), so the fully safe
     * recipe is to wait until then and call with the same token. A token in the past runs the lookup
     * ONLY (nothing is ever signed) and returns the invoice found; a miss is OUTCOME_UNKNOWN naming
     * the time to wait until, and only after that time NOT_FOUND meaning only "no OPEN invoice exists
     * under this token" (the lookup sees open entries, so an invoice since paid, cancelled or expired is
     * not shown): check listInvoices before creating another with a new token.
     *
     * Only the identity's own owner key (stake 100) may create an invoice on the ledger: a scoped
     * `offledger` key with `invoices:create` cannot.
     *
     * @param mixed $walletIds the old scanner-only form: refused, see createScannerInvoice
     * @param mixed $newWallets the old scanner-only form: refused, see createScannerInvoice
     */
    public function createInvoice(
        string $name,
        string $amount,
        ?string $chain = null,
        ?string $walletId = null,
        string $currency = 'native',
        bool $newWallet = false,
        string $keyMethod = 'standard',
        ?int $expiresAt = null,
        ?int $expiresIn = null,
        string $onAmountTaken = 'refuse',
        ?string $description = null,
        ?string $reference = null,
        ?string $callbackUrl = null,
        ?int $fixedExpireAt = null,
        mixed $walletIds = null,
        mixed $newWallets = null,
    ): VarnirInvoice {
        $contract = $this->invoicesContractOrFail();
        $this->requireInvoiceQuorum('createInvoice');
        if ($walletIds !== null || $newWallets !== null) {
            throw new VarnirException(
                ErrorCode::Validation,
                'createInvoice now creates the invoice on the ledger, for one wallet in one asset '
                . "(chain: ..., walletId: ..., newWallet: ...). The old walletIds / newWallets form is createScannerInvoice."
            );
        }
        $this->requireApi('createInvoice');
        if (trim($name) === '') {
            throw new VarnirException(ErrorCode::Validation, 'createInvoice: a name is required.');
        }
        if ($onAmountTaken !== 'next_free' && $onAmountTaken !== 'refuse') {
            throw new VarnirException(ErrorCode::Validation, "onAmountTaken must be 'next_free' or 'refuse'.");
        }
        if ($walletId !== null && $newWallet) {
            throw new VarnirException(ErrorCode::Validation, 'Give either walletId or newWallet, not both.');
        }
        if ($newWallet && $fixedExpireAt !== null) {
            throw new VarnirException(
                ErrorCode::Validation,
                'A retry (fixedExpireAt) must name the wallet the first call used: pass walletId, '
                . 'not newWallet: true (a new call would claim another wallet).'
            );
        }
        if ($walletId === null && $chain === null) {
            throw new VarnirException(ErrorCode::Validation, 'createInvoice: give a chain, or the walletId to pay into.');
        }
        $now = $this->invoiceNowMs();
        if ($fixedExpireAt !== null) {
            if ($expiresAt !== null) {
                throw new VarnirException(
                    ErrorCode::Validation,
                    "fixedExpireAt (the retry token) already fixes the invoice's expiry: give expiresIn, "
                    . 'or nothing, with it, not expiresAt.'
                );
            }
            if ($fixedExpireAt > $now + Invoices::MAX_TOKEN_AHEAD_MS) {
                throw new VarnirException(
                    ErrorCode::Validation,
                    "fixedExpireAt is the transaction's expiry and the default invoice expiry derives from it: "
                    . 'a few minutes ahead, at most 30 minutes (the ledger allows an invoice 30 days by default).'
                );
            }
        }
        // A token already in the past is LOOKUP ONLY: no node can still commit its transaction
        // (once the late-commit window has passed), so only then is a miss final (and only for open invoices).
        $lookupOnly = $fixedExpireAt !== null && $fixedExpireAt <= $now;
        $base = $fixedExpireAt === null ? $now : $fixedExpireAt - Invoices::TX_TTL_MS;
        $expires = self::invoiceExpiry($now, $base, $expiresAt, $expiresIn, $lookupOnly);

        $explicit = null;
        if ($walletId !== null) {
            $explicit = $this->invoiceWalletFromLedger($walletId, $fixedExpireAt !== null);
            $net = (string) $explicit->state['network'];
            $walletChain = Networks::chainConfig($net);
            if ($walletChain === null) {
                throw new VarnirException(
                    ErrorCode::Validation,
                    "wallet {$walletId} is on '{$net}', a network this build does not know."
                );
            }
            if ($chain !== null && Networks::chainConfig($chain)?->alias !== $walletChain->alias) {
                throw new VarnirException(ErrorCode::Validation, "wallet {$walletId} is on {$walletChain->alias}, not {$chain}.");
            }
            $chain = $walletChain->alias;
        }
        $cfg = Networks::chainConfig((string) $chain)
            ?? throw new VarnirException(ErrorCode::Validation, "unknown chain \"{$chain}\"");
        [$tokenKey, $decimals, $symbol] = $this->invoiceAsset($cfg, $currency);
        try {
            $askedRaw = Amounts::toRaw($amount, $decimals);
        } catch (\InvalidArgumentException $error) {
            throw new VarnirException(ErrorCode::Validation, 'createInvoice: ' . $error->getMessage());
        }
        if (preg_match('/^[1-9][0-9]{0,29}\z/', $askedRaw) !== 1) {
            throw new VarnirException(
                ErrorCode::Validation,
                'createInvoice: the amount must be at least one smallest unit and fit 30 digits.'
            );
        }
        $minimumProblem = Invoices::depositMinimumProblem(
            $cfg->ledgerCode,
            (string) (Networks::registryEntry($cfg->ledgerCode)['label'] ?? $cfg->alias),
            $tokenKey,
            $symbol,
            $decimals,
            $askedRaw,
        );
        if ($minimumProblem !== null) {
            throw new VarnirException(ErrorCode::Validation, $minimumProblem);
        }

        /**
         * What every step below needs to know about this call. `tenancy`: a member-signed
         * tenancy invoice's tenancy (memberTenancy), or null. `signedAny`: whether this call
         * has signed a create yet ("nothing was signed" is true only while it has not).
         *
         * @var array<string, mixed> $request
         */
        $request = [
            'contract' => $contract, 'cfg' => $cfg, 'tokenKey' => $tokenKey, 'decimals' => $decimals,
            'askedRaw' => $askedRaw, 'expires' => $expires, 'mode' => $onAmountTaken, 'fixed' => $fixedExpireAt,
            'name' => $name, 'description' => $description, 'reference' => $reference, 'callbackUrl' => $callbackUrl,
            'tenancy' => null, 'signedAny' => false,
        ];
        // A tenancy member's invoice carries the tenancy's fees. Read just before signing:
        // without a token now (before a wallet is claimed); with a token only after the retry
        // scan missed, so a first call's invoice is found whatever the tenancy's rule says now
        // (nothing is signed on the lookup-only path).
        $tenancyExpireAt = $fixedExpireAt ?? $now + Invoices::TX_TTL_MS;
        if ($fixedExpireAt === null) {
            $request['tenancy'] = $this->memberTenancy($cfg, $tokenKey, $tenancyExpireAt);
        }

        // Wallets to try, in order: the named one, or the account's own on this chain, or (none
        // usable) one claimed. Reading the wallet is what lets the amount be clash-free before
        // anything is signed; the ledger re-checks it all.
        $claimedIds = [];
        $claim = function () use ($cfg, $keyMethod, &$claimedIds): InvoiceCandidate {
            // No wait for Varnir's own wallet index: the invoice is on the LEDGER, and the
            // scanner's lag is waited out by registerInvoice. Waiting here could fail AFTER the
            // claim with no wallet id to hand back.
            $claimedWallet = $this->createWallet($cfg->alias, $keyMethod, false);
            $claimedIds[] = $claimedWallet->id;

            return new InvoiceCandidate($claimedWallet->id, $claimedWallet->address, $claimedWallet, true);
        };

        try {
            $claimed = false;
            if ($explicit !== null) {
                $queue = [$explicit];
            } elseif ($newWallet) {
                $queue = [$claim()];
                $claimed = true;
            } else {
                // Listed only: each wallet's ledger state is read when it is tried.
                $queue = [];
                foreach ($this->listWallets() as $w) {
                    if ($w->chain === $cfg->alias && $w->keyMethod === $keyMethod) {
                        $queue[] = new InvoiceCandidate($w->id, $w->address, $w);
                    }
                }
                if ($queue === [] && $fixedExpireAt !== null) {
                    throw self::noUsableWallet(null);
                }
            }

            if ($fixedExpireAt !== null) {
                // A retry (fixedExpireAt is the retry token): before anything is signed, look for
                // this call's own earlier create on EVERY candidate wallet, lazily, stopping at the
                // first hit.
                $reused = null;
                foreach ($queue as $candidate) {
                    $this->invoiceView($candidate, $cfg);
                    if ($candidate->problem !== null && $candidate->state !== null) {
                        continue; // a wallet the ledger does not bind to this identity holds none of ours
                    }
                    if ($candidate->state === null) {
                        throw new VarnirException(
                            ErrorCode::OutcomeUnknown,
                            "A retry could not read wallet {$candidate->id} to see whether the first call's invoice exists. "
                            . 'Nothing was signed; try again.'
                        );
                    }
                    [$hit, $clash] = $this->priorInvoice($candidate->state, $candidate->id, $request, true);
                    if ($clash !== null && $reused === null) {
                        $reused = $clash;
                    }
                    if ($hit !== null) {
                        return $this->finishInvoice($hit[0], $hit[1], $candidate, $hit[2], $hit[2] !== $askedRaw, $request);
                    }
                }
                if ($reused !== null) {
                    // Nothing acceptable on ANY wallet, and an invoice of this identity with this
                    // token's expiry at an amount that cannot be this request's: the token is another
                    // request's. Pre-sign only, so nothing was signed.
                    throw new VarnirException(
                        ErrorCode::Validation,
                        "This fixedExpireAt is already used by another invoice request ({$reused}, not {$askedRaw}). "
                        . 'A retry token must be unique per logical request: use a new one (add random milliseconds, '
                        . 'never a bare timestamp). Nothing was signed.'
                    );
                }
            }
            if ($lookupOnly) {
                $safeAt = $fixedExpireAt + Invoices::LATE_COMMIT_WINDOW_MS + Invoices::CLOCK_SKEW_MARGIN_MS;
                if ($this->invoiceNowMs() >= $safeAt) {
                    throw new VarnirException(
                        ErrorCode::NotFound,
                        'No OPEN invoice exists under this retry token. The invoice may never have been created, or it '
                        . 'may have been created and since paid, cancelled or expired, which the open-invoice index '
                        . 'cannot show. Check listInvoices (and your payments) before creating another with a new '
                        . 'fixedExpireAt. Nothing was signed.'
                    );
                }
                throw new VarnirException(
                    ErrorCode::OutcomeUnknown,
                    'No OPEN invoice was found under this retry token yet, and it passed less than 25 minutes ago, so a '
                    . 'node that timed out may still commit it: do not create another. Nothing was signed. Look again '
                    . "with the same fixedExpireAt after {$safeAt} (ms since the epoch), then check listInvoices (and "
                    . 'your payments) before creating another with a new token.'
                );
            }
            if ($fixedExpireAt !== null) {
                $request['tenancy'] = $this->memberTenancy($cfg, $tokenKey, $tenancyExpireAt);
            }

            $last = null;
            $anyUnreadable = false;
            $unreadableWhy = '';
            while (true) {
                foreach ($queue as $candidate) {
                    $this->invoiceView($candidate, $cfg, $request['signedAny'] === true);
                    if ($candidate->unreadable) {
                        $anyUnreadable = true;
                        $unreadableWhy = $unreadableWhy !== '' ? $unreadableWhy : "wallet {$candidate->id}: {$candidate->why}";
                    }
                    if ($candidate->state === null || $candidate->problem !== null) {
                        $last = new VarnirException(
                            ErrorCode::ContractRejected,
                            "wallet {$candidate->id} is not used: {$candidate->problem}. If you just claimed it, retry with walletId: {$candidate->id}"
                        );
                        continue;
                    }
                    $problem = self::invoiceWalletProblem($candidate->state, $request['tenancy']['id'] ?? null);
                    if ($problem !== null) {
                        $last = new VarnirException(
                            ErrorCode::ContractRejected,
                            "wallet {$candidate->id} cannot take an invoice: {$problem}"
                        );
                        continue;
                    }
                    $result = $this->invoiceCreateOn($candidate, $request);
                    if ($result instanceof VarnirException) {
                        $last = $result; // a refusal another wallet of the account could avoid
                        continue;
                    }

                    return $result;
                }
                if ($explicit !== null || $claimed) {
                    throw $last ?? new VarnirException(ErrorCode::ContractRejected, 'no wallet could take the invoice.');
                }
                if ($anyUnreadable) {
                    // A transient read outage is not "unusable": claiming now would burn the plan's
                    // wallet allowance. Claim only when every candidate was read and found unusable.
                    throw new VarnirException(
                        ErrorCode::NodeUnreachable,
                        "A wallet of this account could not be read from the ledger nodes ({$unreadableWhy}), so no "
                        . 'wallet was claimed. ' . self::signedNote($request) . ' Try again.',
                        retryable: true,
                    );
                }
                if ($fixedExpireAt !== null) {
                    // A retry never claims: the first call may have claimed a wallet the
                    // (asynchronous) wallet list does not show yet.
                    throw self::noUsableWallet($request);
                }
                // Every wallet of the account on this chain is full or unusable: one fresh address,
                // then it is a wallet like the others.
                $queue = [$claim()];
                $claimed = true;
            }
        } catch (VarnirException $error) {
            if ($claimedIds !== []) {
                // This call claimed a wallet: say which, so the caller can look at it (and pass it
                // as walletId). The same call again would claim another.
                $error->walletId ??= $claimedIds[count($claimedIds) - 1];
                $error->retryable = false;
            }
            if ($fixedExpireAt !== null) {
                // The retry token makes the same call safe to repeat: it finds the first call's
                // invoice, and never claims again.
                $error->repeatSafe(true);
            }
            throw $error;
        }
    }

    /**
     * Sign and send the `create` for one wallet, following the ledger's clash answers. Returns the
     * exception (not thrown) for a refusal another wallet of the account could avoid (full,
     * tenancy-fee wallet).
     *
     * @param array<string, mixed> $request
     */
    private function invoiceCreateOn(InvoiceCandidate $cand, array &$request): VarnirInvoice|VarnirException
    {
        /** @var Chain $cfg */
        $cfg = $request['cfg'];
        $tokenKey = (string) $request['tokenKey'];
        $askedRaw = (string) $request['askedRaw'];
        $fixed = $request['fixed'];
        $mode = (string) $request['mode'];
        $state = $cand->state;
        $amountRaw = $askedRaw;
        $adjusted = false;

        $unknown = static function (string $message, ?\Throwable $cause = null) use ($fixed): VarnirException {
            $advice = $fixed === null
                ? 'This call had no fixedExpireAt, so it cannot be retried by lookup: do not retry blindly. Check '
                    . "listInvoices() and this wallet's open invoices for one at this amount before creating another. "
                    . '(A call that may need a retry should pass fixedExpireAt from the start.) '
                : 'Call createInvoice again with the same arguments and the same fixedExpireAt to find it. ';

            return new VarnirException(
                ErrorCode::OutcomeUnknown,
                'An invoice create may have committed. Nothing was signed again. Do not create it again. ' . $advice . $message,
                previous: $cause,
            );
        };
        // Our own earlier create on this wallet, from a FRESH read (null if absent); OUTCOME_UNKNOWN
        // when it cannot be read, or the ledger no longer shows the wallet as this identity's at the
        // address the invoice was bound to.
        $lookupFresh = function (\Throwable $cause) use ($cand, $request, $unknown): ?array {
            $fresh = $this->invoiceRead([$cand->id])[$cand->id]['doc'];
            if (!is_array($fresh)) {
                throw $unknown('The wallet could not be read to check.', $cause);
            }
            if (($fresh['owner'] ?? null) !== $this->identity || ($fresh['address'] ?? null) !== $cand->address) {
                throw $unknown('The ledger no longer shows this wallet as this identity\'s at the address it was bound to.', $cause);
            }

            // After a submit: a mismatching entry is simply not ours, and nothing is claimed about
            // what was signed (the caller reports OUTCOME_UNKNOWN on a miss).
            return $this->priorInvoice($fresh, $cand->id, $request, false)[0];
        };

        for ($attempt = 0; $attempt < $this->invoiceCreateAttempts; $attempt++) {
            $free = $state !== null
                ? Invoices::nextFreeAmount($state, $cfg->ledgerCode, $tokenKey, $amountRaw, $this->invoiceNowMs())
                : null;
            if ($free !== null) {
                if (strlen($free) > Invoices::MAX_AMOUNT_DIGITS) {
                    throw self::nextAmountTooLong($request);
                }
                if ($mode !== 'next_free') {
                    throw self::amountTakenError($amountRaw, $free);
                }
                if (Integers::cmp($free, Integers::add($askedRaw, (string) Invoices::NEXT_FREE_MAX_STEPS)) > 0) {
                    throw new VarnirException(
                        ErrorCode::ContractRejected,
                        "Invoices - INVOICE_AMOUNT_TAKEN: the amounts from {$amountRaw} up are all taken on this wallet "
                        . '(more than ' . Invoices::NEXT_FREE_MAX_STEPS . ' units above the asked amount). Nothing was adjusted.'
                    );
                }
                $amountRaw = $free;
                $adjusted = true;
            }
            /** @var array{id: string, version: int, shardId: string, fees: array<string, mixed>}|null $tenancy */
            $tenancy = $request['tenancy'];
            $tx = Invoices::createTx(
                (string) $request['contract'],
                $this->identity,
                $cand->id,
                $cfg->ledgerCode,
                $tokenKey,
                $amountRaw,
                (int) $request['expires'],
                $this->namespace,
                // A member-signed create needs `$expire` within the next hour: the token (at most
                // 30 minutes ahead), else the ledger's three-minute default.
                $fixed ?? ($tenancy !== null ? (int) floor(microtime(true) * 1000) + Invoices::TX_TTL_MS : $this->expire()),
                $tenancy !== null ? $tenancy + ['memberSigned' => true] : null,
            );
            if ($tenancy !== null) {
                // The master is read with it, so a shard copy that has lapsed never holds the
                // invoice back (as the gateway).
                $tx->set('$r', CanonicalJson::object()->set('tenant', $tenancy['id']));
            }
            $entry = $this->signEnvelope($tx);
            $request['signedAny'] = true;
            try {
                $response = $this->submitSigned($entry, $tenancy['id'] ?? null);
            } catch (VarnirException $error) {
                if ($fixed === null && $error->errorCode === ErrorCode::NodeUnreachable) {
                    // No node answered and there is no retry token: a node may have committed, and a
                    // blind retry (in next_free mode at +1) would make a duplicate.
                    throw $unknown('No ledger node answered (' . self::invoiceReason($error) . ').', $error);
                }
                $message = self::invoiceReason($error);
                if ($error->afterTransportFailure) {
                    // ANY refusal after a node failed to answer: that node may have committed this
                    // create, and the refusal may be caused by it.
                    if ($fixed !== null) {
                        $hit = $lookupFresh($error);
                        if ($hit !== null) {
                            return $this->finishInvoice($hit[0], $hit[1], $cand, $hit[2], $hit[2] !== $askedRaw, $request);
                        }
                        // These exact bytes are on the ledger: their umid names the invoice (open,
                        // or settled since).
                        if (str_contains($message, 'Transaction Exists')) {
                            return $this->invoiceOfEntry($cand, $entry, $error, $request, $unknown);
                        }
                    }
                    throw $unknown('The ledger said: ' . $message, $error);
                }
                if (str_contains($message, 'Transaction Exists')) {
                    // A clean "already on the ledger": these exact bytes (a rebuilt identical create:
                    // classical keys at any build, every key at build 51103 or more) were committed
                    // before, by the first call of this token. Never a plain refusal: with the token,
                    // find that invoice; without it, nothing can be matched.
                    if ($fixed === null) {
                        throw $unknown('The ledger said: ' . $message, $error);
                    }
                    $hit = $lookupFresh($error);
                    if ($hit !== null) {
                        return $this->finishInvoice($hit[0], $hit[1], $cand, $hit[2], $hit[2] !== $askedRaw, $request);
                    }

                    return $this->invoiceOfEntry($cand, $entry, $error, $request, $unknown);
                }
                // The REFUSAL KIND is read from the message (anchored); the number in it is never
                // trusted: a single node named it. The free amount is recomputed locally from an
                // agreed (quorum) read of the wallet.
                $taken = preg_match('/Invoices - INVOICE_AMOUNT_TAKEN \d/', $message) === 1;
                if ($taken && $fixed !== null) {
                    // A clean clash on a retry may be our own lost commit: check, with a fresh read,
                    // before following it.
                    $hit = $lookupFresh($error);
                    if ($hit !== null) {
                        return $this->finishInvoice($hit[0], $hit[1], $cand, $hit[2], $hit[2] !== $askedRaw, $request);
                    }
                }
                if ($taken) {
                    $free = $this->localNextFree($cand->id, $cfg, $tokenKey, $amountRaw, $askedRaw, $error, $request);
                    if ($mode !== 'next_free') {
                        throw self::amountTakenError($amountRaw, $free);
                    }
                    $amountRaw = $free;
                    $adjusted = true;
                    $state = null;
                    continue;
                }
                if (str_contains($message, 'INVOICE_WALLET_FULL')
                    || str_contains($message, "carries its tenancy's deposit fee")
                    || preg_match(Invoices::WALLET_REFUSAL, $message) === 1) {
                    return $error;
                }
                if (str_contains($message, 'this tenancy approves each invoice')
                    || str_contains($message, "needs a live tenancy key's signature")) {
                    throw new VarnirException(
                        ErrorCode::ContractRejected,
                        'This identity belongs to a tenancy that does not allow member-signed invoices, so the ledger refused '
                        . 'the invoice: ask the tenancy to allow member-signed invoices. The ledger said: ' . $message,
                        previous: $error,
                    );
                }
                if (str_contains($message, 'belongs to a tenancy')) {
                    // The ledger read a membership this client did not: nothing about the tenancy's rule.
                    throw new VarnirException(
                        ErrorCode::ContractRejected,
                        'The ledger counts this identity as a tenancy member, so it refused the invoice: try again. '
                        . 'The ledger said: ' . $message,
                        previous: $error,
                    );
                }
                if (str_contains($message, 'own owner key')) {
                    throw new VarnirException(ErrorCode::NotOwner, $message, previous: $error);
                }
                throw $error;
            }
            $umid = (string) ($response['umid'] ?? '');
            if ($umid === '') {
                throw new VarnirException(
                    ErrorCode::OutcomeUnknown,
                    'The ledger accepted the invoice create but returned no transaction id to track it by. It may exist: '
                    . "look at the wallet's open invoices before trying again."
                );
            }

            return $this->finishInvoice(Invoices::idOf($umid), $umid, $cand, $amountRaw, $adjusted, $request);
        }
        throw new VarnirException(
            ErrorCode::ContractRejected,
            "the amount was still taken after {$this->invoiceCreateAttempts} tries: another invoice keeps filling the "
            . 'free amounts on this wallet.'
        );
    }

    /**
     * The invoice a "Transaction Exists" create made: the entry's umid (either build rule),
     * its invoice stream read with the agreed read. Ours (kind, creator, wallet) and open
     * with a valid amount: returned (and registered). Ours and paid, cancelled or expired:
     * ALREADY_SETTLED with its id on the exception (a new invoice needs a new
     * fixedExpireAt). Anything else (absent, unreadable, not ours): OUTCOME_UNKNOWN.
     *
     * @param array<string, mixed> $request
     */
    private function invoiceOfEntry(
        InvoiceCandidate $cand,
        JsonObject $entry,
        VarnirException $error,
        array $request,
        \Closure $unknown,
    ): VarnirInvoice {
        $umids = Invoices::entryUmidCandidates($entry);
        $ids = array_map(static fn (string $u): string => Invoices::idOf($u), $umids);
        $reads = $this->invoiceRead($ids);
        foreach ($ids as $i => $id) {
            $doc = $reads[$id]['doc'] ?? null;
            if (!is_array($doc)
                || ($doc['kind'] ?? null) !== 'varnir.invoice'
                || ($doc['creator'] ?? null) !== $this->identity
                || ($doc['wallet'] ?? null) !== $cand->id) {
                continue;
            }
            $state = $doc['state'] ?? null;
            $amount = $doc['amount'] ?? null;
            if ($state === 'open' && is_string($amount) && preg_match('/^[0-9]{1,40}\z/', $amount) === 1) {
                return $this->finishInvoice($id, $umids[$i], $cand, $amount, $amount !== $request['askedRaw'], $request);
            }
            if (in_array($state, ['paid', 'cancelled', 'expired'], true)) {
                throw new VarnirException(
                    ErrorCode::AlreadySettled,
                    "This fixedExpireAt already made invoice {$id}, which is {$state} now. The ledger refused the identical "
                    . 'create again (Transaction Exists), so nothing new was committed. A new invoice for a new order needs '
                    . 'a new fixedExpireAt.',
                    previous: $error,
                    invoiceId: $id,
                );
            }
        }
        throw $unknown(
            'The ledger said the create exists (' . self::invoiceReason($error) . "), but its invoice could not be read as this call's.",
            $error,
        );
    }

    /**
     * `[hit, conflict]`. `hit` is `[invoice id, umid|null, raw amount]` of an invoice THIS identity
     * made on this wallet for this network and token with exactly this `expires` and an acceptable
     * amount, or null; every candidate entry is checked, and an entry whose amount cannot be this
     * request's is skipped as not ours. `conflict` describes the first such entry (or null), for the
     * caller to report as token reuse only when nothing acceptable was found anywhere.
     *
     * ONE rule, no amount in it: every open entry of the wallet for this network and token whose
     * index `expires` equals the token-derived expiry is read, and matches on kind
     * `varnir.invoice`, state `open`, creator, wallet, network, token and expiry. (The amount may
     * have been adjusted by the first call, and its neighbours freed or taken since.) An entry that
     * cannot be read is an unknown outcome, never "not ours". Only a RETRY (`fixedExpireAt`) may call
     * this: matching across unrelated calls would hand one caller another's invoice.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $request
     * @return array{0: array{0: string, 1: string|null, 2: string}|null, 1: string|null}
     */
    private function priorInvoice(array $state, string $walletId, array $request, bool $preSign): array
    {
        /** @var Chain $cfg */
        $cfg = $request['cfg'];
        $tokenKey = (string) $request['tokenKey'];
        $expires = (int) $request['expires'];
        $askedRaw = (string) $request['askedRaw'];
        $prefix = Invoices::indexKey($cfg->ledgerCode, $tokenKey, '');
        $conflict = null;
        foreach (Invoices::openOf($state, $this->invoiceNowMs()) as $entry) {
            if (!str_starts_with($entry['key'], $prefix) || $entry['expires'] !== $expires) {
                continue;
            }
            $read = $this->invoiceRead([$entry['invoiceId']])[$entry['invoiceId']];
            $doc = $read['doc'];
            if (!is_array($doc)) {
                $why = $read['why'] !== '' ? $read['why'] : 'not found';
                throw new VarnirException(
                    ErrorCode::OutcomeUnknown,
                    "Invoice {$entry['invoiceId']} on the wallet could not be read ({$why}), so whether it is this "
                    . "call's own earlier invoice is unknown." . ($preSign ? ' Nothing was signed.' : ' Do not create it again.')
                );
            }
            if (($doc['kind'] ?? null) === 'varnir.invoice'
                && ($doc['state'] ?? null) === 'open'
                && ($doc['creator'] ?? null) === $this->identity
                && ($doc['wallet'] ?? null) === $walletId
                && ($doc['network'] ?? null) === $cfg->ledgerCode
                && ($doc['token'] ?? null) === Invoices::token($tokenKey)
                && ($doc['expires'] ?? null) === $expires
                && is_string($doc['amount'] ?? null)
                && Integers::isInteger($doc['amount'])
            ) {
                // An adjustment only ever goes UP (next_free) and never happens in refuse mode: a
                // lower or different amount is another request that reused the token.
                $cmp = Integers::cmp($doc['amount'], $askedRaw);
                if ($cmp !== 0 && !($request['mode'] === 'next_free' && $cmp > 0)) {
                    $conflict ??= "invoice {$entry['invoiceId']}, amount {$doc['amount']}";
                    continue;
                }
                $umid = $doc['umid'] ?? null;

                return [[$entry['invoiceId'], is_string($umid) ? $umid : null, $doc['amount']], $conflict];
            }
        }

        return [null, $conflict];
    }

    /**
     * The result for a committed invoice, with the display copy registered.
     *
     * @param array<string, mixed> $request
     */
    private function finishInvoice(
        string $invoiceId,
        ?string $umid,
        InvoiceCandidate $cand,
        string $amountRaw,
        bool $adjusted,
        array $request,
    ): VarnirInvoice {
        /** @var Chain $cfg */
        $cfg = $request['cfg'];
        $base = rtrim($this->requireApi('createInvoice')->baseUrl(), '/');
        $invoice = new VarnirInvoice(
            id: $invoiceId,
            path: "/pay/{$invoiceId}",
            url: "{$base}/pay/{$invoiceId}",
            wallets: [$cand->wallet],
            address: $cand->address,
            chain: $cfg->alias,
            token: (string) $request['tokenKey'],
            amount: Amounts::fromRaw($amountRaw, (int) $request['decimals']),
            rawAmount: $amountRaw,
            amountAdjusted: $adjusted,
            walletId: $cand->id,
            expiresAt: (int) $request['expires'],
            umid: $umid,
            tenant: is_array($request['tenancy'] ?? null)
                ? ['id' => $request['tenancy']['id'], 'shardId' => $request['tenancy']['shardId'], 'fees' => $request['tenancy']['fees']]
                : null,
        );
        try {
            $shown = $this->registerInvoice(
                $invoiceId,
                (string) $request['name'],
                $request['description'],
                $request['reference'],
                $request['callbackUrl'],
            );
        } catch (VarnirException $error) {
            // The invoice exists and is payable. Throwing here would hide its id and invite a second
            // create, so it is returned unregistered.
            return $invoice->with(registered: false, registrationError: self::invoiceReason($error));
        }
        $path = $shown['url'] ?? null;
        if (is_string($path) && $path !== '') {
            return $invoice->with(path: $path, url: $base . $path);
        }

        return $invoice;
    }

    /**
     * The next free amount, computed HERE from a fresh agreed read of the wallet with the SDK's own
     * rule (never the number a node wrote in its refusal): the first amount above `$current` that is
     * free on that read. The ledger says `$current` is taken even if this read does not show it yet,
     * so the search starts after it. Accepted only if strictly above `$current`, at most 50 above the
     * asked amount (the contract's open-entry bound) and at most 30 digits; otherwise the clash is
     * thrown WITHOUT a next amount (30 digits: VALIDATION, nothing signed).
     *
     */
    /** @param array<string, mixed> $request */
    private function localNextFree(string $walletId, Chain $cfg, string $tokenKey, string $current, string $asked, \Throwable $cause, array $request): string
    {
        $fresh = $this->invoiceRead([$walletId])[$walletId]['doc'];
        $free = null;
        if (is_array($fresh)) {
            $next = Integers::add($current, '1');
            $free = Invoices::nextFreeAmount($fresh, $cfg->ledgerCode, $tokenKey, $next, $this->invoiceNowMs()) ?? $next;
        }
        if ($free !== null && strlen($free) > Invoices::MAX_AMOUNT_DIGITS) {
            throw self::nextAmountTooLong($request);
        }
        if ($free === null
            || Integers::cmp($free, $current) <= 0
            || Integers::cmp($free, Integers::add($asked, (string) Invoices::NEXT_FREE_MAX_STEPS)) > 0) {
            throw new VarnirException(
                ErrorCode::ContractRejected,
                'This amount is taken on the wallet, but the next free amount could not be worked out from an agreed read '
                . "of it (the ledger node's own figure is not followed). Nothing was adjusted; use another amount or wallet.",
                previous: $cause,
            );
        }

        return $free;
    }

    /** The refuse-mode clash. `$free` was computed HERE, from an agreed read: it is never parsed from node text. */
    private static function amountTakenError(string $amountRaw, string $free): VarnirException
    {
        return new VarnirException(
            ErrorCode::ContractRejected,
            "Invoices - INVOICE_AMOUNT_TAKEN {$free}: an open invoice on this wallet already asks for {$amountRaw}, and "
            . "nothing was adjusted. Use {$free} (the next free amount), another wallet, or onAmountTaken: 'next_free'",
            nextFreeAmount: $free,
        );
    }

    /**
     * What is true about this call's signatures so far: nothing signed, or every signed create
     * refused (nothing committed).
     *
     * @param array<string, mixed>|null $request
     */
    private static function signedNote(?array $request): string
    {
        return ($request['signedAny'] ?? false) === true
            ? 'Every create this call signed was refused, so nothing was committed.'
            : 'Nothing was signed.';
    }

    /** @param array<string, mixed>|null $request */
    private static function nextAmountTooLong(?array $request): VarnirException
    {
        return new VarnirException(
            ErrorCode::Validation,
            'This amount is taken on the wallet and the next free amount would have more than 30 digits, which no '
            . 'invoice may have. ' . self::signedNote($request) . ' Use another amount or wallet.'
        );
    }

    /**
     * A call with a token NEVER claims a wallet. Not an unknown outcome (a retry would loop for
     * ever): the caller must claim one, or name the one the failed first call claimed.
     *
     * @param array<string, mixed>|null $request
     */
    private static function noUsableWallet(?array $request): VarnirException
    {
        return new VarnirException(
            ErrorCode::Validation,
            'no usable wallet: claim one with createWallet() and pass walletId (a call with fixedExpireAt never claims a '
            . 'wallet, as the first call may have claimed one the wallet list does not show yet: its failure carried it as '
            . 'the exception\'s walletId). ' . self::signedNote($request)
        );
    }

    /**
     * Save the scanner's display copy of a ledger invoice this identity created.
     *
     * `POST /api/invoices` with `ledgerInvoiceId`: the scanner reads the invoice from the ledger,
     * proves it was made by `Varnir.Invoices` `create`, and keeps the name, description, reference
     * and webhook URL (which the ledger does not hold) beside it. The amount, asset, wallet and
     * expiry are the ledger's, never this request's. Retried while the scanner has not yet seen a
     * just-created invoice. Safe to call again after a refusal (a reference already in use, a bad
     * callback URL).
     *
     * @return array<string, mixed> the scanner's answer (`id`, `url`)
     */
    public function registerInvoice(
        string $invoiceId,
        string $name,
        ?string $description = null,
        ?string $reference = null,
        ?string $callbackUrl = null,
    ): array {
        $api = $this->requireApi('registerInvoice');
        $body = CanonicalJson::object()
            ->set('owner', $this->identity)
            ->set('ledgerInvoiceId', $invoiceId)
            ->set('name', $name);
        // Absent, never present-and-null: an omitted optional field is a different body.
        foreach (['description' => $description, 'reference' => $reference, 'callbackUrl' => $callbackUrl] as $key => $value) {
            if ($value !== null) {
                $body->set($key, $value);
            }
        }
        $text = CanonicalJson::encode($body);
        for ($attempt = 0;; $attempt++) {
            try {
                // Re-signed on every attempt: the signature covers a timestamp.
                [$privateKey, $publicKey] = $this->signingKeyForApi();
                $response = $api->signed('POST', '/api/invoices', ApiTransport::TAG_CREATE_INVOICE, $text, $publicKey, $privateKey);
                if (!is_array($response)) {
                    throw new VarnirException(
                        ErrorCode::ContractRejected,
                        'the scanner answered the invoice registration with something that is not JSON.'
                    );
                }

                return $response;
            } catch (VarnirException $error) {
                if ($attempt >= $this->invoiceRegisterRetries || preg_match(Invoices::REGISTER_LAG, self::invoiceReason($error)) !== 1) {
                    throw $error;
                }
                $this->invoicePause($this->invoiceRegisterDelayMs);
            }
        }
    }

    /**
     * Cancel an open ledger invoice this identity created (`Varnir.Invoices` `cancel`).
     *
     * Reads the invoice from the ledger for its wallet, builds and signs the `cancel` locally and
     * sends it. The amount is free again at once. A refusal that follows a node that timed out
     * re-reads the invoice: cancelled by us means done (VarnirInvoiceCancel), paid or expired is
     * ALREADY_SETTLED, anything else is OUTCOME_UNKNOWN. The scanner's display copy follows from the
     * ledger's `invoice-cancelled` event; nothing is sent to the scanner. NOT_FOUND (the nodes agree
     * there is no such invoice; a failed read is a retryable NODE_UNREACHABLE, never "not found"),
     * NOT_OWNER (another identity made it) or ALREADY_SETTLED (it is paid, cancelled or expired).
     */
    public function cancelInvoice(string $invoiceId, ?int $fixedExpireAt = null): VarnirInvoiceCancel
    {
        $contract = $this->invoicesContractOrFail();
        $this->requireInvoiceQuorum('cancelInvoice');
        if (preg_match('/^[0-9a-f]{64}\z/', $invoiceId) !== 1) {
            throw new VarnirException(ErrorCode::Validation, 'cancelInvoice: the invoice id is 64 hex characters.');
        }
        $read = $this->invoiceRead([$invoiceId])[$invoiceId];
        $doc = $read['doc'];
        if (!is_array($doc)) {
            if (str_starts_with($read['why'], 'not found on')) {
                throw new VarnirException(ErrorCode::NotFound, "invoice {$invoiceId} is not on the ledger ({$read['why']}).");
            }
            // A failed read is never "not found": the invoice may be open and payable.
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                "invoice {$invoiceId} could not be read from the ledger nodes ({$read['why']}). Nothing was signed. Try again.",
                retryable: true,
            );
        }
        if (($doc['kind'] ?? null) !== 'varnir.invoice') {
            throw new VarnirException(ErrorCode::NotFound, "{$invoiceId} is not an invoice.");
        }
        if (($doc['creator'] ?? null) !== $this->identity) {
            throw new VarnirException(ErrorCode::NotOwner, 'only the identity that created an invoice may cancel it.');
        }
        if (($doc['state'] ?? null) !== 'open') {
            $state = is_scalar($doc['state'] ?? null) ? (string) $doc['state'] : 'not open';
            throw new VarnirException(ErrorCode::AlreadySettled, "this invoice is {$state}, not open.");
        }
        $wallet = $doc['wallet'] ?? null;
        if (!is_string($wallet) || preg_match('/^[0-9a-f]{64}\z/', $wallet) !== 1) {
            throw new VarnirException(ErrorCode::NotFound, 'the invoice names no wallet.');
        }
        $tx = Invoices::cancelTx($contract, $this->identity, $invoiceId, $wallet, $this->namespace, $fixedExpireAt ?? $this->expire());
        try {
            $response = $this->signAndSubmit($tx);
        } catch (VarnirException $error) {
            if (!$error->afterTransportFailure) {
                throw $error;
            }
            $fresh = $this->invoiceRead([$invoiceId])[$invoiceId]['doc'];
            if (is_array($fresh) && ($fresh['state'] ?? null) === 'cancelled' && ($fresh['creator'] ?? null) === $this->identity) {
                $closed = $fresh['closedUmid'] ?? null;

                return new VarnirInvoiceCancel($invoiceId, is_string($closed) ? $closed : null);
            }
            if (is_array($fresh) && in_array($fresh['state'] ?? null, ['paid', 'expired', 'cancelled'], true)) {
                throw new VarnirException(
                    ErrorCode::AlreadySettled,
                    "this invoice is {$fresh['state']}, not open.",
                    previous: $error,
                );
            }
            throw new VarnirException(
                ErrorCode::OutcomeUnknown,
                'A cancel may have committed: a node did not answer and the next refused it. Read the invoice before '
                . 'trying again. The ledger said: ' . self::invoiceReason($error),
                previous: $error,
            );
        }
        $umid = (string) ($response['umid'] ?? '');

        return new VarnirInvoiceCancel($invoiceId, $umid !== '' ? $umid : null);
    }

    /**
     * Pay an open ledger invoice, hub or tenancy, from this identity's balance (Varnir.CryptoTransfer
     * `payinvoice`): one transaction, no L1 transfer. Everything signed is read from agreed ledger nodes first
     * and refused before signing when it cannot be paid: NOT_FOUND, ALREADY_SETTLED (not open, expired, or
     * already paid), VALIDATION (your own invoice, a payment already held), INSUFFICIENT_BALANCE (below the
     * amount, plus the payer's own tenancy fee when tagged). While the ledger's `payInvoice.enabled` switch is
     * off the ledger refuses. A lost reply re-reads the invoice: paid by this identity is ALREADY_SETTLED,
     * anything else OUTCOME_UNKNOWN. A first payment to this merchant is held 24 hours (`held`, `hold`); over
     * a co-sign threshold nothing moves and `proposal` is set. send() never routes here.
     *
     * A tenancy invoice names its creator's shard (worked out as the ledger proves it) and is refused with the
     * retryable NODE_UNREACHABLE when that shard cannot be worked out now or the tenancy cannot price the
     * payment (its fee config copy unusable, or no invoice.service credit price).
     *
     * A tenancy MEMBER always pays tagged (decisions 2026-11-29 Q1, Q2): automatically for a member of the
     * invoice's own tenancy, otherwise only with `$tenant = ['id' => <master id>]` naming its tenancy
     * (VALIDATION without it). A tenancy that signs every transfer itself (signing live) is
     * TENANT_NEEDS_GATEWAY (Q5). A payment that names a tenancy and would need a co-signer's or the treasury's
     * approval, or a tagged one from a key with a spending policy, is VALIDATION (Q4) - except (M-B) a member's
     * TAGGED payment once tag-free tenancy fees are on (readTagFreeFeesOn(), read fresh just before signing; any
     * failure reads OFF): the ledger then enforces the policy, and one that needs approval is raised as a
     * proposal with the payer's tenancy fee held in escrow (`proposal->tenantFee`; confirmTransfer() confirms
     * it). An untagged payment of a tenancy invoice that needs approval is refused either way. `$asMember = 'refuse'`
     * (default 'allow') is for a surface that cannot name a tenancy: a payer with a live membership record
     * signs nothing. Not yet proven live.
     *
     * @param array{id?: mixed}|null $tenant
     */
    public function payInvoice(string $invoiceId, ?int $fixedExpireAt = null, ?array $tenant = null, string $asMember = 'allow'): VarnirInvoicePayment
    {
        $transfer = $this->requireOption($this->transferContract, 'transferContract', 'payInvoice');
        if (preg_match('/^[0-9a-f]{64}\z/', $invoiceId) !== 1) {
            throw new VarnirException(ErrorCode::Validation, 'payInvoice: the invoice id is 64 hex characters.');
        }
        $named = null;
        if ($tenant !== null) {
            $named = $tenant['id'] ?? null;
            if (!is_string($named) || preg_match('/^[0-9a-f]{64}\z/', $named) !== 1) {
                throw new VarnirException(ErrorCode::Validation, "payInvoice: tenant.id is the tenancy master's 64-hex stream id.");
            }
        }
        if ($asMember !== 'allow' && $asMember !== 'refuse') {
            throw new VarnirException(ErrorCode::Validation, "payInvoice: asMember must be 'allow' or 'refuse'.");
        }
        $this->requireInvoiceQuorum('payInvoice');
        $reads = $this->invoiceRead([$invoiceId, $this->identity]);
        $read = $reads[$invoiceId];
        $doc = $read['doc'];
        if (!is_array($doc)) {
            if (str_starts_with($read['why'], 'not found on')) {
                throw new VarnirException(ErrorCode::NotFound, "invoice {$invoiceId} is not on the ledger ({$read['why']}).");
            }
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                "invoice {$invoiceId} could not be read from the ledger nodes ({$read['why']}). Nothing was signed. Try again.",
                retryable: true,
            );
        }
        $now = $this->invoiceNowMs();
        $problem = Invoices::payDocProblem($invoiceId, $this->identity, $doc, $now, true);
        if (isset($problem['error'])) {
            throw new VarnirException(self::payErrorCode($problem['error']['code']), $problem['error']['message']);
        }
        $fields = $problem['fields'];
        $payerDoc = is_array($reads[$this->identity]['doc']) ? $reads[$this->identity]['doc'] : null;
        // The wallet's index must list this invoice, unreserved: otherwise the ledger refuses (a held payment is in flight).
        $walletDoc = $this->invoiceRead([$fields['wallet']])[$fields['wallet']]['doc'];
        $walletDoc = is_array($walletDoc) ? $walletDoc : null;
        $funds = Invoices::payFundsProblem($invoiceId, $fields, $walletDoc, $payerDoc);
        if ($funds !== null) {
            throw new VarnirException(self::payErrorCode($funds['code']), $funds['message']);
        }
        $expireAt = $fixedExpireAt ?? $this->expire();

        // The payer's tenancy (Q1, Q2): a member always pays tagged. `$at`: the latest the payment can reach the ledger.
        $at = max($now, $expireAt);
        if ($asMember === 'refuse') {
            $here = Invoices::payMemberHereProblem($payerDoc, $at);
            if ($here !== null) {
                throw new VarnirException(self::payErrorCode($here['code']), $here['message']);
            }
        }
        $who = Invoices::payPayerTenancy($doc, $this->identity, $payerDoc, $at, $named);
        if (isset($who['lookup'])) {
            $lookup = $who['lookup'];
            $r = $this->invoiceRead([$lookup])[$lookup];
            if (!is_array($r['doc']) && !str_starts_with($r['why'], 'not found on')) {
                throw new VarnirException(
                    ErrorCode::NodeUnreachable,
                    "The tenancy {$lookup} this identity's membership record names could not be read from the ledger nodes ({$r['why']}). Nothing was signed. Try again.",
                    retryable: true,
                );
            }
            $who = Invoices::payPayerTenancy($doc, $this->identity, $payerDoc, $at, $named, true, is_array($r['doc']) ? $r['doc'] : null);
        }
        if (isset($who['error'])) {
            throw new VarnirException(self::payErrorCode($who['error']['code']), $who['error']['message']);
        }
        $member = null;
        if ($who['tenantId'] !== null) {
            $memberId = $who['tenantId'];
            $master = $this->tenancyMaster($memberId);
            $tm = is_array($payerDoc['tm'] ?? null) ? $payerDoc['tm'] : null;
            $revokedBefore = is_int($master['revokedBefore'] ?? null) ? $master['revokedBefore'] : 0;
            $issued = $tm['issued'] ?? null;
            // A member of the invoice's own tenancy whose record that tenancy has revoked is no member: it pays
            // untagged. A named tenancy is checked in full when the payment is built.
            if ($who['named'] || (is_int($issued) && $issued > $revokedBefore)) {
                $suspended = $master['suspended'] ?? null;
                if ($suspended !== null && $suspended !== false && $suspended !== 0 && $suspended !== '' && $suspended !== 0.0) {
                    throw new VarnirException(ErrorCode::ContractRejected, "This identity's tenancy {$memberId} is suspended, so a payment tagged with it is refused (revoked or suspended): leave the tenancy, or pay the invoice's address on L1. Nothing was signed.");
                }
                try {
                    $mode = TenantTag::signingMode($master);
                } catch (\InvalidArgumentException $e) {
                    throw new VarnirException(ErrorCode::Validation, $e->getMessage() . '. Nothing was signed.');
                }
                if ($mode !== 'membership') {
                    throw new VarnirException(
                        ErrorCode::TenantNeedsGateway,
                        "This identity belongs to tenancy {$memberId}, which signs every transfer itself (signing live): a tagged invoice payment needs that tenancy's own signature, and its gateway cannot pay invoices, so this invoice cannot be paid from the balance. Pay its address on L1. Nothing was signed."
                    );
                }
                $parent = is_string($master['parentId'] ?? null) ? $this->tenancyMaster($master['parentId']) : null;
                $member = ['tenantId' => $memberId, 'master' => $master, 'parent' => $parent];
            }
        }

        // The invoice's tenancy: the creator's shard, and whether the ledger can price the payment now.
        $invoiceTenant = null;
        $invoiceFamily = null;
        if ($fields['kind'] === 'tenancy') {
            $shard = $this->invoiceShard($fields['tenantId'], $fields['creator']);
            $why = InvoiceTenancy::unpriceable($shard['state'], $fields['tenantId'], $at);
            if ($why !== null) {
                throw new VarnirException(
                    ErrorCode::NodeUnreachable,
                    "The invoice's tenancy cannot price this payment now ({$why}): the ledger would refuse it, and a ledger payment cannot wait. Retry after the tenancy's next sync, or pay the invoice's address on L1. Nothing was signed.",
                    retryable: true,
                );
            }
            $invoiceTenant = $shard['id'];
            // A tenancy's family root enters it: a sub-tenancy's copy names its parent.
            $parentId = is_array($shard['state']) && is_array($shard['state']['copy'] ?? null) ? ($shard['state']['copy']['parentId'] ?? null) : null;
            $invoiceFamily = is_string($parentId) && preg_match('/^[0-9a-f]{64}\z/', $parentId) === 1 ? $parentId : $fields['tenantId'];
        }

        // Q4: a payment that names a tenancy is never raised for approval.
        if ($member !== null || $fields['kind'] === 'tenancy') {
            try {
                $own = $this->findLedgerKey($this->ownWireKey());
            } catch (VarnirException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new VarnirException(
                    ErrorCode::NodeUnreachable,
                    "This key's authority on the identity could not be read, so whether the payment needs approval is unknown. Nothing was signed. Try again.",
                    retryable: true,
                    previous: $e,
                );
            }
            $key = $own === null ? null : ['stake' => $own->stake, 'hash' => hash('sha256', $own->publicKey), 'policy' => $own->policy];
            $give = ['network' => $fields['network'], 'token' => $fields['token'], 'amount' => $fields['amount']];
            $approval = Invoices::payApprovalProblem($payerDoc, $key, $give, $member !== null, $fields['kind'] === 'tenancy');
            // M-B: a member's tagged payment the switch-off rule refuses is checked again once the switch reads on
            // (fresh, just before signing; any failure reads off and keeps the refusal). The owner key's direct
            // payment is never refused here, so it never reads the switch.
            if ($approval !== null && $member !== null && $key !== null && $this->readTagFreeFeesOn(true)) {
                $approval = Invoices::payApprovalProblem($payerDoc, $key, $give, true, $fields['kind'] === 'tenancy', true);
            }
            if ($approval !== null) {
                throw new VarnirException(self::payErrorCode($approval['code']), $approval['message'], retryable: $approval['code'] === 'NODE_UNREACHABLE');
            }
        }

        $payerFee = '0';
        $payerShard = null;
        $entryLabel = $invoiceFamily;
        if ($member !== null) {
            $built = Invoices::memberPayTx(
                $transfer,
                $this->identity,
                $invoiceId,
                $fields['wallet'],
                $fields['creator'],
                $fields['network'],
                $fields['token'],
                $fields['amount'],
                $this->namespace,
                $member['tenantId'],
                $member['master'],
                $member['parent'],
                $payerDoc,
                $expireAt,
                $now,
                $invoiceTenant,
            );
            $tx = $built->tx;
            $payerFee = $built->quote['fee'];
            $payerShard = $built->shardId;
            // Routed by the payer's tenancy family: the tag writes its shard (the invoice's shard may be another family's).
            $entryLabel = $built->entryLabel;
            $feesProblem = Invoices::payFundsProblem($invoiceId, $fields, $walletDoc, $payerDoc, $payerFee);
            if ($feesProblem !== null) {
                throw new VarnirException(self::payErrorCode($feesProblem['code']), $feesProblem['message']);
            }
        } else {
            $tx = Invoices::payTx(
                $transfer,
                $this->identity,
                $invoiceId,
                $fields['wallet'],
                $fields['creator'],
                $fields['network'],
                $fields['token'],
                $fields['amount'],
                $this->namespace,
                $expireAt,
                $invoiceTenant,
            );
        }
        $serviceFee = $fields['kind'] === 'tenancy' && is_array($fields['fees']) ? Invoices::quote($fields['fees'], $fields['amount'])['serviceFee'] : '0';
        $shardIds = [];
        if ($invoiceTenant !== null) {
            $shardIds['invoice'] = $invoiceTenant;
        }
        if ($payerShard !== null) {
            $shardIds['payer'] = $payerShard;
        }
        try {
            $response = $this->signAndSubmit($tx, $entryLabel);
        } catch (VarnirException $error) {
            if (!$error->afterTransportFailure) {
                throw $error;
            }
            $fresh = $this->invoiceRead([$invoiceId])[$invoiceId]['doc'];
            if (is_array($fresh) && ($fresh['state'] ?? null) === 'paid' && ($fresh['paidBy'] ?? null) === $this->identity) {
                throw new VarnirException(ErrorCode::AlreadySettled, 'this invoice was paid by this identity.', previous: $error);
            }
            throw new VarnirException(
                ErrorCode::OutcomeUnknown,
                'A payment may have committed: a node did not answer and the next refused it. Read the invoice before '
                . 'paying again. The ledger said: ' . self::invoiceReason($error),
                previous: $error,
            );
        }
        $umid = (string) ($response['umid'] ?? '');
        if ($umid === '') {
            throw new VarnirException(ErrorCode::OutcomeUnknown, 'The ledger accepted the payment but returned no transaction id to track it by.');
        }
        [$proposal, $hold] = $this->inspectCreated($response, 'l2');
        if ($proposal === null && $hold !== null) {
            $this->rememberHold($umid, $hold);
        }

        return new VarnirInvoicePayment($invoiceId, $umid, $proposal === null && $hold !== null, $proposal === null ? $hold : null, $proposal, $serviceFee, $payerFee, $shardIds);
    }

    private static function payErrorCode(string $name): ErrorCode
    {
        return match ($name) {
            'NOT_FOUND' => ErrorCode::NotFound,
            'ALREADY_SETTLED' => ErrorCode::AlreadySettled,
            'INSUFFICIENT_BALANCE' => ErrorCode::InsufficientBalance,
            'NODE_UNREACHABLE' => ErrorCode::NodeUnreachable,
            'CONTRACT_REJECTED' => ErrorCode::ContractRejected,
            default => ErrorCode::Validation,
        };
    }

    /**
     * A tenancy master read with the agreed invoice read; nothing is signed when it fails.
     *
     * @return array<string, mixed>
     */
    private function tenancyMaster(string $tenantId): array
    {
        $read = $this->invoiceRead([$tenantId])[$tenantId];
        $master = $read['doc'];
        if (!is_array($master)) {
            if (str_starts_with($read['why'], 'not found on')) {
                throw new VarnirException(ErrorCode::TenantReadFailed, "The tenancy {$tenantId} is not on the ledger nodes ({$read['why']}). Nothing was signed.");
            }
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                "The tenancy {$tenantId} could not be read from the ledger nodes ({$read['why']}). Nothing was signed. Try again.",
                retryable: true,
            );
        }
        if (($master['kind'] ?? null) !== 'varnir.tenant' || ($master['tenantId'] ?? null) !== $tenantId) {
            throw new VarnirException(ErrorCode::TenantReadFailed, "{$tenantId} is not a tenancy stream. Nothing was signed.");
        }

        return $master;
    }

    /**
     * The `$o.invoiceTenant` a confirm of a `payinvoice` proposal must name (Varnir.CryptoTransfer re-runs every
     * invoice check at the confirm): the invoice creator's shard of its tenancy, worked out now from the agreed
     * read, as payInvoice() works it out; null for a hub invoice, and for a malformed tenancy one. The proposal
     * does not record it: a reshard since the raise moves it. Nothing is signed; a read that fails is the
     * retryable NODE_UNREACHABLE.
     */
    private function confirmInvoiceTenant(mixed $invoiceId): ?string
    {
        if (!is_string($invoiceId) || preg_match('/^[0-9a-f]{64}\z/', $invoiceId) !== 1) {
            throw new VarnirException(ErrorCode::Validation, 'confirmTransfer: the proposal records no valid invoice id.');
        }
        $this->requireInvoiceQuorum('confirmTransfer');
        $read = $this->invoiceRead([$invoiceId])[$invoiceId];
        $doc = $read['doc'];
        if (!is_array($doc)) {
            if (str_starts_with($read['why'], 'not found on')) {
                throw new VarnirException(ErrorCode::NotFound, "invoice {$invoiceId} is not on the ledger ({$read['why']}). Nothing was signed.");
            }
            $why = $read['why'] !== '' ? $read['why'] : 'no answer';
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                "invoice {$invoiceId} could not be read from the ledger nodes ({$why}). Nothing was signed. Try again.",
                retryable: true,
            );
        }
        if (InvoiceTenancy::tenancyOf($doc) !== 'tenancy') {
            return null;
        }
        $creator = $doc['creator'] ?? null;
        if (!is_string($creator) || preg_match('/^[0-9a-f]{64}\z/', $creator) !== 1) {
            throw new VarnirException(ErrorCode::Validation, 'the invoice names no creator. Nothing was signed.');
        }

        return $this->invoiceShard((string) $doc['tenantId'], $creator)['id'];
    }

    /**
     * The invoice creator's shard of `$tenantId` (InvoiceTenancy::creatorShard over agreed reads). A stream
     * no agreeing nodes could read, or shard copies that do not settle on one shard (a reshard in flight), is
     * the retryable NODE_UNREACHABLE.
     *
     * @return array{id: string, state: mixed}
     */
    private function invoiceShard(string $tenantId, string $creator): array
    {
        $unreadable = null;
        $readStream = function (string $id) use (&$unreadable): mixed {
            $r = $this->invoiceRead([$id])[$id];
            if (!is_array($r['doc']) && !str_starts_with($r['why'], 'not found on')) {
                $unreadable = $r['why'] !== '' ? $r['why'] : 'no answer';
            }

            return $r['doc'];
        };
        try {
            return InvoiceTenancy::creatorShard($tenantId, $creator, $readStream);
        } catch (\RuntimeException $e) {
            $why = $unreadable !== null ? "a stream could not be read from the ledger nodes: {$unreadable}" : $e->getMessage();
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                "The invoice's tenancy shard for its creator could not be worked out ({$why}), so the payment cannot name it. Nothing was signed. Retry later, or pay the invoice's address on L1.",
                retryable: true,
                previous: $e,
            );
        }
    }

    // ---- helpers for the ledger invoice -----------------------------------

    private function invoicesContractOrFail(): string
    {
        if ($this->invoicesContract === '') {
            throw new VarnirException(
                ErrorCode::Validation,
                'Invoices are not on the ledger on this network (no invoicesContract was given to Client::create()). '
                . 'Pass invoicesContract (the Varnir.Invoices id) when the scanner has it switched on, or use '
                . 'createScannerInvoice() where it has not.'
            );
        }

        return $this->invoicesContract;
    }

    /**
     * The number of agreeing nodes an invoice read needs: the client's own `nodeReadQuorum` when the
     * contract is the testnet's or `allowSingleNodeInvoiceReads` is set, else at least 2. An explicit
     * signal, never a guess from host names.
     */
    private function invoiceQuorum(): int
    {
        if ($this->invoicesContract === Invoices::TESTNET_CONTRACT || $this->allowSingleNodeInvoiceReads) {
            return $this->nodeReadQuorum;
        }

        return max($this->nodeReadQuorum, 2);
    }

    /** Refuses up front when too few ledger nodes are configured for the agreement the invoice reads need. */
    private function requireInvoiceQuorum(string $action): void
    {
        $need = $this->invoiceQuorum();
        $have = $this->nodeReads->nodeCount();
        if ($have === 0) {
            throw new VarnirException(
                ErrorCode::Validation,
                "{$action} reads the wallet and invoice streams straight from the ledger nodes: pass nodes to Client::create()."
            );
        }
        if ($have < $need) {
            throw new VarnirException(
                ErrorCode::Validation,
                "{$action}: outside the testnet, give at least {$need} ledger nodes (invoice reads need {$need} agreeing nodes; "
                . "allowSingleNodeInvoiceReads is only for a private dev/test ledger). Got {$have}."
            );
        }
    }

    /**
     * The ledger read behind the pay-to address, the amount recompute and the retry lookups. Its
     * strength is the quorum of nodes agreeing (see invoiceQuorum): set `nodeReadQuorum` to 2 or
     * more for agreement on the address. Outside the testnet at least 2 agreeing nodes are required
     * whatever the setting, and the gateway fallback is NEVER used here: a gateway must not be able
     * to name the address a customer pays.
     *
     * @param list<string> $ids
     * @return array<string, array{doc: array<string, mixed>|null, why: string}>
     */
    private function invoiceRead(array $ids): array
    {
        return $this->readAgreedStreams($ids, $this->invoiceQuorum(), false);
    }

    private function invoiceNowMs(): int
    {
        return $this->invoiceClock !== null ? (int) ($this->invoiceClock)() : (int) floor(microtime(true) * 1000);
    }

    private function invoicePause(int $ms): void
    {
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }

    /** The refusal's own text, without the "CODE: " this SDK puts in front of every exception message. */
    private static function invoiceReason(VarnirException $error): string
    {
        $prefix = $error->errorCode->value . ': ';
        $message = $error->getMessage();

        return str_starts_with($message, $prefix) ? substr($message, strlen($prefix)) : $message;
    }

    private static function invoiceExpiry(int $now, int $base, ?int $expiresAt, ?int $expiresIn, bool $lookupOnly = false): int
    {
        if ($expiresAt !== null && $expiresIn !== null) {
            throw new VarnirException(ErrorCode::Validation, 'Give either expiresAt or expiresIn, not both.');
        }
        if ($expiresAt !== null) {
            $expires = $expiresAt;
        } elseif ($expiresIn !== null) {
            $expires = $base + $expiresIn * 1000;
        } else {
            $expires = $base + Invoices::DEFAULT_TTL_MS;
        }
        // A past token is lookup only: its derived expiry may be before now (a short expiresIn), and it is
        // matched, never signed.
        if (!is_int($expires) || (!$lookupOnly && $expires <= $now)) {
            throw new VarnirException(ErrorCode::Validation, "The invoice's expiry must be a time (ms) after now.");
        }
        if ($expires > $now + 90 * 86_400_000) {
            throw new VarnirException(
                ErrorCode::Validation,
                'An invoice may stay open at most 90 days on any ledger (30 by default).'
            );
        }

        return $expires;
    }

    /**
     * `[token key, decimals, symbol]` for `$currency`: native, an address or a symbol (the
     * symbol: the chain's native one, or the registry's).
     *
     * @return array{0: string, 1: int, 2: string}
     */
    private function invoiceAsset(Chain $cfg, string $currency): array
    {
        $text = trim($currency === '' ? 'native' : $currency);
        if (strtolower($text) === 'native' || strtolower($text) === '#native') {
            return ['#native', $cfg->nativeDecimals, $cfg->nativeSymbol];
        }
        $isAddress = preg_match('/^((0x)?[0-9a-fA-F]{20,}|T[1-9A-HJ-NP-Za-km-z]{33})\z/', $text) === 1;
        $wanted = VarnirToken::normaliseAddress($text);
        if ($isAddress && str_starts_with($text, 'T')) {
            // The registry keys a Tron token by its hex address without the 41 prefix, not base58.
            // Decoded only on a Tron chain: elsewhere a T... string would alias an EVM token's bytes.
            if ((Networks::registryEntry($cfg->ledgerCode)['family'] ?? null) !== 'tron') {
                throw new VarnirException(ErrorCode::Validation, "a Tron address is not a token on {$cfg->alias}.");
            }
            try {
                $payload = Bitcoin::base58checkDecode($text);
            } catch (VarnirException) {
                $payload = [];
            }
            // The length check is defensive: 34 base58 characters always decode to 21 bytes.
            if (count($payload) !== 21 || $payload[0] !== 0x41) {
                throw new VarnirException(ErrorCode::Validation, "{$currency} is not a valid Tron address.");
            }
            $wanted = implode('', array_map(static fn (int $b): string => sprintf('%02x', $b), array_slice($payload, 1)));
        }
        // The token address and decimals are SIGNED into the invoice, so they come from the agreed
        // ledger read of the registry stream, never from the gateway (a lying or stale gateway must
        // not make the SDK sign wrong decimals or another token's address). Unreadable is a retryable
        // outage and nothing is signed.
        $stream = $this->requireOption($this->tokenRegistryStream, 'tokenRegistryStream', 'createInvoice');
        $read = $this->invoiceRead([$stream])[$stream];
        if (!is_array($read['doc']) && str_starts_with($read['why'], 'not found on')) {
            throw new VarnirException(
                ErrorCode::Validation,
                'The token registry stream is not on the agreeing ledger nodes: check the tokenRegistryStream option. '
                . 'Nothing was signed.'
            );
        }
        if (!is_array($read['doc'])) {
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                "The token registry could not be read from the agreeing ledger nodes ({$read['why']}), so the token's "
                . 'decimals cannot be trusted. Nothing was signed. Try again.',
                retryable: true,
            );
        }
        $tokens = self::tokensOf($read['doc']);
        if ($isAddress) {
            $described = null;
            foreach ($tokens as $t) {
                if (strcasecmp($t->network, $cfg->ledgerCode) === 0 && VarnirToken::normaliseAddress($t->address) === $wanted) {
                    $described = $t;
                    break;
                }
            }
            if ($described === null) {
                throw new VarnirException(
                    ErrorCode::Validation,
                    "{$currency} is not in the token registry for {$cfg->alias}, so its decimals are unknown and an amount "
                    . 'cannot be scaled safely. See listTokens().'
                );
            }
        } else {
            $matches = array_values(array_filter(
                $tokens,
                static fn (VarnirToken $t): bool => strcasecmp($t->network, $cfg->ledgerCode) === 0
                    && strcasecmp($t->symbol, $text) === 0,
            ));
            if (count($matches) !== 1) {
                throw new VarnirException(
                    ErrorCode::Validation,
                    "'{$currency}' is " . ($matches !== [] ? 'ambiguous' : 'not a token') . " on {$cfg->alias}: give its address "
                    . '(listTokens() shows them).'
                );
            }
            $described = $matches[0];
        }
        if (!$described->enabled) {
            throw new VarnirException(
                ErrorCode::Validation,
                "{$currency} is disabled in the token registry for {$cfg->alias}: no invoice can be made in it."
            );
        }
        if (!$described->decimalsKnown || $described->decimals < 0 || $described->decimals > 36) {
            throw new VarnirException(
                ErrorCode::Validation,
                "{$currency} has no usable decimals (0 to 36) in the token registry for {$cfg->alias}, so an amount "
                . 'cannot be scaled safely.'
            );
        }

        return [$described->address, $described->decimals, $described->symbol];
    }

    /**
     * A wallet named by id, read from the ledger: it must be this identity's.
     *
     * Only an ABSENCE the read nodes agree on is NOT_FOUND. A read that failed (no quorum) is never
     * "not found": with the retry token it is OUTCOME_UNKNOWN (a caller must not take it for
     * "nothing was committed"), without it a retryable NODE_UNREACHABLE.
     */
    private function invoiceWalletFromLedger(string $walletId, bool $hasToken): InvoiceCandidate
    {
        if (preg_match('/^[0-9a-f]{64}\z/', $walletId) !== 1) {
            throw new VarnirException(ErrorCode::Validation, "walletId is the wallet's 64-hex stream id.");
        }
        $read = $this->invoiceRead([$walletId])[$walletId];
        $doc = $read['doc'];
        if (!is_array($doc)) {
            if (str_starts_with($read['why'], 'not found on')) {
                throw new VarnirException(ErrorCode::NotFound, "wallet {$walletId} is not on the ledger ({$read['why']}).");
            }
            throw new VarnirException(
                $hasToken ? ErrorCode::OutcomeUnknown : ErrorCode::NodeUnreachable,
                "wallet {$walletId} could not be read from the ledger nodes ({$read['why']}): this says nothing about whether "
                . 'an earlier create committed. Nothing was signed. Try again.',
                retryable: !$hasToken,
            );
        }
        if (($doc['owner'] ?? null) !== $this->identity) {
            throw new VarnirException(ErrorCode::NotOwner, 'an invoice is paid to a wallet its creator owns.');
        }
        $network = $doc['network'] ?? null;
        $address = $doc['address'] ?? null;
        if (!is_string($network) || !is_string($address) || $address === '') {
            throw new VarnirException(ErrorCode::Validation, "{$walletId} is not a wallet.");
        }
        $alias = Networks::chainConfig($network)?->alias;
        $wallet = new VarnirWallet(
            $walletId,
            $address,
            $alias ?? $network,
            is_string($doc['keyMethod'] ?? null) && $doc['keyMethod'] !== '' ? $doc['keyMethod'] : 'standard',
        );
        $cand = new InvoiceCandidate($walletId, $address, $wallet);
        $cand->state = $doc;
        $cand->loaded = true;

        return $cand;
    }

    /**
     * Binds a listed or claimed wallet to its LEDGER state, once. The pay-to `address` and the wallet
     * fields come from the agreed ledger document, never from the gateway's listing or claim answer
     * (a lying or stale gateway could name another address for the id). `problem` is set, and the
     * wallet is never signed for, when the ledger state is unreadable, is not owned by this identity,
     * has no address, is on another network than `$cfg`, or names another address than the listing.
     */
    private function invoiceView(InvoiceCandidate $cand, Chain $cfg, bool $signedAny = false): void
    {
        if ($cand->loaded) {
            return;
        }
        $read = $this->invoiceRead([$cand->id])[$cand->id];
        $doc = $read['doc'];
        $why = $read['why'];
        if ($cand->claimed) {
            // Read until the ledger shows the assignment (no owner yet is lag, not a lie). A
            // different owner, or an address other than the claim's, is not retried.
            $lagging = static fn (mixed $d): bool => !is_array($d) || ($d['owner'] ?? null) === null || $d['owner'] === '';
            foreach ($this->claimedWalletReadDelaysMs as $delay) {
                if (!$lagging($doc)) {
                    break;
                }
                $this->invoicePause($delay);
                $read = $this->invoiceRead([$cand->id])[$cand->id];
                $doc = $read['doc'];
                $why = $read['why'];
            }
            if ($lagging($doc)) {
                throw new VarnirException(
                    ErrorCode::OutcomeUnknown,
                    "The wallet this call claimed ({$cand->id}) is not yet visible as yours on the ledger nodes. "
                    . self::signedNote(['signedAny' => $signedAny]) . ' Retry with walletId set to it: never claim again.',
                    walletId: $cand->id,
                );
            }
        }
        $cand->loaded = true;
        $cand->problem = null;
        $cand->unreadable = false;
        $cand->state = is_array($doc) ? $doc : null;
        if (!is_array($doc)) {
            // A read that failed (no quorum) is an outage, not "unusable"; an absence the nodes agree
            // on is a wallet that does not exist (unusable, like the walletId path).
            $cand->unreadable = !str_starts_with($why, 'not found on');
            $cand->why = $why;
            $cand->problem = $cand->unreadable
                ? 'its ledger state could not be read, so its pay-to address is unverified'
                : 'the ledger nodes agree it does not exist';

            return;
        }
        $address = $doc['address'] ?? null;
        $network = $doc['network'] ?? null;
        if (($doc['owner'] ?? null) !== $this->identity) {
            $cand->problem = 'the ledger does not show this identity as its owner';
        } elseif (!is_string($address) || $address === '') {
            $cand->problem = 'the ledger state has no address';
        } elseif (!is_string($network) || Networks::chainConfig($network)?->alias !== $cfg->alias) {
            $cand->problem = 'the ledger shows it on ' . (is_string($network) ? "'{$network}'" : 'no network') . ", not {$cfg->alias}";
        } elseif ($address !== $cand->address) {
            // The gateway's listing (or claim answer) and the ledger disagree about the address of
            // this id: never sign for it.
            $cand->problem = "the ledger's address differs from the gateway's";
        } else {
            $cand->address = $address;
            $cand->wallet = new VarnirWallet(
                $cand->id,
                $address,
                $cfg->alias,
                is_string($doc['keyMethod'] ?? null) && $doc['keyMethod'] !== '' ? $doc['keyMethod'] : $cand->wallet->keyMethod,
            );
        }
    }

    /**
     * The tenancy this identity's invoice belongs to, when it is a member (an unexpired `tm`
     * record, as Varnir.Invoices memberRecordOf reads it), with the terms a member-signed
     * invoice carries: `['id', 'version', 'shardId', 'fees']`; null for a hub invoice. Only a
     * tenancy in membership signing whose CURRENT invoice fee rule has `memberSigned: true`
     * takes one: any other is VALIDATION (the tenancy does not allow member-signed invoices;
     * there is no gateway path). Read with the agreed invoice read; nothing
     * is signed when it fails. `$expireAt` is the create's `$expire` (the lease is checked
     * at the later of now and it, as the ledger does at its own clock).
     *
     * @return array{id: string, version: int, shardId: string, fees: array<string, mixed>}|null
     */
    private function memberTenancy(Chain $cfg, string $tokenKey, int $expireAt): ?array
    {
        $identity = $this->identity;
        $own = $this->invoiceRead([$identity])[$identity];
        if (!is_array($own['doc'])) {
            if (str_starts_with($own['why'], 'not found on')) {
                return null; // the ledger refuses a create by an identity it does not hold anyway
            }
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                "This identity's own stream could not be read from the ledger nodes ({$own['why']}), so whether it "
                . 'belongs to a tenancy is unknown. Nothing was signed. Try again.',
                retryable: true,
            );
        }
        $tm = $own['doc']['tm'] ?? null;
        $now = $this->invoiceNowMs();
        // No membership lease (2026-11-30): any tm record is a membership; expires is not read.
        if (!is_array($tm)) {
            return null;
        }
        $tenantId = TenantMembership::masterOf($tm);
        if ($tenantId === null) {
            throw new VarnirException(
                ErrorCode::Validation,
                'This identity belongs to a tenancy (an older membership record that does not name it), so the tenancy '
                . "whose fees its invoice carries can't be found: no invoice can be created for it. Nothing was signed."
            );
        }
        $read = $this->invoiceRead([$tenantId])[$tenantId];
        $master = $read['doc'];
        if (!is_array($master)) {
            if (str_starts_with($read['why'], 'not found on')) {
                throw new VarnirException(
                    ErrorCode::TenantReadFailed,
                    "The tenancy {$tenantId} this identity belongs to is not on the ledger nodes ({$read['why']}). Nothing was signed."
                );
            }
            throw new VarnirException(
                ErrorCode::NodeUnreachable,
                "The tenancy {$tenantId} could not be read from the ledger nodes ({$read['why']}). Nothing was signed. Try again.",
                retryable: true,
            );
        }
        if (($master['kind'] ?? null) !== 'varnir.tenant' || ($master['tenantId'] ?? null) !== $tenantId) {
            throw new VarnirException(ErrorCode::TenantReadFailed, "{$tenantId} is not a tenancy stream. Nothing was signed.");
        }
        if (is_string($master['parentId'] ?? null)) {
            throw new VarnirException(
                ErrorCode::Validation,
                'This identity belongs to a sub-tenancy, which has no invoice fees yet (v1): no invoice can be created for it. '
                . 'Nothing was signed.'
            );
        }
        $suspended = $master['suspended'] ?? null;
        if ($suspended !== null && $suspended !== false && $suspended !== 0 && $suspended !== '' && $suspended !== 0.0) {
            throw new VarnirException(
                ErrorCode::ContractRejected,
                'This identity belongs to a suspended tenancy: its invoices are refused. Nothing was signed.'
            );
        }
        try {
            $mode = TenantTag::signingMode($master);
        } catch (\InvalidArgumentException $e) {
            throw new VarnirException(ErrorCode::Validation, $e->getMessage());
        }
        $fc = $master['feeConfig'] ?? null;
        if ($mode !== 'membership') {
            throw new VarnirException(
                ErrorCode::Validation,
                "This identity belongs to tenancy {$tenantId}, which signs every transaction itself (signing mode "
                . "'{$mode}', not membership), so this tenancy does not allow member-signed invoices. Nothing was signed."
            );
        }
        $rule = is_array($fc) ? ($fc['invoiceFee'] ?? null) : null;
        if (!is_array($rule) || ($rule['memberSigned'] ?? null) !== true) {
            throw new VarnirException(
                ErrorCode::Validation,
                "This identity belongs to tenancy {$tenantId}, and this tenancy does not allow member-signed invoices: "
                . 'ask the tenancy to allow them. Nothing was signed.'
            );
        }
        /** @var array<string, mixed> $fc */
        $member = TenantTag::membershipProblem($master, $identity, $own['doc'], max($now, $expireAt));
        if ($member !== null) {
            throw $member;
        }
        $version = $fc['version'] ?? null;
        try {
            if (!is_int($version)) {
                throw new \InvalidArgumentException("the tenancy's fee config has no version");
            }
            $fees = Invoices::termsFor($master, $version, $cfg->ledgerCode, $tokenKey);
            $shardId = TenantTag::shardStreamId($tenantId, TenantTag::shardIndexFor($identity, $fc));
        } catch (\InvalidArgumentException $e) {
            throw new VarnirException(ErrorCode::Validation, $e->getMessage() . '. Nothing was signed.');
        }

        return ['id' => $tenantId, 'version' => $version, 'shardId' => $shardId, 'fees' => $fees];
    }

    /**
     * Why Varnir.Invoices would refuse this wallet state (the cheap checks, as its walletRefusal: a
     * field counts when it is PRESENT, null included; `depositFeeRule` alone only when it is neither
     * undefined nor null), else null. `$tenantId`: the creator's tenancy on a member-signed
     * invoice, whose own deposit fee rule does not stop the wallet (another tenancy's does).
     *
     * @param array<string, mixed>|null $state
     */
    private static function invoiceWalletProblem(?array $state, ?string $tenantId = null): ?string
    {
        if ($state === null) {
            return null;
        }
        if (array_key_exists('role', $state) && $state['role'] !== 'deposit') {
            return 'it is not a deposit wallet';
        }
        if (array_key_exists('type', $state)) {
            return 'it is not a wallet';
        }
        if (array_key_exists('utxoBook', $state)
            || in_array(strtolower(is_string($state['network'] ?? null) ? $state['network'] : ''), ['btc', 'btc-testnet4', 'btc-signet', 'btc-regtest'], true)) {
            return 'Bitcoin invoices are not paid on the ledger yet';
        }
        foreach ([
            'signed' => 'it is a signing record',
            'btc' => 'it is a signing record',
            'sender' => 'it is a signing record',
            'umidActual' => 'it is a signing record',
            'preSignedStream' => 'it is a signing record',
            'replacedBy' => 'it was replaced: use its replacement',
            'retired' => 'it is retired',
            'mpcFrozen' => 'it is frozen',
            'mpcPurged' => 'it is purged',
        ] as $field => $why) {
            if (array_key_exists($field, $state)) {
                return $why;
            }
        }
        if (array_key_exists('mpcProtocol', $state) && !array_key_exists('mpcCanary', $state)) {
            $diff = $state['diffConfirmed'] ?? null;
            $sig = is_array($diff) ? ($diff['sig'] ?? null) : null;
            if ($sig === null || $sig === false || $sig === '' || $sig === 0 || $sig === []) {
                return 'the Advanced wallet has no canary signature or signed proof yet';
            }
        }
        if (($state['depositFeeRule'] ?? null) !== null) {
            $rule = $state['depositFeeRule'];
            if ($tenantId !== null && is_array($rule) && ($rule['tenantId'] ?? null) === $tenantId) {
                return null;
            }

            return "it carries a tenancy's deposit fee, so only that tenancy's gateway can invoice on it";
        }

        return null;
    }
}
