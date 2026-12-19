# Developers Read First

Custom scripts for developers/partners/exchanges to manage wallets and transactions.

There are two scripts, and each handles **both** account types. A wallet has a
legacy account (secp256k1) and a post-quantum (PQ, ML-DSA-44) account derived
separately from the same recovery phrase. Which account a script uses is
decided by the address format: legacy addresses are plain strings, PQ
addresses are checksummed `FIRST...` strings (address version 1).

## Requirements

- PHP with the cURL extension enabled (`extension=curl` in `php.ini`)
- A local 1stBase node (wallet API on `:3001`, explorer on `:3003`, mempool on `:4003`)

**Security:** only run these scripts against a node you trust (localhost / your
own node). The scripts send your recovery phrase / private key to the wallet
API, so the phrase must never be sent to a third-party or remote node. The PQ
secret key is never returned by the API and cannot be exported — PQ signing
re-derives it from the recovery phrase.

## Key material: what the API returns for each account

`POST /wallet/create?includeKeys=true` and `POST /wallet/recover` return the
**legacy** private/public key only. The **PQ** account returns its address,
public key and metadata — **never a private/secret key**:

| Account | Returned by the API | Not returned |
| --- | --- | --- |
| Legacy (secp256k1) | `privateKey`, `publicKey`, `address` (keys with `includeKeys=true`) | — |
| PQ (`FIRST...`, ML-DSA-44) | `postQuantum.address`, `postQuantum.publicKey`, `postQuantum.algorithm`, `postQuantum.addressVersion`, `postQuantum.accountIndex`, `postQuantum.addressIndex` | **PQ secret key** — derived on the node from the recovery phrase at signing time |

This is deliberate: the ML-DSA-44 secret key is re-derived deterministically
from the recovery phrase and wiped after each signing call. There is **no PQ
private-key environment variable or API field**; the recovery phrase is the PQ
signing credential. `FIRSTBASE_PRIVATE_KEY` / `FIRSTBASE_PUBLIC_KEY` apply to
legacy senders only and are ignored for PQ senders.

## 1. sample_wallet.php

Creates one wallet from one recovery phrase, then recovers it from the phrase
alone and verifies both accounts are reproduced exactly.

```bash
php sample_wallet.php [API base URL]   # default http://localhost:3001/api
```

Output includes:

- `Mnemonic` — the recovery phrase (master secret for both accounts and the PQ
  signing credential; store it safely)
- `Legacy address` + legacy private/public key (returned with `includeKeys=true`)
- `PQ address` (`postQuantum.address`, starts with `FIRST`), `PQ algorithm`
  (`ML-DSA-44`, address version 1) and the PQ public key (`postQuantum.publicKey`)
- No PQ private key — the script prints `PQ private key: (not exported — derived
  from mnemonic at signing)` because the API never returns the PQ secret key

`POST /wallet/create` returns the PQ account as `wallet.postQuantum`
(`address`, `publicKey`, `algorithm`, `addressVersion`, `accountIndex`,
`addressIndex`). The same fields are returned by `POST /wallet/recover`.
`postQuantum` never includes a secret/private key.

## 2. sample_transaction_V2.php

Fetches UTXOs for the sender address, filters out locked UTXOs, builds,
signs and broadcasts a transaction, then returns the canonical tx hash.

```bash
php sample_transaction_V2.php
```

Configuration is at the top of the script. Environment variables override the
test defaults:

| Variable | Meaning |
| --- | --- |
| `FIRSTBASE_WALLET_ADDRESS` | Sender address (legacy or `FIRST...`) |
| `FIRSTBASE_MNEMONIC` | Recovery phrase — **the PQ signing key** (required for PQ senders; the node re-derives the ML-DSA-44 secret key from it for each `POST /wallet/sign-transaction-pq` call, so no PQ private-key variable exists) |
| `FIRSTBASE_PRIVATE_KEY` | Legacy private key (legacy senders only; ignored for PQ senders) |
| `FIRSTBASE_PUBLIC_KEY` | Legacy public key (legacy senders only; ignored for PQ senders) |
| `FIRSTBASE_RECIPIENT` | Recipient address |

The sender path is chosen by `WALLET_ADDRESS`:

- **Legacy sender** — version 1 transaction signed via
  `POST /wallet/sign-transaction`. If the recipient is a `FIRST...` address
  the output is type `P2PQ`, so a legacy wallet can fund a PQ wallet in this
  same flow.
- **PQ sender** (`FIRST...`) — version 2 transaction with `P2PQ` outputs only
  (payment and change), signed via `POST /wallet/sign-transaction-pq`. The
  request is `{ mnemonic, accountIndex?, addressIndex?, transaction,
  previousOutputs }`, where `previousOutputs` are the UTXOs being spent as
  returned by the explorer. There is no PQ private key: the node re-derives the
  ML-DSA-44 secret key from `mnemonic` for the signing call only. The response
  mirrors the legacy signer:
  `{ success, signedTransaction, signature, publicKey, txHash }`. A PQ sender
  requires a PQ recipient (the script stops if given a legacy one).

After signing, the transaction is submitted to `POST /mempool/add`. Poll
`/explorer/transactions/<txHash>` for `blockHeight` / confirmations; outputs
are spendable again after 10 confirmations.

> **Activation:** PQ (`P2PQ`) transactions are only admitted once the chain
> reaches the PQ activation height. Before that, the mempool rejects them
> with `PQ_INACTIVE`.

## UTXO input limits (integrators and exchanges: read this)

**A transaction is limited by how many inputs it spends, not by the amount
it sends.** Transactions must fit the 1 MB block/mempool size limit, and
every input repeats its signature and public key. One signature is made per
transaction, but it is repeated in every input:

| Sender type | Max inputs per transaction | Serialized size per input |
| --- | ---: | ---: |
| Legacy (secp256k1) | **1,500** | ~539 bytes |
| PQ (ML-DSA-44, `FIRST...`) | **133** | ~7,716 bytes (block shape) |

A PQ input carries the ML-DSA-44 signature (2,420 bytes, 4,840 hex chars)
and public key (1,312 bytes, 2,624 hex chars) **in every input**, which is
why the PQ cap is ~11× lower than the legacy cap for the same byte limit.
There is no signature aggregation in ML-DSA-44, so this does not improve
with a "batch signer" — one signature per transaction is already how it
works; the size cost is per-input repetition. The PQ cap carries headroom
below the raw 1 MB division (136 inputs measured over the miner's block-fit
cap and were skipped indefinitely), hence 133.

### What this means in FIRST amounts — examples only

Because the cap is on inputs, the maximum sendable amount depends on the
values of the UTXOs being spent, not on a fixed FIRST figure:

- Wallets funded with typical mining-dust UTXOs (0.1 FIRST each): the
  largest single transaction is ~150 FIRST (legacy, 1,500 inputs) or
  ~13.3 FIRST (PQ, 133 inputs), minus fees.
- Wallets holding a few large UTXOs (the usual exchange pattern) are
  unaffected: a withdrawal funded by a handful of large inputs is nowhere
  near either cap, at any amount.

> The official wallet enforces these limits the same way: if you request
> more than the cap allows, the amount is automatically reduced to the
> largest value spendable within the input cap, with the warning
> *"Too much mining dust, limited to X FIRST per Transaction"*, where X is
> computed from that wallet's own UTXOs.

### Guidance for exchanges and custodians

- **Count inputs before signing.** If coin selection needs more than
  1,500 inputs (legacy) or 133 inputs (PQ), the transaction will not fit
  and must be split — or the UTXOs consolidated first (below).
  `sample_transaction_V2.php` enforces this and stops with an explanatory
  error rather than building an oversized transaction.
- **Prefer fewest-inputs selection** (largest-first, as in the sample
  script). Smallest-first/dust-first selection reaches the cap fastest.
- **Consolidate dust proactively.** Run periodic consolidation
  transactions (spend many small UTXOs back to your own address in batches
  of at most 1,500 legacy / 133 PQ inputs) during low-traffic periods, and
  alert when a hot wallet's UTXO count grows large — for PQ wallets,
  treat ~100 UTXOs as an early-warning threshold. Consolidation itself
  costs fees, so batch it.
- **Do not distribute mining dust to customers.** Pay withdrawals from
  consolidated, larger UTXOs; sweeping miners' 0.1 FIRST outputs directly
  into customer withdrawals fragments the wallet toward the caps above.
- **Deposits:** many small deposits accumulate UTXO count even when the
  balance is large. Monitor UTXO count per address, not just balance.
