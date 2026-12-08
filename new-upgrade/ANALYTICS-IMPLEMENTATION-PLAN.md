# Analytics and role dashboards: implementation plan for POTVMS

Source spec: `new-upgrade/POTVMS_Analytics_and_Role_Dashboards.md` ("the spec"). This plan is **binding**. It fits the spec to POTVMS's founding rules:
- **verification, not surveillance** (blueprint §1.3, principle 1);
- **minimum necessary disclosure** (principle 4);
- **purpose limitation** and **data minimisation** under the Data Protection Act [Chapter 11:12].

The spec's own §5.1 asks for de-identified analytics ("area-based statistics, never person-identifiable"). This plan applies that rule consistently.

## 1. Three categories of spec items

### A. Built now: de-identified aggregates from data POTVMS already holds

POTVMS already holds:
- properties (city, locality, type, occupancy type);
- units;
- tenancies (dates, status, disputes, move-outs);
- households (size, relationships, dependents, dates of birth, which give age bands, and delistings);
- certificates and household proofs of residence;
- verification records;
- ZRP request counts.

From these we can compute every **area, household-composition, stability and turnover** metric in the spec.

### B. Recorded, not faked: needs a data source POTVMS does not capture

We never invent values for these. Each dashboard shows an honest **"Not captured by POTVMS"** panel that names the missing source and the integration it would need:

| Missing source | Spec items that need it |
|---|---|
| Rent payments and collection | Landlord payment performance, defaults, rent collected, area average rent |
| Crime incident records | Police hotspots, crime rates, crime types, response times, repeat offenders |
| Tax assessments and payments | ZIMRA tax base, collection rate, arrears, compliance |
| Property valuations / transactions | Collateral values, value trends, LTV |
| Infrastructure / service inventory | Schools, clinics, water points, service gaps |
| Gender, employment, education | Gender splits, working-member counts, pyramids by sex |
| GPS / ward boundaries and area size | Density per km², maps |

A small, optional **ward** field on properties (plus district and province, derived from the city) is added now, so area analytics have the hierarchy the spec wants.

### C. Declined, with reasons (person-level profiling)

| Spec item | Why POTVMS does not build it |
|---|---|
| Tenant "risk score", "eviction probability", "recommendation: evict" (§3.1.2) | Automated adverse decisions about identifiable people from residence data. Profiling beyond the purpose data was collected for (DPA purpose limitation), and unexplainable. Landlords keep the existing, factual **conduct ratings** (§5.10), which tenants can see and dispute. |
| Bank credit rating (AAA–D) and loan-approval likelihood per borrower from household data (§3.2.1–3.2.2) | Credit scoring from where and with whom someone lives is discriminatory proxy profiling. Banks keep the consented **Level 2 residence confirmation**, plus area-level aggregates only. |
| Police free lookup by name, national ID, phone or address; "person threat level"; associated persons; "persons moving between high-crime areas: tracked"; household-instability alerts on individuals (§3.5.2, §3.5.4) | Open-ended surveillance. POTVMS already gives police **supervised, time-limited, audited, tenant-notified access** (FR13–FR16, §5.9, on chain in Phase 5). That stays the only person-level path. Police get area aggregates only. |
| Names or identity numbers inside any institutional analytics view | Minimum disclosure: institutions see aggregates, never people. |

## 2. Privacy controls (apply to every dashboard)

1. **Aggregates only** for institutions (bank, ZIMRA, council, ZRP analytics, auditor). Landlords see **their own** properties and tenants, as today, plus aggregates about them.
2. **Small-cell suppression (k-anonymity, k = 5).** Any aggregate cell derived from fewer than 5 people or households is shown as "fewer than 5" and excluded from derived rates. Tables and CSV exports suppress the same way.
3. **Area granularity floor.** Ward-level figures appear only where the ward holds at least 5 households; otherwise the ward rolls up to locality or city.
4. **Audited.** Each dashboard view and each export writes `analytics.view` or `analytics.export`. The context holds the role, dashboard, filter digest and suppressed-cell count; never any values.
5. **Scope by role.**

   | Who | Dashboard | Scope |
   |---|---|---|
   | `landlord` | `/landlord/insights` | their institution |
   | `institution.verifier` at a bank | `/institution/insights` | platform-wide area aggregates |
   | a ZIMRA institution | `/institution/insights` | property and rented-unit aggregates by area and landlord entity (the presumptive rental tax base); **no tenant data** |
   | `institution.endorser` (council) | `/council/insights` | population and household statistics for the council's city |
   | ZRP supervisor | `/zrp/insights` | resident and turnover aggregates by area |
   | auditor and admin | `/admin/analytics` | everything aggregated, plus the analytics access log |

6. **No new person-level data.** Age comes from the dates of birth already held for household members, reduced to bands (0–14, 15–24, 25–64, 65+). Stored values are never shown.

## 3. Architecture (POTVMS style, not the spec's stack)

- **No warehouse, Kafka or React.** A `analytics_snapshots` table holds nightly, pre-computed, **already de-identified** aggregates. It is filled by an `analytics-refresh` job (cron and worker), keyed by metric, area and period, with `n` for suppression.
- Live queries stay possible for landlords' own data.
- Repositories go in `app/Repositories/Analytics/*` and services in `app/Services/Analytics/*` (`AreaAnalyticsService`, `HouseholdDemographicsService`, `StabilityIndexService`, `SuppressionPolicy`).
- Charts come from `App\Core\Chart`: bars, stacked, line, calendar, a new population-pyramid-style age-band chart (by relationship, since gender isn't captured), and a ward-by-metric heat table.
- **Defined, documented indices, not black boxes.** The **Residential Stability Index** is an area-level score from mean tenure, member turnover rate, dispute rate and the share of households holding a current proof of residence. Its formula is shown on the page.
- Migrations go in the **191+** range. Routes live in `config/routes/68_analytics.php`, and navigation adds an "Insights" item per role.

## 4. Dashboards to build (category A content)

| Dashboard | Content |
|---|---|
| **Landlord** | occupancy trend; tenant tenure distribution; disputes and move-outs; household composition of current tenant households (single, couple, with children, extended; size 1–5+; dependents); member turnover; area comparison of own properties vs city aggregates (occupancy, tenure) |
| **Bank** | residential stability index by area; share of households with a current proof of residence; tenure distribution by area; household size and composition by area; certificate verification volumes (own institution). No per-borrower view beyond the existing consented Level 2 check. |
| **ZIMRA** | properties and units by area and type; rented (occupied) units by area; landlord entities by portfolio size; tenancy starts and ends per month (market activity); occupancy rate by area. No tax or valuation figures (category B panel). |
| **Council** | households and residents by ward and locality; average household size; age bands; dependency ratio (0–14 and 65+ vs 15–64); household composition; growth (new households per month); endorsement pipeline. Service gaps shown as category B. |
| **ZRP (supervisor)** | residents and households by area; turnover (moves in and out) by area and month; investigative-access activity (own institution, existing data). No crime data (category B). |
| **Admin / auditor** | all of the above, data completeness (share of properties with a ward, households with dates of birth), and the analytics access log. |

## 5. Tests (TC46–TC53)

| TC | Verifies |
|---|---|
| TC46 | Small-cell suppression: a cell with n < 5 never shows its value or feeds a rate, including in CSV exports |
| TC47 | Institutions' analytics contain no names, identity numbers or references of people |
| TC48 | Role scoping: a landlord sees only their own portfolio; a council only its city; ZIMRA sees no tenant or household data |
| TC49 | Every dashboard view and export is audited with no values in context |
| TC50 | The stability index matches its documented formula on factory data |
| TC51 | Age bands come from dates of birth and never expose raw dates |
| TC52 | The snapshot job is idempotent and de-identified (no person keys stored) |
| TC53 | Category B panels render, and no fabricated values appear for uncaptured sources |
