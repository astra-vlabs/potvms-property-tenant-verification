# POTVMS event indexer (Path C)

The indexer mirrors every event of the six POTVMS contracts into MySQL, so that POTVMS reads
on-chain state from **contract events**, not from the transaction receipts the app happened to see
(`POTVMS-blockchain-prompt.md`, "Path C"; `docs/CHAIN-ARCHITECTURE.md` §6, §12, §13).

It is a long-running Node process. There is also a `--once` mode that indexes up to the head and
exits, for scripts and tests. It never signs a transaction and holds no key.

## What it writes

| Table | What the indexer does |
|---|---|
| `chain_events` | It is the only writer. It inserts one row per log, idempotently on `UNIQUE(tx_hash, log_index)`. |
| `chain_state` | It is the only writer. The single row `id = 1` holds the chain id, genesis hash, deploy block, cursor (`last_indexed_block`) and the hash of that block (`last_indexed_hash`), `head_block`, `indexer_heartbeat_at`, the node's reachability (`rpc_ok_at`, `rpc_error_since`) and `reset_count`. |
| `chain_anchors` | It settles rows in `submitted` state as `confirmed`, `reverted` or `failed`, returns forgotten ones to `pending`, marks rows from a reset chain `orphaned`, and stamps `last_checked_at` on the ones it examined but could not settle yet. |
| `chain_accounts` | Read only. For every user-signed (Path A) anchor it gives the wallet the acting user bound: the only acceptable sender. |

It **never** reads or writes a domain table (tenancies, properties, certificates, …).
`App\Services\Chain\ChainSyncService` (PHP) applies confirmed anchors to domain rows through the
normal services, guards and audit (§13).

## Setup

```
cd indexer
npm ci                                   # ethers 6.17.0, mysql2 3.24.4; ganache 7.9.2 (dev, for the tests)
php ../bin/chain-env.php                 # writes indexer/.env from config/env.php (one source of truth, §13)
```

The database needs migrations `171_create_chain_tables.sql` and `172_chain_review_fixes.sql` (`php database/migrate.php`). The
contracts must be deployed, which writes `storage/chain/deployment.json`:
`cd contracts && npx hardhat run scripts/deploy.js --network ganache`.

### Variables (`indexer/.env`, git-ignored)

Real environment variables override the file.

| Variable | Default | Meaning |
|---|---|---|
| `CHAIN_RPC_URL` | `http://127.0.0.1:8545` | JSON-RPC endpoint of the node. |
| `CHAIN_ID` | `1337` | Expected chain id. The node must report the same id. |
| `ALLOW_PRODUCTION_CHAIN` | `0` | Must be `1` to index any chain other than 1337 (§7 startup guard). |
| `DEPLOYMENT_PATH` | `storage/chain/deployment.json` | A relative path resolves against the repository root. This is the only source of contract addresses and ABIs. |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | `127.0.0.1`, `3306`, `potvms`, `root`, empty | The POTVMS database. |
| `INDEXER_POLL_MS` | `2000` | Delay between passes once caught up. It is also the backoff base after a failure. |
| `INDEXER_CONFIRMATIONS` | `0` | The indexer follows `head - confirmations`. 0 suits Ganache's instant mining. |

These optional tuning variables don't need to be in `.env`:

| Variable | Default | Meaning |
|---|---|---|
| `INDEXER_BLOCK_RANGE` | `2000` | Blocks per `eth_getLogs`, from 1 to 2000. A node that refuses a range as too large gets it halved. |
| `INDEXER_SUBMIT_TIMEOUT_MINUTES` | `10` | How long before a `submitted` anchor whose transaction the node does not know goes back to `pending`. |
| `INDEXER_RPC_TIMEOUT_MS` | `10000` | Timeout per JSON-RPC request. |
| `INDEXER_LOG_LEVEL` | `info` | One of `debug`, `info`, `warn`, `error`, `silent`. |
| `DB_TIME_ZONE` | `+02:00` | The session time zone. It matches PHP's `Database` (Africa/Harare), so `NOW()` agrees with PHP. |

## Running

```
node src/index.js                  # follow the head until Ctrl+C / SIGTERM   (npm start)
node src/index.js --once           # index up to head - confirmations, settle anchors, exit   (npm run once)
node src/index.js --status         # print chain_state and the lag as JSON   (npm run status)
node src/index.js --env=PATH       # use another env file
```

Exit codes:
- `0`: done.
- `1`: failed. The node or database was unreachable after retries, or another error occurred.
- `2`: refused by the configuration: a bad variable, or a chain other than 1337 without `ALLOW_PRODUCTION_CHAIN=1`.
- `3`: `--once` only. `deployment.json` does not describe the node's chain yet, so redeploy the contracts.

Run one instance. Two at once are safe, because every write is idempotent or conditional and range
commits lock `chain_state`, but pointless. A `--once` run while the daemon is up is fine.

For development, `php bin/chain-demo.php index` runs one `--once` pass and `indexer-up` /
`indexer-down` start and stop the follower in the background (docs/CHAIN-ARCHITECTURE.md §14).

## How it works

Each pass:

1. **Probe.** One batch request fetches `eth_chainId`, `eth_blockNumber`, block 0 (the genesis hash)
   and the last block this process indexed. It then applies the chain-id guard.
2. **Reconcile the chain identity** with `chain_state`:
   - **First run** (no genesis stored): stores the chain id, genesis hash and deploy block. The
     cursor starts at `deployBlock - 1`, so the whole deployment is backfilled.
   - **New genesis** (Ganache restarted or reset). In **one transaction** it:
     - deletes every `chain_events` row;
     - marks `orphaned` (`last_error = 'chain_reset'`) the anchors that were `confirmed`, or
       `submitted`, on the old chain. A submitted anchor with no recorded chain is kept only if its
       transaction exists on the new chain. A `pending` anchor recorded for the old chain (a demo
       seed step that never ran) is orphaned too; a pending anchor tied to no chain is left to wait.
     - moves the cursor to the new deploy block (from the re-read `deployment.json`);
     - increments `reset_count`.

     Until `deployment.json` carries the node's genesis hash (the contracts were redeployed),
     nothing is indexed. The indexer waits and keeps the heartbeat.
   - **Redeploy on the same chain** (a new deploy block, or indexed events from addresses that are
     not in `deployment.json`): handled the same way, with `last_error = 'chain_redeployed'`.
   - **Rewind under the same genesis** (`evm_revert` or a reorg). The indexer detects it when:
     - the head falls below the cursor;
     - the node's block at the cursor no longer has the stored `last_indexed_hash`. This works in a
       fresh process (`--once`) too, even when the rewound blocks held no events;
     - the hash of the last block this process indexed changed;
     - after a restart, the hash of the newest stored event block changed.

     It keeps the events up to the newest block whose hash the node still has, deletes the rest,
     orphans anchors confirmed above that block (`chain_reorg`) and re-indexes from there.
3. **Index** from the cursor to `head - INDEXER_CONFIRMATIONS` in ranges of at most 2000 blocks. For
   each range it reads:
   - `eth_getLogs` for the six addresses;
   - the block headers (hash and timestamp);
   - the receipts (sender and `gasUsed`).

   The range's rows and the cursor move are committed in **one transaction**, so a crash never
   leaves a half-indexed range behind the cursor.
4. **Settle anchors** (see below).
5. **Heartbeat.** It writes `head_block`, `indexer_heartbeat_at` and `rpc_ok_at` (the node answered;
   `rpc_error_since` is cleared). PHP shows the lag as `head_block - last_indexed_block` only while
   `rpc_ok_at` is recent (`ChainStateRepository::PROBE_FRESH_SECONDS`), and the heartbeat age as liveness.

### `chain_events` rows

| Column | Content |
|---|---|
| `contract_name`, `event_name` | For example `TenancyAttestation`, `TenancyConfirmed`. A log that does not match its ABI (a stale `deployment.json`) is stored as `Unknown`, with its raw topics and data in `args_json`. |
| `contract_address`, `tx_from` | Lowercase `0x` hex. `tx_from` is the transaction's sender, from the receipt. |
| `record_key` | The event's **first `bytes32` argument**: a record key, an audit batch root, or an institution key. It is `NULL` when there is none. |
| `args_json` | The arguments by name, in ABI order. `bytes32` and `address` are lowercase hex, integers are decimal strings, and `bool` is a JSON boolean. |
| `block_hash`, `block_timestamp`, `gas_used` | From the block header, and the receipt's `gasUsed` for the whole transaction. |

### Anchor settlement (§6, §12, §13)

A `submitted` anchor is settled only once its transaction is mined **at or below the cursor**, which
honours `INDEXER_CONFIRMATIONS`. A hash alone never confirms anything (TC29).

At most 200 anchors are examined per pass, in a fair order (§15): first those whose transaction
already has indexed events, then the rest round-robin by `last_checked_at` (never examined first).
Every anchor examined but not settled is stamped, so a pile of hashes the node does not know (e.g.
browser post-backs) never blocks newer anchors while it waits for its timeout.

The checks run in this order:

| Check | Outcome on failure (`status` / `last_error`) |
|---|---|
| `contract_name` is one of the six contracts | `failed` / `unknown_contract` |
| receipt status is 1 | `reverted` / decoded revert name, re-derived by replaying the call with `eth_call` at the parent block (e.g. `ProposalMismatch`, `NotTenancyTenant`, `Panic(0x11)`, `out_of_gas`), else `reverted` |
| Path A: the acting user (`actor_user_id`) has a wallet in `chain_accounts`, the sender is that wallet, and `signer_address`, if set, is that wallet too (a stored "claimed sender" never replaces the binding). Path B: the sender is `signer_address` when set | `failed` / `sender_unbound` (Path A without a binding) or `sender_mismatch` |
| `tx.to` is the contract's address | `failed` / `contract_mismatch` |
| the input decodes to `function_name` | `failed` / `function_mismatch` |
| `calldata` is recorded (every anchor, Path A and Path B) | `failed` / `calldata_missing` |
| the input equals `calldata` byte for byte | `failed` / `calldata_mismatch` |
| for a function that commits content (`anchors.js` `CONTENT_ARGUMENTS`: `contentHash`, `commitment`, `expectedContentHash`, `docketHash`, the import tuple's `contentHash`, an audit batch's `root`): that argument equals `content_hash` | `failed` / `content_missing` (no `content_hash`) or `content_mismatch` |
| an `expected*Digest` argument equals `expected_digest` | `failed` / `digest_mismatch` |
| an indexed event of that transaction, from that contract, with the function's event name | `failed` / `event_missing` |
| that event's `record_key` equals the anchor's `record_key` (not for the registry's key-less calls: `grantRole`, `revokeRole`, `pause`, `unpause`, `sealImports`, `transferAdmin`, `acceptAdmin`) | `failed` / `key_mismatch` |

On success the anchor gets:
- `confirmed`, with `event_id`, `block_number`, `block_timestamp`, `gas_used`, `chain_id`,
  `genesis_hash` and `confirmed_at`;
- `last_error` set to NULL.

Reverted and failed rows get the block fields too, but no `event_id` or `confirmed_at`. A `submitted`
anchor whose transaction the node does not know after `INDEXER_SUBMIT_TIMEOUT_MINUTES` returns to
`pending`: `attempts + 1`, `tx_hash` and `submitted_at` cleared, `next_attempt_at = NOW()`,
`last_error = 'tx_dropped'`. The PHP queue then resubmits a Path B anchor, and a Path A page
offers a retry.

Every anchor update is conditional on `status = 'submitted' AND tx_hash = <the one read>`, so a
concurrent PHP change is never overwritten. `last_error` only ever holds these fixed codes or a
decoded error **name**, never arguments or personal data.

### Outages (§7)

- **Node down:** the pass fails and is retried with exponential backoff (`INDEXER_POLL_MS × 2ⁿ`,
  30 s at most). The heartbeat is still written, and `rpc_error_since` records when the outage began,
  so PHP can tell that the indexer is alive and the chain is unreachable. `head_block` keeps the last
  head the node reported, so the lag is reported as unknown, never as 0. `--status` gives
  `chainReachable` and `lag: null` meanwhile.
- **Database down:** the pass is retried in the same way. The pool reconnects by itself.

Each outage is logged **once** when it starts, and once more when it ends. The indexer starts
normally while the node is still down, and backfills once the node appears.

## Tests

```
cd indexer
npm test            # node:test, run serially: unit + Ganache + MySQL integration
```

The tests:
- spawn their own Ganache on **port 8547**, using the pinned `ganache@7.9.2` devDependency with `-d --chain.chainId 1337 --chain.hardfork shanghai` and two extra accounts. They restart it for the reset tests and stop it at the end.
- deploy with the real `contracts/scripts/deploy.js` (`deployAll` and `writeDeployment` through a small Hardhat-runtime shim). They need `contracts/artifacts`, and compile them if missing.
- use a private database, `potvms_test_indexer`. If its chain tables are missing, the tests migrate it:
  ```
  DB_TEST_NAME=potvms_test_indexer APP_ENV=testing php database/migrate.php --create-database
  ```
  Override the connection with `INDEXER_TEST_DB_HOST`, `_PORT`, `_USER`, `_PASSWORD` and `_NAME`. The name must start with `potvms_test`. Only the chain tables are cleared, plus a fixture user for the wallet-binding test.
- simulate node and database outages with TCP proxies. The real servers are never stopped.

| File | Covers |
|---|---|
| `test/backfill.test.js` | Every emitted event (all 29 event types) is indexed exactly once with the right fields, compared with the node's logs. Small ranges give the same rows as one range. The indexer follows the head. No domain table is written. |
| `test/idempotency.test.js` | Replaying a range twice adds no rows and changes no ids. A crash between insert and cursor rolls back. A cursor restarted mid-range does not duplicate. Two concurrent indexers still store each event once. |
| `test/reset.test.js` | After a Ganache restart: orphaning, clean re-index, waiting for the redeploy. A deterministic replay survives. Reset is detected at startup. A redeploy on the same chain is handled. A rewind with `evm_revert` is handled, with or without in-memory state, and in fresh `--once` processes when the rewound blocks held no events. |
| `test/anchors.test.js` | Settling anchors: confirmed (Path B and Path A), reverted with a decoded reason, `sender_mismatch` (also with a claimed `signer_address`), `sender_unbound`, `calldata_missing`, `calldata_mismatch`, `content_mismatch`, unrelated hashes, key-less calls and audit roots, confirmations, `tx_dropped` timeout, fair settlement behind 200 unknown hashes, and rows left alone. |
| `test/lag-once.test.js` | Lag with confirmations and during a backlog, `--once`, `--status`, the daemon process, the chain-id guard, and the exit codes. |
| `test/outage.test.js` | Node and database outages: heartbeat, `rpc_error_since` and an unknown lag while the node is down, one log line per outage, catch-up afterwards, starting while the node is down, and a stale ABI giving `Unknown`. |
| `test/unit.test.js` | Config, `.env` parsing, the chain guard, `deployment.json` validation, event and revert decoding, the anchor evaluation matrix, and the JSON-RPC client (timeouts, batch fallback). |

## Security notes

- No key material: the indexer only reads the chain.
- Only keys, commitments, codes and addresses are on chain (§1). The indexer stores exactly those,
  and its logs hold nothing else.
- It refuses any chain id other than 1337 unless `ALLOW_PRODUCTION_CHAIN=1`, and it refuses a node
  whose chain id is not `CHAIN_ID`.
- Every SQL value is a bound parameter.
