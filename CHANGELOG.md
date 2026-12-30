# Changelog

## Unreleased

### Fixed: `addKey` refuses the identity's own owner key (2026-12-30)

Adding a key that is already attached replaces it on the ledger, so adding the owner's own key, in any role, would have
left the identity with no owner and nothing able to re-key it. It is now a `VALIDATION` error for every role, not only
when `expire` is set, and nothing is sent.

### Fixed: a write that nobody answered no longer says it is safe to call again (2026-12-29)

`NODE_UNREACHABLE` had `retryable` true for reads and writes alike. After a write, a node may have committed it and lost the reply,
and calling again signs a new transaction, so an app that trusted the flag could pay twice. The code is the same, but
`retryable` is now false when a transaction, an order or a scanner invoice was sent and nobody answered. **If you retry on
`retryable`, check your balance or the ledger before you send a write again.**

- Still true: reads, failures before anything was sent, `onboard`, `leaveTenant`, and `createInvoice` with a retry token
  (`fixedExpireAt`). Repeating those is safe.
- An error raised after the call claimed a wallet is never retryable, and `walletId` names the wallet. Use it: the same call
  again claims another. This now covers `createScannerInvoice` with new wallets and `createWallet`.
- `postOrder`: when none accepts and any gateway does not answer, the error is `NODE_UNREACHABLE`, `retryable` false, because
  that gateway may have booked the order. It was `CONTRACT_REJECTED`, `PLAN_LIMIT` or `TREASURY_GATED`, which are now only for
  an order that every gateway refused. A gateway's error page no longer counts as an accepted order.
  - The message says that the order may be resting and to check your open orders first. The refusal of another gateway, `PLAN_LIMIT` or `TREASURY_GATED`, is its `getPrevious()`.
- `placeOrder`: when one gateway asks for approval and another does not answer, the same signed order is raised for approval, as when all of
  them ask. If the proposal is refused, you get the `postOrder` error, because the order may still be resting.
- `fillOrder`: when the ledger accepts the fill but returns no transaction id, the error is `OUTCOME_UNKNOWN`. It was
  an empty id.

### Fixed: `marketOrder` could fill a second order after a lost reply (2026-12-29)

If a node took the fill and its reply was lost, the next node can refuse the same fill as already filled. `marketOrder`
read that as someone else's fill and filled the next order too, so the buyer could pay twice. It now stops with that
`VarnirException`, `afterTransportFailure` set to `true`. **Check your balance or the ledger before you try again.** A clean "already
filled" still moves on to the next order.

### Fixed: answers that do not say a transaction failed are now an unknown outcome (2026-12-29)

`Transport::submitEnvelope`, and every client method that sends through it, now gives a `VarnirException` with
`afterTransportFailure` set to true for these answers. They looked like clean refusals, so an app could send a payment twice.

- `Result not confirmed, check <umid> before sending this transaction again`, which a coming Activeledger release adds as the
  last error. Every error is read now, not only the first.
- `Transaction Expired`: a node can answer it after an attempt that committed.
- `Transaction Exists` and `Could not check whether <umid> was already accepted`: the same bytes were accepted before, or the
  node could not tell.
- No commits and no errors, or a reply with no `$summary` (an HTTP 500 `{error}`).

`umid` is the transaction to look up when the answer names one, and `errors` is every error the node gave. When an
answer is undecided, the message is the undecided error, and the code follows it. The SDK never sends the transaction again
after such an answer. **Check the ledger before you do:** not finding the umid does not prove that nothing committed.

A reply that is JSON but not an object (`null`, a number) is an answer now. It was read as no answer, and the same bytes went to
the next node.

### Changed: the bundled network registry (2026-12-29)

`src/networks.json` is regenerated from `@varnir/network-codes`. Base Sepolia: `https://base-sepolia.drpc.org` (slow and
rate-limited) is dropped from `publicRpcUrls`.

### Changed: `activeledger/sdk` `^2.6` (2026-12-26)

Up from `^2.4`. Canonical JSON is stricter: an integer that would not keep its value as a JavaScript number (past
2^53, unless a double holds it exactly) is refused before signing. Send such a value as a string; every amount this
SDK takes already is one.

### Removed (breaking): a guardian's withdraw is no longer offered (2026-12-07)

`withdrawRecoveryApproval` and the `SocialRecovery::withdrawInput` builder are removed from the public surface (port of the chain-client change). Varnir.Recovery keeps its
`withdraw` entry unchanged; the SDK just does not offer it. The owner's cancel stays the way to stop a recovery.

### Changed (breaking): invoice creation never sends a tenancy member to a gateway (2026-12-06)

Breaking for a caller that matched on the code: on invoice CREATION, `TENANT_NEEDS_GATEWAY` becomes `ErrorCode::Validation` (refused
before signing: a tenancy that does not allow member-signed invoices) or `ErrorCode::ContractRejected` (the ledger's own refusal). A ledger
refusal that only says the identity "belongs to a tenancy" (a hub create the ledger counts as a member's) is a generic
`ErrorCode::ContractRejected`: "The ledger counts this identity as a tenancy member, so it refused the invoice: try again."

Port of the chain-client change. Every invoice is created on the ledger and signed by the member alone; the tenancy
gateway's `/v1/prepare-invoice` and `/v1/submit-invoice` are gone, so no invoice error points at them any more.

- A member whose tenancy does not allow member-signed invoices (no `memberSigned`, `live` signing, or an older
  membership record that names no tenancy) is `ErrorCode::Validation` before anything is signed, not `TENANT_NEEDS_GATEWAY`: "this
  tenancy does not allow member-signed invoices".
- The ledger's own refusal of a member's create for that reason ("this tenancy approves each invoice" or "needs a live tenancy key's signature") is `ErrorCode::ContractRejected`, in the same words.
- `TENANT_NEEDS_GATEWAY` is unchanged for a `live` tenancy's transfers, withdrawals and invoice payments.

### Changed: social recovery with guardian identities (breaking)

Port of chain-client `recovery.ts` and the VarnirClient recovery methods (contract Varnir.Recovery 1.0.178, scheme
`identity-v1`). Not proven live from PHP.

- Removed, no back-compat: the emailed-code recovery (`setupRecovery`/`updateRecovery` guardian `{id, email}` lists and
  `$ownerEmail`, `submitRecoveryCodes`, `resendRecoveryCode`, and the gateway reads that returned null on a failed
  read).
- `setupRecovery(array $guardians, int $threshold)` / `updateRecovery(?array $guardians, ?int $threshold, bool $revert)`
  take guardian identity ids, checked before signing: 3 to 10 distinct 64-hex ids, not the owner, threshold 2 to
  count-1.
- New: `acknowledgeGuardian`, `getRecoveryBond`, `bondRecovery`, `releaseRecoveryBond`, `approveRecovery`,
  `withdrawRecoveryApproval`; `Client::startRecovery` names the payer (never the target) and returns the umid. Bond
  bounds 10,000 to 100,000 credits are checked client-side.
- Every recovery transaction is sent straight to the ledger `nodes`. Reads (`getRecoveryConfig`, `getRecovery`, the
  record behind approve/withdraw/finalize/expire, the owner config behind acknowledge) need 2 agreeing ledger nodes,
  never the gateway (new `Client::create()` option `allowSingleNodeRecoveryReads` lowers it, for a private dev/test
  ledger only); an unreadable or disputed read is `NODE_UNREACHABLE` (retryable), never null. `getRecoveryBond` takes
  the answer of more than half of the nodes.
- New `SocialRecovery`: the constants, every entry's input, `txBody`, `effectiveConfig`, `acknowledgedGuardians`,
  `isProtected`, `epochOf`, `bondSplit`, `refusal` / `refusalOf` (`REFUSALS`).
- Pinned to the reference by `sdk-python/tests/vectors/recovery-guardian.json` (`tests/RecoveryVectorsTest.php`).

## 0.10.0 - 2026-12-04

Version 0.10.0 in this changelog and the release tag (`composer.json` carries no version). A GitHub-only release: tag `sdk-php-v0.10.0`; nothing is on Packagist. It covers everything since 0.9.0. The tag-free tenancy fee switch (`tenantFeeFromIdentity`) is OFF on testnet on 2026-12-04, so the tag-free withdrawal (W2), the fee bounds that use it and M-B on invoice payments change what this SDK signs only once it is switched ON; with it OFF a member's payment ends as before (a self-added tag the ledger refuses as switched off is sent once more untagged; an M-B payment is refused before signing). None of it is proven live yet.

### Changed: member invoice payments from policy keys and over approval thresholds (M-B, 2026-12-04)

Port of the chain-client change. Not yet proven
live; the tag-free switch is OFF on testnet.

- `payInvoice()`: a tenancy member's TAGGED payment from a key with a spending policy, or one that needs co-sign or
  treasury approval, is no longer refused before signing once tag-free tenancy fees are on (`readTagFreeFeesOn()`,
  read fresh just before signing; any failure reads OFF). The ledger enforces the policy and raises the approval with
  the payer's tenancy fee in escrow (`TransferProposal::$tenantFee`). Switch OFF: refused exactly as before. An
  untagged payment of a tenancy invoice that needs approval is still refused. The owner key's direct payment never
  reads the switch.
- `Invoices::payApprovalProblem(..., bool $tagFreeOn = false)`: new trailing parameter, as chain-client's `o.tagFreeOn`.
- New `Client::readTagFreeFeesOn(bool $fresh = false)` and `TagFreeSwitch` (`readOnFromNodes`, `clearCache`), ported
  from chain-client `tag-free-switch.ts`: ON only when more than half of the configured ledger nodes serve
  `<CryptoTransfer id>:data` with `tenantFeeFromIdentity.enabled` exactly `true`; cached 2 minutes (a read no node
  answered, 30 s); never throws.
- `TransferProposal::$invoice` (`['id' => ..., 'wallet' => ...]`): what an invoice-payment proposal pays, as stored.
- `confirmTransfer()` confirms an invoice-payment proposal: it names `$o.to`, the escrow shard (`$o.tenant`),
  `$o.invoice`, `$o.wallet` and, for a tenancy invoice, the creator's shard (`$o.invoiceTenant`, from the agreed node
  read at the confirm). One that records no invoice or recipient is refused before signing (VALIDATION).
- Shared vectors `pay-invoice-mb.json` copied by `copy-vectors.sh` and driven by `PayInvoiceMbVectorsTest`.

### Added: tag-free withdrawal (W2) and the tenancy fee quote (2026-12-03)

- An L1 withdrawal by a member of a tenancy (the same `TenantTag::identityTenancy` rule a ledger transfer tags by)
  names its shard unsigned in `$o.tenant` with the fee bound `$i.owner.tenant = {version[, parentVersion][, maxFee]}`:
  no `id`, no `$r.tenant`, `$r.parent` for a sub-tenancy (`TenantTag::buildMemberWithdrawal`, ported from chain-client
  `buildMemberWithdrawal`). It enters at the tenant family's node, the advisory balance check counts
  amount + fee, and `SendResult::$tenant` reports the shard and quote. The same switch-off rules as a transfer: refused
  because tag-free fees are off, it is sent once more plain and remembered for 5 minutes (the memory applies with a cap
  too: the capped withdrawal names no id); a remembered plain withdrawal refused "name its shard" clears the memory and
  is rebuilt with the shard once, in the same call.
- `send(maxTenantFee: ...)` now also caps an L1 withdrawal's tenancy `withdrawal` fee (below the quote: VALIDATION,
  nothing signed) on every route that reaches L1.
- `Client::quoteTenantFee($amountRaw)` returns `{tenantId, shardId, transfer, withdrawal}` or null for a hub sender;
  reads only, signs nothing. New pure function `TenantTag::quoteMemberFee`.
- The regenerated `requests.json` and `results.json` (the own-stream read, `POST /a/stream`, before the order-book read
  of an L1 withdrawal) now pass.

### Added: tag-free tenancy fees, client side (2026-11-30)

- An on-ledger transfer with no named tenancy now reads this identity's own stream and, for a member of a live tenancy
  in `membership` signing (the ledger's `tenantOfIdentity` rule: `tm.m`, the hash, not revoked, not stopped, a sub's
  parent not stopped), names its one valid shard.
  Anyone else sends exactly as before. With the optional, highly recommended fee cap (`maxTenantFee`) the transfer is the
  tagged form with the cap as `maxFee` (and `$r.tenant` while the shard copies are not all current, M3); a cap below
  the quoted fee is refused before signing. With no cap it is the tag-free form (`{version[, parentVersion]}`, no id,
  no bound; the ledger refuses a fee above 3% of the amount). A self-added tag the ledger refuses only because tag-free fees are off
  (a shard named without an id, a co-sign raise, a spending-policy key, a shard out of credits) is sent once more
  untagged. New pure functions mirror the reference: `TenantTag::membershipTenancyId`, `identityTenancy`, `isSwitchOffTagRefusal`, `proposalEscrowShard`, `feeBoundShape`.
- R2: confirming a co-sign proposal whose tenancy fee is held in escrow (`tenantFee.state` "held") names that shard as
  `$o.tenant`; the proposal carries it (`TransferProposal::$tenantFeeShard`).
- Vectors: `tenant-tag.json` gains `identityTenancy` (28), `switchOffRefusals` (8), `escrowShards` (7) and
  `feeShapes` (13).
- Review follow-ups: a switch-off refusal that arrives after a transport failure is never retried untagged (the first
  send may have committed); after a switch-off retry the client sends untagged for 5 minutes without reading the
  tenancy (in memory, per client, never persisted; a change in the membership record ends it; an untagged send under that memory refused "name its shard", the switch now on, clears it and is sent once more, tagged, in the same call, and when that fresh read finds no usable tenancy the refusal is thrown with no second send, in every port alike; a send with a fee cap skips the memory, since the capped form names the tenancy id and the ledger accepts it with the switch off); a tenancy whose fee
  config the builder cannot use is sent untagged (the ledger decides) instead of blocking the send. `requests.json` and
  `results.json` are regenerated with the own-stream node read (`POST /a/stream`), which every harness now answers.

### Changed: no membership lease (2026-11-30)

- A tenancy membership has no lease any more (testnet contracts 1.0.168). The client no longer reads `tm.expires`: a member is judged on the record's hash and the
  tenancy's `revokedBefore` only, for a tagged transfer, a member-signed invoice, and paying an invoice as a member.
  A record past `expires` is still a member (it used to be refused with `TENANT_MEMBERSHIP_EXPIRED` or paid untagged).
  `TENANT_MEMBERSHIP_EXPIRED` is kept but no longer raised. The shared `tenant-tag.json` and
  `pay-invoice-tenancy.json` vectors gained the lease-less cases. The client assumes the lease-less ledger contracts that testnet runs.

### Added: `payInvoice` pays tenancy invoices, and pays as a tenancy member (not yet proven live)

- `payInvoice($invoiceId, $fixedExpireAt = null, $tenant = null, $asMember = 'allow')` now pays a **tenancy** invoice too: it names the creator's shard as `$o.invoiceTenant`, worked out as the contract proves it (`InvoiceTenancy::creatorShard`). It is refused before signing, with the retryable `NODE_UNREACHABLE`, when that shard cannot be worked out or the tenancy cannot price the payment (no usable fee config copy, lapsed, other epoch, or no `invoice.service` credit price).
- **A tenancy member always pays tagged** (decision Q1), for hub invoices too. The tag is added automatically for a member of the invoice's own tenancy; a member of another tenancy or a sub-tenancy must pass `tenant: ['id' => $masterId]`, else `VALIDATION`. A revoked membership pays untagged; a suspended tenancy is `CONTRACT_REJECTED` ("Nothing was signed"). A tenancy that signs every transfer itself is `TENANT_NEEDS_GATEWAY`. A payment that names a tenancy and would need a co-signer's or the treasury's approval, or a tagged one from a key with a spending policy, is `VALIDATION`. `asMember: 'refuse'` is for a surface that cannot name a tenancy.
- `VarnirInvoicePayment` gains `serviceFee` (about the most the invoice's tenancy takes), `payerFee` (the member's own fee `t`) and `shardIds`.
- New pure helpers: `Invoices::memberPayTx`, `payPayerTenancy`, `payMemberHereProblem`, `payApprovalProblem`, `quote`, and the new `InvoiceTenancy` (`tenancyOf`, `creatorShard`, `unpriceable`); `Invoices::payTx` takes `$invoiceTenant`, `payDocProblem` takes `$tenancy` and `payFundsProblem` takes `$payerFee`. Pinned by the shared `pay-invoice-tenancy.json` vectors (`copy-vectors.sh` copies it in; `PayInvoiceTenancyVectorsTest`, exact counts builds 5, docChecks 9, funds 4, payerTenancy 18, memberHere 4, approvals 18, creatorShard 8, unpriceable 12); `pay-invoice.json` (3 builds, 41 checks) is unchanged.
- Not yet proven live. The ledger switch (`payInvoice.enabled`) is off.

### Added: `payInvoice($invoiceId)` (pay an open hub invoice from a balance)

- `payInvoice($invoiceId)` builds, signs and sends a `Varnir.CryptoTransfer` `payinvoice`: the payer's ledger balance pays an open Varnir hub invoice in one transaction, no L1 transfer. Ported from `@varnir/chain-client` (`payInvoice`). It needs the `transferContract` option. The invoice, the merchant wallet's open-invoice index and the payer's balance are read from agreed ledger nodes (never a gateway) and the call is refused before signing when it cannot be paid: `NOT_FOUND`, `ALREADY_SETTLED` (not open, expired, or already paid), `VALIDATION` (your own invoice, a payment already held, a tenancy invoice: pay it on L1), `INSUFFICIENT_BALANCE`. A lost reply re-reads the invoice: paid by this identity is `ALREADY_SETTLED`, anything else `OUTCOME_UNKNOWN`. Returns `VarnirInvoicePayment` (`invoiceId`, `umid`, `held`/`hold`, `proposal`). `send()` and its routing are unchanged.
- New pure helpers `Invoices::payTx`, `payDocProblem` and `payFundsProblem`, pinned by the new shared `pay-invoice.json` vectors (`copy-vectors.sh` copies it in; `PayInvoiceVectorsTest`, exact counts 3 builds, 41 checks).
- Not yet proven live. The ledger switch (`payInvoice.enabled`) is off, so the ledger refuses a payment until it is switched on.

### Changed: open-invoice helpers keep a reserved entry

- `Invoices::openOf` / `Invoices::nextFreeAmount` keep a wallet index entry that carries `reserved` (a held `payinvoice` payment) past its expiry, and an entry without a string `invoiceId` is not taken, as `Varnir.Invoices` `openIndexOf` and `@varnir/chain-client` do. A listed entry names its hold. Five new shared `nextFree` vectors pin the rule.

### Changed: the cancel of a held invoice payment names its wallet

- `cancelHeldTransfer` names the invoice's wallet as `$o.wallet` when the hold is a held ledger payment of an invoice (`Varnir.CryptoTransfer` `payinvoice`: the hold stream's `invoice.wallet`), which the contract requires so the invoice's reservation is cleared; any other hold's cancel is unchanged. New helper `WithdrawalHold::heldInvoiceWallet`. Ported from `@varnir/chain-client`. Speed-up of such a hold is refused (next entry). Paying an invoice from a balance is not live (contract switch off). Not yet proven live.
- `speedUpTransfer` of a held ledger payment of an invoice (`Varnir.CryptoTransfer` `payinvoice`: the hold stream records `invoice`) is refused with `VALIDATION` before anything is signed or any code attempt is spent: its release needs the invoice's streams (`$o.wallet`, `$o.invoice`, and `$o.invoiceTenant` for a tenancy invoice), which this call does not name. Wait for the hold to end, or cancel it with `cancelHeldTransfer`. Any other hold's speed-up is unchanged. Not yet proven live.

### Added: ledger-invoice follow-ups

- `createInvoice`: a "Transaction Exists" refusal of a create is never `CONTRACT_REJECTED`. With `fixedExpireAt` the wallet is read again and then the invoice the entry's umid names (`Invoices::entryUmidCandidates`: sha256 of the `$tx` bytes as sent, and of the whole entry as sent below network build 51103): ours and open is returned and registered; ours and paid, cancelled or expired is `ALREADY_SETTLED` with the new `VarnirException::$invoiceId`; anything else, or no token, is `OUTCOME_UNKNOWN`. The same lookup runs after a refusal that followed a transport failure. A retry after the first invoice was paid no longer claims to make a new one (an identical rebuilt create is refused: same token, wallet and amount; classical keys at any build, every key at Activeledger build 51103 or more; below 51103 with a post-quantum key, or when the retry picks another wallet or amount, a second invoice is possible). Not yet proven live.
- `createInvoice`: member-signed tenancy invoices. A member of a tenancy in membership signing whose invoice fee rule has `memberSigned: true` signs the tenancy invoice itself (`owner.tenant` with `Invoices::termsFor`, `$o.tenant` shard, `$r.tenant`, `$expire` within the hour, sent to the tenancy's entry node); `VarnirInvoice::$tenant` carries it. Any other member is `TENANT_NEEDS_GATEWAY` before signing (the gateway path is not in this SDK). A wallet with its own tenancy's deposit fee can take it. `Invoices::createTx` takes an optional `tenant`. Not yet proven live.
- `createInvoice`: an amount below the asset's deposit minimum (the published defaults of `@varnir/network-codes` deposit-minimum.ts: `Invoices::depositMinimumProblem`) is `VALIDATION` before any read or signature. Not yet proven live.
- Wording: after a signed create was refused, an error says "Every create this call signed was refused, so nothing was committed." instead of "Nothing was signed."
- The shared `invoices-followups.json` vectors (`copy-vectors.sh` copies them; `InvoiceFollowupVectorsTest`, with exact counts) pin the two umids, the invoice terms, the member-signed create bytes and the deposit minimums. The test ledger now names a transaction by the sha256 of its `$tx` bytes and refuses a duplicate as "Transaction Exists".

### Changed (breaking): invoices are created on the ledger

- `createInvoice` now builds, signs and sends a `Varnir.Invoices` `create` locally (own owner key, the client's own `signAndSubmit`, like `send`), then registers the display copy with the scanner (`POST /api/invoices` with `ledgerInvoiceId`). Its signature changed: `createInvoice(name:, amount:, chain:, walletId:, currency:, newWallet:, keyMethod:, expiresAt:, expiresIn:, onAmountTaken:, description:, reference:, callbackUrl:, fixedExpireAt:)` returns a `VarnirInvoice` (`id, path, url, wallets, address, chain, token, amount, rawAmount, amountAdjusted, walletId, expiresAt, umid, registered, registrationError`); the old positional `createInvoice(array $walletIds, ...)` form is a `TypeError` (by design). It reuses a wallet the account already owns, declines an amount already open on the wallet and names the next free one (`VarnirException::$nextFreeAmount`; `onAmountTaken: 'next_free'` opts in to using it, with `amountAdjusted`). A tenancy member gets `TENANT_NEEDS_GATEWAY`. It needs the new `Client::create()` options `invoicesContract` (testnet `Invoices::TESTNET_CONTRACT`; a network without one: `VALIDATION`) and `apiBaseUrl`. Retry safety: `fixedExpireAt` is the retry token and the expiry, all open entries of every candidate wallet are scanned, a call with a token never claims a wallet, `OUTCOME_UNKNOWN` after a transport failure, a token in the past is lookup only.
- Added `cancelInvoice` (`Varnir.Invoices` `cancel`), `registerInvoice`, `VarnirInvoice`, `VarnirInvoiceCancel`, `VarnirException::$nextFreeAmount` and `$walletId`, and the pure helpers `Invoices::createTx`, `cancelTx`, `idOf`, `indexKey`, `token`, `nextFreeAmount`, `openOf` and `parseAmountTaken`, pinned by the new shared `invoices.json` vectors (`copy-vectors.sh` copies it in; `InvoiceVectorsTest` compares the signed bytes with the vectors' `json` strings).
- Security: the pay-to address (`$invoice->address`, `wallets`) is taken from the wallet's agreed ledger state, checked (owner, network, address equal to the listing's) before signing, never from the gateway's listing. `nextFreeAmount` is never parsed from a node's message: after a taken-amount refusal the SDK re-reads the wallet and computes it itself, accepts it only up to 50 units above the asked amount and within 30 digits (a 31-digit amount is `VALIDATION`, nothing signed). A failed read is never "not found" or "unusable" (an unreadable listed wallet never makes the call claim one). The invoice reads never use the gateway fallback and need at least 2 agreeing nodes unless `invoicesContract` is the testnet's id or `allowSingleNodeInvoiceReads` is set. A token with no `decimals` in the registry is refused (`VarnirToken::$decimalsKnown`). A wallet this call has just claimed is read again with backoff until the ledger shows it.
- **Renamed:** the old scanner-only path (`createInvoice($walletIds, ..., newWallets:)`) is now `createScannerInvoice`, for a network whose scanner has not switched invoices onto the ledger. Its body and request vector are unchanged.
- Hardening (plan section 6b): the invoice's token address and decimals are read from the token registry stream on the agreeing ledger nodes (never the gateway; unreadable is a retryable `NODE_UNREACHABLE`, nothing signed; disabled tokens, decimals outside 0 to 36 and an ambiguous symbol are refused). A `createInvoice` without `fixedExpireAt` where no node answers is `OUTCOME_UNKNOWN` (not a retryable `NODE_UNREACHABLE`: a blind retry in `next_free` mode would duplicate). A past `fixedExpireAt` with a short `expiresIn` runs the lookup instead of failing `VALIDATION`.

### Added: the tenant deposit fee

- `TenantTag::quoteDepositFee`, `TenantTag::depositFeeCharged` and `TenantTag::parseDepositFeeRule`: the tenant deposit fee on one credited amount (max(floor(amount x bps / 10000), min), plus the activation on a wallet's first credited deposit, never more than half the amount), what the ledger charges (the lower of the wallet's `depositFeeRule` snapshot and the tenant's current rule clamped to Varnir's ceiling; the snapshot only on a wallet of the rule's tenant, the activation derived from the wallet: its snapshot row has one and `depositFeeActivated` is unset; a hex token looked up in lower case; a malformed row is no row), and reading the snapshot off a wallet's state. Pinned by the shared `deposit-fee.json` vectors.

### Added: payout status "Awaiting refund" (2026-11-23)

- `PayoutStatus::of()` reads `refundAt` from its input: a payout the network refused at the gas estimate reads "Awaiting refund" (`PayoutStatus::AWAITING_REFUND_LABEL`) until its refund time, then "Failed — refunded" with the same reason; one that went through after all reads "Confirmed". Shared `core.json` vectors.

### Changed: the bundled network registry (2026-11-18)

- `src/networks.json` is regenerated from `@varnir/network-codes`. Ethereum Sepolia: `https://0xrpc.io/sep` (it stopped at the 2026-11-18 fork) is dropped from both lists; `publicRpcUrls` is now publicnode, nodies, `https://ethereum-sepolia-rpc.blockreq.com` (added), and `scanner.rpcUrls` is publicnode, `https://ethereum-sepolia-rpc.blockreq.com` (added), `https://11155111.rpc.thirdweb.com` (added). Arbitrum Sepolia and Polygon Amoy gain a third, last `scanner.rpcUrls` entry: `https://421614.rpc.thirdweb.com` and `https://80002.rpc.thirdweb.com`.

### Removed

- **Removed:** `consolidate()` (the gateway route was removed; consolidation runs inside the gateway). Its request vector is gone from `requests.json`.

### Fixed

- The client's memory of held transfers no longer grows without bound in a long-running process, as in the reference. `waitForTransfer` drops an entry when it sees the hold released, and `speedUpTransfer` (on release) and `cancelHeldTransfer` drop the one they act on; entries older than a hold lasts (24 h) are evicted on the next insert; at most 1,000 are kept, oldest first. Forgetting a hold is a direct lookup, not a scan. A hold that `waitForTransfer` sees cancelled elsewhere is still remembered (until it ages out), so a repeat `waitForTransfer` still rejects at once. No public API change.

- A recovery record whose `target` is an empty string is no record, as the reference now reads it: `getRecovery` answers `null` and the session methods raise `NotFound`, rather than signing `$o.target.$stream: ""`. Pinned by two new `results.json` cases.

- `submitRecoveryCodes`, `finalizeRecovery` and `expireRecovery` no longer read an unreadable recovery record as a missing one. A missing record stays `NotFound`; a read that failed is `NodeUnreachable`, retryable, with the read error as `getPrevious()`. `VarnirException` takes an optional `previous` for this. Nothing is signed or sent in either case. `getRecovery` itself is unchanged: it still answers `null` for any failure. Pinned by nine new `results.json` cases.
- Gateway GET reads (`Transport::get()`, so `getStream()`, `getJson()` and every read built on them) move on to the next gateway on a 5xx, as they already did on a dead connection. Before, the first gateway's 5xx body was read as the answer: the gateway's fast 503 `{error: 'Store unavailable'}` (store outage) would have made `getBalances`, `listTokens` and `listLedgerKeys` throw `NotFound` and `getTransferHold` answer "no hold". Every gateway failing is `NodeUnreachable`. A 4xx is still read as the answer. POSTs (`postJson()`, `postToAll()`) and ledger submits never move on because of a status, so nothing is sent twice. Pinned by new 503 cases in `results.json` and `tests/GatewayWalkTest.php`.

## 0.9.0 - 2026-11-12

### Added

- SDK parity wave 1: order proposals, new-recipient withdrawal holds
  (`SendResult::$hold`, `waitForTransfer`), wallet check, social recovery,
  `leaveTenant`, signed messages and the other pure helpers, `addKey` roles,
  scopes, spend policy and expiry, per-token `getBalances`, and
  `watchPendingApprovals`. New `Client::create()` options: `recoveryContract`,
  `tenantsContract`, `plansContract`, `plansConfig`. New error codes for the
  hold family, `IDENTITY_RECOVERED` and the wallet-check codes. Reads the
  shared `results.json`.

### Changed

- **BREAKING:** `getBalances()` returns `list<VarnirBalance>` (per token, with
  `reserved`, `available`, `held`) instead of the identity stream. Callers that
  read the stream from it must call `getIdentityStream()`.
- `addKey()` takes named options; the second argument (key type) is now
  optional and checked against the key. `VarnirException` is no longer final.
- The order book is read from `/book/orders` first, `/orders` when that is not
  a list. `postOrder` surfaces `PLAN_LIMIT` and `TREASURY_GATED` refusals.
  The advisory reserved guard no longer counts an approved order twice.
- `Transactions::fromArray` converts nested associative arrays inside lists.

### Changed (node reads)

- Node reads default to ONE node: `nodeReadQuorum` now defaults to 1 and
  accepts any whole number >= 1 (0 and negatives are refused with VALIDATION
  before any request). With 1, nodes are asked one at a time in `nodes` order;
  the first request names every id, later ones only the ids still unanswered;
  a node's usable answer (including "not found") is believed as sent. A node
  with no answer (transport failure, timeout, non-2xx, over the size caps, not
  a JSON array; per id: locked, no string `_rev`, uncanonicalisable) falls
  through to the next; all failing is `TENANT_READ_FAILED` ("none of the <n>
  ledger nodes gave a usable answer (...)"). `nodeReadQuorum` >= 2 is strict
  mode, unchanged. Vectors: 69 node-read cases (49 strict, 20 single-node).

### Fixed

- Node reads (`POST /a/stream`) now ask all nodes at once with curl_multi and a
  TOTAL per-node deadline (body included), instead of one after another with an
  idle timeout. `ext-curl` is now required; `Client::create` throws VALIDATION
  without it unless an `$http` client is injected. Replies nested deeper than
  512 levels, and any per-node processing failure, give that node no answer.
  `shardsSynced` refuses a JSON object as `copySynced`; the bad-tenant message
  matches the TypeScript client.

- `composer install` failed: Packagist still lists `activeledger/sdk` v2.4.0 at
  a commit that no longer exists upstream (the tag was re-cut). `composer.json`
  now reads that package straight from its GitHub repository, so v2.4.0
  resolves to the live tag.

### Added

- `transferOnLedger(..., tenant: ['id' => $tenantMasterId])`: a tenant-tagged
  transfer in the tenant's `membership` signing mode, built and sent by the SDK
  with no tenant gateway. The tenant master, a sub-tenant's parent and the
  member's `tm` are read straight from the ledger nodes (`POST /a/stream`) and
  accepted only when `nodeReadQuorum` nodes (strict mode, 2 or more; the default is now one node, see Changed) agree
  (`nodeReadGatewayFallback`, default off; `nodeReadTimeoutSeconds`). The
  transfer enters at the tenant family's node (rendezvous hashing over node
  positions, with the lock-refusal retry) and `SendResult::$tenant` carries the
  shard and the fee quote. New error codes `TENANT_NOT_MEMBER`,
  `TENANT_MEMBERSHIP_EXPIRED`, `TENANT_NEEDS_GATEWAY`, `TENANT_READ_FAILED`.
  Pinned by `tests/vectors/tenant-tag.json` (15 builder cases, 12 quorum
  cases). `leaveTenant()` is not ported yet.

- `createInvoice(..., newWallets: ['chains' => [...], 'keyMethod' => 'standard'])`
  gives an invoice its own brand-new wallets: one per distinct chain, all
  claimed and assigned in ONE AssignOwner transaction (a "Key already
  assigned" refusal is retried with fresh claims, up to three attempts), each
  waited for in the wallet index, then sent as the invoice's `walletIds` with
  `"newWallets": true` appended last. `createWallet` shares that path. Pass
  `[]` as `$walletIds` with it; giving both is refused. The created wallets
  come back under the result's `wallets` key. A native-coin invoice takes one
  chain only, refused before any wallet is created. Without `newWallets` the
  request is unchanged.

- Bitcoin Signet (`btc-signet`), beside `btc-testnet4`: the Bitcoin address
  table knows it (the same format as testnet4: `tb1...`, P2PKH 0x6f, P2SH
  0xc4; mainnet and regtest addresses are refused on it), and it is on the
  testnet chain list, from the regenerated `networks.json` and vectors.

### Changed

- `createWallet` sends `?identity=<id>` on the pool claim, so the gateway can
  refuse an account already over its plan's wallet cap. That refusal
  (`code: "plan_limit"`) now fails at once with `ErrorCode::PlanLimit` (`PLAN_LIMIT`)
  and the gateway's own message, rather than asking the next gateway.

- `send()` now checks the destination for the requested network before the
  by-address lookup and before signing, and refuses with `VALIDATION` (nothing
  is looked up, signed or sent). Inputs now refused that were passed through
  before: a mixed-case EVM address with a bad EIP-55 checksum; an address with
  surrounding whitespace; an EVM address without `0x`; a Tron address in its
  42-hex `41...` form (only the `T...` base58check form is a destination);
  an upper-case 64-hex identity id (identity ids are lower-case); an identity
  id under `settlement` `l1` (it is a ledger target, not an L1 address); an
  address of the wrong family for the network (a Tron address on an EVM
  network, an EVM address on Tron or Bitcoin, a mainnet Bitcoin address on
  testnet4); and any network whose family has no destination rules (Solana
  today), which fails closed. A send with no destination is refused too where
  the type allows it. Core contract section 5.2.

### Changed (scanner API, no SDK code change)

- `createInvoice` with a native coin (`currency: "native"`), or a token that
  is not a USD stablecoin, now needs every wallet on ONE network: wallets on
  more than one network are refused with HTTP 400 ("An invoice in a native coin
  or a non-stablecoin token accepts wallets on that coin's network only.").
  Stablecoin invoices may still span networks. The scanner also accepts a
  `currencies` list (several USD stablecoins, each payable as the full amount),
  which this SDK does not send yet.

### Added

- Arbitrum Sepolia (`'arb-sepolia'`) is in the chain table.
- Polygon Amoy (`'polygon-amoy'`) is in the chain table.
- Base Sepolia (`'base-sepolia'`, its own ledger code) is in the chain table,
  from the regenerated `networks.json`.

## 0.1.0 - 2026-09-28

### Changed

- `activeledger/sdk` `^2.3` → `^2.4`, now from Packagist. The GitHub `vcs`
  repository block is gone, and consumers no longer need to repeat it.

### Fixed

- **A co-sign proposal behind a lagging read.** `send` / `transferOnLedger`
  decided "held or sent" by reading the streams the transaction created, and a
  not-found read meant "not a proposal". Under Activeledger v5's P2P commit the
  gateway can read a node that has not written the commit yet, so a held
  transfer was reported as sent. Every created stream is now re-read with
  backoff (six reads over ~7.75 s), pinned by the generated `readback.json`
  vectors. If one never appears, the call raises the new `OUTCOME_UNKNOWN` error
  code carrying the committed umid: the transaction committed and must not be
  resent.

- **`confirmTransfer` on a held on-ledger transfer.** The confirm named no recipient, so
  the contract had nobody to credit and the confirm failed in commit (engine
  1301). It now names the proposal's stored recipient stream on `$o.to` as
  `{"$stream": id}`, exactly as `@varnir/chain-client` does. The contract
  checks it and restores the wallet and address from the proposal. Pinned by
  the `confirmTransfer.heldTransfer` request vector. `TransferProposal` gains `entry` and `recipient`; `Transactions::confirmTransfer` takes an optional recipient stream.
- A transfer proposal raised before the ledger stored a recipient is refused
  with `VALIDATION` ("proposal predates recipient storage; void and
  resubmit") before anything is sent.
- Needs the matching Varnir.CryptoTransfer deploy.
