# POTVMS: system overview

**Property Owners and Tenants Verification Management System.** A web system for Zimbabwe that replaces the paper proof-of-residence affidavit with a digital certificate that anyone can verify. It is backed by a two-party tenancy record and an optional blockchain integrity layer.

---

## 1. The problem

Banks (KYC), ZIMRA, mobile networks, schools and government offices all ask for **proof of residence**. A tenant without a utility bill in their own name falls back on a landlord's **affidavit**, stamped by a Commissioner of Oaths. That creates several problems:

- The stamp only proves the statement was *sworn*, not that the person *lives there*.
- Nobody can check the affidavit later, so it is easy to forge or reuse.
- Addresses go stale when tenants move.
- Police cannot reliably locate people at recorded addresses.
- Landlords have no shared record of tenant conduct.

## 2. Aim and objectives

**Aim:** *"To design and develop a secure Property Owners and Tenants Verification Management System (POTVMS) that centralises property, ownership and tenancy records and enables authorised users to perform efficient, controlled and auditable verification."*

| # | Objective | How POTVMS delivers it |
|---|---|---|
| O1 | Register and maintain property ownership records | Property registry, managed by landlord institutions and endorsed by the council |
| O2 | Register tenants occupying properties | Tenant identity profiles and a tenancy record both sides agree to |
| O3 | Produce verifiable, authenticated proof of residency | A digital Proof of Residence Certificate (PDF + QR code) |
| O4 | Provide real-time occupancy and ownership verification | Institutional checks and a public QR verify page |
| O5 | A web front end for tenants, landlords and administrators | A dashboard workspace for each role |
| O6 | Test functional correctness and security controls | Automated tests (unit, feature, integration, contracts), TC01–TC35 |
| O7 *(Phase 5)* | Anchor records to a blockchain so any alteration is independently detectable | The blockchain integrity layer |

## 3. Design principles

1. **Verification, not surveillance.** People get an answer to a specific question, never open browsing of records.
2. **Truth comes from two sides.** A residence record counts only when the landlord's record and the tenant's own confirmation agree.
3. **Audit before response.** Every request is authenticated, authorised and logged before any data leaves the system.
4. **Minimum disclosure.** The public sees only *valid / expired / revoked*; institutions see only what their access level allows.
5. **History is never overwritten.** Tenancies, certificates and ownership keep their timeline.
6. **Not the title deeds register.** POTVMS records management and occupancy, not legal ownership.

## 4. Who uses it

| Role | What they do |
|---|---|
| **Tenant** | Registers, gets an identity check, confirms tenancies, requests and downloads certificates, shares consent codes |
| **Landlord / agency** | Registers properties and units, invites tenants, records move-ins and move-outs, rates tenancies |
| **Council endorser** | Endorses properties, so no certificate can rest on an unendorsed property |
| **Platform admin** | Onboards institutions and accounts, checks identities, approves certificates, runs system health |
| **Institution verifier** (bank, ZIMRA, school, MNO) | Checks a certificate; with the tenant's consent code, confirms current residence (Level 2) |
| **ZRP officer / supervisor** | The officer requests time-limited access for an investigation; a *different* supervisor must approve it |
| **Auditor** | Read-only oversight: the audit log and activity reports |
| **The public** | Scans a certificate's QR code to see whether it is valid (no personal data) |

## 5. How it works, end to end

### 5.1 A tenant gets a proof of residence

1. **Property:** a landlord registers the property. The council (or the admin, in the basic prototype) **endorses** it.
2. **Identity:** the tenant registers. The admin **checks their identity** against an uploaded ID.
3. **Tenancy, two-sided:** the landlord records the tenancy and invites the tenant. The tenant **confirms** it from their own account. Neither side can create it alone.
4. **Certificate:** the tenant requests a certificate and the admin approves it. POTVMS then issues a **PDF certificate with a QR code**, valid for a set period (e.g. 90 days).

### 5.2 An institution verifies it

- **Anyone:** scanning the QR code opens `/verify/{code}`, which shows **Valid / Expired / Revoked** and never names or addresses.
- **A bank verifier:** enters the certificate reference. With the tenant's one-time **consent code**, the bank also gets a "lives here now" confirmation.
- **Every check is logged**, including checks that find nothing.

### 5.3 The tenant moves out

The landlord records the move-out. The tenancy ends and its certificates are **revoked at once**, so the public page immediately shows *Revoked*.

### 5.4 Police access (supervised)

1. An officer submits a request: docket number, lawful purpose, the people concerned, what data is needed, and for how long (at most 30 days).
2. A **different** supervisor approves, narrows or denies it. Separation of duties is enforced by the database, and on chain too.
3. The officer sees only the approved data until the grant expires, and every view is audited.
4. When the grant ends, each tenant whose data was viewed is **notified**. The notice can be deferred but never cancelled.

### 5.5 A family registers as a household

A tenant whose identity is checked, and who lives in a confirmed tenancy, registers a household and becomes its head. They add the people who live with them: a spouse (one at most), children (a birth certificate number is enough), relatives and dependants such as a maid. An administrator verifies the household. The head can then generate a **household proof of residence**: one PDF listing every member, with masked identity numbers and a QR code. Anyone can check that code at `/verify/household/…`; the answer shows the status, the dates and the number of members, never a name.

A person can be active in only one household at a time. If someone tries to register them elsewhere, the answer is "already registered in a household" and never says which one. The attempt is recorded for the administrator, who can search the identity number, see the person's full household history and mandate a delisting. Memberships are never deleted: a person leaves as *delisted* or *transferred*. When the head's tenancy ends, the household is suspended and its proofs expire. The details are in `new-upgrade/IMPLEMENTATION-PLAN.md` and `new-upgrade/IMPLEMENTATION-NOTES.md`.

### 5.6 Institutions see areas, never people (insights)

Each role has an **Insights** page of de-identified statistics built from what POTVMS already holds: properties, tenancies, households and the ages of members (a date of birth becomes an age band and is never shown). A bank sees how settled each area is, through a documented **Residential Stability Index** whose formula is printed beside it; ZIMRA sees rental properties, rented spaces and landlord portfolio sizes but no tenant; a council sees the households, residents, age bands and growth of its own city by ward; a ZRP supervisor sees residents and moves by area; a landlord sees their own portfolio and how it compares with the city. Any figure about fewer than 5 people or households reads "Fewer than 5", in the page and in the export, and every view is audited. Every Insights page can be narrowed to a location (province, district, city, then a ward or locality, only within what that role may see: a council never leaves its city, a landlord sees only the places of their own properties) and has a **By location** section that ranks and compares the areas one level down, with links to drill into each and a quarterly trend for the largest. Because a hidden area could otherwise be worked out as "the total minus the other areas", the nightly snapshot decides once, across the whole hierarchy, which further figures must be held back; those read "hidden" rather than a number, the same on every page and in every export. There are no maps, because POTVMS holds no ward boundaries or coordinates. What the analytics spec asked for but POTVMS cannot or will not provide is said plainly on each page: rent, crime, tax and valuations need sources POTVMS does not hold, and person-level profiling (tenant risk scores, credit ratings, free police lookups) is declined. The details are in `new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md` and `new-upgrade/ANALYTICS-IMPLEMENTATION-NOTES.md`.

### 5.7 Every role can look up a history, each behind its own gate

Each stakeholder has a lookup with history, and none of them is a free "type a name, see a life" search. A landlord vetting a prospective tenant sees a short tenancy-history summary (how many past tenancies, how long they have lived under confirmed tenancies, disputes, whether a proof of residence is current), never another landlord or an address. A police officer's person lookup only starts the existing supervised request; once a different supervisor approves, the case shows the full residence timeline, household memberships included, for as long as the grant lasts, and the person is told afterwards. A bank sees a customer's residence history by city and suburb only when the customer gives it a consent code with the "history" scope, created on their certificate page; a wrong, used or current-only code gets the same answer as an unknown person. ZIMRA sees the rental history of a property or a landlord's portfolio, never a tenant. A council sees the history of a property in its own city, with households only as counts. The administrator sees one timeline of a person's tenancies, households, certificates and proofs. Every lookup states a purpose, is rate limited and is audited, matched or not, with a digest of the query and never the result, and an auditor's "Lookup activity" page shows who looked, through which gate and why. The details are in `new-upgrade/LOOKUPS-PLAN.md` and `new-upgrade/LOOKUPS-NOTES.md`.

## 6. Security and privacy

- **Encryption at rest:** AES-256-GCM on every personal field (names, ID numbers, addresses). Lookups use keyed hashes (HMAC), never plaintext.
- **Access control:**
  - role middleware on every route;
  - guards on every record;
  - output shaped by the institution's access level (validity / confirmation / investigative / oversight).
- **An append-only audit log:** database triggers forbid editing or deleting audit rows.
- **Hardened by hand** (no framework):
  - CSRF protection;
  - strict Content Security Policy;
  - session protection;
  - rate limits and login lockout;
  - MFA for admins and supervisors.
- **Forms that never leak:** registration and password recovery never reveal whether an account or ID number exists. The real work happens in a background worker, and the emails are symmetric.
- **Operations:**
  - encrypted, verified backups;
  - a restore tool;
  - key rotation;
  - a smoke test and a release gate (lint → code style → tests → smoke).

## 7. The blockchain integrity layer (Phase 5)

**Goal:** make records **tamper-evident**. If someone with full database access alters a record, anyone can detect it by comparing it against a blockchain they don't control.

**Key rule: no personal data goes on chain.** The chain holds only random keys, **salted hashes** (commitments), status codes, timestamps and pseudonymous wallet addresses. This is essential under Zimbabwe's Data Protection Act, because a blockchain can never be corrected or erased.

**Six smart contracts** (Solidity):

| Contract | What it enforces |
|---|---|
| Registry | Which wallet holds which role; pause switch |
| PropertyAnchor | Properties anchored by their landlord, endorsed by the council |
| TenancyAttestation | Landlord proposes; **only the named tenant's wallet can confirm**. No overlapping tenancies per unit |
| CertificateRegistry | Issue, revoke, and a free public `verify()`; expiry is computed from the clock |
| AuditAnchor | Batches of audit entries anchored as one Merkle root |
| InvestigativeAccess | ZRP requests; the **supervisor cannot be the requesting officer**; access is checked live |

**How a save goes on chain:**

1. The record saves to **MySQL first**, so the system keeps working if the chain is down.
2. For a person's own attestation (landlord proposes, tenant confirms, council endorses, supervisor decides), **MetaMask opens automatically** and the person signs.
3. For system actions (certificates, audit batches), a local **signing bridge** signs automatically.
4. An **indexer** watches the chain and records every event.
5. POTVMS only marks a record as done once the chain has **confirmed** it, never on a transaction hash alone.
6. A nightly **integrity check** recomputes every record's hash and compares it with the chain; any change shows up as a mismatch.

**What you can see:**
- a **provenance timeline** on each certificate;
- a **"Verify independently"** panel that lets a bank check a certificate against the chain without trusting POTVMS;
- a **tamper-detection** demo;
- a **block explorer**;
- a **Merkle proof** visualiser;
- an **attestation network graph**;
- a **chain health** dashboard with its integrity heartbeat;
- a **ZRP grant monitor**.

**Honest limits:**
- The prototype runs on a development chain (Ganache). A real deployment would need a permissioned consortium chain (council, ZIMRA, ZRP, banks as validators).
- The claim is *tamper-evident*, not tamper-proof.
- "Two-party" stops a lone landlord or tenant from faking a record, but not the platform operator.

## 8. Technology

| Layer | Technology |
|---|---|
| Web application | Raw PHP 8.2 (no framework), server-rendered views, strict MVC-style layering |
| Database | MySQL 8 / MariaDB 10.4 |
| PDF and QR | dompdf, endroid/qr-code |
| Email | PHPMailer (SMTP) with a queued outbox |
| Blockchain | Solidity + Hardhat, Ganache (dev chain), Node.js bridge and indexer (ethers v6), MetaMask |
| Design | Custom design system: Manrope, flag-colour accents, SVG illustrations and charts, no gradients |
| Deployment | XAMPP on Windows, Homebrew on macOS, or Docker (`docker compose up`, with an optional `--profile chain`) |

## 9. Architecture in one picture

```
 Browser (+ MetaMask)
        │
        ▼
 PHP app ── routes → middleware (throttle, CSRF, auth, role) → controllers → services (guards + audit) → repositories
        │                                                                              │
        │                                                                              ▼
        │                                                                       MySQL / MariaDB
        │                                                                     (records, encrypted PII,
        │                                                                      append-only audit log)
        ▼
 Background worker ── registrations, mail, chain sync, anchoring
        │
        ├── Signing bridge (Node, localhost only) ──┐
        │                                           ▼
        └── Indexer (Node) ◄──── events ──── Ethereum chain (6 contracts, Ganache in development)
```

## 10. Testing and evidence

- **PHP:** about 2,650 unit and feature tests, plus integration tests against a real server and a real chain.
- **Smart contracts:** 246 Hardhat tests at **100% coverage**; the gas report is in `docs/evidence/`.
- **Cross-language:** PHP and JavaScript produce byte-identical record hashes from shared fixtures.
- **Test cases:** TC01–TC28 cover the core system and TC29–TC35 the blockchain layer. They include two-party confirmation, tamper detection, public verification without login, ZRP self-approval blocked, Merkle proofs, expiry and revocation, and behaviour with the chain down.

## 11. Where to go next

| File | What it is |
|---|---|
| `STEPS.md` | How to run it on this PC |
| `CHAIN-TEST-TASKS.md` | Hands-on MetaMask test tasks |
| `POTVMS.md` | The full blueprint (requirements FR1–FR16, TC01–TC28) |
| `docs/CHAIN-ARCHITECTURE.md` | The blockchain design |
| `docs/DISSERTATION-IMPACT.md` | Objectives, FR17–FR22, and chapter additions for the dissertation |
| `docs/DEMO-SCRIPT.md` | A timed defence demonstration |
| `docs/design-system.md` | The visual design system |
