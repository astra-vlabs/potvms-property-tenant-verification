# Analytics and role dashboards: implementation notes

This records what was built from `ANALYTICS-IMPLEMENTATION-PLAN.md`, which is binding. The spec is `POTVMS_Analytics_and_Role_Dashboards.md`. It covers what was built, the routes, the tables, the formulas, which tests prove each TC, where the build differs from the plan, and what is still open.

## 1. What was built

Only category A of the plan: de-identified aggregates from data POTVMS already holds. Category B is shown as honest "Not captured by POTVMS" panels (no number, no estimate). Category C (person-level profiling) is not built, and each page says so.

| Dashboard | Path | Who | Content |
|---|---|---|---|
| Landlord | `/landlord/insights` | `landlord`, own institution | occupancy now and its 12-month trend (tenancies lived in at each month end), tenure bands and mean tenure, move-outs and disputes raised per month, tenants' household composition, size, children and dependants and member joins and exits (suppressed), the comparison of each city of the portfolio with the city's occupancy and mean tenure |
| Bank | `/institution/insights` | `institution.verifier` of an active **bank** | Residential Stability Index (headline, by area, formula), households, share holding a current proof, mean tenure, member turnover, stability heat table, tenure bands by area, household size and composition, the bank's own checks per month |
| ZIMRA | `/institution/insights` | `institution.verifier` of an active **zimra** institution | registered properties, lettable and rented spaces, occupancy by area and type (heat table), rented spaces by area, landlord entities by portfolio size, tenancies started and ended per quarter. **Reads only property metrics** (`InsightsService::ZIMRA_METRICS`) |
| Council | `/council/insights` | `institution.endorser` of an active **council** | its jurisdiction city only: households, residents, average household size, dependency ratio, new households, age bands by relationship (pyramid), composition, size, ward and locality heat tables, growth per quarter, properties by endorsement |
| ZRP | `/zrp/insights` | `institution.supervisor` of an active **zrp** institution | households and residents by area, move-ins and move-outs per quarter and by area, member turnover, the station's own investigative-access requests per month |
| Platform | `/admin/analytics`, `/audit/analytics` | `platform_admin`; `institution.auditor` with the oversight level | everything aggregated (area heat table, age pyramid, index and formula), data completeness meters, analytics views per day (calendar), the analytics access log, every category B and C item; administrators can recompute today's snapshot |

Every page has a city filter where it is platform-wide (chips), a CSV export with the same suppression, a "How these figures protect people" card, and the category B and C panel.

**Other institution types** (school, MNO, government, other) get no verifier dashboard: `AnalyticsGuard` refuses them (403) and the menu hides the entry (`config/navigation.php` `institution_types`, filtered by `App\Core\Navigation`). They verify one person's certificate with consent and have no analytic purpose the plan names (minimum disclosure, §1.3).

## 2. Routes (`config/routes/68_analytics.php`)

| Method | Path | Role | Action |
|---|---|---|---|
| GET | `/landlord/insights`, `/landlord/insights/export` | landlord | page, CSV |
| GET | `/institution/insights`, `/institution/insights/export` | institution.verifier (bank or ZIMRA) | page by institution type, CSV; `?city=` |
| GET | `/council/insights`, `/council/insights/export` | institution.endorser (council) | page, CSV |
| GET | `/zrp/insights`, `/zrp/insights/export` | institution.supervisor (ZRP) | page, CSV; `?city=` |
| GET | `/admin/analytics`, `/admin/analytics/export` | platform_admin, institution.auditor (oversight) | page, CSV; `?city=` |
| GET | `/audit/analytics`, `/audit/analytics/export` | institution.auditor (oversight), platform_admin | the same page in the auditor's read-only area (the auditor menu links here) |
| POST | `/admin/analytics/refresh` | platform_admin | recompute today's snapshot (audited `analytics.refresh`) |

Navigation: "Insights" for landlords and bank or ZIMRA verifiers, "Population insights" for council endorsers, "Area insights" for ZRP supervisors, "Analytics" for administrators and auditors (icon `pie`).

## 3. Tables and data (`database/migrations/191_analytics_areas_and_snapshots.sql`)

- `properties.ward` (optional, typed by the landlord on the property form, normalised to "Ward 17"), `properties.district` and `properties.province` (derived from the city by `App\Services\Analytics\AreaReference`, backfilled in the migration, recomputed when the city changes). None changes what a certificate certifies, and none is on chain.
- `institutions.jurisdiction_city`: a council's city (the council's insight scope). Set on the institution form (councils only); the demo sets Harare for HRE-CC.
- `analytics_snapshots`: `(snapshot_date, metric, area_level, area_key, area_label, parent_key, dimension, value, n, computed_at)`, unique per day, metric, area and dimension. Levels: platform, province, district, city, locality, ward. **No person key of any kind** (TC52 checks the column list and the content). `n` is what the cell is derived from (people, households, tenancies, properties or landlord entities); suppression is applied on every read from `n`, so the table keeps exact counts and every page and export suppresses the same way. Snapshots older than 400 days are pruned.

Metrics: `properties[type]`, `endorsement[status]`, `spaces`, `occupied`, `landlords[band]` (platform and city), `current_tenancies`, `tenure_band[band]`, `tenure_mean`, `tenancies_12m`, `disputes_12m`, `move_ins[month]`, `move_outs[month]`, `households`, `residents` (n = households), `hh_size`, `hh_composition`, `dependants`, `age_band[band|unknown]`, `age_group[child|other:band]`, `por_current`, `members_nonhead`, `dob_recorded`, `member_exits_12m`, `member_joins_12m`, `new_households[month]`, `rsi`, `wards_recorded`, `district_known`.

**Job:** `analytics-refresh` (`App\Jobs\AnalyticsRefreshJob`) computes today's snapshot on the first cron run of the day and skips afterwards; `ANALYTICS_FORCE=1` recomputes it. It is idempotent: a run replaces its whole day in one transaction, audited `analytics.refresh` (day, rows, areas, pruned). `database/seeds/99_analytics_snapshot.php` computes one after seeding.

## 4. Formulas and rules

- **Small-cell suppression** (`SuppressionPolicy`, k = 5): a cell with 1–4 behind it reads "Fewer than 5" (a true zero is shown); a rate needs a denominator of at least 5 and a numerator of 0 or at least 5, and for people or households the complement too (18 of 20 would name the other 2); a distribution with exactly one hidden cell hides the next-smallest non-zero one (secondary suppression); a distribution whose total is below 5 is hidden entirely, zeros included. A mean needs at least 5 behind it; the dependency ratio needs at least 5 aged 15–64 and 0 or at least 5 dependants.
- **Area floor:** a ward with fewer than 5 active households is not reported on its own; its properties are combined into the city's "Other wards" (which may itself be suppressed).
- **Residential Stability Index** (`StabilityIndexService`): `RSI = 100 × (0.35 × T + 0.25 × (1 − M) + 0.15 × (1 − D) + 0.25 × P)`, where T = mean tenure of current tenancies in months, capped at 60, ÷ 60; M = members who left in the last 12 months ÷ (members now + members who left); D = tenancies disputed in the last 12 months ÷ tenancies lived in during those months; P = share of active households holding a current proof (a valid household proof or the head's valid certificate for that tenancy). Computed only with at least 5 households and 5 current tenancies; rounded to a whole number. Bands: 75+ settled, 55–74 steady, below 55 changing. The formula is printed on every page that shows it.
- **Age bands** (`HouseholdDemographics`): 0–14, 15–24, 25–64, 65+ on the snapshot day, from members' dates of birth decrypted in memory and dropped. Heads of household have no date of birth in POTVMS, so they count as "age not recorded", which each page says. The pyramid's two sides are relationship groups (the head's children; everyone else with a recorded age) because gender is not captured.
- **Households counted:** verified (`active`) households living in a current tenancy; residents are their active members. Pending households are not counted.
- **Scope:** landlord figures are live and bound to one institution (both the tenancy's creating institution and the property's managing one); tenant-household figures shown to a landlord are suppressed. Bank, ZRP and platform read the whole snapshot; ZIMRA reads property metrics only; a council reads its city's rows only.
- **Audit:** `analytics.view` / `analytics.export` with subject `analytics_dashboard/<dashboard>`, the filter as a `query_digest` only, and a context of `dashboard`, `filtered`, `snapshot_date`, `suppressed_cells` (and `format`, `rows` for exports). Never a figure, never a filter value.

## 5. Charts (`App\Core\Chart`)

- `Chart::pyramid()`: two groups by band growing out from a centre rule, slots 1 and 2, band labels over the centre, values at the tips, a suppressed side reads "Fewer than 5" with no bar and the row total is withheld; full figure, legend, readouts, table view, empty state.
- `Chart::heatTable()`: areas × measures as an HTML table; each figure in ink beside a 12px swatch of the ordinal ramp scaled within its column (so the page stays black and white first); suppressed cells have no swatch and read "<5" ("Fewer than 5" to screen readers); per-column `missing` for "Not enough data".
- A `'missing'` option on `line`, `bars` and `grouped` so a suppressed value reads "Fewer than 5" in readouts, caps and tables instead of "—".
- Styles: `charts.css` (pyramid, heat table, `pl-13…20`), `workspace.css` §F `ws-an-*`. Gallery: `/_design?only=charts`. Documented in `docs/design-system.md` §7.

## 6. Tests (TC46–TC53)

| TC | Test |
|---|---|
| TC46 small-cell suppression, pages and CSV | `tests/Unit/Analytics/SuppressionPolicyTest.php`; `tests/Feature/Analytics/InsightsPrivacyTest::testTc46…`; `tests/Unit/ChartTest::testMissingOption…`, `testHeatTable…` |
| TC47 no names, identity numbers or references | `InsightsPrivacyTest::testTc47InstitutionalAnalyticsNameNoOne` (every institutional page and export) |
| TC48 role scoping | `tests/Feature/Analytics/InsightsAccessTest.php` (landlord own portfolio, council own city and no jurisdiction, ZIMRA no household data, school refused, non-oversight auditor refused) |
| TC49 audited, no values | `InsightsPrivacyTest::testTc49…` (every view and export, context keys allow-listed, filter never written) |
| TC50 stability index formula | `tests/Unit/Analytics/StabilityIndexTest.php`; `AnalyticsRefreshTest::testTc50…` (stored value on factory data) |
| TC51 age bands from dates of birth, never raw dates | `tests/Unit/Analytics/HouseholdDemographicsTest.php`; `AnalyticsRefreshTest::testTc51…` (snapshot, council page and CSV) |
| TC52 idempotent, de-identified snapshot | `AnalyticsRefreshTest::testTc52…` (identical re-run, column list, no ids, names, references or dates; the daily job skips and `ANALYTICS_FORCE` recomputes) |
| TC53 category B panels, no fabricated values | `InsightsPrivacyTest::testTc53…` |
| TC15 allowed and denied roles | `InsightsAccessTest::testTc15…`, `testRefreshIsForAdministratorsOnly`; `NavigationTest`, `CsrfProtectionTest`, `AuditorReadOnlyTest`, `ZrpRoleBoundaryTest` stay green |

`tests/Support/AnalyticsFactory.php` builds an area of verified households in a city of its own, members with dates of birth, institution users of each type, and the refresh.

## 7. Deviations from the plan

- **Auditor path.** The plan names `/admin/analytics` for administrators and auditors. It admits both, but the auditor's menu links to `/audit/analytics` (the same controller), so the auditor's pages keep no link into `/admin/` (the attestation-network test asserts that for auditors).
- **Monthly to quarterly.** Market activity (ZIMRA), moves (ZRP) and growth (council) are charted per quarter: at demo scale most months fall below k and would all read "Fewer than 5". The monthly cells are still stored.
- **Residents' n.** A resident count is suppressed by the number of households behind it (3 households with 14 residents still reads "Fewer than 5").
- **Council scope** needs a jurisdiction city on the council's institution record (new column); without one the page says so and shows nothing.
- **No new illustration.** The insight pages lead with data (a chart or meters in the focus panel) instead of a drawing.
- **"Landlord comparison vs city"** uses occupancy and mean tenure; payment and default rates are category B.

## 8. Known gaps and residual risks

- **Differencing across the hierarchy.** Addressed in §9: the snapshot now stores a coordinated (complementary) suppression decision per cell. The residual risk is that of any heuristic: it is not a full linear-programming audit; the ward and locality partitions of a city are protected separately (an attacker combining both partitions and their residuals is not modelled); and a landlord's live own-portfolio figures are coordinated only within that landlord's own locations.
- **Heads' ages** are not captured, so age bands and the dependency ratio cover members with a recorded date of birth only (said on each page, and measured on the completeness panel).
- **Area size** is not captured, so there is no density per km², and there are no maps (category B, "GPS positions, ward boundaries and area sizes").
- **District names** are the reference's town-level districts for the cities it knows; unknown cities have none (counted on the completeness panel).
- The snapshot is platform-wide and computed in one PHP process; at national scale it would need batching by city.

## 9. Location analytics (every role)

Built on request ("on all the analytics in each role add analytics based on locations too").

### 9.1 What each role gets

Every insight page takes the same **location filter** and shows every one of its existing charts for the chosen location, plus a **"By location"** section comparing the areas one level down.

| Role | Filter scope | "By location" measures (heat table; ranked bars by any of them; comparison with the area above) | Trend by quarter (largest 4 areas) |
|---|---|---|---|
| Landlord | the provinces, districts, cities, wards and localities of the institution's own properties only | own spaces, occupancy, current tenancies, mean tenure, move-outs and tenant households; beside each, the same area across all landlords (occupancy, mean tenure, move-out rate per 100 tenancies) | own tenancies lived in at quarter end; own move-outs |
| Bank | platform-wide | households, share of the area above, stability index, current proof, mean tenure, average household size, member turnover | tenancies started, ended; households registered |
| ZIMRA | platform-wide, property metrics only | properties (residential, commercial), lettable and rented spaces, occupancy, share of lettable spaces, tenancies started, starts per 100 spaces | tenancies started, ended |
| Council | its jurisdiction city and the wards and localities in it; a province, district, other city or other city's ward in the query is ignored | households, residents, share, average size, aged 0–14, aged 65+, dependency ratio, new households | households registered, tenancies started, ended |
| ZRP supervisor | platform-wide | households, residents, share of residents, move-ins and move-outs (12 months and per 100 households), member turnover | tenancies started, ended |
| Admin / auditor | platform-wide | properties, households, residents, stability index, occupancy, mean tenure, current proof, and data completeness per area (ward recorded, age recorded) | all three flows |

- **Filter:** `?province=&district=&city=`, then `ward=` or `locality=` (the form's last select sends `area=ward:Ward 17`), plus `by=ward|locality` (a city's partition), `rank=` and `trend=`. `App\Services\Analytics\LocationScope` applies the parameters from the top down and ignores any that does not name an area inside the current one or inside the viewer's root (a council's root is its city). Every insight controller validates with `LocationScope::RULES`; an invalid `by` redirects like any invalid filter. The CSV export link carries the same query, and the file name carries the location. The breadcrumb links back up; `app.js` submits the form on change and clears the levels below the one changed (the button works without JavaScript).
- **What is compared:** the next level down that has more than one area (a province with one district and one city goes straight to that city's wards or localities; a city defaults to the partition with more areas). At a ward or locality: its city's other wards or localities, with the selected one marked (`aria-current`, a rule on its row, emphasis in the bars). A city whose district or province is not on the area reference sits under "Province not recorded" / "District not recorded", so every level partitions the one above it. Areas where nobody lives are left out of resident-based comparisons.
- **Drill-down:** every row of the comparison and heat tables links to that area's page (`#by-location`).
- **Focus panels** keep their charts, now for the selected location, limited to the 8 largest areas that can be shown (every area is in the section).
- **No maps:** each section says so. Ward boundaries, coordinates and area sizes stay category B.

### 9.2 The differencing rule (coordinated suppression)

`App\Services\Analytics\AreaSuppression`, run by the analytics-refresh job over the whole snapshot, stores one decision per cell in `analytics_snapshots.suppressed` (migration `192_analytics_location_suppression.sql`): 0 shown, 1 fewer than 5 (primary), 2 hidden to protect a smaller group (secondary). Because the decision is stored, a cell reads the same on every page, for every role and in every export.

A constraint is a total T and its parts. There are two kinds. The first is a parent area and its children at one level (platform → province → district → city → ward, and city → locality), for every additive measure. The second is an area's own distributions: households by size, composition and dependants; residents by age band; tenancies by tenure band; properties by type and endorsement; 12-month flows by quarter and by month; proof held and missing; turnover left and stayed; landlord entities by portfolio band. For each constraint:

1. A cell with 1–4 behind it is hidden (primary).
2. The unknown mass U is the hidden parts plus the residual (T minus all its parts, e.g. households in properties with no ward), which is never shown anywhere.
3. If T is shown, U must be 0, or at least 5 **and** spread over at least two unknowns (two hidden parts, or a hidden part and a residual). If T itself is hidden, U must be at least 5.
4. While a constraint fails, the smallest shown non-zero part is hidden too (secondary). Passes repeat until nothing changes. A total is never hidden to protect its own parts.

Landlord entities and the stability index do not add up across areas, so they take no part in the area constraints (the index follows its area's household decision). Rates and means are built only from stored counts that carry decisions: proof (`proof_held`, `proof_missing`, `households`), turnover (`turnover_left`, `turnover_stayed`, `turnover_base`), occupancy (`occupied`, `spaces`), dependency ratio (`age_working`, `age_dependent`), and flows (`*_12m`, `*_q[YYYY-Qn]`). A rate is shown only when all its counts are shown and the rate rule allows it. A distribution's total is not shown where the area's total is hidden.

The landlord's own tenant-household figures are coordinated the same way across the landlord's own locations (live, in `LandlordInsightsService`), so filtering to a ward and then to its city never reveals a household group by subtraction. The landlord's own tenancy figures (occupancy, tenure, move-outs) stay unsuppressed, as before.

Pages say "Fewer than 5" / "<5" for primary cells and "Hidden to protect a smaller group" / "hidden" for secondary ones (KPIs, focus text, heat tables, comparison tables, CSV), and "–" where there is nothing to measure. At demo scale this hides a lot. For example, Harare holds 32 of 43 households, so Bulawayo's 8 are hidden at province level (else Manicaland's 3 could be worked out), and Harare's property count is hidden because the other provinces hold 4. That is the rule working, and it relaxes as areas grow past k.

The platform page's data-completeness meters now follow the rate rule too (with the complement for residents and households), so "2 of 5 households hold a proof" is never shown.

### 9.3 Snapshot changes (format 2)

- Hierarchy parents: a district row's `parent_key` is its province, and a city row's is its district (`~unknown` when not on the reference). Ward and locality rows keep their city. `AnalyticsSnapshotRepository::cells($date, ..., $city)` now matches only the city row and its ward and locality rows (a province or district can share a city's name).
- New derived count cells per area (listed in 9.2), and a `_format` marker (value 2) on the platform row. `latest()` reads only the newest day written in format 2, and the nightly job recomputes a day that exists only in the older format. Idempotent as before (TC52 now compares the decisions too, and lists the new column).

### 9.4 Audit

`analytics.view` / `analytics.export` keep their allow-listed context (`dashboard`, `filtered`, `snapshot_date`, `suppressed_cells`, `format`, `rows`). The resolved location, partition, rank and trend go only into `query_digest`; no place name is ever written (TC57). The platform access log says "one location" for a filtered entry.

### 9.5 Tests (TC54–TC58)

| TC | Verifies | Test |
|---|---|---|
| TC54 | The coordinated suppression rule: primary, next-smallest sibling, two small hidden areas still under k, a small residual, a hidden area's children, distributions, non-additive measures, determinism, and a randomised check that no hidden ward is ever recoverable by subtraction | `tests/Unit/Analytics/AreaSuppressionTest.php` |
| TC55 | Differencing on real pages: the stored decisions, the bank's heat table and CSV ("hidden"), the hidden ward's own page, an invariant over the whole snapshot, and the landlord's own locations | `tests/Feature/Analytics/LocationInsightsTest::testTc55…`; `InsightsPrivacyTest::testTc46…` (a third city hidden to protect Smallville) |
| TC56 | Filter scoping per role (a council never leaves its city, a landlord sees only their own places, ZIMRA still sees no household data), filtered pages and exports, the resolver | `LocationInsightsTest::testTc56…`; `tests/Unit/Analytics/LocationScopeTest.php` |
| TC57 | A filter is audited only as a digest (same location, same digest; no place name in any context) | `LocationInsightsTest::testTc57…` |
| TC58 | Drill-down links, single-level skipping, rank and trend links that keep the location, a ward among its siblings, the no-maps note, an invalid partition refused | `LocationInsightsTest::testTc58…` |

### 9.6 Files

- New: `app/Services/Analytics/AreaSuppression.php`, `AreaTree.php`, `LocationScope.php`, `LocationBreakdown.php`; `app/Views/insights/_location_filter.php`, `_locations.php`; `database/migrations/192_analytics_location_suppression.sql`; the tests above.
- Changed: `AnalyticsRefreshService` (hierarchy, derived counts, decisions, format), `AnalyticsSnapshotRepository`, `SnapshotSet` (stored decisions, `why()`, `share()`), `SuppressionPolicy` (labels, cells already hidden), `InsightsExport` (reasons), `InsightsService` and `LandlordInsightsService` (filter, sections), `LandlordInsightsRepository` (per-property facts), the five insight controllers, every `app/Views/insights/*` page, `App\Core\Chart::heatTable` (per-cell "hidden" / "–" notes, a current row), `charts.css`, `workspace.css` §F, `app.js`, `tests/Support/AnalyticsFactory.php` (province and district options).

### 9.7 Gaps

- Quarterly trends chart flows (moves, new households) from the latest snapshot. Stock trends (households or occupancy per quarter) would need snapshot history; the table keeps 400 days, but the demo has only a few.
- Demo data is dominated by Harare, so most of the other provinces and many wards read "<5" or "hidden". More seeded households outside Harare would make the location pages more demonstrative.
- Residual differencing risk: see §8.
