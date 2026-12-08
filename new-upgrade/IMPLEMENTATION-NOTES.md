# Household hierarchy: implementation notes

This records what was built from `IMPLEMENTATION-PLAN.md`, which is binding. The spec is `POTVMS_Household_Hierarchy_Specification.md`. It covers the routes, the tables, which tests prove each TC, where the build differs from the plan, and what is still open.

## 1. What was built

### Tenant, head of household (`/tenant/household`)

The head of household can:
- register a household in one of their current tenancies;
- add members by national ID, passport or birth certificate, with name, date of birth, relationship and a role for dependants;
- delist a member with a reason, marking them *moved out* (`delisted`) or *joining another household* (`transferred`);
- dissolve the household once every other member has been delisted;
- move a suspended household to their new current tenancy;
- generate and download household proofs of residence;
- see former members.

### Tenant, member with an account

A member with their own account gets a limited view: the household reference, the household status, the head's name, their own relationship and the date they joined.

### Tenant, no household

The page shows a focus panel that either offers to register a household, choosing the tenancy, or says why not yet: the identity is not checked, or there is no current tenancy. A four-step explainer follows.

### Administrator (`/admin/households`)

- **Queue:** a KPI row (waiting, active, suspended, refused duplicates in the last 30 days), the verification queue, "Added after verification" (plan A10) and recently changed households.
- **Search:** by identity number or by household reference.
- **Household page:** a checklist before verifying (the head's identity is checked, the tenancy is current), the members, mandated delisting with a reason, proofs (downloadable), refused registrations, and former members with who delisted them and why.
- **Person history** (`/admin/households/search?by=identity…`): the household the person is in now, every membership they have had, and refused attempts to register them elsewhere.

### Public (`/verify/household/{token}`)

A full-width answer page shows *Valid*, *Expired* or *Not found*, reusing the certificate check's `pub-result-*` styles. It shows the proof reference, the household reference, the issue and end dates and the member count. It never shows a name, an address or an identity number.

### Household proof of residence (PDF)

- Rendered by dompdf from `app/Views/pdf/household_por.php` (`HouseholdPorPdfBuilder`, which reuses the certificate's QR builder).
- It lists the members with masked identity numbers, the address, the head, the dates, a QR code for the public check, and statements of what it confirms and what it does not.
- It is stored under `storage/household-por/<year>/` with its SHA-256.
- If the file is missing or has been altered, it is re-rendered from the frozen snapshot, never from the live household.
- Each download is counted (`download_count`, `last_downloaded_at`) and audited.

### Tenancy-end hook and daily job

- `TenancyService::finish()`, which every end path goes through (move-out, termination, a dispute resolved as ended, lease expiry, the chain apply paths), calls `HouseholdLifecycleService::suspendForTenancy()` in the same transaction. The household becomes `suspended` and its proofs are archived, so they read as expired.
- The `suspend-ended-households` cron job (`SuspendEndedHouseholdsJob`) catches any household whose tenancy stopped being the head's current tenancy by another route. It runs from the CLI only.

### Other changes

- **Identity check hook:** `IdentityReviewService` calls `HouseholdLifecycleService::linkCheckedProfile()` when an identity is checked or a new identity number is approved. That links people a head registered with that number to the tenant account, which then gets the limited view.
- **Setting:** `household_por_validity_days`, default 180, range 1–365. It has its own "Households" card on `/admin/settings` and a default in `config.php`.
- **Navigation:** "Household" for tenants (`users` icon) and "Households" for administrators (`home-check` icon).
- **Seeds:** `database/seeds/85_households.php`, which is idempotent. It creates:
  - Tendai's verified household: spouse, two children (one with only a birth certificate), a maid added after verification, a former member (a delisted nephew) and one generated proof. The seed prints the proof's verify URL.
  - Farai Mazarura's household, pending in the admin queue, with one seeded refused attempt to register Tendai's spouse.
- **Design:**
  - a new `household` spot illustration, added to the gallery and to `IllustrationsTest`;
  - a new `workspace.css` section §E (`ws-hh-*`);
  - status badge domains `household`, `member` and `household_por`, documented in `docs/design-system.md` §8.
- **Throttling:** each attempt to register a member counts against new buckets, `household_member` (20 per hour per head and IP) and `household_member_ip` (40 per hour). This stops the duplicate answer from being used as an oracle.
- **Flash protection:** `Kernel::NEVER_FLASH` now also keeps `identity_number` and `date_of_birth` out of flashed old input. Member names are already covered by `^full_name$`.

## 2. Routes (`config/routes/65_households.php`)

| Method | Path | Role | Action |
|---|---|---|---|
| GET | `/tenant/household` | tenant | household page (head, member or none) |
| POST | `/tenant/household` | tenant | create household (`tenancy_id`) |
| POST | `/tenant/household/{id}/members` | tenant (head) | add member |
| POST | `/tenant/household/{id}/members/{member}/delist` | tenant (head) | delist (`reason`, `outcome`) |
| POST | `/tenant/household/{id}/dissolve` | tenant (head) | dissolve |
| POST | `/tenant/household/{id}/relink` | tenant (head) | move a suspended household to a current tenancy |
| POST | `/tenant/household/{id}/proofs` | tenant (head) | generate a proof |
| GET | `/tenant/household/proofs/{id}/download` | tenant (head) | PDF (counted, audited) |
| GET | `/admin/households` | platform_admin | queue, search, recent changes |
| GET | `/admin/households/search` | platform_admin | `by=identity&id_type=…&query=…` or `by=reference&query=…` |
| GET | `/admin/households/{id}` | platform_admin | household detail |
| POST | `/admin/households/{id}/verify` | platform_admin | pending_verification → active |
| POST | `/admin/households/{id}/members/{member}/delist` | platform_admin | mandated delisting (`reason`, at least 10 characters) |
| GET | `/admin/households/proofs/{id}/download` | platform_admin | PDF (counted, audited) |
| GET | `/verify/household/{token}` | public, `throttle:verify` | public check |

The route sweeps cover every one of these automatically: `CsrfProtectionTest`, `AuditorReadOnlyTest` and `NavigationTest`.

## 3. Tables (migration `181_create_households.sql`)

- **`households`:**
  - columns: `reference` (`HH-XXXX-XXXX`), `head_tenant_profile_id`, `tenancy_id`, `status` (`pending_verification`, `active`, `suspended` or `dissolved`), `verified_by`/`verified_at`, `suspended_at`/`suspension_reason` (a code), `dissolved_at`/`dissolved_by`, `created_by`;
  - named CHECKs: an active household is verified, and `dissolved` goes with `dissolved_at`;
  - a trigger makes `dissolved` final.
- **`household_persons`:** people with no account.
  - columns: `full_name_encrypted`, `date_of_birth_encrypted`, `id_type`, `id_number_encrypted`, `id_hash` (UNIQUE; the kind is mixed into the HMAC, so the key is unique per type), and `tenant_profile_id` (the silent link to a checked account).
- **`household_members`:**
  - columns: `person_type` with `tenant_profile_id`/`household_person_id` (exactly one set, by CHECK), `relationship`, `dependent_role`, `full_name_encrypted`/`date_of_birth_encrypted` as registered in this household, `identity_kind`/`identity_number_encrypted`/`identity_hash`, `status` (`active`, `delisted` or `transferred`), `registered_*`, `delisted_*`, `delisted_by_role` (`head`, `admin` or `system`), `delisting_reason_encrypted`;
  - CHECKs: only an account can be the head; a dependant role only for dependants; delisted rows have a date that is not before registration;
  - triggers: an ended membership never becomes active again, and no row is ever deleted.
- **`household_active_identities`:** `identity_hash` is the PK; `household_id`; `member_id` is UNIQUE. This is the plan's A4 guarantee.
- **`household_por`:**
  - columns: `reference` (`HPOR-YYYY-XXXXXX`), `token_hash` (UNIQUE), `token_encrypted`, `member_snapshot_encrypted`, `member_count`, `valid_from`, `valid_to`, `status` (`generated`, `verified` or `archived`), `archived_at`, `document_sha256`, `pdf_path`, `issued_by`, `issued_at`, `download_count`, `last_downloaded_at`;
  - a trigger refuses any change to what a proof certifies and keeps `archived` final.
- **`settings`:** gains the row `household_por_validity_days = 180`.

Key rotation (`KeyRotationService`):
- every new `*_encrypted` column is re-encrypted by the generic walk;
- `household_members.identity_hash` and `household_persons.id_hash` are in `SELECTED_HASH_SOURCES`, recomputed from the row's own encrypted number with the kind its type column names;
- `household_active_identities.identity_hash` is in the new `COPIED_HASHES` map and is re-copied from `household_members` after the rehash (`KeyRotationRepository::copyHash`).

## 4. Code

**Repositories:**
- `app/Repositories/HouseholdRepository.php`
- `app/Repositories/HouseholdPorRepository.php`

**Guard:** `app/Services/Guards/HouseholdGuard.php`, with the abilities `create`, `view`, `manage`, `download_por`, `view_membership`, `verify`, `mandate_delist`, `search` and `list`.

**Services:**
- `HouseholdService`: the head and member flows.
- `HouseholdAdminService`: queue, detail, verify, mandated delisting, search.
- `HouseholdPorService`: generate, download, public lookup, snapshot.
- `HouseholdPorPdfBuilder`: the PDF.
- `HouseholdLifecycleService`: tenancy-end hook, daily job, identity-check link.
- `HouseholdPresenter`: decrypting, masking and live proof status; presentation only.

**Controllers:**
- `Tenant/HouseholdController`
- `Admin/HouseholdController`
- `PublicHouseholdVerifyController`

**Views:**
- `tenant/household/index.php`
- `admin/households/{index,show,person}.php`
- `verify/household.php`
- `pdf/household_por.php`
- `illustrations/household.php`

**Job:** `app/Jobs/SuspendEndedHouseholdsJob.php`.

**Existing files touched:**
- `TenancyService` (the hook in `finish()`)
- `IdentityReviewService` (the link hook)
- `KeyRotationService` and `KeyRotationRepository`
- `Hasher` (`KIND_BIRTH_CERTIFICATE`)
- `Kernel::NEVER_FLASH`
- `helpers.php` (badge tones)
- `AdminSettingsService` and `AdminSettingsLayout`
- `config/config.php` and `config/navigation.php`
- `design/illustrations.php` and `workspace.css`
- `docs/design-system.md`, `README.md`, `SYSTEM-OVERVIEW.md`, `test-acc.md`

**Audit actions** (the context never holds names or numbers; identities appear only as `query_digest`, and reasons only as `reason_length` and `reason_digest`):
- `household.create`
- `household.view`
- `household.membership.view`
- `household.member.add`
- `household.member.duplicate_attempt`
- `household.member.lockout`
- `household.member.delist`
- `household.member.mandate_delist`
- `household.dissolve`
- `household.relink`
- `household.verify`
- `household.suspend`
- `household.person.link`
- `household.queue.view`
- `household.search`
- `household.por.generate`
- `household.por.download`
- `household.por.pdf_regenerated`
- `household_verify.lookup` (anonymous: no IP, no user agent)

## 5. Tests (TC mapping)

| TC | Test |
|---|---|
| TC36 | `HouseholdMembershipTest::testTc36IdentityCheckedTenantCreatesAHouseholdInTheirCurrentTenancy`, `…PendingIdentityOrNoCurrentTenancyCannotCreateAHousehold` (pending tier, upcoming, ended and someone else's tenancy), `…OneHouseholdPerHead` |
| TC37 | `HouseholdMembershipTest::testTc37APersonActiveInOneHouseholdCannotJoinAnotherAndIsNotToldWhere` (application: the message names no household or person; audit digest), `…TheDatabaseRefusesASecondActiveMembershipOfOneIdentity` (the PK) |
| TC38 | `HouseholdMembershipTest::testTc38DelistingFreesTheIdentityAndKeepsTheHistory` (encrypted reason, audit length/digest, rejoin, history, triggers) |
| TC39 | `HouseholdMembershipTest::testTc39AtMostOneActiveSpouse` |
| TC40 | `HouseholdMembershipTest::testTc40TheHeadCannotBeDelistedAndDissolvingWaitsForEveryoneElse` |
| TC41 | `HouseholdProofOfResidenceTest::testTc41AProofIsAnImmutableSnapshotAndDownloadsAreCountedAndAudited`, `…TheValidityNeverOutlivesTheTenancy`, `…ThePdfListsMembersWithMaskedIdentityNumbersOnly` |
| TC42 | `HouseholdProofOfResidenceTest::testTc42OnlyAnActiveHouseholdWithMembersGetsAProof`, `…EndingTheHeadsTenancySuspendsTheHouseholdAndItsProofsReadExpired` (landlord termination → suspended → public *Expired*, download refused), `…TheDailyJobSuspendsHouseholdsWhoseTenancyEndedAnotherWay`; also `HouseholdRulesTest` |
| TC43 | `HouseholdProofOfResidenceTest::testTc43ThePublicCheckShowsNoPersonalData` |
| TC44 | `HouseholdRoleBoundaryTest` (another tenant, landlord, institution roles and auditor: 403 on every route; limited member view; administrator verify, search and mandate); plus the existing `NavigationTest`, `CsrfProtectionTest` and `AuditorReadOnlyTest` sweeps |
| TC45 | `HouseholdEncryptionTest::testTc45HouseholdIdentityDataIsEncryptedAtRest`, `…KeyRotationCoversTheHouseholdColumns` (key and pepper rotation; lookups and the duplicate rule still work under the new keys); `HouseholdRulesTest::testTc45TheDocumentTypeIsPartOfTheLookupHash` |

**Results** (`DB_TEST_NAME=potvms_test_household`):
- Unit + Feature: 2683 tests, all passing.
- `php bin/lint.php`: 0 problems.
- `vendor/bin/phpcs`: exit 0.
- `php bin/smoke-test.php`: passed.

## 6. Where the build differs from the plan, and why

1. **The name and date of birth are also stored on each membership.** The plan kept them only on `household_persons`. A `household_persons` row is shared by every household the identity ever joins, so showing its name would let a new head see how an earlier head spelled the person's name, and the reverse. Each membership keeps the details as its own head typed them; `household_persons` keeps the latest.
2. **The head never learns that a number belongs to an account.** Members registered by a head are always `household_person` rows (person_type `tenant_profile` is used for the head only). A matching identity-checked account is linked silently through `household_persons.tenant_profile_id`. Showing the account's name, or "has an account", to the head would have been an oracle for "is this number registered in POTVMS".
3. **Each membership carries its own `identity_kind`, `identity_number_encrypted` and `identity_hash`.** docs/architecture-and-domain-rules.md requires an encrypted source for every `*_hash` (key rotation). The copy in `household_active_identities` is re-copied by the new `COPIED_HASHES` step.
4. **Proof statuses:**
   - Every proof is stored as `generated`, because only verified (active) households get one.
   - `archived` is set when the household is suspended or dissolved; the live answer is then *expired* from that date.
   - `verified` is allowed by the CHECK but not used yet.
   - The live status is computed, never stored: valid while the household is active, the proof is not archived and `valid_to` has not passed. `valid_to` never goes past the tenancy's end date, the same rule certificates follow.
5. **A proof needs at least one member besides the head.** This is the spec's §4.5 precondition. For a person alone, the page points to the individual certificate.
6. **Downloads are for valid proofs only**, as for certificates. A refused download is audited as failed. The administrator can download a valid proof too (spec §6.1, officer ✓); it is counted and audited the same way.
7. **Members with an account cannot download the proof.** The plan's limited view (A6) wins over the spec's RBAC table, where the spouse can download.
8. **Moving a suspended household** (`relink`) is not in the plan. It keeps a family's history when they move house instead of forcing them to dissolve and re-register. The household goes back to `pending_verification` at the new address.
9. **Suspension is not reversible except by `relink`.** A household is not re-activated automatically if a tenancy becomes current again.
10. **Error codes** from spec §7.2 appear in the validation messages: `DUPLICATE_ACTIVE_TENANCY`, `SPOUSE_ALREADY_REGISTERED`, `HOUSEHOLD_NOT_ACTIVE`, `CANNOT_DELIST_HOH`, `MEMBER_NOT_FOUND_IN_HOUSEHOLD`, `INVALID_NATIONAL_ID` and `INVALID_RELATIONSHIP`. A forbidden action is the kernel's 403, audited as `security.access_denied`. For duplicates, the spec's `current_household_id` is deliberately not returned (plan §3 rule 1).

## 7. Known gaps

- **One identity document per membership.** A person can hold two documents, for example a national ID and a passport. Registered with a different document, they are a different identity, and the one-household rule would not catch it. The head is always held by their national ID when they have one. Tying a person's documents together needs a registry lookup, which is outside POTVMS.
- **An approved identity-number change does not update an existing membership.** When `IdentityReviewService` approves a new number for a head, their membership keeps the old hash until the household is dissolved and registered again. The account link for other people is updated.
- **Full identity numbers are never shown**, not even to the administrator (spec §6.3 allows officers to see them). Revealing them would need a separate audited "reveal" action.
- **Household proof PDFs are not in `BackupService::FILE_SOURCES`.** They can always be re-rendered from the encrypted snapshot, which the database backup does contain.
- **Other items from plan §6 are not built:**
  - no chain anchoring of household proofs;
  - no institutional (Level 2) household checks;
  - no email notifications (for example to a delisted member).
- **No "reject household" action** for the administrator. An irregular pending household is handled by mandated delisting; the head can dissolve it.
- **Tests write PDFs to `storage/household-por/`**, as the certificate tests do with `storage/certificates/`.

## 8. Individual proof of residence

The household proof (§1) lists everyone. An **individual proof of residence** is one person's own document: it certifies that *this person* resides at the household's address *as <relationship> of <head of household>*, head of household `HH-…`, under tenancy `TN-…`. Both exist side by side and are labelled "Household proof of residence" and "Individual proof(s) of residence" everywhere.

### Who can generate and download it

| Who | For whom |
|---|---|
| Head of household | Any active member, people without an account included, and themself |
| Member with a linked tenant account | Themself only (the limited view gains "Your individual proof of residence") |
| Platform administrator | Any active member (`/admin/households/{id}`, a member picker) |
| Anyone else (other tenants, landlords, institution roles) | Nothing: the guard or the role middleware answers 403, audited by the kernel |

`HouseholdGuard` abilities `generate_member_por` and `download_member_por` (the record carries `head_user_id` and `member_user_id`, the account linked to the membership directly or through `household_persons.tenant_profile_id`).

### Rules

- Only for an **active** (verified) household whose tenancy is still the head's current tenancy, and only for an **active** member (`HOUSEHOLD_NOT_ACTIVE`, `MEMBER_NOT_FOUND_IN_HOUSEHOLD`). Unlike the household proof, the head alone may have one.
- Validity: `household_por_validity_days` (the household proof's setting), never past the tenancy's end date.
- **Immutable snapshot**, encrypted as a whole: the member's name, relationship and dependant role, identity document type and **masked** number (last 3), member since, the head's name, the household and tenancy references, the address and city. A trigger refuses changes to what it certifies; rows are never deleted.
- A new reference (`MPOR-YYYY-XXXXXX`) and token every time; the token is stored encrypted plus its `KIND_TOKEN` hash; the QR code opens `/verify/member/{token}`.
- PDF (`app/Views/pdf/member_por.php`, `HouseholdMemberPorPdfBuilder`): the certificate's design (house mark, green frame, four-colour flag rule, QR block), "This is to certify that <Name> resides at <address> as the spouse of <Head>, head of household HH-…, under tenancy TN-…" (the head's own reads "as head of household HH-…, holding tenancy TN-…"), a facts row (relationship, head, masked number, member since), the dates, the verify block and the confirms / does-not-confirm statements. Stored under `storage/household-por/members/<year>/` with its SHA-256; a missing or altered file is re-rendered from the snapshot (`household.member_por.pdf_regenerated`).
- **Download and print:** "Download" is an attachment; "Print" opens the same PDF inline in a new tab (`?print=1`), where the browser's PDF viewer prints it. Both are counted (`download_count`, `last_downloaded_at`) and audited (`household.member_por.download`, context `mode` = download | print). Only a valid proof can be downloaded; a refusal is audited as failed.
- **Lifecycle** (status `generated` → `revoked` or `archived`, both final; the live answer is computed):
  - a member delisted or transferred (by the head or by administrator mandate): that member's proofs are **revoked** (`member_delisted` / `member_transferred`), in `HouseholdService::endMembership()`'s transaction;
  - the household **suspended** (the head's tenancy ended, or the daily job): all its individual proofs are **archived** and read **expired**, in `HouseholdLifecycleService::suspend()`;
  - the household **dissolved**: every proof still live is **revoked** (`household_dissolved`).
  The counts go into the existing audit entries (`member_proofs_revoked`, `member_proofs_archived`).
- **Public check** (`/verify/member/{token}`, `throttle:verify`): Valid, Expired, Revoked or Not found, with the proof reference, the household reference, the issue and end dates and the relationship **type** (Spouse, Child, Extended family, Dependant, Head of household; never the free-text dependant role). Never a name, an address or an identity number. Audited anonymously as `household_member_verify.lookup` (the token only as a keyed digest). Decision: the relationship type is shown because the document's main claim is the relationship, and a type alone identifies nobody.

### Routes (added to `config/routes/65_households.php`)

| Method | Path | Role | Action |
|---|---|---|---|
| POST | `/tenant/household/{id}/members/{member}/proofs` | tenant (head, or the member themself) | generate |
| GET | `/tenant/household/member-proofs/{id}/download` | tenant (head, or the member themself) | PDF; `?print=1` inline |
| POST | `/admin/households/{id}/member-proofs` | platform_admin | generate (`member`) |
| GET | `/admin/households/member-proofs/{id}/download` | platform_admin | PDF; `?print=1` inline |
| GET | `/verify/member/{token}` | public, `throttle:verify` | public check |

### Table (migration `196_create_household_member_por.sql`)

`household_member_por`: `reference`, `household_id`, `member_id`, `relationship` (code), `token_hash` (UNIQUE), `token_encrypted`, `snapshot_encrypted`, `valid_from`, `valid_to`, `status` (`generated`, `revoked`, `archived`), `revoked_at` + `revocation_reason` (code), `archived_at`, `document_sha256`, `pdf_path`, `issued_by`, `issued_by_role` (`head`, `member`, `admin`), `issued_at`, `download_count`, `last_downloaded_at`. Named CHECKs tie each end state to its date; triggers keep the snapshot immutable, the end states final and the rows undeletable.

Key rotation: the generic walk re-encrypts the two `*_encrypted` columns; `household_member_por.token_encrypted → token_hash` (`KIND_TOKEN`) is in `KeyRotationService::HASH_SOURCES`. The household proof's `household_por.token_encrypted → token_hash` was missing from the map (its public check would have stopped matching after a pepper rotation) and was added at the same time.

### Code

- `app/Repositories/HouseholdMemberPorRepository.php`
- `app/Services/HouseholdMemberPorService.php` (generate, download, lookup, lists, live status), `app/Services/HouseholdMemberPorPdfBuilder.php`
- `app/Controllers/PublicMemberVerifyController.php`; new actions on `Tenant\HouseholdController` and `Admin\HouseholdController`
- Views: `app/Views/pdf/member_por.php`, `app/Views/verify/member.php`; additions to `tenant/household/index.php` (a proof strip under each member, the "Individual proofs of residence" table, the member's own section) and `admin/households/show.php` (the "Individual proofs of residence" card)
- Touched: `HouseholdGuard`, `HouseholdService` (page data, revocation on delist and dissolve), `HouseholdAdminService` (page data), `HouseholdLifecycleService` (archive on suspend), `KeyRotationService`, `helpers.php` (badge domain `member_por`: valid, expired, revoked), `workspace.css` §E (`ws-hh-por*`), `docs/design-system.md`
- Seed: `database/seeds/85_households.php` adds two individual proofs in Tendai's household (Rufaro, spouse; Nyasha, child, birth certificate), idempotent by stable reference; `php database/seed.php` prints their verify URLs.

### Tests (TC80–TC87, `tests/Feature/Households/HouseholdMemberProofOfResidenceTest.php`)

| TC | Test |
|---|---|
| TC80 | `testTc80TheHeadGeneratesForAnyMemberAndThemself`, `…OtherTenantsLandlordsAndInstitutionsCannotGenerateOrDownload`, `…AMemberWithAnAccountGeneratesTheirOwnOnly`, `…TheAdministratorGeneratesAndDownloadsForAnyMember` |
| TC81 | `testTc81AProofIsAnImmutableSnapshot` (later delisting and a renamed head change nothing; triggers refuse UPDATE and DELETE; a new reference and token each time) |
| TC82 | `testTc82DelistingRevokesTheMembersProofs` (head delisting and administrator mandate; public *Revoked*; download refused and audited; revoked stays revoked) |
| TC83 | `testTc83SuspendingExpiresAndDissolvingRevokes` |
| TC84 | `testTc84OnlyAnActiveHouseholdAndAnActiveMemberGetAProof`, `…TheValidityNeverOutlivesTheTenancy` |
| TC85 | `testTc85ThePublicCheckShowsNoPersonalData` |
| TC86 | `testTc86DownloadsAndPrintsAreCountedAndAuditedWithoutPersonalData` (attachment vs inline, counts, audit modes, tampered file re-rendered) |
| TC87 | `testTc87TheDocumentSaysWhoAndHowWithAMaskedNumberOnly` (wording, masked number, key rotation map) |

Results (`DB_TEST_NAME=potvms_test_memberpor`): Unit + Feature 2793 tests, all passing; `php bin/lint.php` 0 problems; `vendor/bin/phpcs` exit 0.

### Gaps

- **Print opens the PDF in a new tab** rather than a print dialog on the page: every response carries `X-Frame-Options: DENY` and the CSP forbids framing, so the PDF cannot be printed from a hidden frame. The browser's PDF viewer prints it in one click.
- The admin **person lookup** (`/admin/lookup`) timeline lists household proofs but not individual proofs yet.
- Individual proof PDFs, like household ones, are not in `BackupService::FILE_SOURCES` (they are re-rendered from the encrypted snapshot), and tests write PDFs under `storage/household-por/members/`.
- No chain anchoring of individual proofs (as for household proofs).
