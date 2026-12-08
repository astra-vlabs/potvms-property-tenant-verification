# POTVMS — Blockchain Expansion Build Prompt

> **How to use this file.** Paste it as the opening prompt to your coding agent (Claude Code, Cursor, or similar) in the POTVMS repository, alongside `POTVMS.md` (the system blueprint). It is written as an instruction set for the agent, not as documentation for a human reader.

---

## Role and objective

You are building **Phase 5 of POTVMS: the blockchain integrity layer**.

POTVMS is a Property Owners and Tenants Verification Management System for Zimbabwe. It replaces the paper proof-of-residence affidavit — a document whose authenticity nobody can confirm after it is signed — with a digitally issued, verifiable residence certificate. Read `POTVMS.md` in full before writing any code; it defines the roles, modules, data model and security architecture you are extending.

The existing stack is **raw PHP 8.2+ (front controller, no framework) with MySQL 8, PDO prepared statements, server-rendered views**. Do not introduce a PHP framework. Do not rewrite existing modules. You are adding a layer, not replacing one.

**Your objective:** make every consequential record in POTVMS independently verifiable against a blockchain, so that a certificate, a tenancy, or an audit entry can be proven unaltered by someone who does not trust the POTVMS database or its operators — including the operators themselves.

---

## The core design principle — read this twice

**No personal data goes on chain. Ever.**

The blockchain is a public, permanent, append-only ledger. Zimbabwe's Data Protection Act (Chapter 11:12) gives data subjects rights of correction and erasure. A national ID, a name, or a residential address written to an immutable ledger cannot be corrected or erased, and would make the whole system unlawful and indefensible in a dissertation defence.

What goes on chain is **commitments, not content**:

| On chain | Off chain (MySQL) |
|---|---|
| `keccak256` hash of a canonical record | The record itself, PII encrypted with AES-256-GCM |
| Record type, status, timestamps | Names, national IDs, addresses, phone numbers |
| Pseudonymous actor address | The mapping of address → real user |
| Merkle roots of audit batches | The individual audit entries |
| Revocation flags | The reason for revocation |

If you find yourself writing a `string` into a contract that could identify a person, stop and hash it instead. The only strings permitted on chain are enum-like status codes and record type identifiers.

**Corollary:** the hash must be reproducible. Define one canonical serialisation function (sorted keys, fixed field order, UTF-8, no whitespace, explicit null handling) and use it everywhere — PHP, JavaScript, and any verification script. A hash that cannot be recomputed identically is worthless. Write the canonicaliser first and unit-test it before anything else.

---

## Development chain configuration

Use Ganache in deterministic mode so every developer and every examiner gets the same addresses.

```
Command:   npx ganache -d
RPC:       http://127.0.0.1:8545
Chain ID:  1337
Hardfork:  shanghai
Mnemonic:  myth like bonus scare over problem client lizard pioneer submit female collect
HD path:   m/44'/60'/0'/0/{account_index}
```

> **Security rule you must enforce in code and documentation.** These are Ganache's publicly published deterministic test keys — they are known to the entire internet and hold no real value. They are fine for local development and for a demonstration. They must never appear in a production configuration, and the repository must never contain any private key for any network. Put the deployer key in a git-ignored `.env`, add a startup check that refuses to run against any chain ID other than 1337 unless an explicit `ALLOW_PRODUCTION_CHAIN` flag is set, and print a visible banner in the UI whenever the app is connected to a development chain.

### Account → role assignment

Seed the demo with this fixed mapping so screenshots and the defence demo are reproducible:

| # | Address | POTVMS role |
|---|---|---|
| 0 | `0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1` | Platform admin / contract deployer / registry owner |
| 1 | `0xFFcf8FDEE72ac11b5c542428B35EEF5769C409f0` | Council endorser (Harare City Council) |
| 2 | `0x22d491Bde2303f2f43325b2108D26f1eAbA1e32b` | Landlord A — Makwanya Properties |
| 3 | `0xE11BA2b4D45Eaed5996Cd0823791E0C93114882d` | Landlord B — Throgmorton Letting Agency |
| 4 | `0xd03ea8624C8C5987235048901fB614fDcA89b117` | Tenant A |
| 5 | `0x95cED938F7991cd0dFcb48F0a06a40FA1aF46EBC` | Tenant B |
| 6 | `0x3E5e9111Ae8eB78Fe1CC3bb8915d5D461F3Ef9A9` | Institution verifier — bank (access level 2) |
| 7 | `0x28a8746e75304c0780E011BEd21C72cD78cd535E` | ZRP officer |
| 8 | `0xACa94ef8bD5ffEE41947b4585a84BdA5a3d3DA6E` | ZRP supervisor |
| 9 | `0x1dF62f291b2E969fB0849d99D9Ce41e2F137006e` | Auditor / oversight body (read-only) |

Store the mapping in `database/seeds/chain_accounts.sql` and expose it in a developer-only "Demo wallets" panel that shows which account to select in MetaMask for each role.

### MetaMask setup

Write `docs/METAMASK-SETUP.md` with exact steps: add a custom network (RPC `http://127.0.0.1:8545`, chain ID `1337`, currency `ETH`), import the accounts above by private key or by the mnemonic, and reset the account nonce after each Ganache restart (Settings → Advanced → Clear activity tab data) — a step that will otherwise waste hours when transactions silently fail with a nonce mismatch.

---

## Smart contracts to build

Solidity `^0.8.20`. Use Hardhat (preferred) or Truffle for compile, test and deploy. Keep contracts small, documented with NatSpec, and covered by tests.

### 1. `POTVMSRegistry.sol` — role and identity registry

The on-chain access control root. Everything else reads from it.

- Maps an Ethereum address to a POTVMS role: `PLATFORM_ADMIN`, `COUNCIL`, `LANDLORD`, `TENANT`, `INSTITUTION`, `ZRP_OFFICER`, `ZRP_SUPERVISOR`, `AUDITOR`
- Stores an institution's access level (1, 2, 3, oversight) as defined in `POTVMS.md` §4.3
- Only the platform admin may grant roles; role grants and revocations emit events
- Include a `paused` state and an emergency pause function (admin only) — examiners ask about failure handling
- Never store a name or registration number; store `keccak256(canonical_institution_record)` as an off-chain pointer

### 2. `PropertyAnchor.sol` — property and endorsement

- `anchorProperty(bytes32 propertyHash, bytes32 standHash)` — callable by a registered landlord
- `endorseProperty(bytes32 propertyHash)` — callable only by a `COUNCIL` address; this is the on-chain equivalent of the council endorsement status in the blueprint
- `transferManagement(bytes32 propertyHash, address newManager)` — closes the old management link and opens a new one; history is preserved because nothing is deleted
- Events: `PropertyAnchored`, `PropertyEndorsed`, `ManagementTransferred`
- `standHash` is `keccak256(normalised stand/cadastre number)` so duplicate detection works on chain without revealing the address

### 3. `TenancyAttestation.sol` — the two-sided handshake, on chain

This is the contract that carries the most weight in the dissertation, because it makes the system's central trust claim mechanical rather than administrative.

- `proposeTenancy(bytes32 tenancyHash, bytes32 propertyHash, address tenant, uint64 startDate, uint64 endDate)` — landlord only, and only for a property they manage and that is endorsed
- `confirmTenancy(bytes32 tenancyHash)` — callable **only** by the tenant address named in the proposal. The tenancy is not `ACTIVE` until this succeeds
- `rejectTenancy(bytes32 tenancyHash, bytes32 reasonHash)` — tenant only
- `endTenancy(bytes32 tenancyHash, uint8 reasonCode)` — either party; automatically marks dependent certificates as revoked (see contract 4)
- Enforce on chain: end date after start date, no two `ACTIVE` tenancies for the same `propertyHash` with overlapping dates (this is test case TC14 from the draft, now enforced by the contract rather than by application code — say so explicitly in the dissertation)
- Events: `TenancyProposed`, `TenancyConfirmed`, `TenancyRejected`, `TenancyEnded`

**Why this matters, and you should write it into the code comments:** a landlord acting alone cannot create a residence record, and a tenant acting alone cannot either. The affidavit problem described in Chapter 1 of the dissertation is precisely that a single party, with a compliant commissioner, could produce a residence document unilaterally. Here the contract makes that impossible.

### 4. `CertificateRegistry.sol` — issuance and revocation

- `issueCertificate(bytes32 certHash, bytes32 tenancyHash, uint64 issuedAt, uint64 expiresAt)` — platform admin or an authorised issuer; reverts unless the tenancy is `ACTIVE`
- `revokeCertificate(bytes32 certHash, uint8 reasonCode)` — issuer, or automatically when the tenancy ends
- `verify(bytes32 certHash) returns (Status status, uint64 issuedAt, uint64 expiresAt, uint256 blockNumber)` — a free `view` call, no gas, no wallet required. **This is what the public QR verification page calls.**
- Status enum: `UNKNOWN`, `VALID`, `EXPIRED`, `REVOKED`
- Expiry is computed at call time from `block.timestamp`, so an expired certificate needs no transaction to become invalid
- Events: `CertificateIssued`, `CertificateRevoked`

### 5. `AuditAnchor.sol` — Merkle-batched audit trail

Anchoring every audit row individually would be absurdly expensive. Batch them.

- A cron job every N minutes collects unanchored `audit_logs` rows, builds a Merkle tree of their canonical hashes, and calls `anchorBatch(bytes32 merkleRoot, uint64 fromId, uint64 toId, uint32 count)`
- `verifyEntry(bytes32 leaf, bytes32[] proof, bytes32 root)` — a view function proving one audit entry belongs to an anchored batch
- Store the proof path in MySQL against each audit row so the UI can show it without recomputing
- Events: `BatchAnchored`

The security property to state in the dissertation: an administrator with full database access can still alter or delete an audit row, but cannot do so without breaking the Merkle proof against a root already written to a chain they do not control. Tampering becomes **detectable**, which is the honest claim; "tamper-proof" is not.

### 6. `InvestigativeAccess.sol` — supervised police access, enforced by code

- `requestAccess(bytes32 requestHash, bytes32 docketHash, uint8 scopeMask, uint64 expiresAt)` — `ZRP_OFFICER` only; reverts if `expiresAt` is more than 30 days out
- `decide(bytes32 requestHash, bool approved, uint8 narrowedScopeMask)` — `ZRP_SUPERVISOR` only, **and the contract must revert if `msg.sender` is the requesting officer**. Separation of duties enforced by the chain, not by a policy class
- `revoke(bytes32 requestHash)` — supervisor only
- `isAccessActive(bytes32 requestHash, uint8 requiredScope) view returns (bool)` — the PHP application calls this before releasing any tenancy data to a ZRP officer
- Scope is a bitmask: `1 = identity_summary`, `2 = current_residence`, `4 = tenancy_history`
- Events: `AccessRequested`, `AccessDecided`, `AccessRevoked`, `AccessExpired`

This contract turns FR13–FR16 from the dissertation into enforceable rules. Make that point in Chapter 4.

---

## Integration architecture

Raw PHP cannot sign Ethereum transactions comfortably, and you should not try to make it. Use a **hybrid signing model** — and document the reasoning, because an examiner will ask why there are two paths.

### Path A — user-signed (MetaMask, in the browser)

Used when the action *is* the person's attestation and must be attributable to them:

- Landlord proposes a tenancy
- **Tenant confirms a tenancy** (the critical one)
- Council endorses a property
- ZRP supervisor approves or revokes investigative access

Flow: PHP renders the page with the contract address, ABI and pre-encoded call data → browser JS (ethers.js v6 via CDN or bundled) requests `eth_requestAccounts` → user signs in MetaMask → JS posts the transaction hash back to PHP → PHP stores it as `pending` → a backend watcher confirms it and updates the record to `confirmed`.

**The rule:** the database record is never marked `ACTIVE` on the strength of a submitted transaction hash alone. Wait for the receipt and the event log. A user can send a hash for a transaction that later reverts.

### Path B — system-signed (Node bridge service)

Used for automated, non-attributable anchoring:

- Audit Merkle batch anchoring
- Certificate issuance and automatic revocation on tenancy end
- Scheduled expiry sweeps

Build a small **Node.js chain bridge** (`bridge/`, Express + ethers.js) listening on `127.0.0.1:3001`, never exposed to the internet. PHP calls it over localhost with a shared secret header. It holds the system wallet key, signs, submits, and returns the transaction hash.

Endpoints: `POST /anchor/certificate`, `POST /anchor/batch`, `POST /revoke/certificate`, `GET /status/:txHash`, `GET /health`.

### Path C — the event indexer (the piece most projects forget)

A long-running Node process subscribing to all contract events, writing them into a MySQL `chain_events` table. **Contract events are the source of truth for on-chain state, not the transaction receipts your app happens to have seen.** The indexer must:

- Backfill from block 0 on first run, then follow the head
- Be idempotent — keyed on `(txHash, logIndex)` — so a restart never double-writes
- Track a `last_indexed_block` cursor and survive Ganache restarts (detect a chain reset by comparing the genesis block hash, and re-index cleanly rather than serving stale data)
- Expose its lag (head block minus last indexed block) for the health dashboard

### PHP-side components to add

```
app/Services/Chain/
    ChainBridgeClient.php     HTTP client for the Node bridge
    ChainReader.php           read-only JSON-RPC calls via cURL (eth_call, eth_blockNumber)
    RecordCanonicaliser.php   THE canonical serialiser — write and test this first
    AnchorService.php         decides what gets anchored and when
    ProofService.php          builds and verifies Merkle proofs
    IntegrityChecker.php      recomputes DB hashes and compares against chain
app/Repositories/
    ChainAnchorRepository.php
    ChainEventRepository.php
```

### Database additions

```sql
chain_anchors        id, record_type, record_id, record_hash, contract_address,
                     tx_hash, block_number, block_timestamp, status
                     (pending|confirmed|failed|reverted), gas_used, confirmed_at
chain_events         id, contract, event_name, tx_hash, log_index, block_number,
                     args_json, indexed_at   UNIQUE(tx_hash, log_index)
chain_accounts       user_id, address, verified_at, signature_proof
audit_merkle_batches id, merkle_root, from_audit_id, to_audit_id, count,
                     tx_hash, block_number, anchored_at
audit_logs           + merkle_batch_id, merkle_proof_json, leaf_hash
integrity_checks     id, run_at, records_checked, mismatches_found, report_json
```

**Wallet binding:** a user proves control of an address by signing a nonce with `personal_sign`; PHP recovers the signer and binds it. Never trust an address the browser simply claims.

**Degrade gracefully.** If the chain is unreachable, POTVMS must keep working: records save to MySQL with anchor status `pending`, a queue retries, and the UI shows an honest "awaiting anchor" state rather than an error. A verification system that stops working when a node goes down is worse than one with no chain at all. Build and test this path deliberately — kill Ganache mid-demo and show it degrading cleanly.

---

## Visual and interactive features

The blueprint's design preference applies: **modern, clean, no emojis — use inline SVG icons and SVG-based visualisations.** Build these as progressive enhancements over server-rendered PHP; the pages must remain readable with JavaScript disabled.

### 1. Certificate Provenance Timeline

The centrepiece. On any certificate page, an animated vertical SVG timeline showing the full chain of custody:

```
 Property anchored  ──●── block 1,204 · 0x7a3f… · Landlord A
 Council endorsed   ──●── block 1,207 · 0x9b2c… · Harare City Council
 Tenancy proposed   ──●── block 1,251 · 0x4e8d… · Landlord A
 Tenancy confirmed  ──●── block 1,253 · 0x1f6a… · Tenant A        ◄ both parties
 Certificate issued ──●── block 1,288 · 0xc07b… · POTVMS
 Integrity verified ──●── checked 14:32 today · hashes match
```

Each node expands to show the transaction hash, block number, gas used and the exact hash committed. Nodes pulse while pending and settle when confirmed. This single view is what makes the value of the blockchain layer legible to a non-technical examiner.

### 2. Live Tamper-Detection Panel

For each record, recompute the hash from current database content and compare against the chain:

- **Match** — green shield, "Verified against block 1,288", with the hash shown in monospace
- **Mismatch** — red panel, a field-level diff showing which values differ from what was committed, and when the anchor was made

Include a **"Simulate tampering"** control, visible only in demo mode, that alters a database field directly via SQL and shows the panel turning red in real time. This is the most persuasive thirty seconds of any defence demo: it proves the system detects what it claims to detect, rather than asserting it.

### 3. Embedded Block Explorer

A lightweight explorer inside the admin workspace — no external tools. Streaming list of the latest blocks (SSE or polling), each expandable to show its transactions, decoded POTVMS events, gas used and the actor's role (resolved from `chain_accounts`, so it reads "Tenant A confirmed tenancy", not a bare hex address). Searchable by transaction hash, block number, address, or record hash.

### 4. Merkle Tree Visualiser

For any audit entry, render the Merkle path as an interactive SVG tree: the leaf highlighted, the sibling hashes along the proof path, and the root marked with the block in which it was anchored. Animate the recomputation step by step — leaf, hash with sibling, hash with next sibling, arrive at the root — with a green tick when it matches the anchored root. Nothing else explains Merkle proofs to an examiner this quickly.

### 5. Transaction Lifecycle Indicator

A reusable component showing `signing → submitted → pending (n confirmations) → confirmed`, with the block number appearing as it lands, and a clear failure state showing the revert reason decoded from the contract. Attach it to every MetaMask action so users are never left staring at a frozen button.

### 6. Attestation Network Graph

A force-directed SVG graph of the verified relationship web: institutions, properties, landlords and tenants as nodes; on-chain attestations as edges. Edge thickness by attestation count, colour by record type, node size by degree. Filter by date range and watch the network grow. Clicking any node opens its provenance timeline. For a dissertation, one screenshot of this communicates "centralised, auditable register" better than three pages of prose.

### 7. Chain Health Dashboard

Block height, indexer lag, pending anchors, average gas per anchor type, anchor success rate, and a sparkline of transactions per hour. Include the total gas cost of the whole demo dataset converted to an indicative fiat figure — a cost-feasibility number for Chapter 1.8 that most student projects cannot produce.

### 8. Public QR Verification with On-Chain Proof

Extend the existing public verify page (no login, per `POTVMS.md` §5.8). It shows validity status, and now also: the anchoring block, the transaction hash, and a **"Verify independently"** panel giving the contract address, the ABI fragment and the exact `eth_call` — so a sceptical bank officer can confirm the certificate without trusting the POTVMS website at all. Still no personal data, ever.

### 9. ZRP Access Grant Monitor

For the supervisor workspace: active grants as cards with a live SVG countdown ring to `expiresAt`, the approved scope as a bitmask badge, every on-chain action listed, and a one-click revoke that writes to the chain. Expired grants grey out automatically because the contract stops returning `true` — no background job required to enforce it.

### 10. Integrity Heartbeat

A nightly cron re-verifies every anchored record and writes to `integrity_checks`. The admin dashboard shows a calendar heatmap of daily verification runs, green for clean, amber for pending anchors, red for mismatches. A permanent, visible claim that the register has not been quietly edited.

---

## Testing requirements

**Contracts (Hardhat/Chai):**
- Every access-control revert path — especially that a supervisor cannot approve their own request, and a non-tenant cannot confirm a tenancy
- Overlapping tenancy rejection
- Certificate expiry by time manipulation (`evm_increaseTime`)
- Merkle proof verification, including a deliberately invalid proof
- Target above 90% contract coverage and include the report as dissertation evidence

**Integration (PHPUnit):**
- Canonical hash reproducibility: PHP and JavaScript produce byte-identical hashes for the same record (test this against fixtures in both languages)
- Anchor lifecycle: pending → confirmed on receipt
- Reverted transaction never marks a record active
- Chain unreachable → graceful degradation, correct queue behaviour
- Tamper detection: mutate a row directly in SQL, assert the integrity checker flags it
- Indexer idempotency: replay the same block range, assert no duplicate rows

**New test cases for the dissertation (continuing from TC28 in `POTVMS.md` §11.3):**

| ID | Verifies |
|---|---|
| TC29 | A tenancy stays inactive until the tenant's own address confirms it on chain |
| TC30 | Editing a tenancy row directly in MySQL causes the integrity panel to report a mismatch |
| TC31 | Certificate verification via `eth_call` succeeds with no POTVMS session and no wallet |
| TC32 | A ZRP supervisor cannot approve a request they submitted — the transaction reverts |
| TC33 | An audit entry's Merkle proof validates against the anchored root; a tampered entry does not |
| TC34 | Revoked and expired certificates return the correct status from the contract |
| TC35 | With the chain stopped, records still save and are queued for anchoring; the UI reflects this honestly |

---

## Deliverables

1. `contracts/` — six Solidity contracts, NatSpec-documented, with Hardhat tests and coverage report
2. `bridge/` — Node signing service, localhost-only, shared-secret authenticated
3. `indexer/` — event indexer with backfill, idempotency and chain-reset detection
4. `app/Services/Chain/` and repositories — PHP integration layer
5. `database/migrations/` — new tables as numbered SQL files, consistent with the existing migration runner
6. `public/assets/js/chain/` — MetaMask integration and the SVG visualisation components
7. `database/seeds/` — demo dataset producing a populated provenance timeline and network graph on first run
8. `docs/METAMASK-SETUP.md`, `docs/CHAIN-ARCHITECTURE.md`, `docs/DEMO-SCRIPT.md`
9. `bin/demo-reset.php` — one command that resets Ganache state, redeploys, reseeds and reindexes, so the demo is repeatable under defence pressure

---

## Dissertation impact — produce this as a separate section

The blockchain layer changes the academic document, and the change must be written, not implied:

- **New objective** to add to §1.5, phrased in the same voice as the existing six: *"To anchor property, tenancy and certificate records to a blockchain so that any alteration of a stored record is independently detectable."*
- **New functional requirements FR17–FR22**: anchor records on chain; require two-party on-chain attestation for tenancy activation; expose public on-chain certificate verification; anchor audit batches by Merkle root; enforce investigative-access separation of duties on chain; detect and report record tampering
- **Chapter 2 additions**: blockchain for land and property registries (the Republic of Georgia and Sweden land registry pilots are the standard citations), Merkle trees and data-integrity proofs, the on-chain/off-chain personal-data debate under data protection law, permissioned versus public chain trade-offs
- **Chapter 3**: a new weakness of the current system — no institution can detect alteration of a centralised register by its own operators
- **Chapter 4**: revised architecture (a fourth tier), contract designs, the hybrid signing rationale, and the hash-not-content decision with its legal grounding
- **Chapter 5**: contract test coverage, gas cost analysis, and the tamper-detection demonstration
- **Limitations to state honestly**: Ganache is a development chain, so the prototype demonstrates the mechanism rather than a production trust model; a real deployment needs a permissioned consortium chain (council, ZIMRA, ZRP, banks as validators) or a public chain with costed gas; and "tamper-evident" is the correct claim, not "tamper-proof"

State that last point plainly rather than overselling. A project that precisely bounds what its blockchain layer does defends far better than one that claims immutability it cannot deliver.

---

## Build order

Do not build features first. Build in this sequence, testing each stage before moving on:

1. `RecordCanonicaliser` in PHP and JS, with cross-language fixture tests — everything downstream depends on hash reproducibility
2. Contracts with full Hardhat test coverage
3. Deployment scripts and the seeded demo dataset
4. Node bridge and event indexer
5. PHP integration layer and new migrations
6. MetaMask flows, starting with tenancy confirmation (the highest-value one)
7. Visual features, starting with the provenance timeline and the tamper-detection panel
8. Integrity heartbeat, health dashboard and the demo reset script

Report progress after each stage. If any stage reveals that the design in this prompt is wrong, say so and propose the correction rather than working around it silently.
