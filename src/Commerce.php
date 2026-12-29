<?php

declare(strict_types=1);

namespace Varnir;

use Activeledger\CanonicalJson;

/**
 * Invoices and webhooks - Varnir's own REST surface, not the ledger.
 *
 * Composed into Client. Every route here is on the API base URL, and the
 * split between them is deliberate:
 *
 *  - the two LIST reads are UNSIGNED, so a browser sends them as CORS
 *    simple requests without a preflight. Do not add headers to them.
 *  - the four write/settings routes are SIGNED with X-Varnir-* headers over
 *    a FIXED route tag, so a signature cannot be replayed against another
 *    route.
 */
trait Commerce
{
    /**
     * Raises a SCANNER-ONLY invoice (`POST /api/invoices`), the pre-ledger path.
     *
     * A FALLBACK, not the default: {@see LedgerInvoices::createInvoice()}
     * creates the invoice on the ledger; this one makes a row in the scanner's
     * database and nothing on the ledger, so the scanner (not the ledger)
     * decides what pays it. Use it only where the scanner has not switched
     * invoices onto the ledger (no invoices contract, as on production today).
     * A scanner that HAS switched (testnet, from 2026-11-26) refuses it with
     * `INVOICE_ON_LEDGER`. Its body and request vector are unchanged.
     *
     * Raises an invoice against one or more of this identity's wallets.
     *
     * `owner` is in the body and is REQUIRED, not merely harmless: with the
     * old API-key table retired there is no lookup-by-public-key left, so a
     * request naming no owner has nothing to check its signature against.
     *
     * The body is built ONCE and that exact string is both signed and sent.
     * Re-serialising a parsed object is not guaranteed to round-trip
     * identically - a different key order is a different signature - and
     * the mismatch surfaces as a 401 that looks like a bad key.
     *
     * `$newWallets` gives the invoice its own brand-new wallets instead of
     * existing ones: `['chains' => ['sep', 'niles'], 'keyMethod' => 'standard']`
     * (keyMethod optional). One wallet per distinct chain is claimed and
     * assigned to this identity first, exactly as createWallet does, then
     * used for this invoice only - so two open invoices for the same amount
     * never get mixed up. Pass `[]` as `$walletIds` with it; giving both is
     * refused. The wallets are permanently yours and count towards your
     * plan's wallet allowance, even if the invoice itself is then refused.
     * With currency 'native' only one chain is allowed, since a native coin
     * belongs to one network. The created wallets come back under the
     * result's `wallets` key (a list of VarnirWallet).
     *
     * @param list<string> $walletIds
     * @param array{chains: list<string>, keyMethod?: string}|null $newWallets
     * @return array<string, mixed> the created invoice
     */
    public function createScannerInvoice(
        array $walletIds,
        string $name,
        string $amount,
        string $currency = 'native',
        ?string $description = null,
        ?string $reference = null,
        ?string $callbackUrl = null,
        ?array $newWallets = null,
    ): array {
        if ($walletIds !== [] && $newWallets !== null) {
            throw new VarnirException(ErrorCode::Validation, 'Give either wallets or newWallets, not both.');
        }
        $created = $newWallets !== null ? $this->createScannerInvoiceWallets($newWallets, $currency) : null;
        if ($created !== null) {
            $walletIds = array_map(static fn (VarnirWallet $wallet): string => $wallet->id, $created);
        }
        if ($walletIds === []) {
            throw new VarnirException(ErrorCode::Validation, 'at least one wallet is required');
        }

        $body = CanonicalJson::object()
            ->set('owner', $this->identity)
            ->set('walletIds', array_values($walletIds))
            ->set('name', $name)
            ->set('amount', $amount)
            ->set('currency', $currency);
        // Absent, never present-and-null: an omitted optional field is a
        // different body, and therefore a different signature.
        foreach (['description' => $description, 'reference' => $reference, 'callbackUrl' => $callbackUrl] as $key => $value) {
            if ($value !== null) {
                $body->set($key, $value);
            }
        }
        // Last, and only for new wallets: marks them as this invoice's own
        // (the scanner records them as invoice wallets, and refuses one any
        // other invoice uses). Absent otherwise, so that body is unchanged.
        if ($created !== null) {
            $body->set('newWallets', true);
        }

        try {
            [$privateKey, $publicKey] = $this->signingKeyForApi();
            $response = $this->requireApi('createScannerInvoice')->signed(
                'POST',
                '/api/invoices',
                ApiTransport::TAG_CREATE_INVOICE,
                CanonicalJson::encode($body),
                $publicKey,
                $privateKey,
            );
            if (!is_array($response) || !isset($response['id'])) {
                throw new VarnirException(ErrorCode::ContractRejected, 'creating the invoice returned no invoice');
            }
        } catch (VarnirException $e) {
            if ($created !== null) {
                $e->walletId ??= $created[0]->id;
            }
            // It may have been created; the same call again creates a second one.
            throw $e->repeatSafe(false);
        }
        if ($created !== null) {
            $response['wallets'] = $created;
        }

        return $response;
    }

    /**
     * The fresh wallets for createScannerInvoice's `$newWallets`: one per distinct
     * chain, all assigned in one AssignOwner transaction signed by this
     * identity (claimAndAssign), then each waited for in the wallet index the
     * invoice route checks. The shape is checked before
     * anything is claimed, so an obviously invalid request uses up no wallets.
     *
     * @param array<string, mixed> $spec
     * @return list<VarnirWallet>
     */
    private function createScannerInvoiceWallets(array $spec, string $currency): array
    {
        $requested = $spec['chains'] ?? null;
        if (!is_array($requested) || !array_is_list($requested)) {
            throw new VarnirException(ErrorCode::Validation, 'newWallets.chains must be a list of chains.');
        }
        $chains = [];
        foreach ($requested as $chain) {
            $cfg = Networks::chainConfig((string) $chain)
                ?? throw new VarnirException(ErrorCode::Validation, "unknown chain \"{$chain}\"");
            $chains[$cfg->ledgerCode] ??= (string) $chain;
        }
        if ($chains === []) {
            throw new VarnirException(ErrorCode::Validation, 'newWallets needs at least one chain.');
        }
        if ($currency === 'native' && count($chains) > 1) {
            throw new VarnirException(
                ErrorCode::Validation,
                "A native-coin invoice belongs to one network - give one chain, or use currency 'USDT'.",
            );
        }
        $keyMethod = is_string($spec['keyMethod'] ?? null) && $spec['keyMethod'] !== '' ? $spec['keyMethod'] : 'standard';
        $wallets = $this->claimAndAssign(array_map(
            static fn (string $chain): array => [$chain, $keyMethod],
            array_values($chains),
        ));
        $this->waitForWalletIndex(array_map(static fn (VarnirWallet $wallet): string => $wallet->id, $wallets));

        return $wallets;
    }

    /**
     * Every invoice this identity has raised, newest first, each carrying
     * its own paid/unpaid status - what a selling agent polls to learn it
     * got paid, since creating one only ever returns the always-unpaid
     * state it was created in.
     *
     * SIGNED: identity ids are public, so the route authenticates the read
     * rather than hand any caller a merchant's invoices. The key must be the
     * identity's own or an attached key granted `invoices:create`; a refusal
     * surfaces classified from the server's message (e.g. SCOPE_DENIED).
     *
     * @return list<array<string, mixed>>
     */
    public function listInvoices(): array
    {
        [$privateKey, $publicKey] = $this->signingKeyForApi();
        $rows = $this->requireApi('listInvoices')->signed(
            'GET',
            '/api/users/' . rawurlencode($this->identity) . '/invoices',
            ApiTransport::TAG_LIST_INVOICES,
            null,
            $publicKey,
            $privateKey,
        );
        if (!is_array($rows)) {
            throw new VarnirException(ErrorCode::Validation, 'the invoice list answered with something that is not a list');
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * One invoice by id, or null if this identity has none with that id.
     *
     * THERE IS NO SINGLE-INVOICE ROUTE - the hosted payment page reads
     * straight off the database rather than through an API - so this is the
     * list, filtered here. One request either way; doing it in the SDK just
     * saves every caller writing the same loop.
     *
     * @return array<string, mixed>|null
     */
    public function getInvoice(string $id): ?array
    {
        foreach ($this->listInvoices() as $invoice) {
            if ((string) ($invoice['id'] ?? '') === $id) {
                return $invoice;
            }
        }

        return null;
    }

    /**
     * This identity's default deposit-notification callback.
     *
     * SIGNED, because the response carries the signing secret - so the route authenticates
     * every method, not just the writes.
     *
     * @return array{callbackUrl: string|null, secret: string|null}
     */
    public function getWebhookSettings(): array
    {
        [$privateKey, $publicKey] = $this->signingKeyForApi();
        $body = $this->requireApi('getWebhookSettings')->signed(
            'GET',
            '/api/users/' . rawurlencode($this->identity) . '/webhook',
            ApiTransport::TAG_GET_WEBHOOK,
            null,
            $publicKey,
            $privateKey,
        );

        return self::webhookSettings($body);
    }

    /**
     * Sets or replaces this identity's global default callback URL.
     *
     * The signing secret is generated once, the first time any callback URL
     * is set for this identity, and then kept: changing the URL later does
     * NOT rotate it, so a receiver's verification code does not have to
     * change every time the URL does.
     *
     * @return array{callbackUrl: string|null, secret: string|null}
     */
    public function setWebhookUrl(string $callbackUrl): array
    {
        [$privateKey, $publicKey] = $this->signingKeyForApi();
        $body = $this->requireApi('setWebhookUrl')->signed(
            'PUT',
            '/api/users/' . rawurlencode($this->identity) . '/webhook',
            ApiTransport::TAG_PUT_WEBHOOK,
            CanonicalJson::encode(CanonicalJson::object()->set('callbackUrl', $callbackUrl)),
            $publicKey,
            $privateKey,
        );

        return self::webhookSettings($body);
    }

    /**
     * Removes the global default callback. Per-invoice callbacks already
     * set are unaffected - each is its own row, not derived from this.
     *
     * No body, and therefore NO content-type header: adding one would sign
     * a request shaped differently from the one sent.
     */
    public function deleteWebhookUrl(): void
    {
        [$privateKey, $publicKey] = $this->signingKeyForApi();
        $this->requireApi('deleteWebhookUrl')->signed(
            'DELETE',
            '/api/users/' . rawurlencode($this->identity) . '/webhook',
            ApiTransport::TAG_DELETE_WEBHOOK,
            null,
            $publicKey,
            $privateKey,
        );
    }

    /**
     * The route answers in snake_case; this SDK speaks camelCase.
     *
     * @return array{callbackUrl: string|null, secret: string|null}
     */
    private static function webhookSettings(mixed $body): array
    {
        if (!is_array($body)) {
            throw new VarnirException(ErrorCode::Validation, 'the webhook route answered in plain text');
        }

        return [
            'callbackUrl' => is_string($body['callback_url'] ?? null) ? $body['callback_url'] : null,
            'secret' => is_string($body['secret'] ?? null) ? $body['secret'] : null,
        ];
    }
}
