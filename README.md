# POTVMS: Property Owners and Tenants Verification Management System

POTVMS is a prototype for a single, verifiable register of who lives where, and under whose tenancy. It replaces the landlord-signed affidavit with a **digitally issued, QR-verifiable Proof of Residence Certificate** (MSU BCom Hons Information Systems dissertation).

- **Blueprint:** [`POTVMS.md`](POTVMS.md) holds the requirements (FR1–FR16), roles, lifecycles and test cases (TC01–TC28).
- **Stack:** raw PHP 8.2 with no framework, MySQL 8 / MariaDB 10.4, and server-rendered views. Every security control (sessions, CSRF, AES-256-GCM field encryption, HMAC lookup hashes, rate limiting, role and record guards, append-only audit) is hand-built code in `app/Core`, `app/Middleware` and `app/Services`.
- **Backup and restore:** [`docs/backup-restore.md`](docs/backup-restore.md).

## Run it locally (XAMPP on Windows, or any PHP 8.2 + MySQL/MariaDB)

**One click on Windows:** with XAMPP for PHP 8.2 and Node.js installed, double-click `start.bat`. The first run sets everything up (packages, `config/env.php`, the database with its demo data, the demo blockchain) and starts the system. Later runs only check and start it. `start.bat stop` stops it, and `start.bat help` lists every option. See [`final-steps-to-run.md`](final-steps-to-run.md).

**With Docker (any OS, nothing else to install):** run `docker compose up --build` and open http://localhost:8000. See [`docs/setup-docker.md`](docs/setup-docker.md).

On a Mac without Docker, follow [`docs/setup-macos.md`](docs/setup-macos.md), which covers Homebrew, PHP 8.2, MariaDB and Composer step by step.

```bash
composer install
php bin/generate-keys.php                    # creates config/env.php with APP_KEY and HASH_PEPPER (never commit it)
php database/migrate.php --create-database   # creates the potvms database and the schema
php database/seed.php                        # demo data; prints the demo password and a certificate verify URL
php -S localhost:8000 -t public public/index.php
```

Open http://localhost:8000. Every demo account's password is `Demo-Pass-2026`. Choose the matching role on the sign-in form.

**Two-step sign-in (MFA):** `admin@potvms.test` and `supervisor@zrp.test` must set up an authenticator app the first time they sign in. Any TOTP app works, such as Google Authenticator, Microsoft Authenticator or Aegis. Scan the QR code and save the 10 recovery codes it shows. To start over, run `php database/migrate.php --fresh --seed`, or have another admin use **Accounts → Reset two-step sign-in**.

**Email:** real mail goes out over SMTP; set the `MAIL_*` values in `config/env.php`. The demo accounts use `.test` addresses, which POTVMS never delivers to. Messages to them are only written to `storage/mail.log`, so you can still follow verification and reset links during a demo. To check the SMTP settings:

```bash
php bin/mail-test.php --check                 # log in to the SMTP server, send nothing
php bin/mail-test.php --to=you@example.org    # send one test message
```

**Background worker (always required):** registrations, password resets and verification-link resends are completed outside the web request, and so is all their email. This stops response times from revealing whether an account or ID number exists. Keep this running in a second console during demos:

```bash
php bin/worker.php          # every 5 s: complete queued registrations/resets/resends, then send queued mail (each email in its own process)
```

Without it, a registration never becomes an account and no verification or reset email is sent. On the production target (Nginx + PHP-FPM), a request's own actions also run right after its response. The worker (or cron) is still needed there for delayed messages and retries. See [`docs/operations.md`](docs/operations.md).

| Account | Role | Workspace |
|---|---|---|
| `admin@potvms.test` | Platform administrator | Institutions, accounts, identity reviews, certificate requests, endorsements, moderation, reports, settings, system health |
| `landlord@kopje.test` | Landlord (Kopje Property Managers) | Properties, tenancies, tenant lookup, ratings, documents, reports |
| `chipo.landlord@potvms.test` | Landlord (individual) | As above |
| `tendai@potvms.test` | Tenant (identity checked, active tenancy, valid certificate) | Profile, tenancies, certificates, consent codes, ratings, documents |
| `rudo@potvms.test` | Tenant (identity pending, invitation waiting) | Shows the "identity must be checked before confirming" rule |
| `verifier@cbz.test`, `verifier@zimra.test` | Institution verifier, Level 2 (confirmation) | Verify certificates; confirm residence with the tenant's consent code |
| `verifier@school.test` | Institution verifier, Level 1 (validity) | Validity checks only |
| `officer@zrp.test`, `officer2@zrp.test` | ZRP officer | Investigative access requests and cases |
| `supervisor@zrp.test` | ZRP supervisor | Approve, narrow, deny or revoke access; extensions and subjects |
| `auditor@oversight.test` | Auditor (oversight) | Read-only audit log, exports and activity reports |

The seed prints a public verify link for certificate `POR-2026-DEMO01`. Opening it without signing in shows validity only, never personal data.

## Walk through the §6 journeys

1. **A tenant gets a proof of residence.** The landlord registers a property and the admin endorses it. The landlord invites the tenant, and the tenant (identity checked) confirms. The tenant then requests a certificate, the admin approves it, and the tenant downloads a PDF with a QR code.
2. **A bank verifies an address.** The tenant generates a consent code under Certificates. The CBZ verifier enters the certificate reference, the customer's national ID and the consent code, and gets *verified current*. The result carries a verification reference.
3. **A tenant moves out.** The landlord records the move-out. The tenancy ends, every certificate on it is revoked at once, and the public verify page shows *Revoked*.
4. **Police locate a suspect.** An officer submits a request with a docket reference, lawful purpose, scope and expiry. A different supervisor approves it or narrows it. The officer then sees only the approved scope until expiry, and every view is audited.

## Households

A tenant with a checked identity and a current tenancy can register a **household**: the people who live with them (spouse, children, relatives, dependants such as a maid), with one household proof of residence covering all of them. The binding plan is `new-upgrade/IMPLEMENTATION-PLAN.md`; what was built is in `new-upgrade/IMPLEMENTATION-NOTES.md`.

- **Tenant** (`/tenant/household`): register a household in a current tenancy, add members by national ID, passport or birth certificate, delist them with a reason, dissolve, and generate and download household proofs of residence (PDF with a QR code, identity numbers masked). A member with their own account sees a limited view.
- **Administrator** (`/admin/households`): the verification queue, search by identity number or household reference, a person's full household history, verification and mandated delisting.
- **Public** (`/verify/household/{token}`): valid, expired or not found, with references, dates and the member count. It never shows a name, an address or an identity number.
- **Individual proof of residence:** one member's own PDF ("<Name> resides at <address> as the spouse of <head>, head of household HH-…, under tenancy TN-…"), generated by the head for any member, by the administrator, or by a member with a linked account for themself; download or print, counted and audited. It is revoked when the member is delisted, expires when the household is suspended, and is checked publicly at `/verify/member/{token}` (status, references, dates and the relationship type only). Details: `new-upgrade/IMPLEMENTATION-NOTES.md` §8; tests TC80–TC87.
- **Rules:** one active household per person (enforced by the `household_active_identities` primary key as well as the service), at most one spouse, the head is never delisted, history is never deleted. When the head's tenancy ends, the household is suspended and its proofs expire. The `suspend-ended-households` job catches any other route.
- **Demo:** `tendai@potvms.test` heads a verified household with a household proof and two individual proofs (the seed prints their verify URLs). `farai.mazarura@inbox.test` heads one waiting in the admin queue.
- **Setting:** `household_por_validity_days` (default 180) on `/admin/settings`.
- **Tests:** TC36–TC45 in `tests/Feature/Households/` and `tests/Unit/HouseholdRulesTest.php`.

## Insights / analytics

De-identified area analytics for each role. The binding plan is `new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md` (it fits `new-upgrade/POTVMS_Analytics_and_Role_Dashboards.md` to POTVMS's privacy rules); what was built is in `new-upgrade/ANALYTICS-IMPLEMENTATION-NOTES.md`.

- **Who sees what:** a landlord sees their own portfolio (`/landlord/insights`); a bank (`/institution/insights`) sees residential stability, proof coverage, tenure and household composition by area; ZIMRA (the same path) sees properties, lettable and rented spaces, landlord portfolio sizes and market activity only, never tenant or household data; a council endorser (`/council/insights`) sees its own jurisdiction city by ward and locality; a ZRP supervisor (`/zrp/insights`) sees residents and turnover by area; administrators (`/admin/analytics`) and oversight auditors (`/audit/analytics`) see everything aggregated, data completeness and the analytics access log. Other institution types (schools, MNOs) get no insight page.
- **Privacy:** aggregates only, never a name, identity number, address or reference. Every figure derived from fewer than 5 people or households reads "Fewer than 5" on the page and in the CSV export (k = 5, with secondary suppression). Every view and export is audited as `analytics.view` / `analytics.export`, with no figure in the entry.
- **Not captured / declined:** each page names, in a "Not captured by POTVMS" panel, the figures it would need another source for (rent, crime, tax, valuations, services, gender), and says what it will never build (tenant risk scores, credit ratings, free police lookups).
- **Locations:** every insight page takes a location filter (`?province=&district=&city=&ward=|locality=`, plus `by=ward|locality`, `rank=` and `trend=`), scoped to what the role may see (a council's own city, a landlord's own properties), kept in the CSV export and audited only as a digest. A "By location" section ranks and compares the next level down (drill-down links, a location × measure heat table, a quarterly trend for the largest areas). The snapshot stores a coordinated suppression decision per cell (migration 192, `AreaSuppression`), so a hidden area can never be recovered as a total minus its siblings; such figures read "hidden". No maps (boundaries are not captured).
- **Residential Stability Index:** `RSI = 100 × (0.35 × T + 0.25 × (1 − M) + 0.15 × (1 − D) + 0.25 × P)`, an area score shown with its formula (`app/Services/Analytics/StabilityIndexService.php`).
- **Snapshot:** the `analytics-refresh` job computes the nightly `analytics_snapshots` (de-identified aggregates only) once a day; `ANALYTICS_FORCE=1 php bin/cron.php analytics-refresh` or the administrator's "Recompute today's snapshot" button recompute it. `php database/seed.php` computes one at the end.
- **Area data:** properties gain an optional council **ward** (landlord property form); the district and province come from the city (`AreaReference`). A council's **jurisdiction city** is set on its institution record.
- **Demo:** `database/seeds/86_analytics_demo.php` adds wards and about 40 verified households; sign in as `verifier@cbz.test`, `verifier@zimra.test`, `council@hararecity.test`, `supervisor@zrp.test`, `landlord@kopje.test`, `admin@potvms.test` or `auditor@oversight.test`.
- **Tests:** TC46–TC58 in `tests/Feature/Analytics/`, `tests/Unit/Analytics/` and `tests/Unit/ChartTest.php`.

## Stakeholder lookups

Every role can look someone or something up with a history, each behind the lawful gate that fits it. The binding plan is `new-upgrade/LOOKUPS-PLAN.md`; what was built is in `new-upgrade/LOOKUPS-NOTES.md`.

- **Landlord** (`/landlord/tenant-lookup`): the tenant lookup now adds a tenancy-history summary (past tenancies, total verified residence, disputes, whether a proof of residence is current). Counts only, no other landlord and no address.
- **ZRP officer** (`/zrp/lookup`): a person lookup that **starts** a supervised investigative request for one person (national ID, passport or POTVMS reference, docket, purpose, optional urgent flag). Nothing shows until a different supervisor approves; the case then shows the full residence timeline, household memberships included, within the approved scope.
- **Bank and other confirmation-level verifiers** (`/institution/lookup`): the customer's residence history by city and suburb, only with a consent code the tenant created with the **history** scope on `/tenant/certificates`. Every refusal reads the same.
- **ZIMRA** (`/institution/lookup`): a property by stand number or a landlord by POTVMS code: let and vacant periods, lettings per year, changes of management, portfolio. Property level only.
- **Council endorser** (`/council/lookup`): a stand in the council's jurisdiction city: endorsement, occupancy, households per year (counts) and management. No names.
- **Administrator** (`/admin/lookup`): one person timeline of tenancies, household memberships, certificates and household proofs.
- **Auditor** (`/audit/lookups`): who looked, through which gate, for which purpose and with what outcome; never the query or the result.
- **Rules:** a purpose is required (free text is stored encrypted, the audit gets only its length and digest); every search is audited as `lookup.<role>.search` with a query digest, matched or not, and recorded in `lookup_records` (migration 195); limits per user (30 an hour) and per institution (200 an hour).
- **Demo:** see `test-acc.md`, "Lookups" (history consent code `TNDA-HSTY` for Tendai, approved case IA-2026-DEMO05 for `officer@zrp.test`).
- **Tests:** TC60–TC69 in `tests/Feature/Lookups/` and `tests/Unit/Lookups/`.

## Blockchain integrity layer

POTVMS can also anchor its consequential records to a blockchain. It writes a salted fingerprint of each record,
never the record itself, for properties, council endorsements, tenancies, certificates, ZRP access grants and
Merkle roots of the audit log. Anyone holding a certificate's QR code can then check it against the chain without
trusting the POTVMS database or its operators. The claim is **tamper-evident, not tamper-proof**: an edit is still
possible, but it is detected. No personal data goes on chain.

The layer adds six Solidity contracts (`contracts/`), a localhost-only signing bridge (`bridge/`) and an event
indexer (`indexer/`), all in Node. MetaMask signs the attestations only a person can make: a landlord proposes a
tenancy, the tenant confirms it (TC29), the council endorses a property, and a ZRP supervisor decides a request
(TC32). The layer is **off by default** (`CHAIN_ENABLED`), and nothing changes while it is off.

**Run it locally.** This needs Node 22 or later and `npm ci` in `contracts/`, `bridge/` and `indexer/`. Put the chain
switches in an overlay file instead of `config/env.php` (`docs/CHAIN-E2E.md` §3), then use one command:

```bash
export POTVMS_ENV_FILE=C:/tmp/env-chain.php   # config/env.php + CHAIN_ENABLED, CHAIN_DEMO_MODE (PowerShell: $env:POTVMS_ENV_FILE=...)
php bin/demo-reset.php                        # ~2 min (1.5-3): a new dev chain (Ganache 1337), contracts, demo register on chain, bridge + indexer, integrity check
php -S localhost:8000 -t public public/index.php
php bin/worker.php                            # applies confirmed chain events and sends queued anchors
```

`php bin/demo-reset.php --db --yes` also rebuilds the database; use it before a demonstration, so records left by
rehearsals or `bin/chain-e2e.php` are gone. `--resume` continues an interrupted reset.
`php bin/chain-demo.php status` shows the chain, the indexer and the anchors; `php bin/chain-demo.php down` stops
everything. Sign in as `admin@potvms.test` and open **Chain health** (`/admin/chain`), **Block explorer**,
**Integrity** (with "Simulate tampering") and **Attestation network**. A tenant's certificate page shows the
provenance timeline, and the public verify page shows the on-chain proof with the exact `eth_call` to check it
yourself.

**With Docker:** `docker compose --profile chain up --build` (`docs/setup-docker.md`). Without the profile, Docker
runs exactly as before.

**Documents:**

| Document | What it covers |
|---|---|
| [`docs/CHAIN-ARCHITECTURE.md`](docs/CHAIN-ARCHITECTURE.md) | The binding design; start with its §0 reading guide |
| [`docs/METAMASK-SETUP.md`](docs/METAMASK-SETUP.md) | The wallet and the ten public demo accounts |
| [`docs/CHAIN-E2E.md`](docs/CHAIN-E2E.md) | The end-to-end run of TC29–TC35 (`php bin/chain-e2e.php`) |
| [`docs/CHAIN-INTEGRITY.md`](docs/CHAIN-INTEGRITY.md), [`docs/CHAIN-ZRP.md`](docs/CHAIN-ZRP.md) | Module guides |
| [`docs/DEMO-SCRIPT.md`](docs/DEMO-SCRIPT.md) | The timed defence walkthrough, with a fallback plan |
| [`docs/DISSERTATION-IMPACT.md`](docs/DISSERTATION-IMPACT.md) | O7, FR17–FR22, the chapter additions and the limitations |

Evidence for Chapter 5 is in `docs/evidence/`: contract coverage (233 tests, 100%) and gas.

**Tests:**
- The PHP suites run with the chain layer off, and `tests/Support/ChainFake.php` fakes it where a test needs it.
- `cd contracts && npx hardhat test` covers the contracts; `hardhat coverage` writes the coverage report.
- `cd bridge && npm test` and `cd indexer && npm test` cover the bridge and the indexer.
- `node --test tests/js/` covers the shared browser code.
- `tests/Integration/Chain/ChainEndToEndTest.php` runs the whole layer in a private sandbox.

## Design and analytics

The interface follows `docs/design-system.md`. It is set in the Manrope font and is mostly black and white, with the Zimbabwe flag colours as small accents. It has no gradients and uses its own SVG icons and illustrations. Every role's workspace opens on a dashboard of charts drawn from its own data. Each dashboard has one main panel and figure tiles. Every chart has a table view and can be read by keyboard. Guests see a landing page at `/` that explains the service.

- **Design gallery:** `http://localhost:8000/_design` shows every component, illustration, chart type and dashboard pattern. It is registered only when `APP_ENV` is not `production`.
- **Rich demo history:** `php database/seed.php` loads about 18 months of it: properties, tenancies, about 2,500 institutional checks and ZRP requests. The seed writes no audit-log rows, because the audit log records only events that really happened. `php bin/demo-stats.php` prints the figures the dashboards chart.
- **Screenshots:** `php bin/snapshot.php --path=/landlord --as=landlord@kopje.test --name=landlord --width=1440` renders a page and screenshots it with headless Chrome into `storage/snapshots/`. Use `--width=390` for a true phone width, and add `--qa` to check that nothing scrolls sideways.

## Quality gate (§11.3)

```bash
php bin/lint.php          # php -l, strict_types, SQL-interpolation check
vendor/bin/phpcs          # PSR-12
vendor/bin/phpunit        # Unit + Feature + Integration (real HTTP server, real mysqldump backup and restore)
php bin/smoke-test.php    # app responds, database reachable, migrations applied, keys work
```

To run test suites side by side, give each run its own test database: `DB_TEST_NAME=potvms_test_2 vendor/bin/phpunit --testsuite Unit,Feature`. It is created and migrated on first use.

Tests for the hand-built controls:

| Test case | What it proves | Test |
|---|---|---|
| TC23 | Every state-changing route rejects a missing or forged CSRF token | `tests/Feature/CsrfProtectionTest.php` (sweeps the live route table) |
| TC24 | Encryption round-trip with a random IV, and tamper detection | `tests/Unit/CryptoTest.php` |
| TC25 | National ID lookup is spacing- and case-insensitive | `tests/Unit/HasherTest.php` |
| TC26 | Login lockout after 5 failures, audited | `tests/Feature/LoginThrottleTest.php` |
| TC27 | Files under `app/`, `config/` and `vendor/` are never served | `tests/Integration/DeploymentBoundaryTest.php` |
| TC28 | Session ID changes on login and the old ID is dead | `tests/Integration/SessionFixationTest.php` |
| TC10 / TC17 | Backup and restore with row-count verification; file backup with sha256 checks | `tests/Integration/BackupRestoreTest.php`, `FileBackupTest.php` |
| §5.1 MFA | TOTP (RFC 6238 test vectors), no reuse of a code, recovery codes, pages unreachable before the second factor | `tests/Unit/TotpTest.php`, `tests/Feature/Mfa/` |
| §5.15 key rotation | Keyring decryption, full re-encryption and re-hashing, backups readable after rotation | `tests/Unit/CryptoKeyringTest.php`, `tests/Feature/KeyRotation/` |

Every module also has role-boundary, record-isolation and audit tests under `tests/Feature/<Module>/`.

## Scheduled jobs

Run `php bin/cron.php all` from system cron, e.g. every 15 minutes. It covers:
- certificate and investigative-access expiry
- ending lapsed tenancies, and suspending households whose head's tenancy has ended
- deferred account actions (registrations, password recovery, registration link resends) and queued mail, including alerts to existing identity holders; finished mail rows are pruned after 30 days
- ZRP tenant notices once they are due
- purging expired unverified registrations
- inactive-account review
- daily verification statistics
- the nightly de-identified analytics snapshot (`analytics-refresh`, once a day; `ANALYTICS_FORCE=1` recomputes it)
- database and file backups, both encrypted and verified

Each run is audited as `cron.run`.

## Key rotation

```bash
php bin/rotate-keys.php --key --pepper --dry-run    # report what would change
php bin/rotate-keys.php --key --pepper --confirm    # backs up first, re-encrypts, re-hashes, rewrites config/env.php
```

The old `APP_KEY` is kept in `APP_PREVIOUS_KEYS` so existing backups stay readable. The full runbook is in [`docs/backup-restore.md`](docs/backup-restore.md).
