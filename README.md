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

## 1. sample_wallet.php

Creates one wallet from one recovery phrase, then recovers it from the phrase
alone and verifies both accounts are reproduced exactly.

```bash
php sample_wallet.php [API base URL]   # default http://localhost:3001/api
```

Output includes:

- `Mnemonic` — the recovery phrase (master secret for both accounts, store it safely)
- `Legacy address` + legacy private/public key (returned with `includeKeys=true`)
- `PQ address` (`postQuantum.address`, starts with `FIRST`), `PQ algorithm`
  (`ML-DSA-44`, address version 1) and the PQ public key (`postQuantum.publicKey`)

`POST /wallet/create` returns the PQ account as `wallet.postQuantum`
(`address`, `publicKey`, `algorithm`, `addressVersion`, `accountIndex`,
`addressIndex`). The same fields are returned by `POST /wallet/recover`.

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
| `FIRSTBASE_MNEMONIC` | Recovery phrase (required for PQ senders) |
| `FIRSTBASE_PRIVATE_KEY` | Legacy private key (legacy senders only) |
| `FIRSTBASE_PUBLIC_KEY` | Legacy public key (legacy senders only) |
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
  returned by the explorer. The response mirrors the legacy signer:
  `{ success, signedTransaction, signature, publicKey, txHash }`. A PQ sender
  requires a PQ recipient (the script stops if given a legacy one).

After signing, the transaction is submitted to `POST /mempool/add`. Poll
`/explorer/transactions/<txHash>` for `blockHeight` / confirmations; outputs
are spendable again after 10 confirmations.

> **Activation:** PQ (`P2PQ`) transactions are only admitted once the chain
> reaches the PQ activation height. Before that, the mempool rejects them
> with `PQ_INACTIVE`.
