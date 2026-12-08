# Stakeholder lookups with history: implementation notes

This records what was built from `LOOKUPS-PLAN.md`, which is binding: what each role got, the routes, the gates, the data, the tests (TC60–TC70), where the build differs from the plan, and what is still open.

## 1. What was built

| Role | Page | Gate (enforced in the service, `LookupGuard`) | What the history shows |
|---|---|---|---|
| Landlord | `/landlord/tenant-lookup` (existing) | business need | the existing result plus a **tenancy-history summary**: past tenancies, total verified residence (time under confirmed tenancies), tenancies ever disputed, whether a proof of residence is valid now. Counts only |
| ZRP officer | `/zrp/lookup` "Person lookup" | the existing supervised investigative request | nothing at lookup time. It **starts** a pending request for one person (national ID, passport or POTVMS reference; docket; purpose code; lawful purpose; basis; scope pre-ticked to all three; optional urgent flag). After a different supervisor approves, `/zrp/cases/{id}` shows the full residence timeline |
| ZRP case view | `/zrp/cases/{id}` (existing) | approved grant, approved scope, chain gate unchanged | under `tenancy_history`: every confirmed tenancy (address, unit, dates, landlord institution, status) and every household membership (household, relationship, joined, left, its home) with the household's members and their periods. Members are **named only when `identity_summary` is also approved**; otherwise their relationships and dates |
| Bank / other confirmation-level verifier | `/institution/lookup` "Customer lookup" | the customer's consent code with the **history** scope, for that person, active, unbound or bound to this institution; identity-checked profile on an active account | residence timeline at city/locality level (period, duration, city, locality, "verified" = a proof of residence was issued for it), residences on record, distinct addresses in 5 years, verified residence time, household size now, proof currency (certificate or household proof valid until) |
| ZIMRA verifier | `/institution/lookup` "Property and landlord lookup" | tax purpose, property level only | a property by stand number: facts, lettings per year (tenancies started, months let of months possible, share), units with let/vacant periods, management history, timeline. A landlord entity by POTVMS code: portfolio, lettings per year, tenancies created |
| Council endorser | `/council/lookup` "Property lookup" | its jurisdiction city (`institutions.jurisdiction_city`, migration 191) | the same property history plus households per year (count and people at year end, aggregate), endorsement and management; individual landlords are not named |
| Administrator | `/admin/lookup` "Person lookup" | registry duty | one timeline of tenancies (address, landlord, stand), household memberships (head, home, who ended it), certificates (status, revocation reason) and household proofs; finds a child without an account by birth certificate |
| Auditor (oversight) and administrator | `/audit/lookups` "Lookup activity" | oversight | every lookup: reference, when, who (role, institution), gate, searched-by kind, purpose (and whether free text was given), outcome. Never the query, the result or the free text |
| Landlord (tenancy page) | `/landlord/tenancies/{id}` | the tenancy's own landlord (TenancyGuard `view`) | the **household panel** (§9): the tenant's household in any state, in full when it lives in a tenancy this landlord institution manages, else reference, size and city. It replaced the first "Household living here" section, which showed only households registered on that exact tenancy and nothing otherwise |
| Tenant | `/tenant/certificates/{id}` | own certificate | consent codes now have a scope selector ("Confirm where I live now" / "Also show my residence history"), shown in the list |

The reusable **history timeline** (`app/Views/partials/history-timeline.php`, events built with `App\Services\Lookups\Timeline`, styles `workspace.css` §G `ws-lk-*`, documented in `docs/design-system.md` §8) is used by the ZRP case, the customer, property and admin lookups.

## 2. Routes (`config/routes/72_lookups.php`)

| Method | Path | Role |
|---|---|---|
| GET, POST | `/zrp/lookup` | institution.officer |
| GET, POST | `/institution/lookup` | institution.verifier (customer or ZIMRA form by institution type) |
| GET, POST | `/council/lookup` | institution.endorser |
| GET, POST | `/admin/lookup` | platform_admin |
| GET | `/audit/lookups` | institution.auditor, platform_admin |

Searches are POSTs so an identity number or consent code never lands in a URL; results are rendered, never stored. Navigation: "Person lookup" (officer, admin), "Lookup" (verifier: bank, ZIMRA, MNO, government, other), "Property lookup" (council endorser), "Lookup activity" (auditor). The landlord keeps "Tenant lookup".

## 3. Data (`database/migrations/195_stakeholder_lookups.sql`)

- `consent_tokens.scope` `current|history`, default `current` (every existing code stays current). A history code also works on `/institution/verify`.
- `lookup_records`: reference (LK-…), kind, actor user/institution/role, gate, search_by, purpose code, `purpose_text_encrypted` (Crypto, re-encrypted by key rotation automatically; no `*_hash` column, so nothing to add to `KeyRotationService`), outcome (`success|submitted|no_match|denied`), `query_digest`, the ZRP request it started. Never a query or a result.
- Migration number 195 (not 193) leaves room for the concurrent analytics work.

## 4. Rules as built

- **Purpose:** controlled codes per role (`LookupRecorder::PURPOSES`; verifiers use the verification purposes in settings); `other` requires free text (`lookup_reason`, in `Kernel::NEVER_FLASH`), stored encrypted; the audit gets `reason_length` and `reason_digest` only. ZRP's free text is the request's lawful purpose (already encrypted with the request).
- **Audit:** `lookup.<kind>.search` (`landlord`, `zrp`, `verifier`, `zimra`, `council`, `admin`) with purpose code and query digest, in the search's transaction, matched or not; context: lookup reference, by, gate, result (+ ids/counts). Also `consent.use` (customer lookup), `lookup.lockout`, `lookup.activity.view`. The landlord lookup's action was renamed from `tenancy.tenant_lookup` to `lookup.landlord.search` (its tests updated).
- **Rate limits:** `stakeholder_lookup` 30/hour per user and `stakeholder_lookup_institution` 200/hour per institution (config `throttle`), counted on every search; 429 before searching. The customer lookup also counts failures in the existing `consent`/`consent_ip` buckets. The landlord lookup keeps its `lookup`/`lookup_ip` buckets.
- **No oracle:** the customer lookup answers unknown person, wrong/used/expired/revoked/current-scope/other-institution code and unchecked profile with byte-identical result markup (TC63); the council answers a stand outside its city exactly like an unknown stand (TC66); the ZRP lookup answers a known and an unknown reference the same way (a pending request); `lookup_records` keeps `no_match` vs `denied` for oversight only.
- **Identity matching:** national IDs only through `Hasher` lookup hashes; third parties (verifier, ZRP case view) see only identity-checked profiles on active accounts. A ZRP reference lookup stores the profile's own identity number as the subject (re-resolved on every case view as before); an unknown reference becomes a subject whose hash never matches. No new chain scope bit: `tenancy_history` covers the household history, and `ZrpChainGate` is untouched.

## 5. Tests (TC60–TC70)

| TC | What | Where |
|---|---|---|
| TC60 | ZRP lookup starts a pending request, shows no data, audited (`lookup.zrp.search`, `zrp.request.submit`), reference vs unknown reference identical, urgent flag, invalid input not flashed, officers only | `tests/Feature/Lookups/ZrpPersonLookupTest.php` |
| TC61 | approved case: full timeline with landlords and households; members named only with identity scope; no history outside scope; pending → 403 audited | same |
| TC62 | tenant chooses the consent scope; column default `current` | `tests/Feature/Lookups/CustomerLookupTest.php` |
| TC63 | history consent opens once, audited; by national ID; eight refusal cases render identically, nothing consumed, audited no_match/denied; unchecked profile refused; "other" purpose text encrypted, audit has length/digest only | same |
| TC64 | minimisation: no address, landlord, member name, national ID, profile id | same; `tests/Unit/Lookups/PeriodsTest.php` |
| TC65 | ZIMRA property and landlord history, no tenant/household data; no match audited | `tests/Feature/Lookups/PropertyLookupTest.php` |
| TC66 | council: jurisdiction only, outside = unknown (identical), no jurisdiction refused, individual landlords unnamed | same |
| TC67 | landlord history summary, no other landlords or addresses | `tests/Feature/Lookups/LookupHistoryAndOversightTest.php` |
| TC68 | admin unified timeline, birth certificate, no match audited; auditor activity without query/result, oversight only | same |
| TC69 | per-user and per-institution limits (429, lockout and throttled audited) | same |
| TC70 | landlord tenancy page shows the household panel in full for the household living there (names, relationships, masked numbers, dates; never a full identity number; household id in `tenancy.view`); other landlords 403; the past landlord (another institution) sees reference, size and city only. TC71–TC76: §9 | `tests/Feature/Lookups/LookupHistoryAndOversightTest.php` |
| TC15 | allowed and denied roles in each file; `NavigationTest`, `CsrfProtectionTest`, `AuditorReadOnlyTest` sweep the new routes; `ZrpRoleBoundaryTest` lists `/zrp/lookup` | — |

`tests/Support/LookupsFactory.php` builds a person with a past and a current tenancy at two named landlords, a valid certificate and a verified household (spouse, child by birth certificate, a delisted nephew).

## 6. Demo (`database/seeds/91_lookups_demo.php`; steps in `test-acc.md` "Lookups")

Consent codes `TNDA-HSTY` (history) and `TNDA-CRNT` (current) on POR-2026-DEMO01, refreshed by every seed run; IA-2026-DEMO05, an approved full-scope request of `officer@zrp.test` for Tendai (IA-2026-DEMO01–03 were taken by `50_zrp.php`); six example lookup records (with their audit entries) for the auditor page. `bin/snapshot.php` gained `--post` (a urlencoded body) to screenshot lookup results.

## 7. Deviations from the plan

- **Bank result has no name.** The plan lists what the history shows; the customer's name is not on that list, so the result names nobody (the bank already knows its customer).
- **"Verified"** in the bank timeline means a POTVMS proof of residence was issued for that residence (every listed tenancy is already confirmed by both parties).
- **No street address for ZIMRA either.** The stand, city, locality and ward identify the property; ZIMRA does see landlord entity names (tax purpose), the council only agencies'.
- **Validity-level verifiers (schools)** get no lookup (403, menu hidden), as for insights.
- **Admin search:** a new page; the household queue's identity search stays as it was.
- **ZRP urgency** uses the existing `urgent` case flag raised right after submission; the lookup record is written in its own transaction after the request (the request's own validation failure audit must not be rolled back).

## 8. Known gaps

- `lookup_records` has no append-only trigger (key rotation must re-encrypt `purpose_text_encrypted`); the audit log remains the tamper-evident record.
- A reference that names no profile at submission never resolves later, even if a profile with that reference appears (references are generated at registration, so this is theoretical).
- Per-year figures on a single property are small numbers by nature; they are not suppressed (they describe one property the viewer is entitled to, not an area).
- `tests/Feature/Analytics/InsightsAccessTest.php:87` (concurrent analytics work) has one phpcs line-length warning that is not part of this upgrade.

## 9. Household panel (added on request)

The tenant's household is shown on every stakeholder's view of a tenant or tenancy, through one presenter and one partial: `App\Services\HouseholdPanelService` (queries in `App\Repositories\HouseholdPanelRepository`), `app/Views/partials/household-panel.php`, styles `workspace.css` §H `ws-hp-*`.

**Which household.** The one the person heads in the tenancy being viewed (open first), else the open household they head anywhere, else the open household they are an active member of, else the newest dissolved household they headed in that tenancy. A tenant whose household is registered on another tenancy (Tendai: HH-ZMWK-PNUA on TN-DEMO-0001, viewed from the E2E tenancy TN-JUH2-VA8Q) is no longer shown as having nobody.

**States (always rendered).** No household registered · Pending verification · Household registered at this residence · Tenant's household is registered at another residence · Household registered (pages not about one tenancy). Suspended and dissolved households carry a note.

**What each role sees** (HouseholdGuard `panel_full`, `panel_summary`, `panel_investigative`, `panel_composition`, plus the existing `view`, `view_membership` and `search`; the host page's own guard runs first):

| Viewer | Where | Detail |
|---|---|---|
| Landlord whose institution manages the household's tenancy (here or elsewhere) | `/landlord/tenancies/{id}` | full: reference, status, verified date, head, registered tenancy and address, members now, household proof; each member: name, relationship (+ dependent role), age (or "Age not recorded"), document type and masked number (last 3), joined; former members (left date, delisted) in a fold |
| Landlord, household's tenancy managed by another institution | same | summary: reference, status, member count, city. No names, address or ages |
| Tenant (head) | `/tenant/tenancies/{id}`, dashboard link | full (CTA "Open your household"; "Register your household" when there is none) |
| Tenant (member, not head) | same | their own membership only, with the household's reference, head and city (as `/tenant/household`) |
| Administrator | `/admin/lookup`, `/admin/identity/{id}`, `/admin/households/{id}` (with the mandated-delisting control per member) | full, plus who ended a membership and the delisting reason (administrator only) |
| ZRP officer, approved case | `/zrp/cases/{id}`, under each approved subject | only when `current_residence` or `tenancy_history` is approved; named (names, ages, masked numbers) when `identity_summary` is approved too (with either residence scope); otherwise relationships, periods and counts. Subject re-resolution and chain gating unchanged |
| Verifier (bank etc.), history consent | `/institution/lookup` result | composition: size, relationships, age bands (Under 18 / 18 to 59 / 60 and over / not recorded), verified date, proof validity. No names, reference, member dates or numbers (the consent is the customer's, not the members') |
| Landlord vetting a prospective tenant | `/landlord/tenant-lookup` result | composition, as for the verifier |
| Council | `/council/lookup` | unchanged: households per year, counts only |

No screen ever shows a full identity number or a date of birth (ages only).

**Audit.** No new action. The household id (and on tenancy pages the state) goes into the page's existing entry, in its transaction: `tenancy.view` (`household_id`, `household_state`, replacing the old `households` count), `identity.review.view`, `zrp.access.view` (per subject), `lookup.admin.search`, `lookup.verifier.search`, `lookup.landlord.search`. `/admin/households/{id}` keeps `household.view`. The tenant dashboard link is the tenant's own data and adds nothing to `tenancy.dashboard`.

**Tests.** TC70 updated (`tests/Feature/Lookups/LookupHistoryAndOversightTest.php`). TC71–TC76 are in `tests/Feature/Households/HouseholdPanelTest.php`: TC71 the states (none, pending, here, elsewhere), TC72 same vs other landlord institution, TC73 police scope gating and the household id in the audit, TC74 verifier and landlord-lookup minimisation, TC75 masked numbers, ages and admin-only delisting reasons (landlord, admin household, identity and person-history pages), TC76 tenant as head and as member, and the dashboard link; plus age and age-band checks.

**Decisions and gaps.**
- ZRP household member names need `identity_summary` plus a residence scope (`current_residence` or `tenancy_history`), changed at the user's request on 2026-10-01. Past households and tenancies still need `tenancy_history`; `current_residence` without `identity_summary` shows relationships and counts only (TC73).
- A landlord sees a household registered at another landlord's tenancy at summary level only: the city, never the address.
- `/admin/users/{id}` (the account page) has no panel; the tenant's identity page does.
- The head's own date of birth is not stored on the head's membership, so the head usually reads "Age not recorded".
