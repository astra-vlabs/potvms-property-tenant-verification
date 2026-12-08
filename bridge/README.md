# POTVMS chain bridge (Path B)

The bridge is a small Node service that signs **system** transactions for the POTVMS blockchain
integrity layer. It listens on `127.0.0.1:3001` only, and PHP calls it over localhost with a shared
secret. It holds the system signer key, signs and submits the transaction, and returns the hash. It
writes nothing to MySQL. PHP records the hash on its `chain_anchors` row, and the indexer (Path C)
confirms it from the contract events.

The binding design is in `docs/CHAIN-ARCHITECTURE.md`: §6 for the signing paths, §7 for degradation
and §13 for configuration.

The bridge signs only automated, non-attributable actions:
- certificate issue and revoke;
- audit Merkle batches;
- role grants after PHP has verified a wallet binding;
- role revocations when a wallet is unlinked or replaced, or its account no longer fits the role (stage 5);
- imports of pre-chain history;
- `expire` housekeeping, pause and unpause.

It **cannot** sign anything a person attests, and there is no route or allow-list entry that
reaches those functions:
- proposing, confirming, rejecting, ending or renewing a tenancy;
- a council endorsement;
- anchoring a property;
- a ZRP request, decision, extension or revocation.

Those are Path A actions, signed in the user's own MetaMask. No personal data ever passes through
the bridge: only 32-byte keys and commitments, codes, timestamps and addresses.

## Run it

Prerequisites: Node 22 or later (developed on 24), a running chain, and the deployed contracts.

From the repository root:

```
npx ganache@7.9.2 -d --chain.chainId 1337 --chain.hardfork shanghai              # the dev chain on :8545
(cd contracts && npx hardhat run scripts/deploy.js --network ganache)             # writes storage/chain/deployment.json
php bin/chain-env.php                                                             # writes bridge/.env from config/env.php
cd bridge
npm ci                                                                            # the pinned versions from package-lock.json
npm start                                                                         # node src/index.js
```

For development, `php bin/chain-demo.php up deploy env bridge-up` does the same with background
processes (PID files and logs in `storage/chain/`), and `php bin/chain-demo.php bridge-check` proves
the whole Path B loop against the running chain (docs/CHAIN-ARCHITECTURE.md §14).

`bridge/.env` is git-ignored. `php bin/chain-env.php` generates it so that PHP and Node share one
source of truth. `.env.example` documents the variables. Variables set in the process environment
override the file. `node src/index.js --env=<file>` reads another settings file instead: a second
development instance keeps its own next to its `CHAIN_DEPLOYMENT_PATH`, and `chain-demo bridge-up` passes it
(docs/CHAIN-ARCHITECTURE.md §19.2). A `--env` file that does not exist is refused (`ENV_FILE_MISSING`).

| Variable | Default | Meaning |
|---|---|---|
| `CHAIN_RPC_URL` | required | The chain's JSON-RPC endpoint (http/https). |
| `CHAIN_ID` | required | The expected chain id. It must be `1337` unless `ALLOW_PRODUCTION_CHAIN=1`. |
| `DEPLOYMENT_PATH` | `storage/chain/deployment.json` | Written by `contracts/scripts/deploy.js`. A relative path is resolved against the **repository root**. |
| `ALLOW_PRODUCTION_CHAIN` | `0` | Set it to `1` to allow another chain id. Ganache's published keys are refused there anyway. |
| `BRIDGE_PORT` | `3001` | The TCP port on 127.0.0.1. |
| `BRIDGE_SECRET` | required | At least 32 printable characters. PHP sends it as `X-Bridge-Secret` (`CHAIN_BRIDGE_SECRET`). |
| `BRIDGE_SIGNER_KEY` | required | The system signer's private key. It is never logged or returned. On chain 1337 it is dev key 0 (PLATFORM_ADMIN, which carries issuer rights). |
| `BRIDGE_HOST` | `127.0.0.1` | Any other value is refused. |
| `BRIDGE_CONTAINER_NETWORK` | `0` | Docker only (`1`): listen on every interface of the bridge's own container, for the other containers of the Compose network. Refused outside a container (`NOT_IN_CONTAINER`). See "Security model". |
| `BRIDGE_CONTAINER_HOSTNAMES` | `bridge` | With the above: the service names accepted as `Host` (one DNS label each). |
| `BRIDGE_RPC_TIMEOUT_MS` | `15000` | Timeout for each JSON-RPC request. |
| `BRIDGE_WAIT_TIMEOUT_MS` | `30000` | The longest time `?wait=1` waits for a receipt. |
| `BRIDGE_LOG_LEVEL` | `info` | One of `debug`, `info`, `warn` or `error`. |

### Startup guard

The bridge refuses to start, logging one `bridge.refused` JSON line with a code and exiting 1, when:
- `BRIDGE_HOST` is not 127.0.0.1 (`NON_LOCAL_BIND`), or the socket did not bind there;
- the secret is missing or shorter than 32 characters (`MISSING_SECRET`, `WEAK_SECRET`);
- the signer key is missing or invalid (`MISSING_SIGNER_KEY`, `INVALID_SIGNER_KEY`). The message never contains the key;
- `CHAIN_ID` is not 1337 without `ALLOW_PRODUCTION_CHAIN=1` (`PRODUCTION_CHAIN_REFUSED`);
- the signer is one of Ganache's published `-d` keys on any chain other than 1337 (`PUBLIC_KEY_ON_PRODUCTION_CHAIN`);
- `deployment.json` is missing or invalid (`DEPLOYMENT_UNAVAILABLE`), or its `chainId` differs from `CHAIN_ID` (`DEPLOYMENT_CHAIN_MISMATCH`);
- the allow-list no longer matches the deployed ABIs (`ALLOWLIST_ABI_MISMATCH`);
- the RPC answers with a chain id other than `CHAIN_ID` (`CHAIN_ID_MISMATCH`).

If the RPC does not answer at all, the bridge starts **degraded** and logs `chain.unreachable_at_startup`.
Writes answer 503 until the chain is back. On chain 1337, a `chain.development` warning banner is logged at
startup, and `/health` reports `developmentChain: true` for the PHP dev-chain banner.

## Security model

Every request passes through the same gate, before routing, so an unauthenticated caller learns
nothing about which paths exist:
1. the peer must be the loopback interface (the server binds to 127.0.0.1 only). In the container network mode
   (Docker, `BRIDGE_CONTAINER_NETWORK=1`), it binds every interface of its own container and also accepts peers
   from private address ranges (the Compose network); the port is never published;
2. the `Host` header must be `127.0.0.1:<port>` or `localhost:<port>`, which defeats DNS rebinding (in the
   container network mode also `<service name>:<port>`);
3. a request carrying an `Origin` header is refused, so a web page can never talk to the bridge;
4. `X-Bridge-Secret` must equal `BRIDGE_SECRET`. Both are HMAC'd and compared in constant time,
   and a missing or wrong secret gets **401**.

Before signing anything, the bridge checks:
- that the RPC's chain id is `CHAIN_ID`;
- that the chain's genesis hash is the one in `deployment.json`;
- that the target contract has code.

After a Ganache restart without a redeploy, the old addresses are empty, and a transaction to them
would "succeed" while doing nothing. The bridge answers 503 `DEPLOYMENT_MISMATCH` instead. It
re-reads `deployment.json` whenever the file changes, so a redeploy needs no restart.

Every write is **preflighted** as an `eth_call` from the signer. A revert comes back as **409** with
the decoded custom error, and nothing is signed.

## API

Every request needs `X-Bridge-Secret`. Bodies are `application/json`, at most 16 KB, and have exactly
the fields listed: an unknown field is a 400.

Value formats:
- **bytes32**: `0x` followed by 64 hex digits, in any case. Keys, commitments and roots must be non-zero; `institutionKey` may be zero.
- **address**: `0x` followed by 40 hex digits. Mixed case must be a valid EIP-55 checksum.
- **uint**: a JSON integer up to 2^53−1, or a decimal string for larger values.
- **bool**: `true` or `false`.
- **Times**: unix seconds, as defined in `docs/CHAIN-ARCHITECTURE.md` §4 and §12.

### Writes

| Endpoint | Body | Contract call |
|---|---|---|
| `POST /anchor/certificate` | `{key, tenancyKey, contentHash, issuedAt, expiresAt}` | `CertificateRegistry.issueCertificate` |
| `POST /revoke/certificate` | `{key, reasonCode}` (1–255; defined codes are 1, 2, 3 and 255, see `contracts/REASON-CODES.md`) | `CertificateRegistry.revokeCertificate` |
| `POST /anchor/batch` | `{root, fromSeq, toSeq, count}` | `AuditAnchor.anchorBatch` |
| `POST /grant-role` | `{address, role, institutionKey, accessLevel, binding: {message, signature}}`; `role` is a name (`"TENANT"`) or a number 0–9; `binding` is the enrolled address's own `personal_sign` proof (below) | `POTVMSRegistry.grantRole` |
| `POST /revoke-role` | `{address}` (stage 5, `docs/CHAIN-ARCHITECTURE.md` §16): a wallet unlinked or replaced in POTVMS, or whose account no longer fits its role. A revocation only removes a capability and never creates an attestation; the registry refuses the admin (`CannotRevokeAdmin`) | `POTVMSRegistry.revokeRole` |
| `POST /call/:contract/:fn` | `{args: [...]}`, positional, in ABI order; `args` may be omitted for functions without parameters | allow-list only (below) |

Only these functions can be reached through `/call`. Anything else is **403 `FUNCTION_NOT_ALLOWED`**.

| `:contract/:fn` | `args` |
|---|---|
| `POTVMSRegistry/commitInstitution` | `[institutionKey, commitment]` |
| `POTVMSRegistry/sealImports` | `[]` |
| `POTVMSRegistry/pause` | `[]` |
| `POTVMSRegistry/unpause` | `[]` |
| `PropertyAnchor/importProperty` | `[key, standHash, contentHash, manager, endorsed]` (`manager` may be the zero address) |
| `TenancyAttestation/importTenancy` | `[{key, propertyKey, spaceKey, tenant, contentHash, startDate, endDate, endedAt, endReason}]` |
| `CertificateRegistry/importCertificate` | `[key, tenancyKey, contentHash, issuedAt, expiresAt, revokedAt, revokeReason]` |
| `AuditAnchor/voidBatch` | `[root]` |
| `InvestigativeAccess/expire` | `[key]` |

When a write is accepted, the bridge answers **202** as soon as the node has the transaction:

```json
{"txHash":"0x…","nonce":7,"from":"0x90F8…c9C1","contract":"AuditAnchor","fn":"anchorBatch","status":"submitted"}
```

Adding `?wait=1` makes the bridge wait for the receipt, up to `BRIDGE_WAIT_TIMEOUT_MS`:
- **200** with `status: "confirmed"`, `blockNumber` and `gasUsed`;
- **202** with `status: "pending"` if the wait times out, **or if the receipt cannot be read** (the
  RPC dropped the call or went away). Once the node may have the transaction, the bridge never answers
  an error without its hash;
- **409** if the transaction was mined but reverted.

Store `txHash` and `from`. The indexer checks that the sender is the expected `signer_address`.

#### Role grants need the enrolled address's signed binding

`POST /grant-role` signs nothing unless `binding` proves that the holder of `address` asked to be
enrolled (`docs/CHAIN-ARCHITECTURE.md` §15). `binding.message` is the exact `personal_sign` text of
the POTVMS binding challenge, one field per line:

```
POTVMS wallet binding
Address: 0x<the enrolled address, lowercase>
Chain ID: <CHAIN_ID>
Nonce: <32 to 128 lowercase hex digits: PHP's one-time challenge>
```

Other lines may follow; these four must each appear once. The bridge recovers the signer of
`binding.signature` and refuses the grant (400 `BINDING_SIGNER_MISMATCH`) unless it is `address`; a
malformed text is 400 `INVALID_BINDING`. The answer adds `bindingDigest` (keccak256 of the message).
The nonce's freshness is PHP's check (`chain_binding_nonces`). The message is never logged.

What this does and does not prove: the bridge secret alone can no longer enrol a wallet whose key its
holder does not have. It cannot stop an operator from enrolling keys they generated themselves, so a
TWO_PARTY record means "two distinct wallets the platform enrolled", not "two real people" (§15).

### Reads

`GET /status/:txHash` returns:

```json
{"txHash":"0x…","status":"confirmed","blockNumber":8,"blockHash":"0x…","gasUsed":130520,"confirmations":1,
 "from":"0x…","to":"0x…","contract":"AuditAnchor","revertReason":null}
```

`status` is one of:
- `pending`: the node knows the transaction, but it is not mined;
- `confirmed`: mined, with receipt status 1;
- `reverted`: mined, with receipt status 0. `revertReason` is then decoded by replaying the transaction on the state before its block, as `{name, signature, selector, args, data}`, e.g. `{"name":"NotIssuer","args":{"caller":"0x…"}}`. `Error(string)` gives `{name:"Error", args:{message}}` and `Panic(uint256)` gives `{name:"Panic", args:{code}}`. `name` is null when the revert cannot be reproduced;
- `unknown`: the node has never seen the hash, e.g. after a chain reset.

`GET /health` returns **200** when everything is fine and **503** otherwise, with the same body:

```json
{"ok":true,"chainId":1337,"blockNumber":6,"signer":"0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1","deploymentMatches":true,
 "configuredChainId":1337,"developmentChain":true,"signerIsIssuer":true,"paused":false,"importsSealed":false,"problems":[]}
```

`problems` lists any of `CHAIN_UNREACHABLE`, `CHAIN_ERROR`, `CHAIN_ID_MISMATCH`,
`DEPLOYMENT_UNAVAILABLE`, `DEPLOYMENT_MISMATCH` and `SIGNER_NOT_ISSUER`. `signer` is the address
only.

### Wallet binding

`POST /recover` takes `{message, signature}` and returns `{address}`:
- `message` is the exact UTF-8 text the user signed with `personal_sign`, at most 4096 bytes.
- `signature` is the 65-byte `0x…` value.

The bridge only recovers the signer, with `ethers.verifyMessage`. PHP compares the address with the
one being bound and checks its own nonce. The browser's claim is never trusted (§2 C8). This works
even while the chain is down.

### Errors

Every error body is `{"error": CODE, "message": text, ...}`.

| Status | Codes | What PHP should do |
|---|---|---|
| 400 | `INVALID_JSON`, `INVALID_BODY`, `MISSING_FIELD`, `UNKNOWN_FIELD`, `INVALID_BYTES32`, `INVALID_ADDRESS`, `INVALID_UINT`, `OUT_OF_RANGE`, `ZERO_VALUE`, `INVALID_BOOL`, `INVALID_ROLE`, `INVALID_ARGS`, `INVALID_TX_HASH`, `INVALID_MESSAGE`, `INVALID_SIGNATURE`, `INVALID_BINDING`, `BINDING_SIGNER_MISMATCH`, `INVALID_QUERY` (with `field`) | This is a bug in the caller (or a binding that does not prove the address). Do not retry. |
| 401 | `UNAUTHORIZED` | Check `CHAIN_BRIDGE_SECRET`. |
| 403 | `FORBIDDEN_REMOTE`, `FORBIDDEN_HOST`, `FORBIDDEN_ORIGIN`, `FUNCTION_NOT_ALLOWED` | Do not retry. |
| 404 / 413 / 415 | `NOT_FOUND`, `PAYLOAD_TOO_LARGE`, `UNSUPPORTED_MEDIA_TYPE` (also for any `Content-Encoding`: bodies are never decompressed) | Do not retry. |
| 409 | `CONTRACT_REVERT`, with `revert: {name, signature, selector, args, data}` | The contract said no. `Paused` is transient, so retry later. `RootAlreadyAnchored`, `CertificateExists`, `AlreadySealed` and `RoleAlreadyAssigned` may mean an earlier attempt landed although its answer was lost: check the chain state and find that transaction before marking anything failed (`ChainBridgeException::isAlreadyDone()`, `AuditBatchService::recordBridgeFailure`). Anything else is a permanent failure of that anchor. |
| 502 | `CHAIN_ERROR` | The node returned an unexpected error. Retry with backoff. |
| 503 | `CHAIN_UNREACHABLE`, `CHAIN_ID_MISMATCH`, `DEPLOYMENT_UNAVAILABLE`, `DEPLOYMENT_MISMATCH`, `NONCE_CONFLICT`, `SIGNER_UNFUNDED` | Keep the anchor `pending` and retry with backoff (TC35). |
| 504 | `SUBMIT_UNCERTAIN`, with `txHash` and `from` | The node may have it. Record the anchor as **submitted** with this hash and let the indexer settle it (it requeues the anchor if the node never saw the hash). Never resend it as a new transaction: the retry would revert on the existing key or root and could mark a mined anchor failed. |

## Development chain (`scripts/dev-chain.js`)

`php bin/chain-demo.php up` runs `node bridge/scripts/dev-chain.js --port=<CHAIN_RPC_URL port>`:
Ganache 7.9.2 (`-d`, chain 1337, shanghai) with **locked accounts**, behind a loopback JSON-RPC guard
(`docs/CHAIN-ARCHITECTURE.md` §15). Ganache answers every web origin with permissive CORS, and the
demo keys are public, so without the guard any web page open in the demo browser could pause the
registry, grant roles or move time. The guard:
- listens on `127.0.0.1` only, and requires `Host: 127.0.0.1:<port>` or `localhost:<port>`;
- passes requests **without** an `Origin` header unchanged: local programs (PHP, this bridge, the
  indexer, Hardhat, `seed-demo.js`). Browsers always send `Origin` on cross-origin POSTs;
- lets a browser **extension** (`chrome-extension://`, `moz-extension://`: MetaMask) through, except
  `evm_*`, `miner_*`, `personal_*`, `debug_*`, `admin_*`, `txpool_*`, `eth_sendTransaction`,
  `eth_sign`, `eth_signTransaction` and `eth_signTypedData*`;
- answers every other `Origin` (a web page, `null`) with 403 and no CORS headers.

In Docker (`docker compose --profile chain`), `--host=0.0.0.0` makes the guard listen on every interface of its
own container (refused outside a container) and `--allow-host=ganache:8545,localhost:<p>,127.0.0.1:<p>` adds the
service name and the published port as `Host` values; the Origin rules do not change
(docs/CHAIN-ARCHITECTURE.md §19.3).

Ganache itself listens on an ephemeral loopback port under a random 256-bit path, so a page scanning
local ports only finds 404s. **Residual exposure:** local programs are trusted. Anyone who can run code
on the machine can call `evm_*` or sign with the public keys; that is inherent to a development chain.

## Nonces

There is one signer, and submissions run strictly one at a time through a queue. The next nonce is:
- the node's transaction count for the signer;
- or, while the node still knows the bridge's previous transaction, one past it. That transaction
  may sit in a pool that the count ignores: Ganache's `pending` count excludes pooled transactions.

Any other gap resynchronises to the node's count. This covers a Ganache restart, a dropped
transaction, or another process using the same key, such as the seed script. A genesis change
resets the tracker. If the node rejects a nonce ("nonce too low", or Ganache's "the tx doesn't have
the correct nonce"), the bridge resets the tracker and retries, up to 3 attempts.

The bridge never reuses a cached nonce after a restart. On Ganache, a too-high nonce would hang the
request forever (eager instamine), so this matters.

## Logs

The bridge writes one JSON object per line to stdout: `{ts, level, service, event, ...}`. Events
include:
- `bridge.started`, `chain.development`, `deployment.loaded`;
- `http.request`, with method, path, status and ms;
- `auth.rejected`, with the reason only;
- `tx.submitted`, `tx.confirmed` and `tx.reverted`, with contract, function, txHash, nonce and revert name;
- `nonce.retry`, `nonce.reset`, `nonce.resync`;
- `chain.reset_detected`, `chain.id_mismatch`.

Request bodies, header values, signed messages, the secret and the key are never logged. As a
second line of defence, every line is scrubbed of the secret and the key before it is written.

## Tests

```
cd contracts && npx hardhat compile     # the tests deploy the compiled artifacts
cd bridge && npm test                   # node --test, one file at a time
```

The tests run Ganache 7.9.2 **in-process** on port **8546**, so they do not clash with the demo
chain on 8545. Set `BRIDGE_TEST_RPC_PORT` to use another port. The bridges under test listen on
ephemeral ports. The tests cover:
- the request gate: 401, 403, Host and Origin;
- validation 400s;
- every endpoint's happy path, including the allow-listed `/call` functions;
- decoded reverts, e.g. issuing on an unconfirmed tenancy gives 409 `TenancyNotActive`;
- `/status` for confirmed, reverted, pending and unknown transactions;
- `/recover` with a real node-made `personal_sign` signature (Ganache's `eth_sign` uses the same EIP-191 prefix);
- serialised concurrent submissions;
- nonce recovery: an external transaction, a stale nonce, and a Ganache restart with redeploy;
- the chain-id guard: at startup, at runtime, and with `ALLOW_PRODUCTION_CHAIN`;
- degraded start with the chain down;
- a lost receipt under `?wait=1` (a fault-injecting RPC proxy): 202 pending **with** the hash;
- role grants refused without the address's own binding; compressed bodies refused with 415;
- the dev-chain guard (`test/dev-chain.test.js`): web origins, extension origins, locked accounts, Host;
- logs free of secrets.

Ganache prints nothing: its warning that µWS has no binary for this Node version is muted, and it
falls back to Node's HTTP server.

Every `npm audit` finding sits inside the dependency tree bundled with Ganache, a test-only
devDependency (`node_modules/ganache/node_modules/...`). `npm audit --omit=dev` still lists that
tree. The runtime dependencies, `ethers` and `express`, have no advisories.
