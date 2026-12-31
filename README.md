<picture>
  <source media="(prefers-color-scheme: dark)" srcset="assets/readme-header-dark.png">
  <img alt="Varnir" src="assets/readme-header-light.png">
</picture>

# `varnir/sdk` — the Varnir SDK for PHP

The PHP sibling of [`@varnir/chain-client`][ts], [`varnir` for Python][py],
[`Varnir.Sdk` for .NET][net], [the Kotlin/Java SDK][jvm], [the Go SDK][go],
[the Rust SDK][rust], [the Dart SDK][dart] and [the Swift SDK][swift]. All nine implement [the SDK core contract][core], so an
amount, a network code, a transaction's bytes and an error code mean the same
thing in every language.

## Why it exists

A business that builds Varnir payments and settlement into its own product does
it through an SDK: send across chains (settling on the ledger when the
recipient is on Varnir, over the chain when not), raise invoices, and verify
webhook deliveries, with every transaction signed by a key that stays in the
caller's own process. That integration is how customers on the paid plans
(Hobbyist, Trader) use Varnir, and what it moves is metered in plan credits
([credits](https://docs.varnir.site/commercial/credits)). This
port exists so a PHP backend can do it natively, held to the same bytes as
the TypeScript reference by the shared golden vectors.

## ⚠️ Falcon-512 is not available here — but that is narrower than it sounds

Activeledger's PHP SDK signs **ML-DSA-65** and **secp256k1**, not
**Falcon-512**. A Falcon key is refused when the client is constructed, not at
the first signature, with a message naming the alternative.

**Falcon is Varnir's client-side DEFAULT, not a ledger requirement.** The
onboard transaction names its own key type in `$i.otk.type`, so this SDK
generates an `ml-dsa-65` key, onboards with it, and then acts as that
identity's **owner** key for everything — `Keys::generateKey()` defaults to
`ml-dsa-65` for exactly that reason.

What it cannot do is act for an identity somebody **already** onboarded with a
Falcon-512 owner key. For those, add a scoped `ml-dsa-65` or `secp256k1` key to
the identity from a client that can sign Falcon, and act as that key here.

## Install

Activeledger's SDK comes from Packagist (`activeledger/sdk` `^2.4`), so no
extra repository is needed for it.

`varnir/sdk` itself is not on Packagist either.
Use it from a checkout of this repository through a Composer `path`
repository:

```json
{
  "repositories": [
    {"type": "path", "url": "path/to/sdk-php"}
  ],
  "require": {"varnir/sdk": "*@dev"}
}
```

PHP 8.1+ (`composer.json`: `"php": ">=8.1"`).

## It implements no cryptography

Signing, key handling and **canonical JSON** all come from
[Activeledger's own PHP SDK][alphp] — checked, not assumed: its
`CanonicalJson::encode` reproduces the reference bytes exactly, verified
against the shared golden vectors before any of this was written.

What's left is the Varnir half: amounts, networks, the error taxonomy, the
identity hash, the transaction shapes, and the client. Key generation and
phrase recovery are upstream's too — `KeyPair::generate()`,
`KeyPair::fromPhrase()`, `Secp256k1KeyPair` — wrapped here only to put both
halves into Varnir's own encoding.

The one thing implemented here that upstream does not provide is **exact
integer arithmetic** (`Varnir\Integers`). Order amounts routinely exceed
64 bits — 10 ETH in wei is already past `PHP_INT_MAX` — and the fill maths
multiplies two of them together; this build has neither `bcmath` nor `gmp`,
so the digits are done by hand rather than silently rounded through a float.

Webhook verification (`Varnir\Webhooks`) uses PHP's own `hash_hmac()` and
`hash_equals()` for HMAC-SHA256. Nothing is implemented by hand there either.

The **identity hash is ours on purpose.** `sha256(publicKey . "identity")` is a
*Varnir* contract, not an Activeledger default — upstream deliberately does not
fix a public-key-to-identity map, because doing so would pigeonhole the
multi-key support it advertises.

### Why seeds matter more in PHP than anywhere else

PHP's ML-DSA-65 private key **is** a 32-byte seed.
`paragonie/pqcrypto_compat` implements FIPS 204 key generation from a seed but
has no `skEncode`/`skDecode`, so there is no 4032-byte private-key form at all.
Before upstream's seed work, a PHP identity could not leave PHP and no other
SDK's identity could enter it. That is why `fromSeedBase64` is the only route
in here, and why this port is possible.

### Exporting a PHP identity: share the seed, never the key

Because the 4032-byte ML-DSA private key form does not exist here, a PHP
identity has exactly one portable export: `seedBase64()`. That seed opens the
same identity in every other Activeledger SDK.

The inverse does not hold. A 4032-byte key from another SDK **cannot be loaded
here, and cannot be turned back into the seed it came from** - the derivation
is one-way. So if a key might ever need to reach PHP, the seed is the thing to
keep, and keeping only the expanded key is a decision that cannot be undone
later.

## Use it

```php
use Varnir\Client;
use Varnir\Keys;

// ml-dsa-65 by default, because a falcon-512 key would be refused on the
// next line. secp256k1 is selectable; falcon-512 is refused by name.
$pair = Keys::generateKey();

// Idempotent: the identity id is a pure function of the public key, so this
// checks the ledger first and submits nothing if the key is already onboarded.
$client = Client::onboard(
    privateKey: $pair->privateKey,
    nodes: [$ledgerNodeUrl],
    onboardContract: $onboardContractId,
    gateways: [$gatewayUrl],
);

// Or act for an identity that already exists:
$client = Client::create(
    identity: $myIdentity,
    privateKey: $pair->privateKey,  // ml-dsa-65 or secp256k1
    nodes: [$ledgerNodeUrl],        // where a signed transaction goes
    transferContract: $transferContractId,
    gateways: [$gatewayUrl],        // where every read goes
    apiBaseUrl: $scannerUrl,        // the second base URL - invoices, wallets, webhooks
    tokenRegistryStream: $registryStreamId,
    swapContract: $swapContractId,
);

$result = $client->send('niles', 'TSC9KBw...', '1.5');

if ($result->settled) {
    echo "sent: {$result->umid}\n";
} elseif ($result->held) {
    // Over the key's co-sign threshold. NO MONEY HAS MOVED.
    echo "held for a co-signature — approval needed\n";
}
```

`send()` returns a `SendResult` rather than a umid because **a send can
succeed without moving money**: over the signing key's co-sign threshold the
ledger records a proposal instead of executing, and nothing is thrown either
way. Treating "no exception" as "money moved" reports a payment that has not
happened.

## The repeat-payment guard: `ref` and `repeat`

`send()` and `transferOnLedger()` both take an optional `?string $ref` and
`bool $repeat`. The contract refuses an identical payment (same sender,
asset, raw amount, recipient and `ref`) sent again within 10 minutes:

```php
try {
    $client->send('niles', $other, '1.5', ref: 'invoice-42');
} catch (\Varnir\VarnirException $e) {
    if ($e->errorCode === \Varnir\ErrorCode::RepeatPayment) {
        echo "already sent as {$e->priorUmid} at {$e->priorAt}\n";
    }
}
```

* `ref` distinguishes an otherwise-identical payment — two sends that differ
  only in `ref` are not a repeat. Any key may set it. Outside 1-256
  characters it throws `VarnirException` with `ErrorCode::Validation`
  **before any request is made** — no network call, no signature.
* `repeat: true` deliberately resends an identical payment made in the last
  10 minutes. Only the stake-100 **owner** key may set it; any other key gets
  `ErrorCode::NotOwner` (`"Repeat override needs the owner key"`).
* On the wire, `ref` then `repeat` are appended to `$i.owner` after every
  other field, and `repeat` is written only when `true` — a caller that sets
  neither signs exactly the same bytes as before.

`VarnirException` also carries `afterTransportFailure`, set on a rejection
from `Transport::submitEnvelope`'s node failover: `true` when an EARLIER
node in the same call failed at the transport level (connect error,
timeout, or an unreadable/non-JSON reply) before this rejection came back.
A non-2xx HTTP status with a parseable JSON body is still an answer, not a
transport failure — the walk never resubmits an already-rejected
transaction's bytes to another node. When `afterTransportFailure` is
`true`, an earlier node may have committed and only lost the reply, so the
rejection's outcome should be treated as unknown rather than a clean
refusal safe to edit and retry.

The flag is also `true`, with no transport failure, for an answer that does
not say whether the transaction committed: `Result not confirmed`,
`Transaction Expired`, `Transaction Exists`, `Could not check whether ...`, no
commits with no errors, or a reply with no `$summary`. `umid` is the
transaction to look up, when the answer names it, and `errors` is every
error the node gave. Check the ledger before sending again.

`retryable` on an error means the same call may be made again without checking
anything. It is true on `NODE_UNREACHABLE` from a read, or before anything was
sent. It is false when a write was submitted and nobody answered: a node may
have committed it, and calling again signs a new transaction, which can pay
twice. Check your balance or the ledger first. Three writes stay `true`,
because repeating them is safe: `onboard`, `leaveTenant`, and
`createInvoice` with a retry token (`fixedExpireAt`). An error raised after the
call claimed a wallet is never retryable and names it in `walletId`: use that
wallet, do not claim another.

## Paying as a tenant member: `tenant`

An identity that joined a tenant (in the tenant's `membership` signing mode)
can tag a ledger transfer for it, with no tenant gateway involved:

```php
$result = $client->transferOnLedger('niles', $other, '1.5', tenant: ['id' => $tenantMasterId]);
$result->tenant['quote'];   // ['fee' => ..., 'total' => amount + fee, (sub-tenant: 'base', 'overlay')]
$result->tenant['shardId'];
```

The SDK reads the tenant master, a sub-tenant's parent and this identity's
membership record (`tm`) **straight from the ledger nodes** (`POST /a/stream`),
from ONE node by default (`nodeReadQuorum` 1: the first node in `nodes` order
that gives a usable answer; the next is asked only when a node gives none). The
ledger re-checks the tenant, shard, fee and membership when it runs the
transfer and refuses a fee above the signed `maxFee`, so a wrong read costs a
refusal, never funds. Set `nodeReadQuorum` to 2 or more to accept a stream only
when that many nodes return the same state. It then builds the tagged transfer byte-for-byte
as the tenant gateway would, signs it with your key alone, and sends it to the
node the tenant family's label picks (rendezvous hashing over the positions in
`nodes`, so **list the nodes in the same order everywhere**: node1..node4).
The tenant fee is charged on top of the amount, in the same asset.

* No gateway is contacted for the reads unless you build the client with
  `nodeReadGatewayFallback: true`, which re-reads a stream that reached no
  quorum through the gateways once.
* Refused before anything is signed: `TENANT_NOT_MEMBER` (no record, or a
  revoked one; no membership lease), `TENANT_NEEDS_GATEWAY` (a `live` tenant signs
  every transfer itself), `TENANT_READ_FAILED` (no node answered, or in strict mode nodes did not agree or the
  stream was not found; **never** a verdict that you are not a member),
  `NOT_FOUND`, `CONTRACT_REJECTED` (suspended), `VALIDATION`.
* Node reads go one node after another (PHP's stream layer blocks), each with
  `nodeReadTimeoutSeconds` (default 10), and send a `User-Agent`: Cloudflare
  refuses a request with none.
* `leaveTenant($tenantId = null)` clears this identity's membership record
  (needs `tenantsContract`). A ledger answer that it holds no membership record
  is `['umid' => null, 'alreadyLeft' => true]`, not an error.

## Committed but not confirmed: `OutcomeUnknown`

`send()` can throw after the transaction already committed: if the stream it
created can't be read back in time (read-after-write lag, more likely under
Activeledger v5's P2P commit), the SDK doesn't know whether it moved money or
is held for co-sign. **Never resend** on this error — confirm first:

```php
try {
    $client->send('niles', $other, '1.5', ref: 'invoice-42');
} catch (\Varnir\VarnirException $e) {
    if ($e->errorCode === \Varnir\ErrorCode::OutcomeUnknown) {
        echo "commit unknown: {$e->committedUmid}\n";
        // $e->getMessage() names the created stream to check with getTransferProposal,
        // or look $e->committedUmid up in the transaction history.
    }
}
```

See [the error taxonomy](https://docs.varnir.site/sdk/core-contract#6-error-taxonomy).

## Payout speed on an L1 withdrawal

`send()` takes an optional `$speed` for a withdrawal that goes out over the
chain: `PayoutSpeed::Economy` (out within 24 hours, the default),
`PayoutSpeed::Standard` (within an hour) or `PayoutSpeed::Instant` (straight
away, on its own). The string values `'economy'`, `'standard'` and
`'instant'` are accepted too.

```php
use Varnir\PayoutSpeed;

$result = $client->send('niles', 'TSC9KBw...', '1.5', speed: PayoutSpeed::Instant);

echo $result->speed?->value;        // 'instant'; 'economy' when omitted
var_dump($result->speedRecorded);   // true, false, or null when omitted
```

Payout speeds are not built on the network yet. Every withdrawal still goes
out immediately and is charged at the Standard rate, so for now the choice is
only recorded:

* An unknown value throws `VarnirException` with `ErrorCode::Validation`
  before anything is sent, whichever route the send would have taken.
* The speed is never signed into the `$tx`. It changes neither the umid nor
  the repeat-payment fingerprint.
* `speed` is set only on an L1 withdrawal that actually went out. A ledger
  settlement, a held transfer and a proposal carry none.
* An explicit speed is then posted to `POST /api/withdrawals/speed`, signed
  with the identity's own onboarding key. An attached `useApiKey()` key is
  not used here, because the route accepts only the onboarding key. The call
  is best-effort: one retry on a 503 or a network error, and it never throws.
  `speedRecorded` is `false` when the speed could not be stored, including
  when no `apiBaseUrl` is set. That does not mean the send failed. An
  omitted speed sends no extra request and leaves `speedRecorded` null.

## Invoices on the ledger

`createInvoice` makes the invoice on the ledger (`Varnir.Invoices`), signed
with your own owner key and sent to the nodes by the SDK. The scanner holds no
key and creates nothing: it keeps a display copy (name, description,
reference, webhook URL), sends webhooks and serves the pay page. The ledger
holds only the wallet, `network`, `token`, `amount` and the expiry, and the
ledger alone decides which payment pays it. It needs `invoicesContract` (testnet:
`Invoices::TESTNET_CONTRACT`, `6957783681f591c5c85421bc778c483d9ffbdfb6cd4e8150adf3f61a0606a32e`)
and `apiBaseUrl` (the display copy) in `Client::create()`, plus `tokenRegistryStream`
for a token and `assignOwnerContract` if it may have to claim a wallet. With no
invoices contract configured, `createInvoice` throws `VALIDATION` naming `createScannerInvoice`.

```php
$invoice = $client->createInvoice(
    name: 'Order 1042',
    amount: '25',                 // a human decimal string, scaled at the token's decimals
    chain: 'niles',
    currency: 'USDT',             // 'native', a token address, or its symbol
    reference: 'order-1042',
    callbackUrl: 'https://shop.example/hook',
);
echo $invoice->url;                       // the pay page
echo $invoice->address, $invoice->amount; // where, and what the payer pays
```

A token may be named by its symbol or its contract address. On a Tron network the address may also be in Tron's base58 form (`T...`): it is decoded (base58check, version byte `0x41`) to the hex form the token registry uses, and a bad checksum is refused. On any other chain a `T...` address is refused with `VALIDATION` before anything is signed.

Amounts are decimal **strings** (up to 30 digits raw), never floats; the arithmetic is
`Varnir\Integers`' exact digits (this build has neither bcmath nor gmp).

* **One wallet, reused.** An invoice is paid to one wallet in one asset. The
  SDK reuses a wallet you already own on `chain` (the first that is usable and
  not full), so one address carries invoice after invoice. It claims a wallet
  only when you have none, or every one was read and found unusable or full;
  `newWallet: true` always claims a fresh address (it counts towards your
  plan's wallet allowance). `walletId` names a wallet yourself. A wallet that
  cannot be read is never signed for and never replaced by a claim.
* **Same amount twice.** The ledger refuses a second open invoice for the same
  amount and asset on a wallet. By default the SDK declines it (never
  adjusted) and throws with the next free amount on the exception's
  `nextFreeAmount`. That number is computed by the SDK from an agreed read of
  the wallet, never taken from a node's refusal text, and an adjustment more
  than 50 units above the asked amount, or past 30 digits, is not followed.
  `onAmountTaken: 'next_free'` opts in to using that amount: it sets
  `$invoice->amountAdjusted`, and **the payer must pay `$invoice->amount`**,
  which differs from what you asked.
* **Agreed reads.** The pay-to address, the owner and the network of a wallet,
  and the next free amount, come from the wallet's ledger state read with
  `nodeReadQuorum` nodes agreeing, never from the gateway's wallet listing or
  a node's refusal text. That is only as strong as the quorum: the default is
  1 (one node), so set `nodeReadQuorum` to 2 or more where a lying node is a
  concern. Invoice reads never use `nodeReadGatewayFallback`. A single agreeing
  node is allowed only when `invoicesContract` is the testnet's id, or with
  `allowSingleNodeInvoiceReads: true` (only for a private dev/test ledger);
  everywhere else they need at least 2 agreeing nodes, and
  `createInvoice`/`cancelInvoice` throw `VALIDATION` with fewer than 2 `nodes`.
  Host names are never used to guess a testnet. Right after a claim on a
  lagging node the wallet is read again with backoff; if it stays invisible,
  retry with `walletId` (the exception names it).
* **Expiry.** `expiresIn` (seconds) or `expiresAt` (ms); at most 30 days on the
  ledger's clock, 30 days minus an hour by default. A wallet holds at most 20
  open invoices by default.
* **Retrying after a lost reply.** `fixedExpireAt` (ms, a few minutes ahead, at
  most 30 minutes) is the retry token and it is the invoice's expiry
  (`expiresAt` is refused with it). Pass it from the start on any call that may
  need a retry, and make it **unique per logical request** (add random
  milliseconds; a bare timestamp is not enough). If a call fails with
  `NODE_UNREACHABLE` (with a token) or `OUTCOME_UNKNOWN` the invoice may exist. Call again
  with the same arguments and mode (the same `chain` or `walletId`;
  `newWallet` is refused with a token) and the same `fixedExpireAt`: the SDK
  scans all open entries of your candidate wallets for your own invoice with
  that expiry and returns it (registered again, last write wins) instead of
  creating another. A hit at an amount that cannot be this request's (lower,
  or any other in refuse mode) is another request that reused the token:
  `VALIDATION`. A different `walletId`, `expiresIn`, mode or amount is a new
  request. A call with a token never claims a wallet: with none usable it is
  `VALIDATION` ("claim one with `createWallet()` and pass `walletId`"; a
  failure after a claim carries the id as the exception's `walletId`).
  **Transaction Exists** (not yet proven live): the same token rebuilds the
  same `create` (same token, wallet and amount: classical keys at any build, every key at Activeledger build 51103 or more; below 51103 with a post-quantum key, or when the retry picks another wallet or amount, a second invoice is possible), which the ledger refuses as `Transaction Exists`. That is never
  a `CONTRACT_REJECTED`: with the token the SDK reads the wallet again, then the
  invoice the entry's umid names (sha256 of the `$tx` bytes as sent, and of the
  whole entry as sent, for nodes below build 51103). Yours and open: returned and
  registered. Yours and paid, cancelled or expired meanwhile: `ALREADY_SETTLED`,
  with that invoice's id as the exception's `invoiceId` (a new invoice needs a new
  `fixedExpireAt`). Anything else, or no token: `OUTCOME_UNKNOWN`. **Known limit:** a node that timed out can still commit the first
  transaction until the token has passed. The fully safe recipe is to wait
  until `fixedExpireAt` has passed by 25 minutes (a node's contract run
  timeout plus 5 minutes, plus a minute for clock skew), then call with the
  same token. A token in the past runs the lookup only (nothing is signed) and
  returns the invoice found; a miss is `OUTCOME_UNKNOWN` naming the time to
  wait until, and only after that time `NOT_FOUND`, which means only "no OPEN
  invoice exists under this token": an invoice since paid, cancelled or expired
  cannot be shown by the open-invoice index. Recipe: wait until the token has
  passed + 25 min + 60 s, check `listInvoices()` (and your payments), and create
  again with a new token only if no invoice for that order exists. Without a token there is no lookup, and a refusal that
  follows a node that timed out is `OUTCOME_UNKNOWN` (check `listInvoices()`
  and the wallet). So is a call without a token where every node failed to
  answer: it is NOT a retryable `NODE_UNREACHABLE` (a blind retry in `next_free`
  mode would create a duplicate at +1); do not retry blindly, and pass
  `fixedExpireAt` from the start if you may retry. A past token with a short
  `expiresIn` still runs the lookup. The invoice's token address and decimals
  come from the token registry read from the agreeing ledger nodes (never the
  gateway): an unreadable registry is a retryable `NODE_UNREACHABLE` (an agreed absence is
  `VALIDATION`) and nothing
  is signed; a disabled token or an ambiguous symbol is refused (give the
  address).
* **Display copy.** If the scanner refuses it (a reference already in use) the
  invoice still exists and is payable: you get it back with
  `$invoice->registered === false` and `$invoice->registrationError`; fix it
  and call `registerInvoice($invoice->id, name: ..., reference: ...)`. Never
  create it again.
* **Cancel.** `cancelInvoice($invoice->id)` builds, signs and sends the ledger
  `cancel`; the amount is free again at once. `NOT_FOUND` (only when the nodes
  agree there is no such invoice), `NOT_OWNER` and `ALREADY_SETTLED` are
  answered before anything is signed.
* **Pay.** `payInvoice($invoiceId)` pays an open hub or tenancy invoice from your ledger
  balance (`Varnir.CryptoTransfer` `payinvoice`, one transaction, no L1 transfer;
  needs `transferContract`); it refuses before signing what cannot be paid. The
  ledger switch is off, so it is not yet proven live.
* **Keys.** Only your own owner key (stake 100) may create or cancel an
  invoice on the ledger; a scoped `offledger` key with `invoices:create`
  cannot (`NOT_OWNER`).
* **Deposit minimum** (not yet proven live). An invoice is paid by one deposit
  of the exact amount, and a deposit below its asset's deposit minimum is never
  registered, so `createInvoice` refuses an amount below it with `VALIDATION`
  ("The minimum payment on Tron Nile is 0.1 TRX. ...") before a wallet is listed or claimed and before anything is signed (a named wallet id and the token registry are read first). The figures are the published defaults of
  `@varnir/network-codes` (`Invoices::NATIVE_DEPOSIT_MINIMUMS`, the testnet rows
  `Invoices::TESTNET_NATIVE_DEPOSIT_MINIMUMS` on a network the registry marks
  testnet, and one whole unit of USDT, Tether, USDC or VUSDC at the token's own
  decimals); a gateway's own override is server config this client cannot see.
  Bitcoin, Solana and any other token are not gated.
* **Nothing was signed** is said only where it is true: an error raised after a
  signed `create` was refused (no other usable wallet, an unreadable wallet, a
  claimed wallet not visible yet, a next amount over 30 digits) says "Every create
  this call signed was refused, so nothing was committed." instead.
* **Member-signed tenancy invoices** (not yet proven live). A tenancy member
  (an unexpired membership record on its identity) whose tenancy is in
  membership signing and allows member-signed invoices (`invoiceFee.memberSigned: true`) gets a tenancy
  invoice signed by its own key alone: the tag `owner.tenant` with the fee terms
  that apply now (`Invoices::termsFor`), its shard as an unsigned `$o.tenant`,
  `$r.tenant`, `$expire` within the hour, sent to the tenancy family's entry
  node; `$invoice->tenant` carries the tenancy, shard and fees. The ledger checks
  the terms and the membership again. The membership and terms are read before
  any wallet is claimed (with `fixedExpireAt` only after the retry lookup
  missed, so a retry finds its first invoice whatever the rule says now). A
  wallet with its own tenancy's deposit fee can take it; another tenancy's
  cannot. Any other member (a tenancy that approves each invoice, live signing,
  an older record that names no tenancy) gets `VALIDATION` before anything is
  signed (the tenancy does not allow member-signed invoices; every invoice is
  member-signed, there is no gateway path); the ledger's own refusal of one is
  `CONTRACT_REJECTED` in the same words. A revoked membership is `TENANT_NOT_MEMBER` (there is no
  membership lease); a sub-tenancy or an asset the tenancy does not
  invoice is `VALIDATION`.
* `listInvoices`, `getInvoice` and the webhook helpers are unchanged.

### The scanner-only fallback

`createScannerInvoice` is the old `POST /api/invoices` path (what `createInvoice`
was before this release): a row in the scanner's database, nothing on the
ledger. Use it only where the scanner has not switched invoices onto the
ledger, i.e. a client with no `invoicesContract`. A scanner that has switched (testnet, from 2026-11-26) answers it
`INVOICE_ON_LEDGER`. It is explicit rather than an automatic fallback so a
deployment never drifts back to scanner-decided payments unnoticed.

### A new wallet for each scanner-only invoice

A scanner-only invoice can get a new wallet of its own on each chain instead of
using wallets you already have. Nobody has paid into these before, so a payment
into one can only be for this invoice, and two open invoices for the same
amount never get mixed up. A native-coin invoice takes one chain; USDT can
take several. The new wallets are yours to keep and count towards your
plan's wallet allowance, even if the invoice is then refused.

```php
$invoice = $client->createScannerInvoice([], 'Order 1043', '25', 'USDT',
    newWallets: ['chains' => ['sep', 'niles']]);   // 'keyMethod' => 'standard'
foreach ($invoice['wallets'] as $w) {
    echo "{$w->chain} {$w->address}\n";           // where the payer sends
}
```

## Verifying webhooks

A webhook receiver needs only the signing secret from
`getWebhookSettings()`. It does not need a client. Verify the **raw** body,
exactly as received, before you parse the JSON:

```php
use Varnir\Webhooks;

$raw = file_get_contents('php://input');
if (!Webhooks::verifyRequest($secret, $raw, getallheaders())) {
    http_response_code(401);   // not from Varnir, or stale
    exit;
}
$event = json_decode($raw, true);
```

`verifyRequest()` reads `X-Varnir-Timestamp` and `X-Varnir-Signature`
case-insensitively. It accepts a `getallheaders()` array, `$_SERVER`, a
PSR-7 `getHeaders()` array or a PSR-7 request. A header sent twice counts as
missing. `Webhooks::verifySignature($secret, $body, $timestamp, $signature)`
takes the two values directly. Both return `false` rather than throw when:

* the signature does not start with `v1=`,
* the timestamp is not whole unix seconds,
* the timestamp is more than `Webhooks::TOLERANCE_SECONDS` (300) from your
  clock in either direction,
* or the HMAC-SHA256 does not match.

The comparison is constant-time.

## What is here

| | |
|---|---|
| Amounts | `toRaw` / `fromRaw`, string arithmetic only |
| Networks | aliases, ledger codes, native decimals, gas reserve |
| Keys | generation, phrase recovery, type detection, on-wire form, the Varnir identity hash |
| Errors | the full stable code taxonomy, with classification, including `REPEAT_PAYMENT` |
| Transactions | every `$tx` shape, byte-identical to the reference |
| Signing | delegated, dispatching on the key's own tag |
| Transport | gateway failover, and the commit-decides submission rule |
| Client | onboard, the ledger reads, send, transfer, key changes |
| Exchange | orders, fills, matches, cancels, market orders, atomic swaps |
| Proposals | read, confirm and void a held treasury transfer |
| Wallets | list, claim and assign, L1 balances, deposit status |
| Commerce | invoices and webhooks, over the signed `X-Varnir-*` headers; `Webhooks` verifies a delivery with only the secret |

**Two base URLs, not one.** The *gateway* is a list of interchangeable
minigate nodes walked until one answers; the *API* is scanner-web, a single
origin under `/api/`. Its invoice and webhook routes, reads included, carry
`X-Varnir-*` headers signed over a **fixed route tag**, never one derived from
the URL — that is what stops a signature being replayed against another route.
`listInvoices` (and `getInvoice`, which filters it) is signed because identity
ids are public: the key must be the identity's own or an attached key granted
`invoices:create`.
A client built without `apiBaseUrl` refuses those methods by name.

**Deployment ids are options, never constants.** The contract ids and the
token registry stream are passed in, and the method that needs one refuses
with the option to set. A hardcoded registry id would have any other
deployment silently reading the wrong registry: wrong decimals, wrong symbols,
on the money path.

**Recovery is upstream's derivation only**, for both key types.
`Keys::deriveKeyPairFromPhrase()` carries no KDF of its own and takes whatever
upstream's construction is per type — `HKDF-SHA512` with the info string
`activeledger-seed-v1:ml-dsa-65` for post-quantum, and the ordinary BIP-32
master scalar (`HMAC-SHA512("Bitcoin seed", …)`) for secp256k1. Two
constructions, not one: secp phrases predate the post-quantum types, so
`activeledger-seed-v1` is not involved on that path. The secp result is gated
against Activeledger's **Go** SDK, not against this port alone.

Varnir's own two older schemes are gone — HKDF-SHA256 with info
`varnir/pq-keygen/v1:<type>`, and the secp BIP-44 child at `m/44'/1'/0'/0/0`.
Each gives a **different identity for the same twelve words**, with nothing
thrown either way, so an identity created under either cannot be recovered
here and no legacy reader was kept. There is no phrase *generator* in any
Varnir SDK: recovery only.

## Parity with the TypeScript reference

New `Client::create()` options: `recoveryContract`, `tenantsContract`,
`plansContract` and `plansConfig`. Each method that needs one refuses by name.

- **Order proposals:** `placeOrder`, `proposeOrder`, `getOrderProposal`,
  `listPendingOrderApprovals`, `approveOrder`, `voidOrderProposal`,
  `releaseOrderHold`. `placeOrder` returns a `PlacedOrder` (`status` is
  `posted` or `awaiting_approval`).
- **New-recipient withdrawal holds:** `SendResult::$hold`, `getTransferHold`,
  `speedUpTransfer`, `cancelHeldTransfer`, `getWithdrawalHoldSetting`,
  `setWithdrawalHold`, `learnKnownAddresses`, `waitForTransfer` (refuses a
  held payment with `WITHDRAWAL_HELD` instead of polling for a day).
- **Wallet check:** `checkWallet`, `quoteWalletCheck`, `listWalletChecks`,
  `getWalletCheck`, `shareWalletCheck`, `revokeWalletCheckShare`. Results are
  arrays with the reference's field names; failures are `WalletCheckException`
  (one class, `errorCode` plus `retry`, `ref`, `serverCode`...). Cancel with
  the `isCancelled` callable (`WalletCheckCancelled`).
- **Social recovery with guardian identities** (Varnir.Recovery, `identity-v1`):
  `setupRecovery`, `updateRecovery` (`revert: true` drops a staged change),
  `disableRecovery`, `cancelRecovery`, `acknowledgeGuardian`, `getRecoveryBond`,
  `bondRecovery`, `releaseRecoveryBond`, `Client::startRecovery` (with the payer;
  returns the client for the record and the umid), `approveRecovery`,
  `finalizeRecovery`, `expireRecovery`,
  `getRecovery`, `getRecoveryConfig`, `Client::recoveryIds`. The inputs and
  helpers are static on `SocialRecovery` (`effectiveConfig`,
  `acknowledgedGuardians`, `isProtected`, `epochOf`, `bondSplit`, `refusal`).
  Sends go to the ledger `nodes` only; reads need 2 agreeing nodes
  (`allowSingleNodeRecoveryReads` is for a private dev/test ledger) and throw
  `NODE_UNREACHABLE`, never "no recovery". The old emailed-code recovery is
  gone.
- **Helpers:** `SignedMessage` (sign/verify with the Varnir prefix),
  `AddressLookalike`, `PayoutStatus`, `PlanLimits`, `MarketsAccess`,
  `TenantMembership`, `Networks::advancedOfferedOn`, `OrderProposals`,
  `WithdrawalHold`.
- **Keys:** `addKey($key, role: 'offledger'|'proposer'|'verifier'|'dual'|'readonly',
  scopes:, policy:, approvalThreshold:, expire:)`.
- **`getBalances()`** now returns `list<VarnirBalance>` (per token, with
  `reserved`, `available`, `held`), not the identity stream; use
  `getIdentityStream()` for that.
- **`watchPendingApprovals($onPending)`** returns a `PendingApprovalWatcher`:
  PHP has no event loop, so call `run()` (blocking) or `poll()` yourself.

Not here: Falcon-512 signing (see above). Signed-message signatures from
OpenSSL use a random nonce, so they verify but are not byte-equal to the
reference's.

### Where methods run

`listTransactions` is served by any gateway and does **not** need the
centralized scanner: the gateway answers from the scanner's D1 activity feed
when it can reach it, and from its own rolling ~7-day cache otherwise.
Balances, transfers, deposits and the order book are gateway answers too.
Only the scanner's API origin is a hard dependency — invoices, webhooks and
`listWallets` are signed `X-Varnir-*` calls to it, with no gateway
fallback. The full picture is
[docs.varnir.site/sdk/backends](https://docs.varnir.site/sdk/backends).

## Three things to get right

**Amounts are strings, and PHP makes this sharper than most.** Its integers
are 64-bit, so an 18-decimal amount overflows silently into a float. The
arithmetic here is string-based for that reason, not out of caution. Excess
precision is an error rather than truncation — truncating moves a different
amount than the caller wrote.

**Field order is the contract.** Transactions are built with upstream's
`JsonObject`, whose `set()` preserves insertion order. A PHP associative array
would have worked for ordering, and that is exactly the trap: it looks ordered
right up until someone merges, filters or re-encodes it. `$expire` is appended
**last**; `onboard` and key-change omit `$entry` **entirely**; an unsupplied
optional field is **absent**, never present-and-empty.

**`$sigs` is base64, and keyed by stream id** — never by the `$i` object key,
which fails with `Input Signature Incorrect`. Onboard is the one exception,
using the literal `"otk"` because no identity exists yet to key by. Upstream's
`sign()` returns raw DER; the base64 is applied in `Signing::signPayload`,
which is where this port had it wrong — raw bytes inside a JSON string, an
unparseable envelope, and sign/verify agreeing with each other the whole time.
The shared signing vectors now verify here, which is what catches that class
of bug.

## Bitcoin addresses

Check a Bitcoin address before paying it. Networks are `btc`, `btc-testnet4` and `btc-regtest`; anything else, an address for the other network, a bad checksum or a witness version we do not pay is refused with `VALIDATION`. Bech32 comes back lower-case. Amounts need nothing new: Bitcoin is 8 decimal places, so `"0.0001"` is `"10000"` satoshis, and `send()` returns the ledger `umid` as on every chain (core contract section 5.1). `send()` itself refuses a destination that is not valid for the requested network (EVM with its EIP-55 checksum, Tron, Bitcoin) with `VALIDATION`, before the Varnir-known lookup and before anything is signed (section 5.2). The cases are generated from the TypeScript reference.

```php
Bitcoin::isValid('btc-testnet4', 'tb1qw508d6qejxtdg4y5r3zarvary0c5xw7kxpjzsx');  // true
Bitcoin::normalise('btc-testnet4', 'TB1QW508D6QEJXTDG4Y5R3ZARVARY0C5XW7KXPJZSX');  // lower-case
Networks::family('btc-testnet4');  // 'bitcoin', even while the network is disabled
```

## Build and test

```bash
composer install
composer test        # the `test` script: phpunit
```

There is no build step. The tests read the shared golden vectors, generated from the TypeScript
reference client, so this SDK is pinned to the same bytes, amounts and error
codes as every other Varnir SDK. They are read from `tests/vectors/`.

## Related docs

- [SDK core contract][core]: the language-agnostic spec every port implements
- [PHP guide](https://docs.varnir.site/sdk/php): the public guide for this SDK
- [SDK overview and backends](https://docs.varnir.site/sdk/backends)
- [`CHANGELOG.md`](CHANGELOG.md)

## Licence

Licensed under the MIT licence; see [`LICENSE`](LICENSE).

[ts]: https://www.npmjs.com/package/@varnir/chain-client
[py]: https://docs.varnir.site/sdk/python
[net]: https://docs.varnir.site/sdk/dotnet
[jvm]: https://docs.varnir.site/sdk/kotlin
[go]: https://docs.varnir.site/sdk/go
[core]: https://docs.varnir.site/sdk/core-contract
[alphp]: https://github.com/activeledger/SDK-PHP
[rust]: https://docs.varnir.site/sdk/rust
[dart]: https://docs.varnir.site/sdk/dart
[swift]: https://docs.varnir.site/sdk/swift

## Tenancy members: the shard and the optional fee cap

When this identity's own membership record names a tenancy that is live, not
stopped, signs in `membership` mode and still counts it a member (the ledger's
own rule), `transferOnLedger` and `send` name that tenancy's one valid shard for it, so the ledger
can take the tenancy's fee in the same transaction. Anyone else (no record, a
record without the tenancy id, a revoked membership, a stopped or `live`
tenancy) sends exactly as before. A tenancy you name yourself (`tenant: ['id' => ...]`) works
as before.

The fee cap `maxTenantFee` is **optional and highly recommended**: pass the fee you
showed the user, in the asset's smallest unit.

- No cap: the send processes, unless the fee is above 3% of the amount or the
  tenancy raised its fee a few minutes ago (then it is refused until a cap is
  signed).
- Fee at or below the cap: the send processes.
- Fee above the cap: the send fails. A cap below the fee the SDK quotes is
  refused before anything is signed.

While the ledger's tag-free fee switch is off, a send the SDK tagged on its own
that the ledger refuses only for that reason is sent once more untagged, as
before (never after a transport failure, when the first send may have
committed), and the client then sends untagged for a few minutes without
reading the tenancy (in memory only; a change in the membership record ends
it). A tenancy whose fee config the SDK cannot use is sent untagged too: the
ledger decides.
