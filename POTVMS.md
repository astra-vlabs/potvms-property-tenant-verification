# POTVMS — System Blueprint

**Property Owners and Tenants Verification Management System**

| | |
|---|---|
| Document type | System blueprint (features, objectives, architecture) — no code |
| Source | *First draft POTVMS dissertation* (MSU BCom Hons Information Systems, R241203Z) |
| Status | Blueprint v1.1 — stack changed to raw PHP + MySQL (see §8); supersedes the Laravel/React implementation described in the draft |
| Audience | Developers, supervisor, examiners, future implementers |

> **How to read this document.** Where this blueprint states what the dissertation already says, it follows the draft. Where the draft is silent or inconsistent, this blueprint makes a decision and marks it **[Blueprint decision]** so it can be accepted, changed or rejected deliberately rather than by accident.

---

## 1. Purpose and vision

### 1.1 The problem in one paragraph

In Zimbabwe, proof of residence is required by banks (KYC), ZIMRA, mobile network operators, schools and government departments. A tenant without a utility bill in their own name must rely on a landlord-signed affidavit certified by a Commissioner of Oaths. The commissioner certifies only that the affidavit was sworn in their presence — not that the person actually lives there — and no receiving institution can later confirm the claim. Addresses go stale when tenants move, police cannot locate suspects and witnesses at addresses on record, landlords have no shared record of tenant conduct, and ZIMRA (under the Presumptive Rental Income Tax, effective January 2026) has to reconcile incomplete, self-declared landlord schedules.

### 1.2 Vision

POTVMS becomes the **single, continuously updated, independently verifiable register of who lives where, under whose tenancy, on which property** — and replaces the paper affidavit with a **digitally issued, QR-verifiable Proof of Residence Certificate** that any receiving institution can check in seconds, without seeing more personal data than it needs.

### 1.3 Design philosophy

1. **Verification, not surveillance.** Authorised stakeholders get a controlled answer to a specific question, never open browsing of personal records.
2. **Truth comes from two sides.** A residence claim is only trusted when the landlord side (property + tenancy) and the tenant side (identity) agree.
3. **Security before retrieval, audit before response.** Every request is authenticated, authorised and logged before any data is returned.
4. **Minimum necessary disclosure.** Outputs are shaped by role and purpose; the public sees only "valid / not valid".
5. **History is never overwritten.** Ownership and tenancy change over time; the system keeps the timeline, not just the latest state.
6. **POTVMS is not the legal title registry.** It records management and occupancy relationships; legal ownership remains with the Deeds Registry and local authorities.

---

## 2. Aim and objectives

### 2.1 Aim (verbatim from the dissertation)

> "To design and develop a secure Property Owners and Tenants Verification Management System (POTVMS) that centralises property, ownership and tenancy records and enables authorised users to perform efficient, controlled and auditable verification."

### 2.2 Objectives (verbatim from the dissertation)

| # | Objective | Delivered by (this blueprint) |
|---|---|---|
| O1 | "To register and maintain property ownership records." | Property & Institution module (§5.3) |
| O2 | "To register tenants occupying residential and commercial properties." | Tenant Identity & Tenancy modules (§5.4, §5.5) |
| O3 | "To produce verifiable and authenticated proof of residency ." | Proof of Residence Certificate module (§5.6) |
| O4 | "To provide real-time occupancy and ownership verification." | Verification & Public Verify modules (§5.7, §5.8) |
| O5 | "To develop a web-based frontend that connects tenant, landlord and administrative users to the implemented backend, covering at minimum the login, property/tenancy management and verification-request workflows." | Role workspaces (§7) |
| O6 | "To test the system's functional correctness and security controls — authentication, role-based access, and audit logging — through automated and manual test cases," | Quality & testing strategy (§11) |

> Note for the final draft: O3 contains a stray space before the full stop and O6 ends mid-sentence with a trailing comma. They are quoted as written here; fix them in the dissertation and this table will follow.

### 2.3 Success measures **[Blueprint decision]**

| Measure | Target for prototype |
|---|---|
| Time to verify a certificate (QR scan to result) | Under 5 seconds |
| Certificate issuance after complete, confirmed tenancy | Same working day (admin review) |
| Requests returning data without an audit entry | Zero |
| Cross-institution data leaks in role-boundary tests | Zero |
| Functional requirements with at least one passing test | 100% (FR1–FR16) |

---

## 3. Scope

### 3.1 In scope

- Registration of landlords/managing agencies, properties and tenants
- Tenancy lifecycle (creation, confirmation, renewal, termination, history)
- Tenant identity capture with encrypted storage
- Digital Proof of Residence Certificate with QR code and public verification
- Role-based verification for institutions (banks, ZIMRA, MNOs, schools, councils)
- Supervised, time-limited ZRP investigative access
- Tenant conduct ratings by landlords
- Reports, audit logs and platform administration

### 3.2 Out of scope (from the delimitations)

- Determining legal ownership independently of the Deeds Registry / local authority
- Conveyancing, property valuation, municipal billing, land surveying, court dispute resolution
- Live integration with government registries in the prototype (mock or labelled sample data is used instead)

---

## 4. Stakeholders and roles

### 4.1 Role model

The implemented system uses a **primary role** per user account plus an **institution role** for users who belong to an institution. The dissertation's analysis chapters use older role names; this table reconciles them.

| Blueprint role | Implemented as | Dissertation name (Ch. 3/4) | Core purpose |
|---|---|---|---|
| Tenant | `role = tenant` | Tenant | Owns their identity profile, confirms tenancies, requests and downloads certificates |
| Landlord / Managing agent | `role = landlord`, linked to an Institution | Property owner / Property-Registry Officer | Registers properties, creates tenancies, rates tenants |
| Institution verifier | `role = institution`, `institution_role = verifier` **[Blueprint decision]** | Local Authority / Verification Officer | Checks certificates and residence claims within the institution's access level |
| ZRP officer | `role = institution`, `institution_role = officer` | Police Verification Officer | Submits scoped investigative access requests |
| ZRP supervisor | `role = institution`, `institution_role = supervisor` | — (added with FR13–FR16) | Independently approves, narrows, denies or revokes investigative access |
| Auditor | `role = institution`, `institution_role = auditor` **[Blueprint decision]** | Auditor | Read-only access to audit logs and reports; cannot edit operational data |
| Platform administrator | `role = platform_admin` | System Administrator | Onboards institutions and accounts, decides verification requests, manages platform settings |
| Public verifier | No account | — | Scans a certificate QR code and sees validity only |

> **[Blueprint decision] Auditor role.** The dissertation lists an Auditor actor, but the implemented login accepts only `tenant`, `landlord`, `institution` and `platform_admin`. Rather than adding a fifth primary role, the auditor is modelled as an institution role, so an internal audit unit or an external oversight body is simply an institution with auditors.

### 4.2 Separation of duties (non-negotiable)

- An administrator can manage accounts but **cannot** create or edit tenancies.
- A landlord can manage only properties their own institution manages.
- A ZRP officer **cannot** approve their own investigative access request.
- An auditor can read logs but **cannot** alter any record, including logs.
- Nobody, including administrators, can edit or delete an audit log entry.

### 4.3 Institution access levels **[Blueprint decision]**

The `institutions.access_level` field becomes a formal tier that controls what an institution's verifiers can see.

| Level | Typical institutions | What they can see |
|---|---|---|
| 1 — Validity | Any receiving institution, schools | Certificate valid/expired/revoked, certificate reference, issue and expiry dates |
| 2 — Confirmation | Banks, MNOs, ZIMRA | Level 1 plus confirmation that a named person (matched by national ID hash) currently resides at the certified property — **only with the tenant's consent token** |
| 3 — Investigative | ZRP | Nothing by default; data only through an approved, scoped, time-limited investigative access grant (§5.9) |
| Oversight | Audit bodies | Audit logs and aggregate reports; no personal record content |

---

## 5. Functional modules

Each module lists its purpose, key features, business rules and the functional requirements (FR) it satisfies.

### 5.1 Identity, Authentication and Session Management

**Purpose:** Establish who the user is before anything else happens. *(FR1)*

**Features**
- Login with identifier (email/phone/username) or registry number, password and selected role
- PHP native session authentication with a hand-built CSRF token on every state-changing form
- Session regeneration on login; logout destroys the session
- Session expiry forces re-authentication without exposing cached data
- Account recovery (password reset) through a separate recovery flow
- Inactive or suspended accounts are blocked even with correct credentials

**Business rules**
- A single generic error message on failure — never reveal whether the identifier or the password was wrong
- Every login, logout and failed attempt is audited
- Rate limiting on login and recovery endpoints **[Blueprint decision]**
- Multi-factor authentication for platform administrators and ZRP supervisors **[Blueprint decision — phase 2]**

### 5.2 Account and Institution Onboarding

**Purpose:** Control who is allowed into the system and on whose behalf they act. *(FR2)*

**Features**
- Tenant self-registration, with identity verification before trust is granted
- Landlord / agency onboarding: an Institution record is created, then landlord users are attached to it
- Institution onboarding (banks, ZIMRA, councils, ZRP) by the platform administrator only, with an assigned access level
- Institution user management: create, deactivate, reissue credentials, assign institution role
- Periodic access review: flag accounts inactive for a configurable period

**Business rules**
- Institutions are never self-registered
- Deactivation takes effect immediately and ends active sessions
- Every account change records who made it and why

### 5.3 Property Registry

**Purpose:** Maintain the list of properties and who manages them. *(FR3, FR4, O1)*

**Features**
- Register a property with a stand/cadastre number, encrypted address, city/locality and property type (residential / commercial)
- Link each property to its managing Institution (landlord or agency)
- Council endorsement status: `pending → endorsed / rejected`
- Unit support for multi-occupancy properties (flats, rooms, cottages) **[Blueprint decision]**
- Ownership/management history: when management moves to a new institution, the old link is closed, not overwritten

**Business rules**
- Stand/cadastre number is unique system-wide — duplicates are rejected
- A property cannot be the basis of a certificate until it is council-endorsed **[Blueprint decision]** (in the prototype, endorsement is simulated by the platform administrator)
- Only the managing institution's landlords can edit a property

> **Reconciliation note.** The design chapter shows separate `owners` and `property_owners` tables; the working backend models ownership through an **Institution** linked to Property (`managed_by_institution_id`). This blueprint adopts the implemented model: an individual landlord is simply a one-person institution. The dissertation's ERD and data dictionary should be updated to match (see §13).

### 5.4 Tenant Identity Profile

**Purpose:** Hold one trustworthy identity record per tenant. *(FR5, O2)*

**Features**
- Unique POTVMS reference per tenant (`tvms_reference`)
- Encrypted full name, national ID and passport number, plus hash columns for exact-match lookup
- Trust tier that reflects how well the identity is established (see below)
- Tenant can view their own profile, tenancy history, certificates and ratings

**Trust tiers [Blueprint decision]**

| Tier | Meaning | How it is reached |
|---|---|---|
| `pending` | Account exists, identity unconfirmed | Registration |
| `identity_checked` | National ID reviewed against the supplied document | Admin review of uploaded ID |
| `tenancy_confirmed` | Identity checked and at least one active tenancy confirmed by both parties | Landlord creates + tenant confirms tenancy |
| `biometric_verified` | Identity matched biometrically (future integration with national registry) | Phase 3 integration |

**Business rules**
- One national ID hash = one tenant profile (duplicate detection)
- A tenant can never edit a verified identity field directly; changes go through a review request

### 5.5 Tenancy Management

**Purpose:** Record who occupies which property, when, and under what status. *(FR6, O2)*

**Features**
- Landlord creates a tenancy for a property (or unit) and invites the tenant by POTVMS reference or national ID
- Tenant confirms or rejects the tenancy — the two-sided handshake
- Start date, end date (optional for open-ended leases), status and history
- Renewal, early termination and move-out recording
- Landlord-side tenant lookup before letting (`/landlord/tenant-lookup`)

**Tenancy lifecycle**

```
 draft ──► awaiting_tenant_confirmation ──► active ──► ended
                    │                          │
                    ▼                          ├──► terminated (early)
                 rejected                      └──► disputed ──► active / ended
```

**Business rules**
- End date must not precede start date
- A single-occupancy property (or unit) cannot have two overlapping active tenancies — the system rejects or flags them (TC14)
- Ending a tenancy automatically triggers certificate revocation or expiry (§5.6)
- A tenancy only counts for proof of residence once it is `active` (both sides confirmed)

### 5.6 Proof of Residence Certificate

**Purpose:** Replace the affidavit with a verifiable digital document. *(FR8, FR11, O3)*

**Features**
- Tenant submits a verification request against an active tenancy
- Platform administrator (later: automated rules) reviews and decides: approve / reject / request more information
- On approval, a PDF certificate is generated with:
  - Certificate reference number
  - Tenant name and certified property address (as the tenant chose to disclose)
  - Issue date and expiry date
  - QR code and short link pointing to the public verification page
- Tenant can download the certificate from their workspace at any time while it is valid

**Certificate lifecycle**

```
 requested ──► under_review ──► issued (valid) ──► expired
                    │                   │
                    ▼                   └──► revoked  (tenancy ended, fraud, admin action)
                 rejected
```

**Business rules**
- The verification token is stored encrypted; the public lookup uses only a one-way hash of the token
- Certificate validity is capped (e.g. 90 days) and never outlives the tenancy **[Blueprint decision]**
- Revocation is immediate and is reflected at the public verification page on the next scan
- A revoked or expired certificate can never become valid again — a new one must be issued

### 5.7 Institutional Verification

**Purpose:** Let approved institutions confirm residence claims within their access level. *(FR7, FR8, FR9, O4)*

**Features**
- Verify by certificate reference or QR scan
- Level 2 institutions can confirm "does this person currently reside at this certified property?" using the tenant's consent token **[Blueprint decision]**
- Every verification produces a verification record: requester, institution, time, purpose, outcome
- Outcome values are controlled: `verified_current`, `verified_historical`, `not_verified`, `no_match`, `certificate_expired`, `certificate_revoked`

**Business rules**
- Security checks run before any search, and the attempt is logged even when there is no match (TC07)
- Results are filtered by role and access level on the server, never only in the interface (TC15)
- The verifier must state a purpose from a controlled list (KYC, SIM registration, school enrolment, tax compliance, other + text)

**Verification flow (from the dissertation's pseudocode, expanded)**

```
 Authenticated request
   → validate role, access level and required fields
   → record purpose
   → look up by approved identifier (certificate ref / token hash / ID hash)
   → no match?  return "No matching record" + log
   → match?     check certificate & tenancy status
                create verification record (timestamp, requester, institution, outcome)
                return only the fields the requester's level allows
```

### 5.8 Public Certificate Verification (QR)

**Purpose:** Let anyone holding a certificate confirm it is genuine without logging in. *(O3, O4, TC22)*

**Features**
- Public page opened by scanning the QR code or following the verify link
- Displays only: valid / expired / revoked / not found, certificate reference, and validity dates

**Business rules**
- Never shows name, address, national ID or any other personal data
- Rate-limited and logged (hashed token only, no requester identity)
- A lost or shared certificate exposes nothing beyond what the holder could show in person

### 5.9 ZRP Investigative Access

**Purpose:** Give police lawful, supervised, time-bound access to residence information for investigations. *(FR13–FR16)*

**Features**
- **Request (officer):** docket reference, written lawful purpose (min. 30 characters), authorisation basis, subject(s), scope and expiry
- **Scope options:** `identity_summary`, `current_residence`, `tenancy_history` (one to three)
- **Decision (supervisor):** approve, approve with narrowed scope, or deny — never by the requesting officer
- **Active access:** officer sees only the approved scope for the approved subjects until expiry
- **Case management:** case notes, requests to add subjects, extension requests, flags — each subject and extension needing supervisor approval
- **Revocation:** supervisor can revoke before expiry; access ends automatically at `expires_at`

**Access lifecycle**

```
 pending ──► approved (full or narrowed) ──► active ──► expired
    │                                           │
    ▼                                           ├──► revoked (by supervisor)
  denied                                        └──► extended (new expiry, supervisor-approved)
```

**Business rules**
- Maximum expiry of 30 days per grant
- Lawful purpose and authorisation basis stored encrypted
- The submission itself is audited before any decision, so a record exists whatever the outcome
- Docket reference is stored normalised and hashed in the audit log
- A tenant notification policy after the case closes should be decided with legal advice **[Open question]**

### 5.10 Tenant Conduct Ratings

**Purpose:** Give landlords a shared, fair record of tenant conduct. *(Problem statement, §1.3 of the dissertation)*

**Features**
- Landlord rates a tenant at the end of (or during) a tenancy on defined criteria: rent payment, property care, compliance with lease terms
- Ratings are tied to a specific tenancy — no free-floating reviews
- Landlords see a summary during tenant lookup before letting

**Business rules [Blueprint decision — required for fairness and data-protection compliance]**
- Only a landlord with a real, confirmed tenancy with that tenant can rate them
- The tenant sees every rating about them and can submit a right-of-reply
- A tenant can dispute a rating; disputed ratings are marked as such until resolved
- Ratings older than a set retention period are excluded from summaries
- No free-text defamatory content: structured scores plus short, moderated comments

> This feature needs particular care under Zimbabwe's data protection law. It should be covered explicitly in the privacy impact assessment (§12).

### 5.11 Documents

**Purpose:** Store supporting evidence (lease agreements, ID copies, council endorsements).

**Features**
- Upload linked to a tenancy, property or verification request
- Type and size validation; files stored outside the web root; access by permission only

**Status:** Landlord document management is currently disabled in the frontend navigation and is listed as pending work.

### 5.12 Reports

**Purpose:** Turn activity into usable management information. *(FR11)*

| Report | Audience |
|---|---|
| Proof of Residence Certificate (PDF with QR) | Tenant |
| Tenancy history report | Tenant, landlord |
| Property occupancy report | Landlord |
| Verification activity report (by date range, outcome) | Institution, admin |
| User activity / audit export | Auditor, admin |
| Management summary (volumes, turnaround time, rejection reasons) | Admin |

### 5.13 Audit Logging

**Purpose:** Make every significant action accountable. *(FR10, FR16)*

**Every entry records:** unique ID, actor, actor's institution, action code, stated purpose, query digest (hash of what was searched), IP address, user agent, timestamp.

**Events that must be logged:** login/logout/failed login, account changes, property and tenancy create/update/end, verification requests and outcomes, certificate issue/revoke, every ZRP request/decision/access/note/extension/revocation, report exports, public verify lookups (hashed).

**Rules**
- Append-only: no update or delete path exists in the application
- Logs are written in the same database transaction as the action they describe
- Audit exports are themselves audited

### 5.14 Platform Administration

- Institution and account management
- Verification request decisions
- Property endorsement (prototype stand-in for council)
- Reference data: purposes, rating criteria, certificate validity period
- System health view (API health, migration status, backup status)

### 5.15 Backup and Recovery *(FR12 — not yet implemented)*

**Required features**
- Scheduled encrypted database backups to separate storage
- Encryption key backup and rotation procedure
- Documented, tested restore procedure (TC10, TC17)
- Restore verification: record counts and spot-checks match the pre-backup state

> The existing `RecoveryController` handles **account** recovery, not data backup. FR12 remains open.

---

## 6. Key end-to-end journeys

### 6.1 A tenant gets a proof of residence

1. Landlord (already onboarded) registers the property; admin endorses it.
2. Landlord creates a tenancy and invites the tenant by national ID or POTVMS reference.
3. Tenant registers (if new), uploads ID, and confirms the tenancy.
4. Tenant requests a certificate.
5. Admin reviews and approves; the certificate is issued with a QR code.
6. Tenant downloads the PDF and presents it to the bank.

### 6.2 A bank verifies a customer's address

1. Bank officer scans the QR (Level 1) or enters the certificate reference in the institution workspace.
2. With the customer's consent token, the officer confirms current residence (Level 2).
3. The result and purpose ("KYC") are recorded as a verification record.

### 6.3 A tenant moves out

1. Landlord (or tenant) records the move-out; the tenancy becomes `ended`.
2. All certificates based on that tenancy are revoked automatically.
3. Any later scan of the old certificate shows "revoked".
4. Landlord optionally rates the tenant; tenant can reply.

### 6.4 Police locate a suspect

1. ZRP officer opens a request with docket reference, lawful purpose, scope and expiry.
2. A different supervisor reviews, narrows scope if needed, and approves.
3. Officer sees the approved scope (e.g. current residence) until expiry.
4. Every view, note and extension is logged; the supervisor can revoke at any time.

---

## 7. Role workspaces (frontend)

| Workspace | Main screens |
|---|---|
| Tenant | Dashboard, my profile, my tenancies (confirm/reject), certificates (request/download), ratings and replies, documents |
| Landlord | Dashboard, properties and units, tenancies, tenant lookup, ratings, documents*, tenant list*, audit activity* |
| Institution verifier | Verify certificate, verification history, reports |
| ZRP officer | New access request, my requests, active cases, case notes, extension and subject requests |
| ZRP supervisor | Pending requests, decide/narrow/deny, active grants, revoke, extension and subject approvals |
| Auditor | Audit log search and export, activity reports |
| Platform admin | Institutions, accounts, verification decisions, property endorsement, settings, system health |
| Public | Certificate verification page (no login) |

\* Currently disabled in navigation, pending completion.

**Interface principles:** the dashboard shows only functions the role permits; mandatory fields are clearly marked; validation happens on submit with specific messages; internal database IDs are never shown; every result screen shows a verification reference and timestamp; mobile-responsive layouts for field use.

---

## 8. Architecture

**Stack decision: raw (framework-free) PHP with MySQL.** No Laravel, no Eloquent, no Sanctum. Every control the framework used to provide — routing, sessions, CSRF, hashing, encryption, authorisation, migrations — is written by hand as a small, named component of the application. §8.6 lists exactly what must be built, because these are the controls the dissertation's security chapter claims, and an unwritten control is a false claim.

### 8.1 Logical architecture — three tiers

```
┌────────────────────────────────────────────────────────────────┐
│ PRESENTATION  Server-rendered PHP views + CSS + vanilla JS     │
│  Role workspaces · Public verify page · Forms · Printable PDFs │
│  Layout + partials; JS only for progressive enhancement        │
└───────────────────────────────┬────────────────────────────────┘
                                │ HTTPS · POST forms with CSRF token · session cookie
┌───────────────────────────────▼────────────────────────────────┐
│ APPLICATION  Single front controller (public/index.php)        │
│  Router          → maps method + path to a controller action   │
│  Middleware      → Auth · ActiveAccount · Role · CSRF · Throttle│
│  Controllers     → thin: validate, call service, render view   │
│  Services        → Auth · Onboarding · Property · Tenancy ·    │
│                    Certificate · Verification · ZrpAccess ·    │
│                    Ratings · Report · Audit                    │
│  Repositories    → all SQL lives here, prepared statements only│
│  Support         → Validator · Crypto · Hasher · Session · Csrf│
└───────────────────────────────┬────────────────────────────────┘
                                │ PDO (MySQL), prepared statements, transactions
┌───────────────────────────────▼────────────────────────────────┐
│ DATA  MySQL 8 (InnoDB, utf8mb4)                                │
│  Encrypted PII + HMAC hash columns · Append-only audit_logs ·  │
│  Private file storage (documents, PDFs) · Encrypted backups    │
└────────────────────────────────────────────────────────────────┘
```

**The rule that keeps this clean:** controllers never write SQL, repositories never echo HTML, views never query the database. That single rule is what makes "separation of concerns" in Chapter 4.2 true rather than aspirational, and it is the main thing an examiner can check by opening any three files.

> **[Blueprint decision] Presentation approach.** Server-rendered PHP views, not a React SPA. With no framework, a JSON API plus a separate SPA doubles the work (session/CSRF handling across origins, two build pipelines, two deployment units) without adding anything the examiners ask for. If the React frontend is kept instead, the only change is that controllers return JSON instead of rendering views, and the CSRF token is issued to the SPA on first load — the layers, services and repositories below stay identical.

### 8.2 Request lifecycle

Every request, without exception, walks this path:

```
 public/index.php  (the only PHP file the web server exposes)
   → load config + autoloader, open PDO connection
   → start hardened session (HttpOnly, Secure, SameSite=Lax, regenerate)
   → Router: resolve method + path → controller action + middleware list
   → Middleware chain:
        Throttle       → too many attempts? 429 + audit
        Csrf           → POST without a valid token? 419 + audit
        Auth           → no session? redirect to login
        ActiveAccount  → suspended/deactivated? end session + audit
        Role           → wrong role class? 403 + audit
   → Controller: validate input (server-side, always)
   → Service: apply business rules, check record-level permission,
              open transaction, write data + audit entry together
   → Repository: prepared statement, typed bindings
   → View or PDF: render only fields this role and access level may see
```

Two properties of this flow are load-bearing for the dissertation: **security checks run before retrieval**, and **the audit write shares the transaction with the action**, so an action cannot succeed while its log entry fails.

### 8.3 Authorisation — two layers

| Layer | Mechanism (raw PHP) | Stops |
|---|---|---|
| Route level | `RoleMiddleware` declared per route in the route table | Wrong role class reaching a controller (e.g. a tenant calling a landlord route) |
| Record level | `can()` guard methods in each service, called before every read or write | Right role, wrong record (e.g. a landlord editing another institution's tenancy) |
| Access-level filter **[Blueprint decision]** | View/response shaping by institution access level | An institution seeing fields above its tier |

The record-level guard is the layer most often skipped in framework-free projects, and skipping it is exactly the cross-institution leak the draft warns about. Keep the guards together in one file per entity (`PropertyGuard`, `TenancyGuard`, `TenantProfileGuard`) so they read like the policy classes they replace and can be cited in Appendix B.

### 8.4 Physical / deployment architecture

**Prototype**

```
 Browser ──► Apache/Nginx (document root = public/ only)
                │   all requests rewritten to index.php
                ▼
             PHP 8.2+ (mod_php or PHP-FPM)
                │  PDO
                ▼
             MySQL 8
 Application code, storage/ and config live ABOVE the document root
```

**Production target [Blueprint decision]**

```
 Internet ──► TLS termination + rate-limited reverse proxy (Nginx)
                └──► PHP-FPM pool (public/ as the only web-exposed path)
                          ├──► MySQL (private network, no public port,
                          │      application user with least privilege)
                          ├──► storage/ on a private volume (documents, PDFs)
                          ├──► cron worker (expiry, backups, statistics)
                          └──► log shipping + monitoring
 Encrypted backups to separate storage · Secrets in environment variables
 or a config file outside the web root, never in the repository
```

**Non-negotiable deployment rules**

- Only `public/` is web-accessible; `app/`, `config/`, `storage/`, `database/` sit above it
- `display_errors = Off` in production, errors logged to file
- `session.cookie_httponly = 1`, `session.cookie_secure = 1`, `session.cookie_samesite = Lax`, `session.use_strict_mode = 1`
- The MySQL application user has `SELECT, INSERT, UPDATE` and only the `DELETE` it genuinely needs — never `DROP` or `GRANT`
- No credentials in the repository; `.env`-style config file is git-ignored and readable only by the PHP process user

### 8.5 Scheduled jobs (cron) **[Blueprint decision]**

A single `bin/cron.php` entry point dispatching named tasks, run by system cron:

- Expire certificates past their expiry date
- Expire ZRP access grants past `expires_at`
- Flag inactive accounts for review
- Run `mysqldump` backups, encrypt them, verify integrity
- Produce daily verification statistics

Each run writes an audit entry, so the scheduler is as accountable as a human actor.

### 8.6 Controls to hand-build (the framework replacement list)

This is the part of the decision that carries real cost. Each item below was previously provided by Laravel and now has to be written, tested and cited.

| Control | Was | Build it as | Non-negotiable detail |
|---|---|---|---|
| Routing | Laravel router | `Router` class with an explicit route table (method, path, controller, middleware) | One front controller; no direct `.php` file access |
| Password storage | `Hash::make` | `password_hash()` with `PASSWORD_DEFAULT`, `password_verify()`, `password_needs_rehash()` | Never MD5, SHA-1 or a home-made scheme |
| Sessions | Sanctum | PHP native sessions, hardened ini settings, `session_regenerate_id(true)` on login and privilege change | Idle and absolute timeouts, both enforced server-side |
| CSRF | Built in | `Csrf` helper: per-session token, hidden field in every form, `hash_equals()` comparison | Every POST/PUT/DELETE, no exceptions |
| SQL safety | Eloquent | PDO prepared statements in repositories, `ATTR_EMULATE_PREPARES = false`, `ERRMODE_EXCEPTION` | No string concatenation into SQL, ever — this is the TC08 test |
| Field encryption | `Crypt` | `Crypto` class using `openssl_encrypt` AES-256-GCM, random IV per value, key from config | Store IV + tag with the ciphertext; key never in the repo |
| Lookup hashes | Custom | `hash_hmac('sha256', $normalised, $pepper)` | Normalise case and spacing before hashing, or lookups silently fail |
| Authorisation | Middleware + policies | `RoleMiddleware` + per-entity guard classes | Enforced server-side; hiding a menu item is not a control |
| Validation | Form requests | `Validator` class with per-action rule sets | Server-side always, client-side only as a courtesy |
| Migrations | Artisan | Numbered SQL files in `database/migrations/` + a `migrate.php` runner recording applied files in a `migrations` table | Never edit an applied migration; add a new one |
| Rate limiting | Throttle middleware | `login_attempts` table keyed by identifier and IP, with lockout window | Covers login, recovery and public verify |
| PDF + QR | Package | Composer: `dompdf/dompdf` (or FPDF) + `endroid/qr-code` | Still server-side; certificate is never assembled in the browser |
| Logging | Monolog | `Logger` writing to `storage/logs/`, rotated | Application errors only — the audit trail is a database table, not a log file |
| Dependencies | Composer | Composer for the two or three real libraries only | "Raw PHP" means no framework, not hand-rolling a PDF engine |

> Everything above is small — most are 30 to 80 lines. The risk is not difficulty, it is **omission under deadline**. Build the whole list before building features, because retrofitting CSRF or encryption across 40 endpoints is far more expensive than writing them on day one.

### 8.7 Suggested project structure

```
potvms/
├── public/                 ← the only web-exposed directory
│   ├── index.php           ← front controller
│   ├── verify.php*         ← (or routed) public certificate check
│   └── assets/             css, js, images
├── app/
│   ├── Core/               Router, Request, Response, View, Session, Csrf,
│   │                       Validator, Crypto, Hasher, Database, Logger
│   ├── Middleware/         AuthMiddleware, ActiveAccountMiddleware,
│   │                       RoleMiddleware, CsrfMiddleware, ThrottleMiddleware
│   ├── Controllers/        Auth, Tenant, Landlord, Institution, Zrp,
│   │                       PlatformAdmin, PublicVerify
│   ├── Services/           business rules + guards + audit writes
│   ├── Repositories/       all SQL
│   └── Views/              layouts/, partials/, per-role folders
├── config/                 config.php, routes.php  (git-ignored secrets)
├── database/
│   ├── migrations/         001_create_users.sql, 002_create_institutions.sql …
│   ├── seeds/              demo data for the defence
│   └── migrate.php         runner
├── storage/                logs/, documents/, certificates/, backups/
├── bin/                    cron.php, smoke-test.php
└── composer.json           dompdf, endroid/qr-code, phpunit (dev)
```

### 8.8 Technology choices

| Concern | Choice | Rationale |
|---|---|---|
| Frontend | Server-rendered PHP views, CSS, vanilla JS | One deployable unit; no build step to fail; matches the raw-PHP decision |
| Backend | Raw PHP 8.2+, front controller, no framework | Full visibility of every control; nothing hidden behind framework magic |
| Auth | PHP native sessions, `password_hash`/`password_verify`, hand-built CSRF | Standard library primitives, not a home-made crypto scheme |
| Database | MySQL 8 (InnoDB, utf8mb4) | Transactions, foreign keys, relational and temporal data |
| Data access | PDO with prepared statements, emulation off | Injection prevention (OWASP), the control TC08 tests |
| Encryption | `openssl_encrypt` AES-256-GCM + HMAC-SHA256 hash columns | Encrypted PII with exact-match lookup, no decryption on search |
| PDF + QR | dompdf (or FPDF) + endroid/qr-code, server-side | Certificates generated and signed on the server |
| Schema management | Numbered SQL migrations + PHP runner | Reproducible, reviewable schema history |
| Deployment | Nginx/Apache + PHP-FPM + MySQL; `public/` as document root | Simple to host anywhere in Zimbabwe, including shared hosting |

**What this decision buys and costs — state it plainly in Chapter 5.2.** It buys transparency (every security control is visible, inspectable code that can be cited in Appendix B rather than attributed to a framework), portability onto modest or shared hosting, and no dependency on framework release cycles. It costs framework-tested security defaults, meaning the project takes on responsibility for its own session, CSRF, encryption and injection controls — which is precisely why §8.6 exists and why those controls are the first thing tested in Chapter 5.

> Chapter 5.2 of the draft still describes the stack generically ("PHP or Java… MySQL or another relational DBMS"). Replace that with the table above.

---

## 9. Data architecture

### 9.1 Core entities (conceptual)

| Entity | Purpose | Key attributes |
|---|---|---|
| User | Login account | id, identifier, password hash, role, institution, institution role, account status |
| Institution | Landlord/agency, bank, ZIMRA, council, ZRP, audit body | id, name, unique code, type, access level, status |
| Property | Physical property | id, stand/cadastre no. (unique), address (encrypted), city, type, council endorsement status, managing institution |
| Property management history | Who managed a property, when | property, institution, from date, to date |
| Unit **[Blueprint decision]** | Sub-division of a property | id, property, label, occupancy type |
| Tenant profile | Tenant identity | id, user, POTVMS reference, name/national ID/passport (encrypted + hashes), trust tier |
| Tenancy | Occupancy relationship | id, property/unit, tenant, start date, end date, status, confirmed by tenant at |
| Verification request | Tenant's request for a certificate | id, tenancy, status, decided by, decision reason |
| Certificate | Issued proof of residence | id, reference, request, token (encrypted), token hash, issued at, expires at, status, revoked reason |
| Verification record | An institution's check | id, certificate or subject, requester, institution, purpose, outcome, timestamp |
| Investigative access request | ZRP request and grant | id, officer, institution, docket ref, lawful purpose (encrypted), authorisation basis (encrypted), scope, subjects, status, decided by, expires at |
| Case note / subject / extension / flag | ZRP case activity | linked to the access request, author, status, timestamps |
| Rating | Landlord's rating of a tenant | id, tenancy, landlord, scores, comment, tenant reply, dispute status |
| Document | Uploaded evidence | id, owner entity, type, storage path, uploaded by |
| Audit log | Append-only action record | id, actor, institution, action, purpose, query digest, IP, user agent, created at |

### 9.2 Key relationships

- An **Institution** manages many **Properties**; a Property has one current manager and a management history.
- A **Property** has many **Units** (optional) and many **Tenancies** over time.
- A **Tenant profile** has many **Tenancies** over time.
- A **Tenancy** can lead to many **Verification requests**, each issuing at most one **Certificate**.
- A **Certificate** can be checked in many **Verification records**.
- A **Tenancy** can have at most one **Rating** per landlord.
- An **Investigative access request** has many subjects, notes, extensions and flags.
- Every **User** action produces **Audit log** entries.

### 9.3 Data protection rules

- **Encrypt at field level:** names, national ID, passport number, addresses, lawful purpose, authorisation basis, verification tokens.
- **Hash for lookup:** national ID, passport, verification token and docket reference get keyed hashes (HMAC) so exact matches are possible without decryption.
- **Minimise:** collect only fields needed for verification; no unnecessary contact or demographic data.
- **Retain by rule [Blueprint decision]:** active records kept while relevant; ended tenancies kept for a defined period for history; audit logs kept for a longer statutory period; ratings excluded from summaries after their retention period.
- **Never expose keys:** internal IDs are UUIDs and are not shown in the interface.

---

## 10. Non-functional requirements

| Category | Requirement (from Table 3.4, made measurable **[Blueprint decision]**) |
|---|---|
| Security | Passwords hashed with a modern algorithm; RBAC plus record-level policies; HTTPS everywhere; PII encrypted at rest |
| Performance | Common searches and certificate checks return in under 2 seconds at prototype load |
| Usability | Consistent navigation per workspace; clear labels; specific error messages; mobile-responsive |
| Reliability | Daily encrypted `mysqldump` backups; restore tested and timed; no data loss on service restart |
| Maintainability | Controller / service / repository separation; PSR-12 coding standard; PHPDoc on every public method; numbered SQL migration for every schema change |
| Scalability | Indexes on hash, reference and foreign-key columns; sessions movable to a database handler for multi-server use; heavy jobs (PDF batches, statistics) moved to cron |
| Auditability | 100% of data-returning requests produce an audit entry |
| Data integrity | Server-side validation, unique constraints, foreign keys, transactions, overlap checks on tenancies |
| Privacy | Data minimisation, purpose recording, role-shaped outputs, privacy impact assessment before production |

---

## 11. Quality and testing strategy

### 11.1 Test levels

| Level | What it covers |
|---|---|
| Static checks | `php -l` lint on every file, PHP_CodeSniffer against PSR-12, `declare(strict_types=1)` in every file |
| Unit tests | PHPUnit on validation rules, status transitions, guard decisions, crypto round-trip and hash normalisation |
| Feature / integration tests | Each route with each role — allowed and denied — against a test database |
| Smoke test | `bin/smoke-test.php`: app responds, database reachable, all migrations applied, encryption key loaded |
| Security tests | Invalid login, privilege escalation, direct URL access, injection, cross-institution access, audit completeness (OWASP WSTG) |
| User acceptance | Tenant, landlord, institution and ZRP representatives walk through §6 journeys |

### 11.2 Requirement-to-test coverage

Table 5.2 in the draft already maps FR1–FR16 to modules and test cases TC01–TC22. Two gaps to close:

- **FR12 (backup/recovery)** has test cases (TC10, TC17) but no implementing module yet.
- **Test ID collision:** Appendix B.4 proposes new "TC11, TC12, TC13" for the smoke-test checks, but those IDs are already used in Table 5.1 for session expiry, account deactivation and missing-field validation. Renumber the smoke-test cases (e.g. TC23–TC25).

### 11.3 Release gate

A change is releasable only when: lint and coding-standard checks pass → PHPUnit tests pass → smoke test passes → role-boundary and investigative-access security cases pass → any failure returns the change to development.

**Framework-free additions to the test plan [Blueprint decision].** Because the controls in §8.6 are now project code rather than framework code, each needs its own test, and these are the strongest evidence in Chapter 5 that the stack decision was handled responsibly:

| New test | Verifies |
|---|---|
| TC23 | Every state-changing route rejects a request with a missing or wrong CSRF token |
| TC24 | Encryption round-trip: value encrypts, decrypts identically, and produces a different ciphertext each time (random IV) |
| TC25 | HMAC lookup: the same national ID entered with different spacing or case resolves to the same record |
| TC26 | Login throttling locks out after the configured number of failed attempts and audits the lockout |
| TC27 | Direct access to a file under `app/` or `config/` returns 404/403, not source or content |
| TC28 | Session fixation: the session ID changes on login and the old ID is invalid |

---

## 12. Security, privacy and governance

### 12.1 Security layers

| Layer | Controls |
|---|---|
| Physical | Restricted server access, secured backup media, protected admin workstations |
| Network | TLS, firewall, private database network, rate-limited reverse proxy, monitoring of suspicious authentication activity |
| Application | Hardened PHP sessions, CSRF tokens on every form, session regeneration on login, generic auth errors, role middleware + record-level guards, server-side validation, PDO prepared statements everywhere |
| Data | Field encryption, keyed hashes, append-only audit, encrypted backups, key rotation plan |
| Operational | Strong password policy, least-privilege MySQL user, periodic access review, `composer audit` on the few dependencies, patched PHP and MySQL versions, user training on privacy and phishing |

### 12.2 Governance requirements before any real deployment

- Privacy and data protection impact assessment under Zimbabwe's data protection law, covering especially ratings, institutional confirmation and ZRP access
- Formal data-sharing agreements with each institution, stating access level and permitted purposes
- Legal review of the ZRP investigative workflow and certificate status
- Incident response procedure (breach notification, key compromise, fraudulent certificate)
- Data governance policy: data owners, retention, correction and deletion requests

### 12.3 Abuse cases to design against

| Abuse | Control |
|---|---|
| Landlord invents a tenant to issue a fake certificate | Tenant must confirm with their own verified identity; property must be endorsed |
| Tenant claims residence without landlord | Tenancy must be created by the managing landlord |
| Stolen certificate shown by someone else | Level 2 check matches national ID hash with consent; public page shows no personal data |
| Officer fishing through records | Supervisor approval, scope limits, 30-day cap, full audit |
| Malicious bad rating | Tenancy-linked ratings only, right of reply, dispute process |
| Insider admin misuse | Separation of duties, admins cannot edit tenancies, audit reviewed by independent auditor role |

---

## 13. Consistency fixes for the dissertation

These are places where the draft's design chapters and its implementation evidence disagree. Aligning them will make the document read as one coherent system.

**The stack change is the largest single edit.** The current draft documents a Laravel/React implementation in detail, and all of that evidence becomes wrong the moment the rebuild starts. Plan a focused document pass rather than fixing it line by line as you go.

| Area | Draft says | Blueprint | Fix |
|---|---|---|---|
| Stack | "PHP or Java… MySQL or another relational DBMS" (§5.2) | Raw PHP 8.2+ front controller, MySQL 8, PDO, server-rendered views | Replace §5.2 with the §8.8 table, plus the buys/costs paragraph |
| Appendix B | Nine Laravel/React excerpts (vite.config.ts, tsconfig, Dockerfile, smoke-test.mjs, AuthController, EnsureRole, TenancyPolicy, ZRP controller, migration, TenantReportController) | Raw-PHP equivalents | **Rewrite entirely.** Best replacements: front controller + router, CSRF helper, `Crypto` class, a repository showing prepared statements, the role middleware + a record guard, the ZRP request validation, a migration file, the QR/PDF certificate builder |
| Table 5.2 | Maps FRs to Laravel controller and policy class names | Maps FRs to PHP controller/service/repository names | Rewrite the implementing-module column after the rebuild, using real class names |
| §5.2.1 | "89 API routes across 24 controllers, 14 Eloquent models, 7 policy classes"; strict TypeScript build; containerised frontend | Route table entries, controllers, services, repositories; PSR-12 + `php -l`; PHP-FPM deployment | Rewrite with counts from the new codebase — do not carry the old numbers over |
| Figures 4.3, 4.7, B.1–B.3 | Container/Vite/Sanctum sequence and build diagrams | §8.1, §8.2, §8.4 diagrams here | Redraw: request lifecycle replaces the Sanctum SPA sequence; PHP-FPM deployment replaces the Docker Compose view |
| §5.4.1 runbook | `docker compose up`, `php artisan migrate`, `node smoke-test.mjs` | Web server config, `php database/migrate.php`, `php bin/smoke-test.php` | Rewrite the deployment sequence |
| §5.5.1 maintenance | `npm audit`, node base image, `tsc -b` | `composer audit`, PHP/MySQL patching, `php -l` and PHPUnit | Rewrite the four maintenance bullets |
| Ownership model | `owners` + `property_owners` tables (Table 4.1, Fig. 4.4) | Institution linked via `managed_by_institution_id` | Update ERD, Table 4.1 and data dictionary |
| Roles | Administrator, Registry Officer, Local Authority/Police Officer, Auditor | tenant, landlord, institution (+ officer/supervisor/verifier/auditor), platform_admin | Update use case diagram (Fig. 3.4) and context diagram (Fig. 4.1) |
| Keys | `INT` auto-increment IDs | UUIDs stored as `CHAR(36)`, or `BINARY(16)` for space | Update data dictionary types consistently |
| Menu design | Owner Management, System Settings, etc. | Role workspaces (§7) | Replace menu list with per-role menus |
| Test IDs | TC11–TC13 reused in Appendix B.4 | TC23–TC28 added for hand-built controls (§11.3) | Renumber smoke tests, add the new control tests |
| Abbreviations | Lists VID (Vehicle Inspection Department) | Not used in the document | Remove, or add ZRP, ZIMRA, KYC, QR, PII, STMS, PDO, PSR which are used |
| FR12 | Listed as a requirement | `mysqldump` + encrypted backup + tested restore | Implement (it is easier on this stack) or declare as a limitation |
| Chapter 1.3 | Sentence on delayed justice studies ends mid-sentence ("…identify") | — | Complete the sentence |

---

## 14. Delivery roadmap

| Phase | Focus | Contents |
|---|---|---|
| **0 — Foundation (first, before any feature)** | Build the framework replacement | Front controller + router, session hardening, CSRF, `Crypto` and `Hasher`, `Validator`, PDO wrapper, migration runner, middleware chain, audit writer, base layout. Test each one (TC23–TC28) before moving on |
| **1 — Academic prototype** | Prove the model | Auth, onboarding, properties, tenancies with two-sided confirmation, certificates with QR, public verify, institution verification, ZRP workflow, ratings, audit, reports, smoke test |
| **1b — Close gaps** | Finish what's promised | Backup/restore (FR12), landlord documents/tenant list/audit views, auditor role, access-level filtering, test execution with screenshots, Appendix B and Table 5.2 rewritten against the new codebase |
| **2 — Pilot readiness** | Harden | Nginx + TLS + PHP-FPM, MFA for privileged roles, CI pipeline (lint, PHPUnit, smoke), monitoring, privacy impact assessment, data-sharing agreements, pilot with one council area and a small set of landlords and one bank |
| **3 — Integration** | Become authoritative | Council endorsement API, Deeds Registry lookup, national ID/biometric verification, ZIMRA rental tax schedule export, SSO for institutions |
| **4 — Scale** | National service | Mobile apps for field users, geospatial view, analytics dashboards (volumes, turnaround, exceptions), automated data-quality and duplicate detection |

---

## 15. Glossary

| Term | Meaning |
|---|---|
| Access level | The tier (1–3, oversight) that controls what an institution's users can see |
| Certificate | A POTVMS-issued digital proof of residence with a QR code |
| Consent token | A tenant-provided token allowing a Level 2 institution to confirm residence |
| Hash column | A one-way keyed hash of an encrypted value, used for exact-match lookup |
| Institution | Any organisation in the system — landlord/agency, bank, ZIMRA, council, ZRP, audit body |
| Investigative access | A supervised, scoped, time-limited grant allowing ZRP to view specific records |
| Trust tier | The level of confidence in a tenant's identity |
| Two-sided confirmation | A tenancy is active only when the landlord creates it and the tenant confirms it |
