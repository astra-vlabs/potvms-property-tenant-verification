# Demo Accounts and Test Walkthroughs

To start it, first start MariaDB:

C:\xampp\mysql\bin\mysqld.exe --defaults-file=C:\xampp\mysql\bin\my.ini --standalone   # or Start MySQL in XAMPP
php -S localhost:8000 -t public public/index.php                                   # then open http://localhost:8000
php bin/worker.php

Every demo account uses the password Demo-Pass-2026. On the sign-in page, enter the email and choose the matching Sign in as role.

┌────────────────────────────┬───────────────────────────┬──────────────────────────────────────────────────────────────────────────────┐
│           Email            │        Sign in as         │                                   Lands on                                   │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ admin@potvms.test          │ Platform administrator    │ /admin, but asks for two-step setup on first sign-in                         │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ landlord@kopje.test        │ Landlord / managing agent │ /landlord (Kopje Property Managers)                                          │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ chipo.landlord@potvms.test │ Landlord / managing agent │ /landlord (individual landlord)                                              │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ tendai@potvms.test         │ Tenant                    │ /tenant: identity checked, active tenancy, valid certificate POR-2026-DEMO01 │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ rudo@potvms.test           │ Tenant                    │ /tenant: identity still pending, one invitation waiting                      │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ verifier@cbz.test          │ Institution               │ /institution (bank, Level 2: can confirm residence with a consent code)      │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ verifier@zimra.test        │ Institution               │ /institution (ZIMRA, Level 2)                                                │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ verifier@school.test       │ Institution               │ /institution (school, Level 1: validity only)                                │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ officer@zrp.test           │ Institution               │ /zrp: officer, pending request IA-2026-DEMO01                                │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ officer2@zrp.test          │ Institution               │ /zrp: officer, active case IA-2026-DEMO02                                    │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ supervisor@zrp.test        │ Institution               │ /zrp, but asks for two-step setup on first sign-in                           │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ auditor@oversight.test     │ Institution               │ /audit (read-only audit log)                                                 │
├────────────────────────────┼───────────────────────────┼──────────────────────────────────────────────────────────────────────────────┤
│ council@hararecity.test    │ Institution               │ /council: Harare City Council endorser (with the chain layer on; wallet 1)   │
└────────────────────────────┴───────────────────────────┴──────────────────────────────────────────────────────────────────────────────┘

Blockchain layer (docs/CHAIN-ARCHITECTURE.md §10, docs/METAMASK-SETUP.md): each demo account has one of Ganache's
ten PUBLISHED development wallets (chain 1337 only, no real value). Select that account in MetaMask when you sign
in as it. php bin/demo-reset.php prints the same list.

  #  Wallet address                               Account                      Role on chain
  0  0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1   admin@potvms.test            PLATFORM_ADMIN (deployer; the bridge signs system writes with it)
  1  0xFFcf8FDEE72ac11b5c542428B35EEF5769C409f0   council@hararecity.test      COUNCIL (Harare City Council)
  2  0x22d491Bde2303f2f43325b2108D26f1eAbA1e32b   landlord@kopje.test          LANDLORD (Landlord A)
  3  0xE11BA2b4D45Eaed5996Cd0823791E0C93114882d   chipo.landlord@potvms.test   LANDLORD (Landlord B)
  4  0xd03ea8624C8C5987235048901fB614fDcA89b117   tendai@potvms.test           TENANT (Tenant A)
  5  0x95cED938F7991cd0dFcb48F0a06a40FA1aF46EBC   farai.mazarura@inbox.test    TENANT (Tenant B)
  6  0x3E5e9111Ae8eB78Fe1CC3bb8915d5D461F3Ef9A9   verifier@cbz.test            INSTITUTION, level 2
  7  0x28a8746e75304c0780E011BEd21C72cD78cd535E   officer@zrp.test             ZRP_OFFICER
  8  0xACa94ef8bD5ffEE41947b4585a84BdA5a3d3DA6E   supervisor@zrp.test          ZRP_SUPERVISOR
  9  0x1dF62f291b2E969fB0849d99D9Ce41e2F137006e   auditor@oversight.test       AUDITOR (read-only)

The council account's workspace (/council) reads nothing while the chain layer is off (docs/CHAIN-ARCHITECTURE.md
§18.7); then the administrator endorses properties as before. To run with the chain layer on: php bin/demo-reset.php
with POTVMS_ENV_FILE pointing at the chain overlay (README, "Blockchain integrity layer"), or in Docker
docker compose --profile chain up --build.

All the demo accounts share one password:

Demo-Pass-2026

There are no per-account passwords. It's set once in database/seeds/DemoSeed.php (DemoSeed::PASSWORD), and php database/seed.php prints it at the end.

A few cases where the password alone won't get you in:
- admin@potvms.test and supervisor@zrp.test: after the password you also need a six-digit code from your authenticator app. You set that up on first sign-in.
- former.agent@kopje.test: the account is deactivated, so sign-in is refused even with the right password.
- A demo account whose password you changed at /account/password: use your new password, or run php database/migrate.php --fresh --seed to reset every account to Demo-Pass-2026.

The automated tests use a separate password, Test-Pass-12345, which only exists in the test database.
Insights / analytics (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md; seeded by database/seeds/86_analytics_demo.php and
99_analytics_snapshot.php). No new accounts; the existing ones open these pages:
- landlord@kopje.test (Landlord) → /landlord/insights: own portfolio, tenants' households as totals, compared with each city.
- verifier@cbz.test (Institution, bank) → /institution/insights: residential stability by area (Residential Stability Index).
- verifier@zimra.test (Institution, ZIMRA) → /institution/insights: rental properties, rented spaces, market activity; no tenant data.
- verifier@school.test (Institution, school) → no Insights entry (403 on /institution/insights by design).
- council@hararecity.test (Institution, council endorser) → /council/insights: Harare by ward and locality (jurisdiction city Harare).
- supervisor@zrp.test (Institution, ZRP supervisor) → /zrp/insights: residents and turnover by area (asks for the two-step code).
- admin@potvms.test → /admin/analytics (with "Recompute today's snapshot"); auditor@oversight.test → /audit/analytics.
Small groups (Mutare, Gweru, Bulawayo's Suburbs) read "Fewer than 5". Recompute the snapshot with
ANALYTICS_FORCE=1 php bin/cron.php analytics-refresh.

Households (new-upgrade/IMPLEMENTATION-PLAN.md; seeded by database/seeds/85_households.php):
- tendai@potvms.test (Tenant) opens /tenant/household. Tendai heads a VERIFIED household in TN-DEMO-0001:
  spouse Rufaro, son Tanaka, daughter Nyasha (birth certificate only), Memory Chiweshe (dependant, maid;
  added after verification) and a former member (nephew Blessing, delisted Jan 2026). It also has one valid
  household proof of residence, HPOR-2026-..., to download. php database/seed.php prints its public verify URL
  (/verify/household/<token>).
- farai.mazarura@inbox.test (Tenant) heads a household that is PENDING verification, with a spouse and a child.
- admin@potvms.test (Platform administrator) opens /admin/households: Farai's household in the queue (Review,
  then Verify household), a search by identity number (for example National ID 63-654321 R 42 shows Rufaro's
  history and one refused attempt by Farai to register her) or by household reference, and mandated delisting.
- Individual proofs of residence (one person, with their relationship to the head of household): on /tenant/household
  as tendai@potvms.test each member row has "Generate proof of residence" (or Download / Print / New proof), and the
  "Individual proofs of residence" table lists the two seeded ones, MPOR-2026-... for Rufaro (spouse) and Nyasha
  (child). php database/seed.php prints their public verify URLs (/verify/member/<token>: Valid, the relationship
  type, never a name). Delist a member and their proof reads Revoked. admin@potvms.test sees and generates them on
  /admin/households/<id> ("Individual proofs of residence").

Lookups with history (new-upgrade/LOOKUPS-PLAN.md; seeded by database/seeds/91_lookups_demo.php). Every lookup asks for a
purpose and is recorded; nothing searched or shown is stored.
- landlord@kopje.test → Tenant lookup (/landlord/tenant-lookup): POTVMS reference TV-TEND-AI01 (or national ID
  63-123456 A 42). The result adds "Tenancy history summary": past tenancies, verified residence, disputes, proof current.
- officer@zrp.test → Person lookup (/zrp/lookup): national ID 63-123456 A 42 (or reference TV-TEND-AI01), any docket
  (e.g. CR 900/10/2026), a lawful purpose of 30+ characters, a basis. It opens a PENDING request; supervisor@zrp.test
  approves it on /zrp/review (two-step code). Already approved for the demo: Active cases → IA-2026-DEMO05 shows
  Tendai's full residence timeline with the household (Rufaro, Tanaka, Nyasha, Memory; nephew Blessing delisted).
- verifier@cbz.test → Lookup (/institution/lookup): certificate reference POR-2026-DEMO01 + consent code TNDA-HSTY
  (history scope) → Tendai's residence history by city and suburb. The code TNDA-CRNT (current scope only) is refused
  with the same answer as a wrong code. Each code works once; php database/seed.php makes both usable again. Tendai can
  make a new one on /tenant/certificates/<POR-2026-DEMO01> with "Also show my residence history".
- verifier@zimra.test → Lookup (/institution/lookup): stand number STAND 889 BELVEDERE (units, let and vacant periods,
  lettings per year), or landlord code KOPJE (portfolio). No tenants.
- council@hararecity.test → Property lookup (/council/lookup): STAND 4521 AVONDALE (Harare is its jurisdiction). A stand
  in another city reads "No property in Harare has that stand number".
- admin@potvms.test → Person lookup (/admin/lookup): national ID 63-123456 A 42 → one timeline of tenancies, household
  memberships, certificates and household proofs; birth certificate numbers find children without an account.
- auditor@oversight.test → Lookup activity (/audit/lookups): who looked, gate, purpose, outcome (six seeded examples
  plus every lookup you run), never the query or the result.

Household panel (new-upgrade/LOOKUPS-NOTES.md §9): the tenant's household on every view of the tenant or tenancy, always
shown, in one of four states (No household registered / Pending verification / Household registered at this residence /
Tenant's household is registered at another residence).
- landlord@kopje.test → /landlord/tenancies/<TN-DEMO-0001>: Tendai's household HH-ZMWK-PNUA in full (names, ages,
  masked identity numbers, joined dates; former member Blessing in the fold). /landlord/tenancies/<TN-JUH2-VA8Q> (an E2E
  tenancy): "registered at another residence", still in full because Kopje also manages TN-DEMO-0001. A landlord of
  another institution would see only the reference, member count and city.
- tendai@potvms.test → /tenant/tenancies/<TN-DEMO-0001> shows the same panel; the dashboard has a "Household
  HH-ZMWK-PNUA" link under "Where you've lived".
- admin@potvms.test → /admin/households/<HH-ZMWK-PNUA>, /admin/identity/<Tendai's profile> and /admin/lookup: full,
  with delisting reasons (administrator only).
- officer@zrp.test → Active cases → IA-2026-DEMO05: the household under the subject, named (identity summary + tenancy
  history approved); with current residence only it shows relationships and counts.
- verifier@cbz.test → Lookup with TNDA-HSTY, and landlord@kopje.test → Tenant lookup TV-TEND-AI01: "Household now" as
  composition only (size, relationships, age bands), no names, reference or identity numbers.
