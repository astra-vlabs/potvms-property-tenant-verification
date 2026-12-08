# Dissertation impact of the blockchain integrity layer

The blockchain integrity layer (Phase 5; `POTVMS-blockchain-prompt.md`, binding design `docs/CHAIN-ARCHITECTURE.md`)
changes the dissertation. This document writes those changes out, chapter by chapter, ready to adapt into the final
draft. The text written in the dissertation's own voice is quoted or marked *draft text*. Every citation is a
suggestion marked **(to verify)**: check each source, its year and its wording before citing it. No page numbers
are given, on purpose. The figures come from the evidence files named next to them, with the date of measurement.

The single claim the whole layer supports, and the one to defend:

> POTVMS records are **tamper-evident**: an alteration of a stored record by anyone, including the operators of the
> database, is independently detectable against commitments written to a blockchain. They are **not tamper-proof**:
> the database can still be edited, and the chain proves that it was.

## 1. Chapter 1: the new objective (§1.5) and the cost question (§1.8)

### 1.1 Objective O7

Add as the seventh objective, in the same voice as O1 to O6:

> O7. "To anchor property, tenancy and certificate records to a blockchain so that any alteration of a stored
> record is independently detectable."

In the objectives table (`POTVMS.md` §2.2), O7 is "Delivered by" the blockchain integrity layer (Chapter 4, §4.x
below): six smart contracts, the signing bridge, the event indexer, the integrity checker and the public on-chain
verification. In the success measures (§2.3), extend "Functional requirements with at least one passing test" from
FR1–FR16 to **FR1–FR22**, and add: "Integrity mismatches found on the unaltered demonstration register: zero;
deliberate alterations detected: every one".

### 1.2 Feasibility (§1.8): what anchoring costs

*Draft text:* "On a public Ethereum-compatible chain every write costs gas. The prototype measures it. Anchoring the
complete demonstration register (156 anchored records: properties, endorsements, tenancies, certificates, ZRP
requests and decisions, institutions, role grants and audit batches) used 23.9 million gas, and deploying the six
contracts 8.3 million. At an assumed 10 gwei and US$2,500 per ether this is about US$597 and US$207. At 1 gwei it
is about US$60 and US$21. A single two-party tenancy (proposal and confirmation) costs about US$8 at 10 gwei; a
certificate about US$3.40. An audit batch of up to 2,000 entries also costs about US$3, a fraction of a cent per
audit entry. These figures are indicative only: the gas price and the ether price move, and on a permissioned
consortium chain (§7) gas has no market price at all, so the cost becomes the validators' infrastructure."

The live figure, with its assumptions shown, is on the chain health dashboard (`/admin/chain`, "Indicative cost").
Use the figure from the machine the defence runs on, **measured straight after `php bin/demo-reset.php --db --yes`**.
The dashboard sums every confirmed anchor of the running chain instance, so anything done after the reset (rehearsing
the demo script, `php bin/chain-e2e.php`, manual testing) adds to it: on the development machine the same page read
246 anchors, 35.5 million gas and US$886 at 10 gwei after a day of such use, against the 156 anchors, 23.9 million
gas and US$597 of a fresh reset. To reproduce the quoted figure: run `php bin/demo-reset.php --db --yes`, wait for
the reset to report the chain seeded and the indexer caught up, then open `/admin/chain` as `admin@potvms.test`
before doing anything else, and read "Indicative cost" (or sum `chain_anchors.gas_used` over the confirmed anchors of
the running genesis hash). Quote the date and the anchor count with the figure.

## 2. New functional requirements FR17–FR22

| ID | Requirement | Test cases |
|---|---|---|
| FR17 | Anchor records on chain | TC29, TC31, TC35 |
| FR18 | Require two-party on-chain attestation for tenancy activation | TC29 (and TC14 on chain) |
| FR19 | Expose public on-chain certificate verification | TC31, TC34 |
| FR20 | Anchor audit batches by Merkle root | TC33 |
| FR21 | Enforce investigative-access separation of duties on chain | TC32 |
| FR22 | Detect and report record tampering | TC30 (and TC33) |

**FR17. Anchor records on chain.** The system shall write a commitment of every consequential record (property,
council endorsement, tenancy, certificate, ZRP access request and decision, institution) to the chain, and never
the record itself. Acceptance criteria:
1. The commitment is `keccak256` of one canonical serialisation (RCS-1), and it is salted wherever the record
   carries personal data. PHP and JavaScript produce byte-identical output on shared fixtures.
2. Nothing written to the chain identifies a person: only 32-byte keys and commitments, status and reason codes,
   timestamps and pseudonymous addresses.
3. The record always saves in MySQL first. Its anchor is `pending`, and it becomes `confirmed` only when the
   indexer has seen the matching event in a mined block, never on a transaction hash alone.
4. With the chain unreachable, records still save, system anchors queue and retry with back-off, and every page
   says so honestly (TC35).

**FR18. Two-party on-chain attestation for tenancy activation.** A tenancy shall become active only when the
landlord has proposed it and the named tenant has confirmed it, each from their own wallet. Acceptance criteria:
1. Only the current manager of an endorsed property can propose.
2. Only the tenant address named in the proposal can confirm, and only the exact proposal it was shown (the
   confirmation pins the proposal's digest).
3. The database marks the tenancy active only after the confirmed event has been applied. A reverted
   transaction, or another wallet's transaction, never activates it (TC29).
4. Two active tenancies of the same space with overlapping dates are refused by the contract (TC14, now enforced on
   chain).

**FR19. Public on-chain certificate verification.** Anyone holding a certificate's QR code shall be able to check
it against the chain without a POTVMS account, a wallet or trust in the POTVMS website. Acceptance criteria:
1. The key is derived from the QR token (`keccak256("potvms:certificate:" ‖ token)`), and `verify(key)` is a free
   `eth_call` (TC31).
2. The public page shows the chain's answer, the anchoring block and transaction, the provenance (two-party or
   imported), and the exact call for an independent check. It shows no personal data.
3. Revoked and expired certificates return the correct status from the contract. Expiry is computed at call time,
   so no transaction is needed for a certificate to expire (TC34).

**FR20. Anchor audit batches by Merkle root.** Audit entries shall be batched, and each batch's Merkle root anchored,
so that any single entry can be proven to belong to an anchored batch. Acceptance criteria:
1. Batches cover contiguous ranges of the append-only audit log. The tree uses sorted-pair `keccak256`; only the
   root, range and count go on chain.
2. Each entry's proof is stored, is verifiable locally and on chain (`AuditAnchor.verifyEntry`), and fails for an
   altered entry (TC33).
3. The integrity check recomputes every batch root from all its entries, in order, with the count.

**FR21. Investigative-access separation of duties on chain.** A ZRP officer's access request shall be decided on chain
only by a different supervisor of the same institution, and case data released only while the chain says the grant
is active. Acceptance criteria:
1. Only a ZRP officer can request access, for at most 30 days.
2. The decision reverts when its signer is the requesting officer (`SelfDecision`, TC32). A narrowed scope must be
   part of what was requested.
3. POTVMS releases case data only after a live `isAccessActive` call, and only for the subjects the on-chain
   commitment pins. Otherwise it fails closed.
4. Expiry is enforced by the view function itself; no background job is needed.

**FR22. Detect and report record tampering.** The system shall regularly recompute every anchored record's commitment
from the database and compare it with the anchor and with the chain, and report any difference. Acceptance
criteria:
1. A daily integrity check covers every anchored record and audit batch and records the result (TC30).
2. A mismatch names the changed fields for the administrator. Stored reports hold field names only, never values.
3. The daily results are visible as a heartbeat calendar.
4. A mismatch is reported, never silently "repaired".

## 3. Chapter 2: literature additions

Four short subsections. Each gives the argument to make and sources to read; every source is **(to verify)**.

### 2.x.1 Blockchain in land and property registries

*Draft text:* "Land and property registries are among the most cited public-sector uses of blockchain. They share
POTVMS's problem: a register is only as trustworthy as the institution that keeps it. In the Republic of Georgia,
the National Agency of Public Registry worked with Bitfury from 2016 to record cryptographic hashes of land title
records on the Bitcoin blockchain, through a private chain whose state was anchored to Bitcoin. The registry
stayed the legal record; the chain made later alteration of it detectable. In Sweden, Lantmäteriet (the land
registry authority) ran a testbed from 2016 to 2018 with ChromaWay, Kairos Future, Telia and several banks. It
modelled the whole property-transfer process, with each party signing its step, and found the technology workable
but the legal and organisational change the harder part. Both pilots anchor commitments and keep the register
itself off chain, which is the design POTVMS adopts. Neither made the blockchain the legal source of truth."

Suggested sources **(to verify)**:
- Shang, Q. and Price, A. (2019), "A Blockchain-Based Land Titling Project in the Republic of Georgia",
  *Innovations: Technology, Governance, Globalization*, 12(3–4).
- Lantmäteriet, Telia, ChromaWay and Kairos Future (2016/2017), *The Land Registry in the Blockchain* (testbed
  reports).
- Lemieux, V. L. (2016), "Trusting records: is Blockchain technology the answer?", *Records Management Journal*,
  26(2).
- Graglia, J. M. and Mellon, C. (2018), "Blockchain and Property in 2018: At the End of the Beginning",
  *Innovations: Technology, Governance, Globalization*, 12(1–2).
- Kshetri, N. (2017), "Will blockchain emerge as a tool to break the poverty chain in the Global South?", *Third
  World Quarterly*, 38(8). Useful for the developing-country context and its caveats.
- As a cautionary contrast: reports on the stalled Honduras land-registry pilot (2015), which show that technology
  cannot fix a register whose inputs are disputed. This is the same boundary POTVMS draws.

### 2.x.2 Merkle trees and data-integrity proofs

*Draft text:* "A Merkle tree lets a single short value, the root, commit to an arbitrarily large set of records.
Any one record can then be proven to belong to the set with a logarithmic number of hashes. Tamper-evident logging
builds on this. Haber and Stornetta showed how to time-stamp documents by linking their hashes. Schneier and Kelsey
designed audit logs that an attacker who compromises the logging machine cannot alter without detection. Crosby
and Wallach gave efficient tamper-evident log structures. Certificate Transparency applies the same idea to web PKI
at internet scale. POTVMS's audit anchoring is a direct application: the audit rows stay in the database, and only
each batch's root goes on chain."

Suggested sources **(to verify)**:
- Merkle, R. C. (1988), "A Digital Signature Based on a Conventional Encryption Function", *Advances in Cryptology
  (CRYPTO '87)*, LNCS 293.
- Haber, S. and Stornetta, W. S. (1991), "How to time-stamp a digital document", *Journal of Cryptology*, 3(2).
- Bayer, D., Haber, S. and Stornetta, W. S. (1993), "Improving the efficiency and reliability of digital
  time-stamping", *Sequences II*.
- Schneier, B. and Kelsey, J. (1999), "Secure audit logs to support computer forensics", *ACM Transactions on
  Information and System Security*, 2(2).
- Crosby, S. A. and Wallach, D. S. (2009), "Efficient Data Structures for Tamper-Evident Logging", *USENIX Security
  Symposium*.
- Laurie, B., Langley, A. and Kasper, E. (2013), *Certificate Transparency*, RFC 6962.

### 2.x.3 On-chain versus off-chain personal data under data protection law

*Draft text:* "A public blockchain is append-only and replicated, which conflicts directly with data-subject rights
to correction and erasure. The literature on the EU General Data Protection Regulation treats this as the central
design problem, and regulators recommend keeping personal data off chain and writing only commitments. Hashing
alone is not enough. A plain hash of low-entropy personal data, such as an ID number, a date or an address, can be
reversed by enumeration, so it is pseudonymous data, still personal data, not anonymous data. A salted commitment
whose salt is held off chain can be made unlinkable by deleting the off-chain record and its salt. Zimbabwe's Data
Protection Act [Chapter 11:12] (2021) gives data subjects comparable rights (including correction and deletion),
sets principles of purpose limitation and data minimisation, and names POTRAZ as the Data Protection Authority.
POTVMS therefore writes no personal data to the chain, salts every commitment of a record that carries personal
data, and blinds even the stand-number hash with an installation secret."

Suggested sources **(to verify)**:
- Data Protection Act [Chapter 11:12] (Act No. 5 of 2021), Zimbabwe. Cite the exact sections on data-subject rights
  and on the data-protection principles from the gazetted text; this document does not give section numbers.
- Finck, M. (2018), "Blockchains and Data Protection in the European Union", *European Data Protection Law Review*,
  4(1); and Finck, M. (2019), *Blockchain and the General Data Protection Regulation*, European Parliamentary
  Research Service (PE 634.445).
- CNIL (2018), *Blockchain: Solutions for a responsible use of the blockchain in the context of personal data*.
- European Data Protection Board (2025), Guidelines 02/2025 on the processing of personal data through blockchain
  technologies (check the adopted version and date).
- Article 29 Data Protection Working Party (2014), *Opinion 05/2014 on Anonymisation Techniques* (WP216): on why
  hashing is pseudonymisation, not anonymisation.

### 2.x.4 Permissioned versus public chains

*Draft text:* "Public chains (Bitcoin, Ethereum) let anyone validate. Their integrity rests on the cost of rewriting
history, and every write is paid for in a volatile currency. Permissioned or consortium chains (for example
Hyperledger Fabric, or an Ethereum-compatible network with known validators) restrict validation to named parties.
They offer lower and predictable cost, privacy controls and governance, but their integrity is only as independent
as their validators. A chain that one party validates adds no protection against that party. Wüst and Gervais's
decision model asks exactly this: whether several mutually distrustful writers exist, and whether a trusted third
party could do the job instead. For POTVMS the answer points to a consortium in which the council, ZIMRA, the ZRP and
the banks, who already rely on residence evidence, run the validators."

Suggested sources **(to verify)**:
- Nakamoto, S. (2008), *Bitcoin: A Peer-to-Peer Electronic Cash System*.
- Wood, G., *Ethereum: A Secure Decentralised Generalised Transaction Ledger* (Yellow Paper; cite the version
  used).
- Androulaki, E. et al. (2018), "Hyperledger Fabric: A Distributed Operating System for Permissioned
  Blockchains", *EuroSys '18*.
- Wüst, K. and Gervais, A. (2018), "Do you need a Blockchain?", *Crypto Valley Conference on Blockchain
  Technology (CVCBT)*.
- Xu, X. et al. (2017), "A Taxonomy of Blockchain-Based Systems for Architecture Design", *IEEE International
  Conference on Software Architecture (ICSA)*.

## 4. Chapter 3: a new weakness of the current system

*Draft text:*

> **No institution can detect alteration of a centralised register by its own operators.** Digitising the
> affidavit (Chapter 1) moves trust from the commissioner of oaths to whoever operates the register's database. A
> database administrator, or anyone who obtains their access, can change a tenancy's dates, re-point a certificate
> at another address or delete an audit entry. Every control in the application (roles, guards, the append-only
> audit log) can be bypassed by writing to the database directly. A bank, a council or the police relying on the
> register has no way to tell whether it has been quietly edited: the evidence of an edit lives in the same
> database as the edit. The weakness is not specific to POTVMS; it applies to any centralised register. It is
> nevertheless a weakness a verification system must answer, because its whole purpose is to be believed by
> parties who do not control it.

The layer answers it (Chapter 4): commitments written to a chain the operators do not control, recomputed every day
and on demand. What it does not answer is stated in §7.

## 5. Chapter 4: design

### 4.x.1 The revised architecture: a fourth tier

*Draft text:* "The three tiers of §4.1 (presentation, application, data) are unchanged. A fourth tier sits beside
the data tier: the chain and the three small services that connect POTVMS to it. PHP never signs a transaction
itself and never holds a key."

```
┌─────────────────────────────────────────────────────────────────────────────┐
│ PRESENTATION   server-rendered views; MetaMask in the user's browser signs  │
│                attestations (Path A); public verify page with the on-chain  │
│                proof                                                        │
└──────────────┬──────────────────────────────────────────────┬──────────────┘
               │                                              │ Path A: the user's own wallet
┌──────────────▼──────────────────────────┐                   │ signs, the page posts the hash
│ APPLICATION  PHP: services, guards,     │                   │
│  AnchorService (what gets anchored),    │                   │
│  ChainSyncService (applies confirmed    │                   │
│  events), IntegrityChecker, ProofService│                   │
└──────┬───────────────┬──────────────────┘                   │
       │ PDO           │ localhost + shared secret            │
┌──────▼─────────┐  ┌──▼───────────────────────┐   ┌──────────▼──────────────────┐
│ DATA  MySQL    │  │ FOURTH TIER              │   │ the CHAIN (Ganache 1337 in  │
│ records, PII   │◄─┤ bridge  (Path B: signs   │──►│ development; a consortium   │
│ encrypted,     │  │         system writes)   │   │ chain in production):       │
│ chain_anchors, │◄─┤ indexer (Path C: mirrors │◄──┤ six contracts holding keys, │
│ chain_events   │  │         events to MySQL) │   │ commitments, codes, times   │
└────────────────┘  └──────────────────────────┘   └─────────────────────────────┘
```

### 4.x.2 The contracts

| Contract | Holds | Key rules | Requirement |
|---|---|---|---|
| `POTVMSRegistry` | Role and access level per address; institution commitments | Only the admin grants roles; one-way `sealImports`; pause for failure handling (protective writes still allowed) | FR17, FR21 |
| `PropertyAnchor` | Property key → commitment, blinded stand hash, manager, endorsement | A registered landlord anchors; only a COUNCIL address endorses, pinning the exact commitment it saw; a stand cannot be registered twice | FR17 |
| `TenancyAttestation` | Tenancy key → proposal digest, parties, dates, state | The manager of an endorsed property proposes; only the named tenant confirms the exact proposal; no overlapping active tenancies per space | FR18 |
| `CertificateRegistry` | Certificate key (from the QR token) → commitment, tenancy, validity | Issued only on an active tenancy; `verify()` is a free view; expiry and revocation-by-tenancy-end derived at call time | FR19 |
| `AuditAnchor` | Merkle roots of audit batches, contiguous ranges | `verifyEntry(leaf, proof, root)` view; voided roots fail | FR20 |
| `InvestigativeAccess` | Request key → docket commitment, scope bitmask, expiry, decision | Officer requests (≤ 30 days); a supervisor of the same institution, never the requester, decides; `isAccessActive` fails closed while paused | FR21 |

All are Solidity 0.8, NatSpec-documented, with custom errors and events for every state change. The contracts are
covered by 233 Hardhat tests (Chapter 5).

### 4.x.3 The hybrid signing model

*Draft text:* "There are two ways to sign, because two kinds of act are recorded. An **attestation**, such as a
landlord proposing a tenancy, a tenant confirming it, the council endorsing a property or a supervisor approving
police access, is only meaningful if the person made it. It is signed in the person's own wallet (MetaMask, Path A).
POTVMS prepares the exact call and shows what is being signed; the browser sends it; POTVMS records the transaction
hash. The record changes only when the indexer has seen the mined event, because a submitted transaction can still
revert. **System acts**, namely issuing and revoking certificates, anchoring audit batches and granting roles to
verified wallets, are not anyone's personal attestation. They are signed by a small bridge service (Path B) that
holds the system key, listens only on localhost and requires a shared secret. PHP cannot sign transactions safely
without cryptographic libraries this stack deliberately avoids. Keeping the key in one small, separately
reviewable service limits what a compromise of the web application can do. A third component, the indexer
(Path C), mirrors every contract event into the database. It is the source of truth for on-chain state, so POTVMS
never believes a transaction merely because the browser reported it."

### 4.x.4 Hash, not content, and its legal grounding

*Draft text:* "The chain holds commitments, never content (§2.x.3). Each record is serialised canonically (RCS-1:
sorted keys, no whitespace, integers only, explicit nulls, byte-identical in PHP and JavaScript) and hashed with
`keccak256`. A record carrying personal data is hashed together with a 32-byte random salt that stays in the
database, so the commitment is hiding: nobody can test a guessed ID number or address against it. Records are
identified on chain by stable keys (`keccak256("potvms:<type>:" ‖ id)`) rather than by their content hash. A
legitimate correction, such as an address fix, therefore re-commits under the same key with an event, so history
is kept rather than orphaned. This satisfies the Data Protection Act's rights of correction and deletion: the
personal data is corrected or deleted where it lives, off chain, and without its salt the on-chain commitment can
no longer be linked to anyone. It also follows the principle of data minimisation: the chain receives no more than
it needs to detect alteration."

### 4.x.5 Corrections to the original design (from `docs/CHAIN-ARCHITECTURE.md` §2)

The build prompt was followed except where it was wrong. Each correction was made openly, as the prompt asked
("say so and propose the correction"). This table belongs in Chapter 4 as evidence of design reasoning:

| # | The original design said | The implementation does | Why |
|---|---|---|---|
| C1 | Records identified by their content hash | A stable key plus a separate content commitment; edits re-commit under the same key | With content-as-identity every legitimate edit would orphan the endorsement, the tenancy and the certificates hanging off it |
| C2 | The certificate looked up by its content hash | Key = `keccak256("potvms:certificate:" ‖ QR token)` | The verifier holds only the QR code; they can compute the key themselves. The token is 256-bit random, so keys cannot be enumerated |
| C3 | `keccak256` of the canonical record | A salted commitment for any record with personal data | A hash of low-entropy personal data is brute-forceable: pseudonymous, not anonymous |
| C4 | `standHash = keccak256(stand number)` | Blinded with an installation secret (superseded by §18.3) | A stand number has so little entropy that the plain hash inverts by enumeration, and a public certificate leads to it |
| C5 | Tenancy overlap per property | Per space (property, unit or whole) | A multi-occupancy property holds many concurrent tenancies |
| C6 | New columns on `audit_logs` | A separate `audit_merkle_leaves` table | `audit_logs` rejects every UPDATE by trigger (append-only) |
| C7 | Batches over numeric audit ids | Over a contiguous sequence assigned at batching | Audit ids are UUIDs |
| C8 | "PHP recovers the signer" | The bridge recovers it; PHP checks and binds | No secp256k1 in this PHP; hand-rolled ECDSA would be a liability |
| C9 | A "council endorser" as a loose role | A council institution sub-role with its own workspace | The endorsement must be attributable to the council, not to the operator the chain is meant to check |
| C10 | Only users sign attestations | Pre-chain history imported by the admin, labelled "Imported record (pre-chain)", then imports sealed for good | Only ten development wallets exist; history must not pose as two-party attestation |
| C11 | Expiry sweeps by the system | Expiry and lapse derived at view time from block time | No transaction, no unbounded loop, nothing a cron job can forget |
| C12 | ethers.js from a CDN in the browser | Raw EIP-1193 calls; calldata encoded by PHP; vendored keccak | The Content Security Policy allows scripts from the site only |
| C13 | An `AccessExpired` event | Emitted by a permissionless housekeeping call; enforcement stays in the view function | An event needs a transaction |

Later security reviews amended the design again (`CHAIN-ARCHITECTURE.md` §12, §15 and §18). The amendments worth
naming in Chapter 4:
- attestations pin exactly what the signer was shown;
- imports are sealed for good;
- a transaction hash posted back must be the poster's own transaction for that exact call;
- a ZRP grant pins the people it covers;
- the stand hash is blinded.

## 6. Chapter 5: evaluation

### 5.x.1 Contract test coverage

*Draft text:* "The six contracts are covered by 233 Hardhat tests, all passing, with 100% statement, branch, function
and line coverage: 344 of 344 statements, 422 of 422 branches, 106 of 106 functions and 476 of 476 lines (Hardhat
2.29.1, solidity-coverage 0.8.17, solc 0.8.24; target ≥ 90%). The tests cover every access-control revert path, in
particular that a supervisor cannot decide their own request and that a non-tenant cannot confirm a tenancy. They
also cover overlapping-tenancy rejection, certificate expiry by time manipulation (`evm_increaseTime`), and Merkle
proofs including deliberately invalid ones. A separate suite replays each finding of the adversarial security
review against the fixed contracts." Evidence: `docs/evidence/contract-coverage.txt` (26 September 2026).

The canonicaliser, the layer everything depends on, has 587 PHP and 311 JavaScript tests on the same fixtures
(`CHAIN-ARCHITECTURE.md` §12).

### 5.x.2 Gas cost analysis

Average gas per operation, from the Hardhat gas reporter (`docs/evidence/contract-gas.txt`), and the indicative cost
at US$2,500 per ether:

| Operation | Gas | At 1 gwei | At 10 gwei | At 50 gwei |
|---|---:|---:|---:|---:|
| Two-party tenancy (propose 181,624 + confirm 139,388) | 321,012 | US$0.80 | US$8.03 | US$40.13 |
| Property anchored (122,777) + endorsed (62,198) | 184,975 | US$0.46 | US$4.62 | US$23.12 |
| Certificate issued | 135,632 | US$0.34 | US$3.39 | US$16.95 |
| Certificate revoked | 47,830 | US$0.12 | US$1.20 | US$5.98 |
| ZRP request (126,451) + decision (78,211) | 204,662 | US$0.51 | US$5.12 | US$25.58 |
| Audit batch of up to 2,000 entries (about 61 gas per entry) | 122,532 | US$0.31 | US$3.06 | US$15.32 |
| The whole demonstration register (156 anchors), measured on 27 September 2026 | 23,870,709 | US$59.68 | US$596.77 | US$2,983.84 |
| Deploying the six contracts | 8,289,688 | US$20.72 | US$207.24 | US$1,036.21 |

Formula: cost = gas × gas price (gwei) × 10⁻⁹ × ether price. The measured register total comes from
`chain_anchors.gas_used` straight after `php bin/demo-reset.php --db --yes` (156 confirmed anchors), before any other
use of the system: every later anchor (a rehearsal, `bin/chain-e2e.php`) is added to the live total on
`/admin/chain`, which read 246 anchors and 35.5 M gas on the development machine after a day of testing. Re-measure
the same way on the defence machine (§1.2). By gas, it is dominated by the 62
imported tenancies (13.3 M) and 41 imported certificates (5.6 M), which re-enact the pre-chain history. A live
register grows only by the per-record costs above.

### 5.x.3 The tamper-detection demonstration

*Draft text:* "To test the central claim, a tenancy's start date was changed directly in the database with one SQL
UPDATE, bypassing every application control, as a database administrator could. The integrity panel reported the
record as *Tampered* within the same request. It named the changed field (`start_date`), the value committed at
anchoring and the current value, and the chain block holding the commitment. The chain itself was never touched.
Restoring the value returned the record to *Verified*. The same comparison runs over the whole register in the daily
integrity check. On the unaltered demonstration register it reports zero mismatches (130 records and every audit
batch compared, 27 September 2026). An edited audit entry fails its Merkle proof both locally and in the contract's
`verifyEntry`." Screenshots: the integrity record page before, during and after (`/admin/chain/integrity/tenancy/{id}`),
and the Merkle visualiser (`/audit/proofs/{id}`). The demonstration is scripted in `docs/DEMO-SCRIPT.md` (Scene 3).

### 5.x.4 Test cases TC29–TC35

The end-to-end run drives the real app, the real chain, the bridge, the indexer and the worker, with every
attestation signed by the acting demo account's own wallet (`php bin/chain-e2e.php`, `docs/CHAIN-E2E.md`). Its 116
checks all passed on 27 September 2026, including the recovery onto a new chain instance
(`tests/Integration/Chain/ChainEndToEndTest.php` runs the same scenario in a private sandbox).

| ID | Verifies | Automated tests | End-to-end checks (step) |
|---|---|---|---|
| TC29 | A tenancy stays inactive until the tenant's own address confirms it on chain | `contracts/test/tenancy.test.js`; `tests/Feature/Chain/tenancy/TenancyAttestationTest.php`, `AnchorLifecycleTest.php`, `ChainSyncTest.php`; `indexer/test/anchors.test.js`; `bridge/test/bridge.test.js` | `tenancy`: a proposal alone activates nothing; another tenant's wallet is refused by the contract; "awaiting confirmation" after the post-back and after the indexer's confirmation; "active" only once chain-sync applied the event |
| TC30 | Editing a tenancy row directly in MySQL makes the integrity panel report a mismatch | `tests/Feature/Chain/integrity/IntegrityCheckerTest.php`, `IntegrityPanelTest.php`, `IntegrityLivePanelTest.php`; the canonicaliser fixtures (`tests/Unit/Chain/RecordCanonicaliserTest.php`, `tests/js/canonical.test.mjs`) | `tamper`: "Tampered", naming `start_date`; the integrity run reports the mismatch without values; it matches again once restored |
| TC31 | Certificate verification via `eth_call` succeeds with no POTVMS session and no wallet | `contracts/test/certificate.test.js`; `tests/Feature/Chain/integrity/PublicChainVerificationTest.php`; `tests/Feature/Chain/provenance/ProvenanceTimelineTest.php`; `tests/Unit/Chain/ChainKeysTest.php` | `certificate`: one raw `eth_call` of `verify(keccak256("potvms:certificate:" + token))` with no session, wallet or Origin; the public page shows the same proof |
| TC32 | A ZRP supervisor cannot approve a request they submitted: the transaction reverts | `contracts/test/investigative.test.js`, `contracts/test/wallet-sim.test.js`; `tests/Feature/Chain/zrp/ZrpChainSeparationOfDutiesTest.php`, `ZrpGrantMonitorTest.php` | `zrp`: POTVMS refuses the officer the review (403); the officer's wallet's preflight decodes `SelfDecision`; sent anyway, the chain reverts it; the supervisor's own signature approves it, and the case opens only after a live `isAccessActive` |
| TC33 | An audit entry's Merkle proof validates against the anchored root; a tampered entry does not | `contracts/test/audit.test.js`; `tests/Feature/Chain/AuditBatchServiceTest.php`, `integrity/ProofServiceTest.php`, `integrity/MerkleVisualiserTest.php`; `tests/Unit/Chain/MerkleTreeTest.php`, `MerklePathLayoutTest.php`; `tests/js/merkle-viz.test.mjs` | `audit`: the leaf recomputed from the row, `verifyEntry` accepts the stored proof and refuses a tampered leaf; the oversight auditor can check it too |
| TC34 | Revoked and expired certificates return the correct status from the contract | `contracts/test/certificate.test.js` (`evm_increaseTime`); `tests/Feature/Chain/integrity/IntegrityCheckerTest.php`, `PublicChainVerificationTest.php`; `bridge/test/bridge.test.js` | `revoked`: `verify()` says REVOKED; `expired`: after the clock is moved past expiry from the command line (a wallet extension is refused `evm_*`), `verify()` says EXPIRED |
| TC35 | With the chain stopped, records still save and are queued for anchoring; the UI says so honestly | `tests/Feature/Chain/integrity/ChainDownTest.php`, `CertificateAnchoringTest.php`, `AnchorChainJobTest.php`, `tenancy/PropertyAnchoringTest.php`; `bridge/test/resilience.test.js`; `indexer/test/outage.test.js`, `reset.test.js` | `outage`: a property registers and a certificate is issued with the chain down; pages say "Chain unreachable" and "On-chain check unavailable"; the same chain returns and the queue drains; with `--reset`, a new chain instance is recovered |

The layer's operational tooling has its own tests: the demo reset's pruning (`tests/Feature/Chain/DemoResetServiceTest.php`) and the
container network mode (`bridge/test/container-network.test.js`, `tests/Unit/Chain/ChainBridgeClientPrivateNetworkTest.php`).

## 7. Limitations, stated plainly

Put these in the limitations section in these words, or close to them. A project that bounds exactly what its
blockchain layer does defends better than one that claims more.

1. **A development chain demonstrates the mechanism, not a production trust model.** The prototype runs on Ganache,
   a single-machine development chain whose keys are published. Anyone with access to that machine can rewrite its
   history. The prototype shows how anchoring, attestation and detection work; it does not show a chain the
   operator cannot control.
2. **A real deployment needs an independent chain.** Either a permissioned consortium chain whose validators are
   parties that do not trust each other (the council, ZIMRA, the ZRP, the banks), or a public chain with costed gas
   (§1.2). A chain validated by the register's own operator adds no protection against that operator.
3. **Tamper-evident, not tamper-proof.** The database can still be edited, including the audit log. The layer
   makes the edit detectable, by the daily check and by anyone who verifies a certificate. It does not prevent the
   edit and does not restore the record.
4. **"Two-party" means two distinct wallets the platform enrolled** (`CHAIN-ARCHITECTURE.md` §15). It holds against
   a lone landlord and a lone tenant: neither can create a residence record alone. It does not hold against the
   operator, who controls role enrolment and could enrol wallets it generated and have them "attest" to each
   other. A second enrolling authority (the council, or a multisignature) would be needed, and that requires a
   contract change.
5. **Pseudonymous is not anonymous** (`CHAIN-ARCHITECTURE.md` §18.3). No name, ID number or address is on chain. But
   the contracts are public, so someone holding a certificate's code can follow it to its tenancy's dates and the
   two parties' wallet addresses, and a tenant's wallet links that person's tenancies. Hiding those links needs
   contract changes (salted party commitments, a verify-only certificate view). The claim is "no personal data on
   chain", never "unlinkable".
6. **The demonstration register is a re-enactment.** Its attestations were made with the ten published development
   keys, re-enacting history the database already held. The interface labels them "Demo re-enactment"
   (`CHAIN-ARCHITECTURE.md` §15), and older history is labelled "Imported record (pre-chain)". They demonstrate the
   mechanism, not real people's signatures.
7. **The chain vouches for what was committed, not for whether it was true.** A landlord and a tenant who agree to
   record a false tenancy produce a valid two-party attestation. The layer detects later alteration; it does not
   verify facts on the ground. That remains the council's endorsement and the identity checks.

## 8. Where each piece goes

| Dissertation location | Add | From |
|---|---|---|
| §1.5 Objectives | O7 | §1.1 |
| §1.8 Feasibility | The indicative cost paragraph | §1.2, §5.x.2 |
| Chapter 2 | 2.x.1 to 2.x.4 | §3 |
| Chapter 3 | The new weakness | §4 |
| Requirements (Table of FRs) | FR17–FR22 with acceptance criteria | §2 |
| Chapter 4 | Fourth tier, contracts, hybrid signing, hash-not-content, corrections table | §5 |
| Chapter 5 | Coverage, gas, the tamper demonstration, TC29–TC35 | §6 |
| Limitations | Items 1–7 | §7 |
| Appendix | `docs/evidence/contract-coverage.txt`, `docs/evidence/contract-gas.txt`, the e2e report (`php bin/chain-e2e.php`), screenshots of the demo scenes | — |
