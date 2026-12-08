# POTVMS Phase 5: the blockchain integrity layer

Scope: `POTVMS-blockchain-prompt.md`. System blueprint: `POTVMS.md`.

This file is **binding for the implementation**. Where it differs from the prompt, §2 says why. The prompt asks us to "say so and propose the correction rather than working around it silently".

## 0. Reading guide

The file grew stage by stage, and its history is kept rather than rewritten. **Read it this way: where two sections
differ, the later one wins.** Each amendment section says what it supersedes, and a superseded rule is marked in place
(for example §2 C4, "Superseded by §18.3").

| Sections | What they are | Superseded by |
|---|---|---|
| §1–§11 | The original design: what goes on chain, the canonical form, record schemas, contracts, signing paths, modes, Merkle trees, integrity checks, the demo accounts | §12 onwards, where they differ |
| §2 | Corrections to the build prompt (C1–C13), the reasoning behind the design | C4 by §18.3 |
| §12 | Stages 1–2 review: attestations pin what was shown, sealed imports, occupancy per space, time rules, pause, ZRP, RCS-1 rules 9–10 | §3–§6 where they differ |
| §13–§14 | Stages 3–4: tables, who writes what, configuration, demo seeding, `chain-demo`, chain resets, audit batches, PHP clients | §15 onwards |
| §15 | Stage 3–4 review: what TWO_PARTY does and does not prove (F1), bridge failure handling (F2), indexer health, calldata pinning, the dev-chain guard (F8) | §12–§14 where they differ |
| §16 | Stage 5 core: `ChainMode`, `AnchorService::prepare`, the lifecycle endpoints, effects, the anchor-chain job, wallet binding, `ChainFake` | §13–§15 where they differ |
| §17 | The end-to-end run: wallet-sim, the offer in the lifecycle JSON, persistence, a clock for simulations, TC35 recovery | §14–§16 where they differ |
| §18 | Second security review: ZRP subjects pinned (`zrp_request` v2), post-backs verified with the node, the blinded stand hash and the public proof's limits, the admin's property steps, renewals, the binding challenge, the council workspace | §2–§17 where they differ |
| §19 | Operations: the demo reset, a second development instance, Docker's container network mode | §14 (where `chain-demo` keeps its files), §6 and §15 F8 (the loopback rule, inside containers only) |
| §20 | Saving leads on chain: a save with a Path A counterpart prepares its step at once and the record's page opens MetaMask by itself; Path B saves show their live indicator | §16.3 (the markup contract gains `data-chain-autostart`) |

Sections added after §19 follow the same rule.

**By topic, the sections that currently decide:**
- **Canonical form:** §3, §12 (rules 9–10, fault order), §18.1 (schema versions).
- **Keys and commitments:** §2 C1–C3, §4, §18.3 (blinded stand hash).
- **Contracts:** §5 and §12.
- **Signing paths and post-backs:** §6, §15 F6, §16.2–§16.4, §17.2, §18.2, §20 (saves that lead into a signature).
- **Indexer:** §6, §13, §15 F3–F5 and F7.
- **Seeding, resets, the demo reset:** §13, §14, §15 F9–F10, §17.3, §19.
- **Wallet binding:** §15 F1, §16.7, §18.6.
- **ZRP:** §5, §12 F7, §18.1, `docs/CHAIN-ZRP.md`.
- **Integrity checking and tampering:** §9, §12, `docs/CHAIN-INTEGRITY.md`.
- **Public verification:** §2 C2, §18.3, `docs/CHAIN-INTEGRITY.md` §2.
- **Docker:** §19.3.

**The other documents:**
- `docs/CHAIN-INTEGRITY.md` and `docs/CHAIN-ZRP.md` are the module guides.
- `docs/CHAIN-E2E.md` covers the end-to-end runs.
- `docs/METAMASK-SETUP.md` covers the wallet.
- `docs/DEMO-SCRIPT.md` is the defence walkthrough.
- `docs/DISSERTATION-IMPACT.md` is the chapter-by-chapter text for the dissertation.
- `docs/setup-docker.md` covers Docker.

The honest limits are listed in `docs/DISSERTATION-IMPACT.md` §7. They are drawn from §7, §15 F1 and §18.3.

## 1. What the layer does

It makes consequential POTVMS records **tamper-evident**, not tamper-proof. Properties, endorsements, tenancies, certificates, ZRP access grants and the audit trail each get a commitment written to an EVM chain. Anyone who holds a record, or a certificate's QR code, can check it against the chain without trusting the POTVMS database or its operators.

**No personal data goes on chain.** On chain there are only 32-byte keys and commitments, enum-like status and reason codes, timestamps, and pseudonymous addresses. The map from an address to a user lives in MySQL (`chain_accounts`).

Tiers: MySQL + PHP (as today), plus a fourth tier made of:
- the chain: Ganache in development;
- a localhost-only **Node bridge** that signs system transactions;
- a **Node indexer** that mirrors contract events into MySQL;
- the user's **MetaMask**, for attestations only a person can make.

## 2. Corrections to the prompt (and why)

| # | Prompt says | We do | Why |
|---|---|---|---|
| C1 | Records are identified on chain by their content hash (`tenancyHash`, `certHash`, …) | Each record has a **stable key** plus a **content commitment**. key = `keccak256("potvms:<type>:" ‖ id)`; commitment = `keccak256(canonical record)`. Contracts store key → {commitment, state}, and a legitimate edit re-commits under the same key with an event, so history is kept. | Legitimate edits happen (an address fix, a move-out date). With content-as-identity every edit would orphan the endorsement, the tenancy and the certificates hanging off it. |
| C2 | `certHash` is looked up on the public verify page | The certificate key is `keccak256("potvms:certificate:" ‖ verify_token)`. | The QR/link token is what a bank officer holds, so they can compute the key **themselves** and `eth_call verify(key)` without trusting the site (TC31). The token is 256-bit random, so keys can't be enumerated. |
| C3 | `keccak256` of a canonical record | The canonical record of anything carrying personal data includes a **32-byte random salt**, kept off chain in `chain_anchors`. | A hash of low-entropy personal data (an ID number, a date, an address) is brute-forceable. It would be pseudonymous, not anonymous, under the Data Protection Act. A salted hash is a hiding commitment. |
| C4 | `standHash = keccak256(normalised stand)` | We kept it: `keccak256("potvms:stand:" ‖ normalised stand)`, unsalted on purpose. **Superseded by §18.3:** the stand hash on chain is now blinded with an installation secret, `keccak256("potvms:stand:v2:" ‖ secret ‖ ":" ‖ normalised stand)`. | On-chain duplicate detection needs a deterministic hash. A stand/cadastre number identifies land, not a person. But a stand has so little entropy that the unsalted hash inverts by enumeration, and a certificate's public chain data leads to it (§18.3), so only POTVMS can compute it now. |
| C5 | Tenancy overlap is per `propertyHash` | Overlap is per **space**: space key = `keccak256("potvms:space:" ‖ property id ‖ ":" ‖ (unit id or "whole"))`. | A multi-occupancy property holds many concurrent tenancies. TC14 is "one tenancy at a time per single space". |
| C6 | Add `merkle_batch_id`, `merkle_proof_json`, `leaf_hash` to `audit_logs` | A separate table `audit_merkle_leaves(audit_log_id PK, seq, batch_id, leaf_hash, proof_json)`. | `audit_logs` has DB triggers rejecting every UPDATE and DELETE (append-only, §5.13). Adding columns filled in later would need UPDATEs. |
| C7 | `anchorBatch(root, fromId, toId, count)` with numeric audit ids | Audit ids are UUIDs, so batches cover a contiguous range of `audit_merkle_leaves.seq` (BIGINT, assigned at batching in `created_at, id` order). | There is no numeric audit id to range over. |
| C8 | "PHP recovers the signer" (wallet binding) | The **bridge** recovers the `personal_sign` signer (`POST /recover`); PHP checks the result and binds. | This PHP has no GMP or secp256k1. A hand-rolled ECDSA recovery in PHP would be a security liability. The check stays server-side; the browser's claim is never trusted. |
| C9 | "Council endorser" as a role | A new institution sub-role `endorser` for council-type institutions (demo: Harare City Council), with its own small workspace. | The blueprint's prototype stand-in is the admin (§5.3). On chain the attestation must be attributable to the council, not to the operator the chain is meant to check. The admin's in-app endorsement stays when the chain layer is off. |
| C10 | Only users sign attestations | Pre-chain demo history, whose parties hold no demo wallet, is brought on chain by `import*` functions (admin only). They are flagged `imported`, with their own events. | Only 10 dev wallets exist. The seeded history (about 80 tenancies) must still appear in the provenance and network views, and it must not pose as two-party attestations. The UI labels it "Imported record (pre-chain)". |
| C11 | `endTenancy` by either party; expiry sweeps by the system | Lapse and expiry are computed **at view time** from `block.timestamp` (a tenancy past `endDate`, a certificate past `expiresAt`). `endTenancy` is only for early or explicit ends. A certificate on an ended tenancy reads **REVOKED** at view time, or **EXPIRED** if it expired before the end. | No transaction or unbounded loop is needed, and nothing can be forgotten by a cron job. The DB still marks rows as today; the integrity checker compares the two. |
| C12 | ethers.js v6 in the browser via CDN | No CDN: the CSP is `script-src 'self'`. MetaMask is driven through raw EIP-1193 (`eth_requestAccounts`, `eth_sendTransaction`, `personal_sign`, `eth_getTransactionReceipt`). Calldata is ABI-encoded by PHP. A vendored `js-sha3` (MIT) gives keccak for the in-browser Merkle and hash checks. | Smaller, CSP-clean, and nothing has to be trusted from a third-party host. |
| C13 | `AccessExpired` event | Emitted by a permissionless `expire(key)` housekeeping call (the indexer's sweep calls it). `isAccessActive` never depends on it. | An event needs a transaction. Enforcement comes from the view function, as the prompt intends. |

## 3. Canonical serialisation (RCS-1): the most important rule

One function in PHP (`App\Services\Chain\RecordCanonicaliser`) and one in JS (`public/assets/js/chain/canonical.js`, UMD, used by the browser, the bridge, the indexer and the tests). They must produce **byte-identical** output. `tests/fixtures/canonical/*.json` holds the cases, and both test suites assert the same bytes and hashes.

Rules. This is a subset of RFC 8785 (JCS), restricted so that no float or locale rule can differ between languages:
1. The input is a JSON object. Values may be objects, arrays, strings, **integers** within ±(2^53−1), `true`, `false` or `null`. Floats, NaN, Infinity and bigger integers are **rejected**.
2. Object keys are sorted by their **UTF-16 code units** (as JCS; for our ASCII keys this is plain byte order). Duplicate keys are impossible. Arrays keep their order.
3. No whitespace anywhere.
4. Strings must be valid UTF-8 and are **not** normalised; callers pass what is stored. They are escaped exactly as JCS:
   - `"` becomes `\"` and `\` becomes `\\`;
   - `\b \f \n \r \t` use those short forms;
   - any other U+0000–U+001F is written as `\u00xx` in lowercase hex;
   - nothing else is escaped: not `/`, not non-ASCII.
5. Integers are written in decimal with no leading zeros and no plus sign; `-0` becomes `0`.
6. `null` values are **kept** (explicit null), not dropped.
7. Output is UTF-8 bytes. **hash = keccak256(output bytes)**, written as 0x-prefixed lowercase hex.
8. Every record object carries `"t"` (the type) and `"v"` (the type's schema version: 1, except `zrp_request`, which is 2 since §18.1). The field list per type and version is fixed (§4); unknown or missing fields are an error. A field-list change is always a new version, recorded per anchor in `chain_anchors.schema_version`.

Keccak-256 is the original Keccak with 0x01 padding, **not** NIST SHA3-256. PHP has no native keccak256, so `App\Core\Keccak` is a pure-PHP implementation tested against published vectors:
- `keccak256("")` = `0xc5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470`
- `keccak256("abc")` = `0x4e03657aea45a94fc7d47ba826c8d667c0d1e6e33a64a036ec44f58fa12d6c45`

Keys (§2 C1, C2, C5) are `keccak256` of the UTF-8 string shown, not of a canonical object.

## 4. Record schemas (v1; `zrp_request` v2 since §18.1)

Dates (SQL `DATE`) are `"Y-m-d"` strings. Datetimes are `"Y-m-d H:i:s"` strings as stored (Africa/Harare local, no conversion). Encrypted columns are **decrypted** before canonicalising, so a key rotation never changes a commitment. HMAC lookup hashes are never included, because they change when `HASH_PEPPER` rotates.

| type `t` | fields besides `t`, `v` | salt |
|---|---|---|
| `property` | `id`, `stand` (normalised: trimmed, internal whitespace collapsed to one space, upper-cased), `address`, `city`, `locality`, `property_type`, `occupancy_type`, `managed_by` (institution id) | yes |
| `tenancy` | `id`, `reference`, `property_id`, `unit_id`, `tenant_profile_id`, `landlord_institution_id`, `start_date`, `end_date` | yes |
| `certificate` | `id`, `reference`, `tenancy_id`, `tenant_profile_id`, `holder_name`, `certified_address`, `certified_city`, `certified_unit_label`, `disclose_address`, `issued_at`, `expires_at` | yes |
| `zrp_request` (v2) | `id`, `reference`, `officer_user_id`, `institution_id`, `docket_reference`, `lawful_purpose`, `requested_scope` (sorted list), `requested_expires_at`, `subjects` (sorted list, possibly empty, of `"national_id:<normalised>"` / `"passport:<normalised>"`: every subject row of the request, decrypted from `subject_identifier_encrypted`). v1 had no `subjects`. | yes |
| `institution` | `id`, `code`, `type`, `access_level` | yes |
| `audit_entry` | every `audit_logs` column: `id`, `actor_user_id`, `actor_institution_id`, `actor_role`, `action`, `subject_type`, `subject_id`, `outcome`, `purpose`, `query_digest`, `ip_address`, `user_agent`, `context`, `created_at` (`"Y-m-d H:i:s.u"`) | no (only the Merkle root goes on chain) |

The salt is 32 random bytes as lowercase hex in field `"salt"`, stored in `chain_anchors.salt`.

Status fields are **not** part of commitments. Status lives in contract state and in the DB, and the integrity checker compares the two (§9).

**On-chain time.** A `DATE` becomes the unix time of 00:00 Africa/Harare (UTC+2, no DST) that day. A `DATETIME` becomes its unix time read as Africa/Harare. An open end date is 0.

## 5. Contracts (Solidity ^0.8.20, Hardhat 2, OpenZeppelin 5, EVM shanghai)

All live in `contracts/contracts/`. Every state-changing function checks `registry.paused()` and reverts with custom errors. Everything is NatSpec-documented.

1. **POTVMSRegistry**
   - `enum Role { NONE, PLATFORM_ADMIN, ISSUER, COUNCIL, LANDLORD, TENANT, INSTITUTION, ZRP_OFFICER, ZRP_SUPERVISOR, AUDITOR }`, with one role per address.
   - `accessLevel` (1 validity, 2 confirmation, 3 investigative, 4 oversight) for INSTITUTION, ZRP and AUDITOR addresses. `institutionOf(address)` returns a bytes32 institution commitment, used for same-institution checks.
   - `grantRole` and `revokeRole` are admin only and emit events. `pause` and `unpause` are admin only.
   - The admin transfer is two-step. The deployer is the first admin.
2. **PropertyAnchor**
   - `anchorProperty(key, standHash, contentHash)`: a LANDLORD becomes the manager; a stand already in use reverts.
   - `recommit(key, contentHash)`: manager or admin.
   - `endorseProperty(key)`: COUNCIL only.
   - `transferManagement(key, newManager)`: the current manager or the admin; the new manager must be a LANDLORD; the history is kept as events.
   - `importProperty(key, standHash, contentHash, manager, endorsed)`: admin, flagged as imported.
   - Events: `PropertyAnchored`, `PropertyEndorsed`, `ManagementTransferred`, `PropertyRecommitted`, `PropertyImported`.
3. **TenancyAttestation**
   - `proposeTenancy(key, propertyKey, spaceKey, tenant, contentHash, startDate, endDate)`. Only the property's current manager may call it. The property must be endorsed, the tenant must have role TENANT, and `endDate` must be 0 or greater than `startDate`.
   - `confirmTenancy(key)`: only the named tenant. The overlap check against ACTIVE tenancies on the same space runs **here**, since only confirmed tenancies occupy a space.
   - `rejectTenancy(key, reasonHash)`: the tenant.
   - `endTenancy(key, reasonCode)`: the manager or the tenant.
   - `recommit` and `importTenancy`: admin, flagged as imported, may be ACTIVE or ENDED.
   - `isActive(key)` is a view that respects start and end dates at `block.timestamp`.
   - Events: `TenancyProposed`, `TenancyConfirmed`, `TenancyRejected`, `TenancyEnded`, `TenancyRecommitted`, `TenancyImported`.
   - The code comments state the two-party argument (prompt §3).
4. **CertificateRegistry**
   - `issueCertificate(key, tenancyKey, contentHash, issuedAt, expiresAt)`: ISSUER or PLATFORM_ADMIN; the tenancy must be ACTIVE.
   - `revokeCertificate(key, reasonCode)`: ISSUER or PLATFORM_ADMIN.
   - `importCertificate`: admin.
   - `verify(key)` returns `(Status status, uint64 issuedAt, uint64 expiresAt, uint256 blockNumber)`, where `Status { UNKNOWN, VALID, EXPIRED, REVOKED }`, derived per §2 C11.
   - `recordOf(key)` gives the content hash and tenancy key for integrity checks.
   - Events: `CertificateIssued`, `CertificateRevoked`, `CertificateImported`.
5. **AuditAnchor**
   - `anchorBatch(root, fromSeq, toSeq, count)`: ISSUER or PLATFORM_ADMIN; sequences must be contiguous with the previous batch.
   - `verifyEntry(leaf, proof, root)` is a view that returns false for a root never anchored.
   - Uses OpenZeppelin `MerkleProof` (sorted-pair keccak), so PHP and JS build trees the same way (§8).
   - Event: `BatchAnchored`.
6. **InvestigativeAccess**
   - `requestAccess(key, docketHash, scopeMask, expiresAt)`: ZRP_OFFICER only, with `expiresAt` no more than 30 days out.
   - `decide(key, approved, narrowedScopeMask)`: ZRP_SUPERVISOR of the **same institution**. It reverts if `msg.sender` is the requesting officer, and the narrowed scope must be a subset of the request.
   - `extend(key, newExpiresAt)`: a supervisor, capped at 30 days from now.
   - `revoke(key)`: a supervisor.
   - `expire(key)`: anyone, after expiry; emits only.
   - `isAccessActive(key, requiredScope)` is a view.
   - Scope bits: 1 = identity_summary, 2 = current_residence, 4 = tenancy_history.
   - Events: `AccessRequested`, `AccessDecided`, `AccessExtended`, `AccessRevoked`, `AccessExpired`.

Reason codes (uint8) are listed in `contracts/REASON-CODES.md` and mirrored in PHP (`App\Services\Chain\ReasonCodes`).

Deployment writes `storage/chain/deployment.json`: chainId, genesis hash, deploy block, and each contract's address and ABI. The PHP app, bridge and indexer read addresses from there and nowhere else.

## 6. Signing paths

- **Path A, user-signed (MetaMask):**
  - tenancy propose, confirm, reject and end;
  - council endorsement;
  - ZRP request, decide, extend and revoke;
  - property anchoring by the landlord.

  PHP renders `{to, data, chainId}`, the browser sends it, and posts back `tx_hash`. The anchor is stored as `pending`. The DB state changes **only** when the indexer has seen the matching event in a mined receipt: TC29, and "never ACTIVE on a hash alone".
- **Path B, system-signed (bridge, account 0 / ISSUER):**
  - certificate issue and revoke;
  - audit batches;
  - role grants after wallet binding;
  - imports;
  - `expire` housekeeping.

  The bridge listens on `127.0.0.1:3001` only and requires an `X-Bridge-Secret` header. It serves `POST /anchor/certificate`, `/revoke/certificate`, `/anchor/batch`, `/grant-role`, `/recover` and `/call/:method` (generic, allow-listed), plus `GET /status/:tx` and `/health`.
- **Path C, the indexer:**
  - backfills from the deploy block, then follows the head;
  - is idempotent on `UNIQUE(tx_hash, log_index)`;
  - keeps its cursor in `chain_state`;
  - detects a chain reset by the genesis hash (`chain_state.genesis_hash`) and re-indexes cleanly;
  - exposes its lag;
  - applies confirmed events to `chain_anchors`, and through PHP-agnostic SQL to pending attestations.

## 7. Chain modes and graceful degradation

`config('chain.enabled')` is **false by default**, and in every existing test. Nothing changes when it is off.

When the chain layer is on:
- **System anchors** are queued in `chain_anchors` (status `pending`). The `anchor-chain` cron job retries with backoff and moves them to `submitted`, then to `confirmed`, `failed` or `reverted`. Records always save in MySQL first (TC35).
- **User attestations** need the chain. If it is unreachable, the page says so honestly and offers a retry. The DB record stays in its pre-attestation state; it never errors out and never goes active.
- A dev-chain banner shows whenever the chain id is 1337.
- A startup guard refuses any other chain id unless `ALLOW_PRODUCTION_CHAIN=1`. No private key ever lives in the repository. Dev keys live in a git-ignored `.env` for the bridge, and Ganache's published keys are acceptable only on chain 1337.

## 8. Merkle trees (audit batches)

- **Leaf** = `keccak256(RCS-1 bytes of the audit_entry)`.
- **Tree:** pairs are sorted then concatenated, as `keccak256(min(a,b) ‖ max(a,b))` (OpenZeppelin `MerkleProof`). An odd node is promoted unchanged to the next level. A one-leaf tree's root is the leaf.
- **Proof:** the list of sibling hashes from leaf to root. The PHP `ProofService` and the JS tree must agree with the fixtures in `tests/fixtures/merkle/`.

## 9. Integrity checking

`IntegrityChecker` recomputes each anchored record's commitment from the current DB row and compares it with:
1. the anchored commitment in `chain_anchors`;
2. the on-chain value (`recordOf` / `eth_call`);
3. for status, the chain's derived status against the DB status.

A mismatch in (1) or (2) is **tampering**. `chain_anchors.canonical_encrypted` stores the canonical JSON at anchor time, encrypted, so the UI can show a **field-level diff**. That diff is advisory; the proof is the hash.

The nightly `integrity-check` job writes `integrity_checks`. TC30 covers the demo "Simulate tampering" control, which is available only when `APP_ENV=local` and `chain.demo_mode=1`, and whose own use is audited.

## 10. Demo accounts (Ganache `-d`)

Mnemonic: `myth like bonus scare over problem client lizard pioneer submit female collect` (public test keys, chain 1337 only).

| # | Address | POTVMS account |
|---|---|---|
| 0 | 0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1 | admin@potvms.test (PLATFORM_ADMIN, deployer, ISSUER via the bridge) |
| 1 | 0xFFcf8FDEE72ac11b5c542428B35EEF5769C409f0 | council@hararecity.test, new: Harare City Council, institution role `endorser` (COUNCIL) |
| 2 | 0x22d491Bde2303f2f43325b2108D26f1eAbA1e32b | landlord@kopje.test (Landlord A: Kopje Property Managers) |
| 3 | 0xE11BA2b4D45Eaed5996Cd0823791E0C93114882d | chipo.landlord@potvms.test (Landlord B) |
| 4 | 0xd03ea8624C8C5987235048901fB614fDcA89b117 | tendai@potvms.test (Tenant A) |
| 5 | 0x95cED938F7991cd0dFcb48F0a06a40FA1aF46EBC | farai.mazarura@inbox.test (Tenant B) |
| 6 | 0x3E5e9111Ae8eB78Fe1CC3bb8915d5D461F3Ef9A9 | verifier@cbz.test (INSTITUTION, level 2) |
| 7 | 0x28a8746e75304c0780E011BEd21C72cD78cd535E | officer@zrp.test (ZRP_OFFICER) |
| 8 | 0xACa94ef8bD5ffEE41947b4585a84BdA5a3d3DA6E | supervisor@zrp.test (ZRP_SUPERVISOR) |
| 9 | 0x1dF62f291b2E969fB0849d99D9Ce41e2F137006e | auditor@oversight.test (AUDITOR) |

The prompt's names "Makwanya Properties" and "Throgmorton Letting Agency" map to the existing demo landlords, so the PHP demo, the screenshots and `test-acc.md` stay consistent.

## 11. Stack notes

The PHP application stays framework-free with no npm build step. Node is used only in `contracts/`, `bridge/` and `indexer/`, each with its own `package.json`, never in the PHP request path. Browser JS is plain files under `public/assets/js/chain/`.

New migrations use the **171+** range. Test IDs continue at **TC29–TC35**.

## 12. Amendments from stages 1–2 (binding; they supersede §3–§6 where they differ)

These came out of the adversarial reviews. Each has regression tests in `contracts/test/security-review.test.js` or in the shared fixtures.

**Attestations pin what the signer was shown (review F1).** A signature over a bare key could later be pointed at edited content.
- `confirmTenancy(key, expectedDigest)`, where digest = `keccak256(abi.encode(propertyKey, spaceKey, tenant, contentHash, startDate, endDate))`. The `proposalDigestOf(key)` view returns it.
- `endorseProperty(key, expectedStandHash, expectedContentHash)`.
- `decide(key, expectedRequestDigest, approved, narrowedScopeMask, narrowedExpiresAt)`, where digest = `keccak256(abi.encode(officer, docketHash, scopeMask, expiresAt))`, from `requestDigestOf(key)`.

PHP computes these digests from **its own rows** and puts them in the MetaMask calldata, so the user signs exactly what the page showed.

**The admin cannot manufacture two-party records through the import door (F2).** This closes the `import*` door only. Role enrolment is a second door, so TWO_PARTY does not hold against the operator: see §15 (F1) for what it does and does not prove.
- `POTVMSRegistry.sealImports()` is one-way: after it, every `import*` reverts with `ImportsSealed`. The demo seed seals once the history import is done.
- `CertificateRegistry.provenanceOf(key)` returns UNKNOWN, TWO_PARTY or IMPORTED, and `TenancyAttestation.isTwoPartyAttested(key)` says whether both parties signed. The provenance timeline and the public "Verify independently" panel show this.
- A tenancy `recommit` (renewal) is signed by the property's **current manager**, mirroring `TenancyService::renew`: fixed term only, the end kept or extended, never on a lapsed tenancy. It moves from Path B to **Path A**.

**Occupancy (F3).** Occupancy is keyed on chain by `(propertyKey, spaceKey)`; the C5 formula is unchanged. The indexer and `IntegrityChecker` flag any event whose `spaceKey` is not `ChainKeys::spaceKey(property_id, unit_id)` of the DB row, and any Path A event whose sender is not the wallet bound to the acting DB user.

**Time.** Tenancy end dates are **inclusive**: a tenancy is active while `startDate ≤ now < endDate + 86400`. A certificate is EXPIRED when `now ≥ expiresAt`. A lapsed tenancy cannot be renewed and a term cannot be shortened, so a derived REVOKED or EXPIRED never flips back to VALID (F4).

**Pause (F5).** Pause blocks new claims, but protective writes still work while paused: `endTenancy`, `revokeCertificate`, ZRP `revoke` (which the admin may also call on any grant), `AuditAnchor.voidBatch`, `sealImports`, `revokeRole`, the admin transfer, and `unpause`. `isAccessActive` **fails closed** (false) while paused.

**ZRP (F7).**
- A grant is active only while its officer still holds ZRP_OFFICER in the same institution.
- Approving a revoked officer's request reverts with `OfficerNotActive`.
- `confirmTenancy` re-checks that the proposer still manages the property and that it is still endorsed (F8). The admin can cancel a proposal through `rejectTenancy`.

**Codes and batches.**
- Reason codes: tenancy end is 1 LEASE_COMPLETED, 2 TERMINATED_EARLY, 3 DISPUTE_ENDED, 255 OTHER. Certificate revoke is 1 TENANCY_ENDED, 2 ADDRESS_CHANGED, 3 ADMIN_REVOKED, 255 OTHER. 0 is rejected.
- Audit batches: `MAX_BATCH_SIZE` 10,000. `voidBatch(root)` is admin only, allowed only after the anchoring key has lost issuer rights; voided roots fail `verifyEntry`, and `nextSeq` never rolls back.
- `IntegrityChecker` recomputes each batch root from **all** leaves `fromSeq..toSeq` in order and compares both the root and the count. A per-entry proof alone shows membership, not position.

**RCS-1 additions.**
- **Rule 9:** at most 64 nested containers, counting the top level (reason `depth`).
- **Fault order:** depth on entering a container, then all keys of an object, then values in canonical key order.
- **Rule 10:** ids in records and key derivations must be **lowercase** UUIDs.
- **§4 audit_entry:** every string field except `created_at` is "text". Stored bytes that are valid UTF-8 become a JSON string; any other bytes become `{"bytes":"<lowercase hex>"}`, with exactly one form per value. Audit rows are append-only and must always be committable.
- **Node readers:** they must read audit text columns as **binary** (a Buffer), or take the record PHP built. A utf8 decode turns bad bytes into U+FFFD and yields a different leaf.
- **Failure handling:** a `ChainEncodingException` while anchoring is a **permanent** failure that raises an integrity alert, never an endless retry. The same exception while re-checking an anchored record is a **mismatch**.

**Found along the way.** A `0xFF` byte in a User-Agent made MariaDB refuse the audit insert, so 403/419/429 rejections went unaudited. `Request::userAgent()` now replaces invalid bytes. `tests/Feature/.../HostileUserAgentAuditTest` covers it.

**Evidence.**
- Contracts: 233 Hardhat tests, 100% statements, branches, functions and lines (`docs/evidence/contract-coverage.txt`), plus the gas report `docs/evidence/contract-gas.txt`.
- Canonical layer: 587 PHP and 311 JS tests on the same fixtures, with a sha256 manifest so a deleted case fails both suites.

## 13. Stages 3–4 contracts (binding)

**Tables.** Migrations `102_add_endorser_institution_role.sql` and `171_create_chain_tables.sql` add:
- `chain_state` (single row: cursor, genesis, lag);
- `chain_events` (UNIQUE tx_hash + log_index);
- `chain_anchors` (pending → submitted → confirmed | reverted | failed | orphaned);
- `chain_accounts` and `chain_binding_nonces`;
- `audit_merkle_batches` and `audit_merkle_leaves` (append-only `audit_logs` untouched);
- `integrity_checks`.

**Who changes what.**
- The **indexer** (Node) is the only writer of `chain_events` and `chain_state`. It moves `chain_anchors` rows from submitted to confirmed, reverted or orphaned by matching `tx_hash`, and verifies that the sender is the expected `signer_address` (see §12).
- The indexer never changes a domain row (tenancies, properties, …). **`App\Services\Chain\ChainSyncService`** (PHP, stage 5, run by the worker and cron) applies confirmed anchors to domain state through the normal services, with their guards and an audit entry in the same transaction, then sets `chain_anchors.applied_at`.
- The **bridge** (Node) only signs and submits Path B transactions and recovers `personal_sign` signers. It writes nothing to MySQL; PHP records the returned `tx_hash` on the anchor row.

**Configuration.**
- **PHP:** `config('chain.*')` comes from `config/env.php`: `CHAIN_ENABLED`, `CHAIN_RPC_URL`, `CHAIN_ID` (1337), `CHAIN_BRIDGE_URL` (http://127.0.0.1:3001), `CHAIN_BRIDGE_SECRET`, `CHAIN_DEMO_MODE`, `ALLOW_PRODUCTION_CHAIN`, `CHAIN_DEPLOYMENT_PATH` (storage/chain/deployment.json).
- **Node:** reads `bridge/.env` and `indexer/.env` (git-ignored), which `php bin/chain-env.php` generates from the PHP config so there is one source of truth. Variables:
  - chain: `CHAIN_RPC_URL`, `CHAIN_ID`, `DEPLOYMENT_PATH`, `ALLOW_PRODUCTION_CHAIN`;
  - bridge: `BRIDGE_PORT`, `BRIDGE_SECRET`, `BRIDGE_SIGNER_KEY` (dev key 0 only on chain 1337);
  - database: `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`;
  - indexer: `INDEXER_POLL_MS`, `INDEXER_CONFIRMATIONS`.

**Demo chain seeding.**
- `php bin/chain-seed-plan.php` builds `storage/chain/seed-plan.json` from the live demo DB and inserts the matching `chain_anchors` rows (pending, with salts and encrypted canonical JSON). The plan covers:
  - role grants for the 10 wallets (§10) and institution commitments;
  - **live Path A flows** for records whose actors hold demo wallets: the Kopje and Chipo properties anchored by their landlords and endorsed by the council; Tendai's and Farai's tenancies proposed and confirmed two-party; their certificates issued by the system; officer@zrp.test's still-valid requests decided by supervisor@zrp.test;
  - `import*` calls for the rest of the history;
  - finally `sealImports()`.
- `contracts/scripts/seed-demo.js` executes the plan with the right dev signer for each step (chain 1337 only) and writes `storage/chain/seed-result.json`. `php bin/chain-seed-plan.php --apply=storage/chain/seed-result.json` records the tx hashes, and the indexer then confirms them.
- Records that cannot be anchored honestly stay "not anchored (pre-chain)" and are listed in the plan's `skipped` section: ZRP grants that have already expired, and requests by officers without a wallet.

## 14. Stage 3–4 integration (binding)

**The development chain controller.** `php bin/chain-demo.php <command> …` runs the local chain lifecycle. Several commands run in order in one call, and the first failure stops the run. It is refused when `APP_ENV=production`, when `CHAIN_ID` is not 1337, and when `CHAIN_RPC_URL` is not a local http URL. `bin/demo-reset.php` (stage 8) is built from these commands:
- `up`: Ganache 7.9.2 (`-d`, chain 1337, shanghai) on the `CHAIN_RPC_URL` port, taken from the pinned devDependency in `indexer/` or `bridge/`. The PID goes in `storage/chain/ganache.pid` and the log in `ganache.log`. If the port is taken by a process the script did not start, it refuses and names the PID.
- `deploy`: `contracts/scripts/deploy.js`. It is refused when the running chain instance already has the contracts; `--force` overrides.
- `env`: `php bin/chain-env.php`.
- `seed`: plan, execute, then `--apply`. It resumes an interrupted run of the same plan.
- `index`: one indexer pass (`--once`).
- `status`: processes, node head, deployment, indexer cursor and lag, anchors of this chain instance by action and status, and anchors of earlier instances.
- `down`: stops what the script started, and only that.
- `bridge-up` / `bridge-down` and `indexer-up` / `indexer-down`: the bridge and the following indexer as background processes.
- `bridge-check [--size=N]`: see below.
- `fresh`: `down up deploy env seed index bridge-check status`: a new chain with the demo register and every audit batch built so far.

Windows detail: PHP's `proc_open` lets a child inherit every inheritable handle, including the pipe the script's own output goes to, so a piped run would never finish while Ganache runs. Background processes are therefore started through PowerShell `Start-Process` (ShellExecute, nothing inherited) as `cmd /c node … >> log`. Before stopping a PID, the script checks that the process's command line still names the script it started.

**Configuration.** The bridge needs `CHAIN_BRIDGE_SECRET` (at least 32 characters) in `config/env.php`. `env` then writes it to `bridge/.env`. `CHAIN_ENABLED` stays false: nothing here switches the PHP application onto the chain.

**Chain resets.** A restarted Ganache is a new chain instance, with a new genesis hash:
1. **Indexer.** On its next pass it clears `chain_events` and orphans the old instance's anchors (`last_error 'chain_reset'`): those confirmed or submitted there, and those still `pending` with that instance's `genesis_hash` (seed steps that never ran). Pending anchors tied to no instance wait. The indexer then waits for a `deployment.json` of the new instance.
2. **Seeding.** The seed plan is per chain instance. `seed` on the new instance plans afresh: new salts, new commitments, new pending anchors under the new genesis. Orphaned anchors stay as history and are never confirmed again.
3. **Transaction hashes.** Ganache `-d` replays identical transactions (role grants, `sealImports`, re-anchored audit batches) under identical hashes, and `chain_anchors.tx_hash` is unique. `ChainSeedPlanner::apply` and `AuditBatchService::recordSubmitted` therefore release a hash still held by an anchor of another instance (`ChainAnchorRepository::releaseTxHashFromOtherChains`).
4. **Redeploying on a seeded chain.** A redeploy on the same instance is not seedable, because the planner already holds anchors for that genesis. `deploy` refuses it unless `--force`, and the clean path is `down up deploy seed`.

**Audit batches (Path B).** `App\Services\Chain\AuditBatchService`:
- `buildNext(deployment, max, queue)` collects the oldest uncollected `audit_logs` rows in `(created_at, id)` order. It numbers them with explicit contiguous `seq` values (never AUTO_INCREMENT gaps) and stores, in one transaction, the leaves with proofs, the batch (`built`), a pending `anchorBatch` anchor and an audit entry `chain.audit_batch.build`. The anchor has `record_key` and `content_hash` equal to the root, the calldata PHP encoded, and `next_attempt_at` set only when `queue` is true (the anchor-chain job).
- `anchorExisting` re-anchors a built batch on a new instance under the same root and range (`chain.audit_batch.reanchor`). A voided batch is never re-anchored.
- `recordSubmitted` and `recordFailed` record the bridge's answer (`chain.anchor.submit`).
- `markAnchored` sets the batch to `anchored` once its anchor is confirmed. This stands in for `ChainSyncService` until stage 5.
- `recheck` recomputes every leaf from the audit row and the root from all leaves in seq order, and checks each stored proof. A malformed stored value is a mismatch, not an error (§12).

`bridge-check` proves Path B end to end:
1. `GET /health` must be ok.
2. It re-anchors, in seq order, every batch the running chain has not anchored yet; with none, it builds one batch of `--size` entries.
3. Each batch is sent through `POST /anchor/batch?wait=1`, and one indexer pass must confirm it.
4. `AuditAnchor.verifyEntry` must accept a stored proof and reject a tampered leaf.

After a reset, one `bridge-check` restores every earlier batch before anything new is built.

**Indexer: calldata for Path B.** The mined input must equal `chain_anchors.calldata` byte for byte on **either** path (`calldata_mismatch`), and since §15 (F5) every anchor must record it (`calldata_missing`). ABI encoding is canonical: PHP's `Abi` and the bridge's ethers produce identical bytes (checked on a live `anchorBatch`), and `seed-demo.js` sends the plan's calldata verbatim. A seed or bridge step that altered a commitment therefore never confirms.

**PHP clients** (registered lazily in `Bootstrap`; built only when asked for):
- `ChainDeployment::fromConfig`.
- `ChainReader`: read-only JSON-RPC over cURL with `chainId`, `blockNumber`, `block`, `genesisHash`, `call`, `view(deployment, contract, fn, args)`, `code` and `receipt`. It raises `ChainUnavailableException` or `ChainRpcException`, the latter with revert `data`, and its messages never contain the RPC URL.
- `ChainBridgeClient`: `health`, `anchorBatch`, `issueCertificate`, `revokeCertificate`, `grantRole` (with the address's signed binding, §15), `call` (the allow-list), `recover` and `status`. It sends `X-Bridge-Secret`, never an Origin header, and accepts only a loopback URL. It raises `ChainBridgeException` with `httpStatus`, `errorCode`, `revertName`, `txHash`, `from`, and the handling order of §15 (F2): `mayBeMined()`, `isTransient()`, `isAlreadyDone()`; or `ChainUnavailableException`.
- Repositories: `ChainStateRepository` (`current()` with lag, node reachability and heartbeat age, `eventCounts()`, `roleGrants()`), `AuditMerkleRepository`, and `ChainAnchorRepository::actionStatusCounts` / `statusCountsByGenesis`.

## 15. Amendments from the stage 3–4 review (binding; they supersede §12–§14 where they differ)

Each finding has a regression test named after it (e.g. "review F5") in the PHP, bridge, indexer or contracts suites. Migration `172_chain_review_fixes.sql` adds the columns below.

**What TWO_PARTY proves, and what it does not (F1).**
- §12's sealed imports close one door. Role enrolment is a second one: whoever controls the admin key, or the bridge secret, can enrol wallets it generated itself as COUNCIL, LANDLORD and TENANT, and then produce TWO_PARTY tenancies and certificates with them. The demo seed does exactly this, openly, with the published Ganache keys (`demo_seed` bindings).
- So TWO_PARTY means "signed by two distinct wallets the platform enrolled". It holds against a lone landlord and against a lone tenant: neither can create a residence record alone. It does **not** hold against the operator. The dissertation must state this in its limitations, next to "tamper-evident, not tamper-proof".
- What this build does about it:
  - `POST /grant-role` requires the enrolled address's own `personal_sign` binding. The bridge recovers the signer and refuses unless it is that address (`BINDING_SIGNER_MISMATCH`). The secret alone can no longer enrol a wallet whose key its holder does not have.
  - `ChainStateRepository::roleGrants()` lists every wallet holding a role on the indexed chain with its binding: `signature` (the holder proved the key), `demo_seed` (a demo re-enactment), or none (an enrolment POTVMS cannot attribute: an alert). `chain-demo status` prints it. The stage 5 `IntegrityChecker` must flag every grant without a binding.
  - Stage 7: whatever a `demo_seed`-bound wallet attested is labelled "Demo re-enactment" in the provenance timeline and the public "Verify independently" panel.
- The binding message, produced by stage 5's wallet binding and checked by the bridge, has one field per line. Other lines may follow; these four appear exactly once:
  ```
  POTVMS wallet binding
  Address: 0x<the address, lowercase>
  Chain ID: <chain id>
  Nonce: <32–128 lowercase hex digits from chain_binding_nonces>
  ```
- Future work, not built: a second authority (the council, or a multisig) for LANDLORD and COUNCIL grants would make enrolment itself two-party. It needs a contract change.

**A lost answer never loses a mined transaction (F2).**
- Once `eth_sendRawTransaction` may have reached the node, the bridge never answers an error without the hash. A lost reply is 504 `SUBMIT_UNCERTAIN` with `txHash` and `from`. A receipt that cannot be read under `?wait=1` gives 202 `pending` with the hash.
- `ChainBridgeException` is handled in this order, which replaces §14's "`isTransient()` for 5xx":
  1. `mayBeMined()` (a hash is present): record the anchor as submitted with that hash, and let the indexer settle it. The indexer requeues the anchor if the node never saw the hash. Never resend it as a new transaction.
  2. `isTransient()` (nothing was sent: 502, 503, `Paused`): keep the anchor pending.
  3. `isAlreadyDone()` (`RootAlreadyAnchored`, `CertificateExists`, `AlreadySealed`, `RoleAlreadyAssigned`): an earlier attempt may have landed. Check the chain and find that transaction before marking anything failed.
  4. Anything else: failed.
- `AuditBatchService::recordBridgeFailure()` implements this for audit batches. On `RootAlreadyAnchored` it reads `AuditAnchor.batchOf(root)`. With the same range, the `BatchAnchored` log's transaction is recorded as submitted and the indexer confirms it with its usual checks. With another range, the anchor fails (`root_range_mismatch`). `bridge-check` uses it. Stage 5's anchor-chain job must do the same for certificate issues (`CertificateExists`, then `recordOf`) and revocations.

**Honest indexer health (F3).** `chain_state.rpc_ok_at` holds the last successful probe and `rpc_error_since` the start of the current outage. While the node is unreachable `head_block` is stale, so the lag is **unknown** (null), never 0. `ChainStateRepository::current()` adds `chain_reachable`: true when the last probe is at most `PROBE_FRESH_SECONDS` (60) old, false during an outage, and null when nobody has probed recently (no indexer running).

**Every process sees a rewind (F4).** `chain_state.last_indexed_hash` holds the cursor block's hash. Each pass compares it with the node's block at that height, so a fresh `--once` process notices a rewind even when the rewound blocks held no events.

**An anchor pins everything it means (F5).**
- Every `chain_anchors` row records its calldata. `ChainAnchorRepository::insert` refuses a row without it, and the indexer fails one with `calldata_missing`. Stage 5 encodes the calldata in PHP (`ChainDeployment::encodeCall`) before calling the bridge, as `AuditBatchService` does.
- For a function that commits content, the committed argument must equal `content_hash` (`content_missing`, `content_mismatch`): `contentHash`, `commitment`, `expectedContentHash`, `docketHash`, the import tuple's `contentHash`, and an audit batch's `root` (`indexer/src/anchors.js` `CONTENT_ARGUMENTS`).
- So "confirmed" means the chain holds exactly the anchored commitment and arguments.

**Path A senders (F6).** For a user-signed anchor the indexer always requires the acting user's bound wallet (§12 F3). `signer_address` never replaces that lookup: a row whose `signer_address` names another wallet is `sender_mismatch`, and no binding is `sender_unbound`. `ChainAnchorRepository::markSubmitted` stores a reported sender only on Path B rows.

**Fair settlement (F7).** At most 200 submitted anchors per pass: first those whose transaction already has indexed events, then the rest round-robin by `chain_anchors.last_checked_at`. A pile of unknown hashes never blocks newer anchors. Stage 6 should still rate-limit Path A hash post-backs per user.

**The development chain is not a web API (F8).** `chain-demo up` runs `bridge/scripts/dev-chain.js`:
- Ganache 7.9.2 (`-d`, chain 1337, shanghai) with **locked accounts**, so it never signs with its own keys;
- in front of it, a loopback JSON-RPC guard on the `CHAIN_RPC_URL` port. Requests without an `Origin` header (local programs) pass unchanged. A browser extension (MetaMask) passes, except `evm_*`, `miner_*`, `personal_*`, `debug_*`, `admin_*`, `txpool_*` and node-side signing. Any other `Origin` gets 403 with no CORS headers. The `Host` header is checked;
- Ganache itself listens on an ephemeral loopback port under a random 256-bit path.

Residual exposure: local programs are trusted. Anyone who can run code on the machine can call `evm_*` or sign with the public keys; that is what a development chain is. `docs/METAMASK-SETUP.md` (stage 6) must say that MetaMask reaches the chain through the guard, and `docs/DEMO-SCRIPT.md` (stage 8) that time travel (`evm_increaseTime`) is run from the command line, never from a page.

**Seeding (F9, F10).**
- `--apply` accepts a later successful attempt of a step it had recorded as failed or reverted. The anchor becomes `submitted` again (counted as `resubmitted`), and `chain.anchor.resubmit` keeps the previous status and code in the audit trail.
- `seed-demo.js` finds revert data wherever ethers and Ganache put it (so `Paused` decodes), and prints `--apply` as the next step only when the run is COMPLETE. It treats a role already held as done only when the role, the access level **and** the institution all match; any other membership is a failed step (`role_mismatch`).
- An `already_done` step carries the transaction that granted the role (its `RoleGranted` log), so the indexer checks it like any other. Without one it is closed as `failed / already_done_untraced`, never left pending.

**Serialised batch builders (F11).** `AuditBatchService::buildNext` takes the named lock `<database>:audit_merkle_batch` (`GET_LOCK`, 30 s) around the build. Concurrent builders queue instead of deadlocking on the seq gap lock.

**Smaller hardening (F12, F13).**
- The bridge never decompresses a body: any `Content-Encoding` is 415, and other body-parser refusals are 400, not 500.
- `ChainReader` ignores proxy environment variables (`CURLOPT_PROXY ''`, `CURLOPT_NOPROXY '*'`), like `ChainBridgeClient`.

## 16. Stage 5 core: the contracts the domain modules build on (binding)

This section is what the property/tenancy, certificate/integrity and ZRP modules call. It supersedes §13–§15
where they differ. Migration `173_chain_anchor_apply_state.sql` adds `chain_anchors.apply_attempts`,
`apply_error` and `apply_next_at`.

### 16.1 Chain mode (`App\Services\Chain\ChainMode`)

| Method | Meaning |
|---|---|
| `enabled()` | `config('chain.enabled')` **and** the §7 guard passes. Every chain code path starts here: off means nothing changes anywhere. |
| `configured()`, `guardProblem()` | the raw flag; why the guard refuses the chain id (null when it does not) |
| `devChain()`, `chainId()` | chain 1337 or not |
| `demoMode()` | layer on, `CHAIN_DEMO_MODE`, and `APP_ENV=local` |
| `walletNetwork()` | `{chain_id, chain_hex, name, rpc_url, currency}` for MetaMask (`CHAIN_WALLET_RPC_URL`, default `CHAIN_RPC_URL`; `CHAIN_NETWORK_NAME`) |
| `layoutData($viewer)` | every layout's `$chain`: `enabled` (the Wallet entry in the account menu) and `banner` |

The banner (`partials/chain-banner.php`, under the top bar in `layouts/app` and `layouts/public`) shows while the
layer is on against chain 1337: what the development chain is, and the indexer's last word on the node
(reachable, unreachable or unknown; never a live call from the page). When the guard refuses the configured
chain, signed-in users see "Blockchain checks off" and only the admin sees why. Nothing shows while the layer is
off, or on an allowed production chain.

### 16.2 Requesting a chain write: `AnchorService::prepare()`

```php
$this->db->transaction(function () use ($user, $tenancy): void {
    // your own guard->authorize(), your own domain writes and audit entry …
    try {
        $request = $this->anchors->prepare(ChainActions::CONFIRM_TENANCY, ['id' => $tenancy['id']], $user);
    } catch (AnchorRefusedException $e) {
        // nothing was written: show $e->userMessage() (or branch on $e->reason)
    }
});
```

`prepare(string $action, array $recordRow, ?AuthUser $actor, array $opts = []): AnchorRequest` runs inside the
caller's transaction (a SAVEPOINT). It creates ONE pending `chain_anchors` row and audits it
(`chain.anchor.prepare`: action, path, record type and id, record key, content hash, digest; never personal data).

- **The row is re-read by id** (`ChainRecordRepository`), so the commitment always hashes the stored columns,
  including the caller's uncommitted writes. Pass `['id' => …]`. Account actions take the binding row
  `['id' => chain_accounts.id, 'address' => …]`.
- **Commitments.** An action that commits content gets a fresh 32-byte salt, the RCS-1 content hash and the
  encrypted canonical JSON (`canonical_encrypted`). Attestations instead pin the commitment already
  **confirmed** on chain (§12 F1), recomputed from the row as it is now with that commitment's salt:
  - `endorse_property` pins the property's commitment;
  - `confirm_tenancy` pins the proposal's, and its digest must equal the one the landlord proposed, computed
    with the tenant's current wallet;
  - `decide_access` pins the request's digest.
- **Calldata** is encoded here (`ChainDeployment::encodeCall`). It is mandatory for every anchor (§15 F5).
- **Path A** (the path in `ChainActions::MAP`):
  - the actor must have linked a wallet that already holds a role on chain;
  - `signer_address` is that wallet (§15 F6: the indexer checks the real sender against the binding);
  - `actor_user_id` is the actor, and `next_attempt_at` stays NULL: the person's wallet sends it, never the system;
  - a newer prepare of the same action on the same record by the same actor closes the older unsent one
    (`failed / superseded`), so a page never offers two transactions for one step.
- **Path B**: `next_attempt_at` is now, so the anchor-chain job sends it. `actor_user_id` is the acting user
  when there is one (it may be null). Record your MySQL change first, then prepare, in one transaction: the record
  is saved whatever the chain does (TC35).
- **Nothing changes on the domain row.** A Path A attestation changes it only when the confirmed anchor is
  applied (16.5; TC29).

`$opts` per action (anything else is ignored; everything is validated):

| Action | `$opts` |
|---|---|
| `grant_role` | `role` (int, not NONE or PLATFORM_ADMIN), `institution_id` (?string), `access_level` (int) |
| `import_property` | `manager` (?address), `endorsed` (bool) |
| `recommit_property` | `reset_endorsement` (bool, default false) |
| `transfer_management` | `new_manager` (address) |
| `reject_tenancy` | `reason_hash` (?bytes32, default zero: the reason text stays off chain) |
| `end_tenancy` | `reason_code` (`ReasonCodes::TENANCY_END`) |
| `import_tenancy` | `tenant` (?address), `ended_at` (unix, default 0), `end_reason` (default 0) |
| `revoke_certificate` | `reason_code` (`ReasonCodes::CERTIFICATE_REVOKE`) |
| `import_certificate` | `revoked_at` (unix, default 0), `revoke_reason` (default 0) |
| `decide_access` | `approved` (bool); when approved, `approved_scope` (a list or "a,b", a non-empty part of the request) and `expires_at` ("Y-m-d H:i:s"; an earlier expiry than requested narrows it) |
| `extend_access` | `expires_at` ("Y-m-d H:i:s") |

`propose_tenancy` names the tenant's linked wallet, which must hold TENANT on chain. `anchor_audit_batch` is not
prepared here (`AuditBatchService`).

**Refusals.** `AnchorRefusedException` carries a `$reason`, and nothing is written. `userMessage()` says each
reason in plain words: show it as the honest state.

| `$reason` | When |
|---|---|
| `chain_disabled`, `deployment_missing` | the layer is off; no usable deployment |
| `wallet_unbound`, `role_pending`, `actor_required` | Path A: no linked wallet; its role is not on chain yet; no acting user |
| `counterparty_unbound`, `counterparty_role_pending` | the tenant a proposal names has no wallet, or no TENANT role yet |
| `not_on_chain` | the commitment the action pins is not confirmed yet |
| `record_changed` | the row no longer hashes to the pinned commitment: edited without a recommit, or tampered with |
| `proposal_mismatch` | the proposal digest differs from the landlord's (e.g. the tenant relinked since) |
| `invalid_option`, `unencodable`, `unsupported`, `record_missing` | a bad `$opts` value; the row breaks an RCS-1 rule; audit batches; no such record |

Also: `request($anchorId)` and `latestFor($recordType, $recordId, ?$action, ?$actorUserId)` return an
`AnchorRequest` (null when none), e.g. to show a pending step again after a reload. The caller's own guard decides
who may see it.

**`AnchorRequest`**: `id, action, path, contract, function, to, data, chainId, from, recordType, recordId,
recordKey, status, txHash, lastError, applied, actorUserId`, plus `isUserSigned()`, `statusPath()`, `postPath()`
and `chainHex()`.

### 16.3 Rendering a Path A step: `partials/chain-action.php`

```php
// controller
'chainAction' => $anchors->viewData($request, ['title' => 'Confirm on chain', 'done_url' => url('/tenant/tenancies/' . $id)]),
// view
<?php require __DIR__ . '/../../partials/chain-action.php'; ?>
```

`viewData($request, $options)` builds everything the partial needs, including the contract's error selectors.
Options: `title`, `lead`, `button`, `done_url`, `return_url`. The partial renders:
- the **Transaction Lifecycle Indicator**: sign in your wallet → submitted → pending (block, n confirmations) →
  confirmed and recorded, or failed with the decoded reason;
- the no-JavaScript path, "Sign without MetaMask": the call's `to` and `data`, and a form to paste the hash.

The **markup contract** that `public/assets/js/chain/wallet.js` binds is documented at the top of the partial:
- `[data-chain-action]` with `data-chain-anchor`, `-to`, `-data`, `-id`, `-hex`, `-name`, `-rpc`, `-currency`,
  `-from`, `-status-url`, `-post-url`, `-stage`, `-tx`, `-retryable`, `-done-url`, `-errors`, `-static`;
- inside it: `[data-chain-steps] > li[data-step=sign|submit|mine|confirm]`, `[data-chain-message]`,
  `[data-chain-send]`, `[data-chain-retry]`, `[data-chain-cancel]` and `[data-chain-form]`.

wallet.js, in order:
1. connects, and checks that the selected account is the linked wallet;
2. switches to chain 1337, adding it first if MetaMask does not know it;
3. preflights the call with `eth_call`, so a revert is decoded before anything is signed;
4. sends exactly `data`, with value 0;
5. posts the hash back, keeping it in sessionStorage until the server has it;
6. polls until the anchor is applied.

Every wait can be stopped, and a failure offers "Try again". `window.POTVMSWallet` exposes `connect`,
`ensureChain`, `personalSign`, `sendTransaction`, `preflight`, `decodeRevert`, `describeError`, `postForm`,
`getJson`, `bindAction`, `bindWallet` and `bindAll` for the other chain scripts. wallet.js is in the shared
head, so no view links it.

Styles live in `chain.css` §1 (`.chain-action`, `.chain-steps`, `.chain-message`, `.chain-banner`, the wallet
page). Each module styles only its own section: §2 tenancy, §3 certificates and integrity, §4 ZRP. The design
gallery shows every state at `/_design?only=chain`.

### 16.4 The lifecycle endpoints (`config/routes/80_chain.php`)

**`GET /chain/anchors/{id}`** (auth). Only the acting user or the platform admin; anyone else gets 403 (audited).
The JSON holds `id, action, path, status, stage, tx_hash, block_number, head_block, confirmations, error,
error_text, retryable, applied, apply_error, chain_id, updated_at`:
- `stage` is signing, queued, pending, confirmed, applied or failed;
- `confirmations` is head − block, from the indexer;
- there is no calldata and no personal data.

**`POST /chain/anchors/{id}/tx`** (`tx_hash`; roles tenant, landlord, institution.endorser, officer, supervisor, and
platform_admin since §18.4):
- the acting user only, Path A only, `0x` followed by 64 hex digits;
- since §18.2, the node must know the hash as THIS step's transaction (sent by the user's linked wallet, to the
  anchor's contract, with exactly its calldata), or it is refused: 422 `tx_mismatch`, 409 `tx_unknown` (not seen
  yet: wallet.js asks again), 503 `chain_unreachable`;
- the anchor becomes `submitted`, and the linked wallet stays the expected sender (a claimed `from` is ignored);
- it is accepted while `pending`, or `failed` / `reverted` unless it can never succeed (`superseded`, a reset
  chain: `AnchorLifecycleService::NOT_RETRYABLE`); the same hash twice is answered as it stands;
- it is refused (409) for a stale chain, a wallet changed since the prepare, or a hash another anchor holds;
- rate limit `chain_tx`: 30 posts per 15 minutes per user, every post counted;
- JSON with `Accept: application/json`; as a form it redirects to `return` (an application path) with a message.

### 16.5 Applying confirmed anchors: effects (`App\Services\Chain\Effects`)

`ChainSyncService` runs in the `chain-sync` job and every worker pass. It takes each **confirmed** anchor with
`applied_at` NULL, in chain order (block, then event), and in ONE transaction:
1. locks the anchor;
2. runs the effect registered for its action;
3. sets `applied_at` and audits `chain.anchor.apply`.

It is idempotent: a second run finds nothing, and two runs cannot both apply one anchor.

```php
final class ConfirmTenancyEffect extends AbstractChainEffect   // implements ChainEffect
{
    protected const ACTIONS = [ChainActions::CONFIRM_TENANCY];

    public function __construct(UserRepository $users, private readonly TenancyService $tenancies)
    {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        // $anchor: the locked chain_anchors row; $event: the matched chain_events row with 'args', or []
        // $this->actor($anchor): the acting user as an AuthUser (also the request context's user meanwhile)
    }
}
```

Rules for effects:
- **Register** the class in `ChainEffects`, in **your module's list** (`TENANCY`, `INTEGRITY`, `ZRP`; `CORE`
  belongs to chain-core). Exactly one effect per action (`ChainSyncTest` checks it). An action with no effect is
  simply marked applied.
- Change domain rows **through your normal service**, with its guard and its own audit entry, inside the
  transaction you are given.
- Be **idempotent against the database**. The demo seed re-enacts history MySQL already holds, so "already in
  that state" is success.
- Throw `ChainEffectException('state_conflict')` (any fixed code) when the chain and the row cannot be reconciled.
  The anchor then stays "confirmed, not applied" with `apply_error`, is never retried, and shows in the integrity
  views. A guard's 403 is treated the same way.
- Any other exception rolls back and is retried after 30 s, 2 min, 10 min and 30 min, at most
  `ChainSyncService::MAX_APPLY_ATTEMPTS` (5) times.
- Read what the chain did from `$event['args']` (bytes32 and addresses as lowercase hex, uints as decimal
  strings), never from the browser.

Core effects:
- `GrantRoleEffect` and `RevokeRoleEffect` keep `chain_accounts.chain_role` in step with the binding the anchor
  was made for (`record_id`);
- `AuditBatchEffect` marks the audit batch anchored, replacing the manual `markAnchored` of §14.

### 16.6 Sending Path B anchors: the anchor-chain job (`AnchorQueueService`)

Every run (the cron job `anchor-chain`, and every worker pass while the layer is on):

1. **Roles** (`WalletBindingService::reconcileRoles()`). It grants the role a signature-linked wallet now fits
   (e.g. a tenant whose identity was checked since), and revokes a role its account no longer fits (suspended,
   deactivated, moved to another role). It never touches the admin's wallet, never acts while that wallet's role
   write is in flight, and never retries a grant that failed for good.
2. **The audit batch** (`scheduleAuditBatch()`):
   - at most one batch anchor is unsettled at a time; an unscheduled one (e.g. left by `bridge-check`) is taken
     over;
   - the chain's `AuditAnchor.nextSeq` decides: a batch starting there is re-anchored (after a reset), and a
     database that disagrees builds nothing (`seq_mismatch`);
   - otherwise a new batch of up to `chain.audit_batch_max` (2000) rows is built, at most every
     `chain.audit_batch_seconds` (300).
3. **Due anchors** (`submitDue()`). Each goes through the bridge with the arguments **decoded from its own
   calldata**, so the indexer can compare the mined input byte for byte. A grant carries the wallet's stored
   binding (`binding_missing` / `binding_changed` fail it). A refusal is handled in the §15 F2 order, exactly:
   1. `mayBeMined()`: submitted with that hash, never resent;
   2. `isTransient()`, or no answer at all: stays pending with `attempts` + 1. The next attempt comes after 15 s,
      30 s, 1 min, 2 min, 5 min, 10 min and 30 min, then hourly, and the rest of the run waits without calling;
   3. already done: `AnchorReconciler` asks the chain and records the landed transaction, from its event log, as
      **submitted**; or it fails the anchor with why (`role_mismatch`, `record_mismatch`,
      `already_done_untraced`, `already_anchored`). The checks: grant, `memberOf` must match; revoke role,
      `roleOf` is NONE; seal, the `ImportsSealed` log; issue, `recordOf` holds this commitment and tenancy; revoke
      certificate, `statusOf` is REVOKED;
   4. anything else: failed, with the revert name or the bridge's code (lower-case).

**Amendment to §15 F2.** Besides `ChainBridgeException::ALREADY_DONE_REVERTS`, `CertificateNotValid` (for
revoke_certificate) and `NoRoleAssigned` (for revoke_role) mean "already done", for those actions only
(`AnchorQueueService::ALREADY_DONE_BY_ACTION`).

Writes about one record key go out in creation order: an earlier unsettled Path B anchor of the same key defers
the later one, so a revocation never overtakes its issue or grant. An anchor prepared for another chain instance
is closed as `failed / stale_chain`.

### 16.7 Wallet binding (`WalletBindingService`, `/account/wallet`)

**Routes.** `GET /account/wallet`, `POST /account/wallet/nonce` (`address`), `POST /account/wallet`
(`address, nonce, signature`) and `POST /account/wallet/unbind`, for every signed-in role. They are self-service,
like the password (`AuditorReadOnlyTest` lists them). They answer JSON with `Accept: application/json`, and work
as plain forms without JavaScript: the challenge is shown, signed in any wallet, and the signature pasted.

**The challenge** (`chain_binding_nonces`: 64 hex digits, ten minutes, the user's own) is the §15 message, with
lines that follow it:

```
POTVMS wallet binding
Address: 0x<lowercase address>
Chain ID: 1337
Nonce: <64 lowercase hex>
URI: <APP_URL>                      (since §18.6)
Account: AC-XXXX-XXXX               (since §18.6: the account code the user's wallet page shows)
Issued: <Y-m-d H:i:s> (Africa/Harare)
Expires: <Y-m-d H:i:s> (Africa/Harare)
Signing links this wallet to the POTVMS account above, on the site above. Sign it only there, and only if the account code is the one your wallet page shows. It costs nothing and sends no transaction.
```

Since §18.6 a challenge is issued for one address (`chain_binding_nonces.address`) and only a binding of that
address may use it (`nonce_address_mismatch`).

The server rebuilds it from the stored challenge, and the bridge recovers the signer (`/recover`). The wallet is
linked only when the signer is the claimed address. Any verified attempt uses the challenge up, so a replay
finds it gone; a bridge that does not answer leaves it usable (503).

**Rules.**
- One wallet per user, and one user per wallet.
- Linking another wallet replaces it in place (same binding id): the old wallet's unsent grant is superseded, and
  any role it holds, or is about to hold, gets a Path B `revoke_role`.
- Unlinking deletes the binding and queues the same revocation.
- The admin's deployer wallet is never granted or revoked.

**The role** comes from `ChainRoles::derive()`, which the seed planner uses too:

| POTVMS role | On chain |
|---|---|
| tenant (identity checked) | TENANT |
| landlord | LANDLORD, with its institution |
| institution.endorser | COUNCIL |
| institution.verifier | INSTITUTION, level 1 or 2 |
| institution.officer / supervisor | ZRP_OFFICER / ZRP_SUPERVISOR, level 3 |
| institution.auditor | AUDITOR, level 4 |
| platform_admin | none: the admin acts through the deployer wallet |

A pending tenant is linked without a role until the identity check; `reconcileRoles` then grants it.

**Audit** (addresses, never signatures):
- `chain.wallet.challenge`;
- `chain.wallet.bind`: success with the outcome bound, rebound or reproved; or denied with `nonce_invalid`,
  `nonce_expired`, `nonce_address_mismatch` (§18.6), `signature_invalid`, `signer_mismatch` or `address_taken`;
- `chain.wallet.unbind`;
- `chain.wallet.role`: granted or revoked, from the effects.

**Rate limits** per user, from any IP: `wallet_nonce` allows 10 challenges per 15 minutes, `wallet_bind` 5 failed
attempts per 15 minutes.

**Bridge amendment.** `POST /revoke-role {address}` (`ChainBridgeClient::revokeRole`) is a dedicated system
endpoint like `/grant-role`, and stays off `/call`. A revocation only removes a capability: it can never create an
attestation, and the registry refuses to revoke the admin.

### 16.8 Tests: `tests/Support/ChainFake.php`

```php
$chain = ChainFake::install($this, $this->db);        // the layer ON for this feature test, no real chain
$chain->bindWallet($userId, ChainFactory::WALLETS['tenant'], ReasonCodes::ROLE_TENANT);  // a signature binding
$request = $this->container()->get(AnchorService::class)->prepare(/* … */);
$chain->confirm($request->id);                         // "the indexer confirmed it" (event decoded from the calldata)
$chain->revert($request->id, 'TenancyOverlap');       // mined but reverted
$this->container()->get(ChainSyncService::class)->run();   // apply
$chain->chainDown(); $chain->bridgeDown();             // outages (TC35)
$chain->answerNext('/anchor/certificate', 504, [/* … */]); // script one bridge answer
$chain->onView('CertificateRegistry', 'recordOf', fn (array $args) => [/* … */]);   // script an eth_call
$chain->addLog(/* … */); $chain->head(120); $chain->signature($address, $message);
```

Every container the test builds (requests, `$this->container()`, jobs) gets the chain configuration (enabled,
chain 1337) and the fake clients. Every feature test can also use `FeatureTestCase::onEachContainer()` and
`withHeaders(['Accept' => 'application/json'])`. `RecordingChainEffect` shows how to register a test effect.

### 16.9 Worker and cron

While the layer is on, every pass of `bin/worker.php` runs `ChainSyncService::run()` and then the anchor-chain
work (roles, the audit batch, due anchors):
- it prints a `chain:` line only when something happened, and writes no `cron.run` entry per pass;
- a failure is logged and never stops the pass.

`bin/cron.php` discovers `anchor-chain` and `chain-sync`; both report "chain layer off" while it is.

### 16.10 Known limits of stage 5 core

- The domain effects (a tenancy active on confirmation, the endorsement, certificates, ZRP) belong to the domain
  modules (16.5). Until they are registered, confirmed attestations are marked applied without a domain change.
- `reconcileRoles` compares the role, not the access level or the institution; moving to another institution
  needs an unlink and a relink.
- "Pending (n confirmations)" comes from the indexer's head. With `INDEXER_CONFIRMATIONS=0` an anchor goes from
  submitted to confirmed in one indexer pass; meanwhile wallet.js shows the block from the wallet's own node.

## 17. End-to-end run: amendments (binding; they supersede §14–§16 where they differ)

The whole layer was run end to end on a real development chain: the app, Ganache behind the guard, the bridge,
a following indexer and the worker, with each attestation signed by the acting demo account's wallet. That run
is `docs/CHAIN-E2E.md`, `bin/chain-e2e.php` and `tests/Integration/Chain/ChainEndToEndTest.php`. These amendments
came out of it.

### 17.1 Development tools

- `contracts/scripts/wallet-sim.js` is the MetaMask stand-in, for chain 1337 and the ten published keys only.
  - It loads the real `wallet.js` in a window-like realm and gives it an EIP-1193 provider that holds one
    development key.
  - It talks to the guard as a wallet extension would (with an extension `Origin`).
  - Its commands are `accounts`, `sign`, `bind` and `unbind`.
- `bin/chain-session.php --as=<identifier>` creates a real signed-in session in the app's session store and prints
  the cookie and the CSRF token. It is the snapshot tool's sign-in, persisted, with no password and no second
  factor, and it is refused in production.
- `bin/chain-e2e.php` runs the end-to-end steps against the running development environment.

### 17.2 The lifecycle JSON offers the call (amends §16.4)

`GET /chain/anchors/{id}` also returns `offer`:
`{contract, function, to, data, value: "0x0", from, chain_id, chain_hex}`.
- It is filled only for the **acting user**, while a transaction may be sent (pending, or failed and retryable),
  and only on the running chain instance.
- It is `null` for the admin and after a hash is recorded.

The offer carries the same values the page renders for wallet.js (`data-chain-to`, `-data` and `-from`): keys,
commitments, codes and addresses only. This is what the chain will hold anyway.

### 17.3 The development chain (amends §14 and §15 F8)

- **A current clock for simulations.** Ganache mines only on a transaction, so on an idle chain `eth_call` and
  `eth_estimateGas` ran with a stale `block.timestamp`. The guard now mines one empty block before it forwards a
  simulation, whenever the latest block is from an earlier second than now. It never does so for a clock moved
  ahead with `evm_increaseTime`, and `startDevChain({freshClock: false})` turns it off.
- **Persistence.** `dev-chain.js --db=<dir>` keeps the chain in a directory, and `chain-demo up --persist` keeps it
  in `storage/chain/ganache-db`. A later `up --persist` resumes the SAME instance: same genesis, state and
  contracts. `fresh --persist` discards it first.
- **`chain-demo chain-down`** stops Ganache only. The bridge and the indexer keep running and see the outage
  (TC35).

### 17.4 A certificate ahead of the chain's clock waits (amends §16.6 and the §15 F2 order)

A certificate issue or import refused with `InvalidValidity` while its `issuedAt` is later than the latest
block's timestamp is not a failure. The anchor stays `pending` with `last_error = 'chain_clock_behind'` and backs
off like a transient refusal: a live chain's next block settles it. The contract's other `InvalidValidity` cases
(an expiry already past, an expiry not after the issue) stay permanent failures. When the chain cannot be read,
the refusal stands.

### 17.5 TC35 recovery

The two paths, an outage of the same chain and a chain reset, are spelled out step by step in
`docs/CHAIN-E2E.md` §6.

## 18. Amendments from the second security review (binding; they supersede §2–§17 where they differ)

A second adversarial review of the whole layer (chain up, node and bridge down, no deployment; ~40 pages for
seven roles) found no way to activate a tenancy, endorse a property or approve a ZRP grant on a posted hash, a
reverted transaction, another wallet's transaction, another user's anchor or a hash replayed from an old chain.
It found nine other problems: one high, four medium and four low. These amendments fix all nine. Migration
`177_chain_second_review_fixes.sql` adds `chain_secrets` and `chain_binding_nonces.address`. Each fix has a
regression test that names the finding.

### 18.1 Who a ZRP grant covers is pinned on chain (high)

**The problem.** The chain attested what a grant was for (docket, purpose, scope, expiry) but not whom it covered.
In chain mode a supervisor with no wallet could approve a subject added after the on-chain approval, a
MySQL-only decision. The gate still passed on the original grant, and the view was logged as `chain_verified`.

**The rules now.**
- **`zrp_request` is schema v2.** It adds `subjects`: every subject row of the request, whatever its status, as
  `"national_id:<normalised>"` or `"passport:<normalised>"`, decrypted from `subject_identifier_encrypted` and
  sorted. Lookup hashes are never committed, because a pepper rotation changes them. The subjects stay inside the
  salted commitment, so nothing about a person reaches the calldata, `chain_events` or an audit context.
  - `RecordCanonicaliser` and `canonical.js` have `SCHEMA_VERSIONS` / `versionOf()`.
  - `chain_anchors.schema_version` records the version of each commitment.
  - The shared fixtures cover v2.
- **The officer's signature, and the supervisor's pinned request digest (§12 F1), therefore cover the people.**
  `DecideAccessEffect` applies a confirmed decision only while the request, its subjects included, still
  recomputes to the commitment the decision pinned. Otherwise it records `record_changed`.
- **With the layer on, no one can be added to a grant.**
  - `InvestigativeCaseService::requestSubject` is refused and audited: `zrp.subject.request`, denied,
    `chain_subjects_fixed`.
  - `InvestigativeAccessService::decideSubject` refuses an approval and audits it (`zrp.subject.decide`, denied).
    A denial is recorded as usual.
  - The contract has no step that widens a grant's people, so a new person needs a new request, signed and decided
    on chain.
- **The gate checks who, not only whether** (`ZrpChainGate::pinnedSubjects`). After `isAccessActive` says yes:
  - the request's confirmed `requestAccess` anchor on the running instance must equal `grantOf(key).docketHash`,
    read live;
  - the stored request, its subjects included, must recompute to it with that anchor's salt.
  - Otherwise the whole case is withheld: `record_changed`, or `subjects_unpinned` for a v1 commitment.
  - Only subject rows inside that commitment are released. Each is resolved from its committed identifier, never
    from the stored lookup hash alone, and only those views carry `chain_verified: true`.
- **A pending or denied addition stays part of the request.** Such an addition can exist only if it was made
  before the layer was switched on, or by SQL, so the case stays withheld (fail closed) until the officer
  submits a new request.
- **Older commitments.**
  - A v1 `zrp_request` anchor pins no subjects, so no new attestation may pin it: `AnchorCalls` refuses with
    `schema_superseded`, and the gate withholds it as `subjects_unpinned`.
  - `IntegrityChecker` re-checks a v1 anchor as v1 (`ChainRecordBuilder::zrpRequestV1Commitment`) and adds the
    finding `older_schema`. The schema growing is never reported as tampering, and the field diff skips fields
    v1 did not commit.

### 18.2 A post-back must be the poster's own transaction (medium; and the low "history erasure")

**The problem.** Any Path A user could post someone else's mined transaction hash to their own anchor. The
victim's attestation could then never be recorded (`tx_in_use`), and a system anchor holding that hash failed as
`already_anchored`. A post-back also nulled the hash on other chain instances' anchors, erasing history.

**The rules now.**
- **The node vouches for the hash.** `AnchorLifecycleService::recordTransaction` asks the node
  (`ChainReader::transaction`, `eth_getTransactionByHash`, pending or mined) before recording or releasing
  anything. The transaction must come from the user's linked wallet, go to the anchor's contract and carry exactly
  its calldata. Otherwise:
  - 422 `tx_mismatch`, for anyone else's transaction, or the user's own for another call;
  - 409 `tx_unknown`, when the node has not seen it yet (wallet.js asks again and keeps the hash for a reload);
  - 503 `chain_unreachable`.
  A hash can therefore be squatted only by its own sender, for its own call.
- **Old instances' history stays.** `releaseTxHashFromOtherChains` runs only after that verification. The hash is
  then provably the poster's own transaction on the running chain, and an old instance's row can hold it only as a
  Ganache `-d` replay of that same transaction (§14).
- **The indexer gives foreign hashes back.** An anchor it fails with `sender_unbound`, `sender_mismatch`,
  `contract_mismatch`, `function_mismatch` or `calldata_mismatch` (`anchors.FOREIGN_TX_CODES`) gets its `tx_hash`
  cleared, so the transaction's rightful step can still record it. Such an anchor stays retryable.
- **The system never loses its own transaction to a user's claim.** Path B `recordSubmitted`, the audit batches'
  `recordSubmitted`, `AnchorReconciler` and the batch "already anchored" path ignore a holder that is an
  unconfirmed Path A claim (`ChainAnchorRepository::isUnconfirmedUserClaim`). That claim is released as `failed /
  tx_released` (retryable) and audited as `chain.anchor.release` (denied).

### 18.3 The stand hash is blinded; the public proof leads no further than it must (medium)

**The problem.** From a QR code alone, public chain data led to the land parcel. The path was: certificate key →
`recordOf` → tenancy key → `TenancyProposed` → property key → `PropertyAnchored` → `standHash`. Enumerating "STAND
<n> <SUBURB>" inverted the stand hash in about 60k hashes a second, which defeated `disclose_address = false`.
The tenant's wallet also linked all of that person's tenancies and their dates.

**The rules now.**
- **The stand hash on chain is blinded** (supersedes §2 C4). It is
  `ChainKeys::blindedStandHash(stand, secret) = keccak256("potvms:stand:v2:" ‖ secret ‖ ":" ‖ normaliseStand(stand))`,
  with its JS twin `canonical.blindedStandHash` and fixtures in `keys.json`.
  - **The secret** is 32 random bytes as hex in `chain_secrets` (`stand_hash`), encrypted with `APP_KEY`, and
    created once on first use by `StandHasher`. A key rotation re-encrypts it and never changes it.
  - **What it keeps and what it stops.** The hash is still deterministic, so `PropertyAnchor` still refuses a stand
    registered twice. But only POTVMS can compute it: nobody can invert it, test whether a stand is registered, or
    pre-register another landlord's stand on chain. The latter would need the hash, and POTVMS encodes one only for
    a property its own register accepted.
  - The unsalted `ChainKeys::standHash` stays as the fixtures' and the contract tests' primitive; nothing puts it
    on chain.
- **The public page does not lead a verifier onward.** It no longer returns the certified tenancy's key or the
  `recordOf` call (`PublicChainVerification`); it still reads `recordOf` itself. It also says plainly what anyone
  holding the code can still derive from the public chain: the tenancy's dates and the two parties' pseudonymous
  wallet addresses. It never holds a name, an ID number or an address.
- **What remains, for the dissertation's limitations.** The contracts are public, so a verifier who reads them can
  still follow a certificate to its tenancy key, the tenancy's dates and both wallets. A tenant's wallet links
  that person's tenancies. Pseudonymous is not anonymous. Hiding those links needs contract changes (salted
  party commitments in `TenancyProposed`, a verify-only certificate view), which are future work. The claim stays
  "tamper-evident, and no personal data on chain", never "unlinkable".

### 18.4 The administrator's chain steps on a property (medium)

**The problem.** An endorsed property that was edited, or whose management moved, could never go back on chain.
The contract locks an endorsed property for its manager, the manager it holds is the only wallet that may
propose tenancies, and POTVMS offered the administrator neither a re-commit nor an on-chain transfer.

**The rules now.** These are Path A steps, signed on `/admin/properties/{id}` with the administrator's own linked
wallet (the deployer, which the contract treats as admin). They use `POST /admin/properties/{id}/chain/recommit`
and `/chain/transfer`, role `platform_admin`, and `PropertyGuard` abilities `recommit` and `transfer`.
- **`recommit_property`** covers an edited property, endorsed or not. `resetEndorsement` mirrors MySQL: it is true
  exactly when the chain holds the property as endorsed and the register no longer does (an address or city edit
  reset it). So the chain never keeps vouching for an address the council did not see.
- **`transfer_management`** moves management to a LANDLORD wallet of the institution that manages the property in
  MySQL (`ChainAccountRepository::landlordWallets`). In chain mode, `PropertyService::transfer` stays MySQL first,
  and the controller then prepares the on-chain step when there is exactly one eligible wallet. Otherwise the
  review page offers a choice. `managed_by` is committed, so a re-commit follows, without a reset: a transfer
  keeps the endorsement.
- **The bridge's allow-list gains neither.** Both change what the chain vouches for, so a person signs them.
- `POST /chain/anchors/{id}/tx` admits `platform_admin` for these steps. `ChainAnchorGuard` still limits it to the
  anchor's own actor.
- **Linking the deployer wallet.** When an administrator links the wallet that holds `PLATFORM_ADMIN` on chain
  (read live), the binding records that role, so the administrator's steps can be prepared.
- **The manager on chain is a fact.** `ChainRecordFacts::property()['manager']` comes from the latest confirmed
  anchor, import or transfer. A landlord whose wallet the chain does not hold as manager (a colleague's anchor, or
  a transfer not yet on chain) is told so before signing, instead of being offered a proposal that reverts with
  `NotManager`.
- **Chain order, never preparation order.** Two anchors prepared in the same second used to swap:
  - the endorsement state replays confirmed anchors in block and event order;
  - an attestation pins the record's newest confirmed commitment in block order
    (`ChainAnchorRepository::latestConfirmedCommitmentOf`).
- **Not built.** An administrator's view of on-chain properties unknown to the register. With the blinded stand
  hash a stand can no longer be squatted from outside, and any such property shows as an `unanchored_event`
  anomaly in the integrity views.

### 18.5 A certificate issued after a MySQL-first renewal waits for the renewal (medium)

**The problem.** A certificate issued between a MySQL renewal and its on-chain re-commit asked for more than the
on-chain term. The contract refused it (`CertificateOutlivesTenancy`), the anchor failed for good, and the public
page kept saying "not anchored yet".

**The rules now.**
- **The issue waits.** While the tenancy as stored no longer matches its confirmed commitment, or a
  `renew_tenancy` is on its way, the refusal is not a failure. The issue stays `pending` with `last_error =
  'tenancy_term_behind'` and backs off like a transient refusal, as §17.4 does for the chain's clock. Once the
  landlord's renewal is on chain the next attempt goes through.
- **A renewal re-queues old failures.** When a `renew_tenancy` anchor is applied (`TenancyCommitEffect`), every
  certificate of that tenancy that POTVMS holds valid and whose issue had failed with `CertificateOutlivesTenancy`
  on this chain instance is queued again, with a fresh commitment (`chain.anchor.requeue`).
- **Otherwise the refusal stands.** Without a renewal behind it, `CertificateOutlivesTenancy` is still a permanent
  failure.

### 18.6 The binding challenge names the site and the account (low)

**The problem.** The signed text named neither the site nor the POTVMS account. A phishing page could have a
victim sign a challenge its author had requested, on the author's account, for the victim's wallet.

**The rules now.**
- The message adds `URI: <APP_URL>` and `Account: <AC-XXXX-XXXX>`.
  - The account code is 8 hex digits of `sha256("potvms:wallet-account:" ‖ user id)`. It identifies nobody outside
    POTVMS.
  - The wallet page shows the code, with "sign only when both are right".
  - The four fields the bridge checks (§15) are unchanged, and the title stays the first line.
- A challenge is stored with the address it was issued for. Binding any other address with it is refused as
  `nonce_address_mismatch` (audited, counted, challenge used up).
- MetaMask's own domain check applies only to full EIP-4361 messages. A SIWE-format binding is future work; it
  would change the bridge's first-line check.

### 18.7 The council workspace and endorser accounts (low)

- **With the layer off, the council reads nothing.**
  - `/council` shows that the administrator endorses meanwhile. It reads no register data and writes no
    `property.list`.
  - `/council/properties/{id}` and its endorse POST answer 404.
  - The seeded council account is therefore no longer a register-wide reader.
- **Administrators can provision endorsers.** `institution.endorser` is a role they may create or assign, for a
  council institution only (`InstitutionService::roleFits`).

### 18.8 The development sign-in tool (low)

`bin/chain-session.php` still skips the password and the second factor, by design (§17.1). Now:
- it runs only with `APP_ENV` `local` or `testing`, and only with the chain layer on against chain 1337;
- it audits every session it makes as `auth.login` with `via: dev_tool`.

It remains the one place outside `AuthService` and `AccountService` that calls `Session::login`, and it cannot
run on any server that is not a development one.

### 18.9 Upgrading an existing development chain

Both the `zrp_request` schema (v2) and the stand hash (blinded) changed what new anchors commit to. A chain
instance seeded before these amendments keeps its old commitments:
- a v1 ZRP request is re-checked as v1 and releases no case data (`subjects_unpinned`);
- a property anchored with the unsalted stand hash would be reported as `stand_mismatch`, and its endorsement pin
  would revert with `EndorsementMismatch`.

The development path is a new instance: `php bin/chain-demo.php fresh` (plans afresh with new salts, the blinded
stand hashes and v2 requests). A production chain never needs this path: these amendments predate any
production use.

## 19. Operations: the demo reset, a second development instance, and Docker (binding; amends §14, and §6 and §15 F8 inside containers only)

### 19.1 The demo reset (`bin/demo-reset.php`)

One command makes the defence demo repeatable (`docs/DEMO-SCRIPT.md`). It is built from `chain-demo`'s commands and
runs these steps in order, each one timed:
1. **preflight.** It refuses `APP_ENV=production`, a chain id other than 1337, a `CHAIN_RPC_URL` that is not local
   http, `CHAIN_ENABLED` off or refused by the §7 guard, a missing `CHAIN_BRIDGE_SECRET`, missing `node_modules`,
   uncompiled contracts, and a database that is unreachable or not migrated.
2. **stop:** `chain-demo down`.
3. **database** (only with `--db`, which also needs `--yes`): `migrate --create-database --fresh --seed`.
4. **chain:** `chain-demo fresh --persist`.
5. **prune.**
6. **services:** `bridge-up indexer-up`.
7. **apply:** `worker.php --once` until every confirmed anchor is applied.
8. **integrity:** `INTEGRITY_FORCE=1 cron.php integrity-check`.
9. **ready:** a summary listing the chain, the anchors, today's integrity run, the app URL, the pages the router
   actually has, the demo accounts with their wallet numbers, and the MetaMask reminder.

**Prune** (`DemoResetService::pruneDeadInstances`, `ChainDemoResetRepository`):
- It deletes every anchor whose `genesis_hash` is set and differs from the running instance. The indexer has already
  orphaned them, or they failed as `stale_chain`, and they are never confirmed again (§14).
- It also deletes the step details that hang off those anchors (`chain_tenancy_intents`,
  `investigative_chain_steps`).
- It keeps:
  - the running instance's anchors;
  - anchors not tied to any instance (live work queued before a deployment);
  - every anchor an audit Merkle batch points at. Batches and leaves are never touched: they are re-anchored under
    the same root (§14).
- It runs after the new instance exists, so an interrupted reset never leaves a live chain without its anchors. It
  runs in one transaction with the audit entry `chain.demo.prune`, which holds counts and the running genesis only.
- It refuses production and every chain but 1337 itself, whatever its caller checked.

**Resuming.** The reset keeps its progress in `<state>/demo-reset.json` and the full output of every tool in
`<state>/demo-reset.log`, where `<state>` is the directory described in §19.2. `--resume`:
- skips the steps that finished, and runs the failed or interrupted one (after Ctrl+C) again from its start;
- redoes the chain step with a NEW instance. A half-seeded instance can hold a transaction that was mined but never
  recorded in `seed-result.json`, and `seed-demo.js` would send that step again (found in testing: it reverted with
  `PropertyExists`);
- brings a stopped persisted chain back (`up --persist`) for the steps after the chain step, and refuses if its
  genesis changed;
- always re-runs `services`, which is idempotent.

A run is about 50 s; with `--db`, about 60 s.

### 19.2 A second development instance

`chain-demo` keeps every file it owns in the **state directory**: the directory of `CHAIN_DEPLOYMENT_PATH`,
`storage/chain` by default. That covers the PID files, the logs, the seed plan and result, and the persisted
chain (`ganache-db`). The Node settings are `bridge/.env` and `indexer/.env` for the default state directory, and
`<state>/bridge.env` and `<state>/indexer.env` for any other one, passed with `--env=` (the bridge now accepts it
too). `deploy`, `seed` and `--apply` receive the paths explicitly (`DEPLOYMENT_OUT`, `--out`, `--plan`, `--result`,
`--deployment`). `bin/chain-e2e.php` and `bin/demo-reset.php` follow the same directory.

So a second instance needs only its own `POTVMS_ENV_FILE` overlay, with another `DB_NAME`, a `CHAIN_RPC_URL` port,
a `CHAIN_BRIDGE_URL` port and a `CHAIN_DEPLOYMENT_PATH`, e.g. `storage/chain-iso/deployment.json`. It never reads
or writes the first instance's processes, files or database. `/storage/chain-*/` is git-ignored.

### 19.3 Docker: the container network mode

`docker compose --profile chain up --build` (`docs/setup-docker.md`) runs Ganache behind its guard, the bridge,
the indexer and a one-shot `chain-setup` as services of their own. The chain profile is opt-in: without it,
nothing below starts and `CHAIN_ENABLED` stays off.

Inside a container, `127.0.0.1` is the container itself, so the loopback-only rules (§6, §15 F8) cannot connect
the PHP containers to the bridge or the chain. Each needs an explicit **container network mode**, and each mode is
refused outside a container (no `/.dockerenv` or `/run/.containerenv`), where `0.0.0.0` would be every interface of
the machine.

- **The bridge** (`BRIDGE_CONTAINER_NETWORK=1`, `BRIDGE_CONTAINER_HOSTNAMES=bridge`):
  - it binds every interface of its own container and is never published;
  - it accepts peers from private address ranges only (10/8, 172.16/12, 192.168/16, fc00::/7);
  - it accepts the `Host` values `bridge:<port>` besides the loopback ones;
  - the Origin rule and the `X-Bridge-Secret` are unchanged;
  - `BRIDGE_HOST` still accepts only 127.0.0.1;
  - `startBridge` re-checks the container itself, so a configuration built by hand cannot bypass it (`NOT_IN_CONTAINER`).
- **PHP** (`CHAIN_BRIDGE_PRIVATE_NETWORK`, config `chain.bridge_private_network`): `ChainBridgeClient` accepts
  `http://<one DNS label>:<port>`, a Compose service name. It never accepts a dotted name, an IP literal or https.
- **The guard** (`dev-chain.js --host=0.0.0.0 --allow-host=ganache:8545,localhost:<p>,127.0.0.1:<p>`):
  - it binds the container's interfaces, while Ganache stays on the container's loopback under its random path;
  - the extra `Host` values are one-label names, `localhost` or 127.0.0.1, each with a port;
  - the Origin rules are unchanged: web pages are refused, and wallet extensions cannot call `evm_*` and the rest;
  - it is published on the host's loopback only (`127.0.0.1:${POTVMS_CHAIN_PORT:-8545}`), for MetaMask.
- **`chain-demo` in service mode:** in a container, `CHAIN_RPC_URL` may name a service. Only `deploy`, `seed`,
  `index` and `status` run there, and `index` hands the indexer its settings through the process environment.
- **Settings** (`docker/make-env.php`):
  - `CHAIN_BRIDGE_SECRET` is generated once into the state volume, like `APP_KEY`;
  - it is also written to `chain-bridge.env` (0600) for the bridge container, so it is in neither the Compose file
    nor `docker inspect`;
  - the bridge derives the published Ganache account 0 key at start, on chain 1337 only;
  - `CHAIN_ENABLED` changes only through `make-env.php --chain=on|off`, which `chain-setup` calls after deploy,
    seed and index have succeeded;
  - a plain start keeps the layer on only while the chain it points at still answers.
- **Residual exposure**, as in §15 F8: every container on the project's Compose network counts as a "local
  program" to the guard. It can reach the bridge's port, but still needs the secret. Nothing is published except
  the app, the database (loopback) and the guard (loopback).

Verified on Docker Desktop (project `potvms-chaincheck`):
- The first `up` was ready in 92 s: `chain-setup` deployed, seeded and indexed 154 anchors.
- The worker applied all of them and sent an audit batch through the bridge, which the indexer confirmed.
- The public verify page showed the on-chain proof. Its `curl` line, run from the host through the published port,
  answered VALID.
- The bridge refused a missing secret (401), a foreign Host (403) and an Origin (403).
- A plain `up` after `--profile chain down` ran with the layer off.
- A second `--profile chain up` resumed the same persisted chain, with 154 steps unchanged, in 20 s.

### 19.4 Tests

- `tests/Feature/Chain/DemoResetServiceTest.php`: the prune (kept and deleted, idempotent, audited with counts,
  refused outside 1337).
- `tests/Unit/Chain/ChainBridgeClientPrivateNetworkTest.php`.
- `bridge/test/container-network.test.js`: the bridge configuration and gate, the guard's options, and the bridge's
  `--env`.
- The end-to-end scenario on a second instance: `php bin/chain-e2e.php --reset`, 116 checks.

## 20. Saving leads on chain (binding; amends §16.3)

**The rule.** With the layer on, every save of a record that has a Path A counterpart goes straight into its chain step.
The record saves in MySQL first, unchanged (TC35). In the same request the step is prepared (`AnchorService::prepare`
through the module's own service), and the redirect to the record's page carries the prepared step marked for
auto-start. On that page `wallet.js` sends it by itself: MetaMask opens with the exact transaction. Nothing about what
MySQL records changes: an attestation still changes a row only when its confirmed anchor is applied (§16.5, TC29).

**`App\Services\Chain\ChainAutostart`.**
- `mark(?anchorId)` puts the anchor id in the flash (`chain_autostart`). `follow($user, fn () => …)` runs an
  after-save step (an `AnchorRequest`, an id, or null when nothing applies now) and marks it; a refusal never undoes the
  save and becomes the page's notice (flash `chain_notice`, rendered by `partials/flash.php`).
- `claim($request, $stage)` (called by `AnchorService::viewData`, which adds `autostart`) is true once: the flash names
  this anchor, it is Path A, its `actor_user_id` is the signed-in user, and the stage is `signing`. Claiming uses the
  mark up; a reload finds none.
- **No linked wallet** is never an error: the save lands on the record with an info notice and a "Link your wallet"
  link to `/account/wallet` (`refused()`; `walletHint()` adds it next to the refusal of a step that exists only on
  chain, a ZRP decision or extension).
- With the layer off every method does nothing: zero behaviour change.

**`partials/chain-action.php` and `wallet.js`.** The section gains `data-chain-autostart="1"` (and `tabindex="-1"`)
when `autostart` is true. `wallet.js` then scrolls the step into view, focuses it and calls `send()` ("Opening
MetaMask…"), only while the stage is `signing`, only when a provider exists (otherwise the honest "MetaMask is not
available" message stays) and at most once per anchor per tab (`sessionStorage` `potvms.chain.autostart.<id>`). The
send button stays for retries.

**The flows** (route → what follows the save):

| Save | Step prepared and opened |
|---|---|
| `POST /landlord/properties` (register) | `anchor_property` (`PropertyChainService::afterSave`) |
| `PUT /landlord/properties/{id}` (with a change) | `recommit_property`, or the first anchor; the landlord's own unsent anchor is prepared afresh. Endorsed on chain: the notice says the administrator re-commits it |
| `POST /landlord/tenancies` (intent send), `POST /landlord/tenancies/{id}/send` | `propose_tenancy` (`TenancyChainService::afterSend`); without the tenant's wallet the honest "waiting for the tenant to link a wallet" notice |
| `POST /landlord/tenancies/{id}/renew` | `renew_tenancy` when the tenancy is active on chain (`afterRenew`) |
| `POST /landlord/tenancies/{id}/chain/{propose,withdraw,end,renew}`, `POST /tenant/tenancies/{id}/chain/{confirm,reject,end}` | that step |
| `POST /landlord/properties/{id}/chain/anchor`, `POST /council/properties/{id}/endorse` | that step |
| `POST /admin/properties/{id}/chain/{recommit,transfer}`, `POST /admin/properties/{id}/transfer` | that step (the transfer when `afterTransfer` could prepare it) |
| `POST /zrp/requests`, `POST /zrp/requests/{id}/chain/{request,revoke}` | `request_access`, `revoke_access` |
| `POST /zrp/review/{id}`, `POST /zrp/approvals/extensions/{id}`, `POST /zrp/grants/{id}/revoke`, `POST /zrp/monitor/{id}/{revoke,chain-revoke}` | `decide_access`, `extend_access`, `revoke_access` |

In chain mode the MySQL-only tenant confirm, decline and move-out, and the landlord's withdraw and end, are already
refused once the tenancy is on chain (`TenancyService::CHAIN_REQUIRED_MESSAGES`); their pages post to the chain routes
above.

**Path B saves stay automatic.** A certificate issue or revocation by the administrator is queued for the worker as
before. `CertificateAnchoring::lifecycle()` gives the verification request page its Transaction Lifecycle Indicator
(Path B labels: "Queued, POTVMS signs it with its own key"), which `wallet.js` polls from queued to confirmed. It never
carries `data-chain-autostart`. Audit batches have no user save; they stay on the chain health and integrity pages.

**Tests.** `tests/Feature/Chain/tenancy/SaveLeadsOnChainTest.php`, `SaveLeadsOnChainOffTest.php`,
`tests/Feature/Chain/zrp/ZrpSaveLeadsOnChainTest.php`, `tests/Feature/Chain/integrity/CertificateLifecycleOnPageTest.php`,
and `tests/js/wallet.test.mjs` (auto-start once, never when the stage is not signing, never without a provider).
