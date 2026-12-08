# Stakeholder lookups with history: plan (binding)

**User request:** "each stakeholder account should do a lookup that will show history, just like landlords are doing".

**Principle:** every role gets a lookup with history. Each one sits behind the **lawful gate that fits that role**, and is purpose-bound, audited (even on no match), rate-limited and minimum-disclosure. No role gets a free "type a name, see a life" search; that would make POTVMS the surveillance register its blueprint rules out (§1.3).

| Role | Lookup | Gate | What the history shows |
|---|---|---|---|
| **Landlord** (exists) | By POTVMS reference or national ID: an identity-checked tenant | The landlord's own business need. Audited | Conduct ratings. **Add:** a tenancy-history summary for prospective tenants: number of past tenancies, total years of verified residence, disputes, and whether a current proof of residence exists. No other landlords' names and no addresses. |
| **ZRP officer** | "Person lookup" at `/zrp/lookup`: enter national ID or POTVMS reference plus docket number and purpose | The **existing supervised investigative request** (FR13–FR16). The lookup page *starts* it pre-filled; a different supervisor approves; the result opens in the case. Urgent requests use the existing urgent flag | **Full residence timeline:** every confirmed tenancy (address, dates, landlord institution), current residence, **household memberships** (household, relationship, joined and left dates) and household members within the approved scope. Time-limited, audited, tenant notified. |
| **Bank and other verifiers** | "Customer lookup" at `/institution/lookup`: certificate reference or national ID plus the customer's **consent code** | The customer's consent. A consent code now carries a scope: `current` (as today) or `history`, which the tenant chooses when generating it on `/tenant/certificates` | With `history` consent: residence timeline at **city/locality level** (period, duration, city/locality, verified yes or no), number of addresses in 5 years, current household size, and proof-of-residence currency. No landlord names, no other members' names. |
| **ZIMRA** | "Property / landlord lookup" at `/institution/lookup` for a ZIMRA institution: stand number or landlord entity reference | The tax purpose (presumptive rental income tax): **property-level, never tenant-level** | Rental history of the property and its units: let and vacant periods, number of tenancies per year, months let per year, and management (landlord entity) changes. For a landlord entity: its portfolio and lettings per year. No tenant identities. |
| **Council endorser** | "Property lookup" at `/council/lookup`: stand number within the council's jurisdiction city | Endorsement and planning duty, jurisdiction only | Endorsement history, occupancy history (let and vacant periods), household count and size over time (aggregate), and changes of management. No names. |
| **Auditor** | Audit log (exists), **plus** a "Lookup activity" view | Oversight | Every lookup above: who, role, gate, outcome and purpose, never the result data. |
| **Admin** | "Person history" (exists for households). **Unify** into one timeline: tenancies, household memberships, certificates and proofs | Registry duty. Audited | Full timeline. |

## Rules for every lookup

- **Purpose:** a required field for verifiers, ZRP and council. A purpose code plus optional free text; the free text is stored encrypted, and the audit context gets only `reason_length` and `reason_digest`.
- **Every search is audited**, matched or not, as `lookup.<role>.search` with a query digest only. The result is never logged.
- **Rate limits:** new buckets in config `throttle`, per user and per institution.
- **No account oracle:** a non-match and a "no consent" answer look the same where that matters. National IDs are matched through `Hasher` lookup hashes only, and only identity-checked profiles on active accounts count (docs/architecture-and-domain-rules.md rule).
- **Retention:** results are rendered, never stored.

## Tests

TC continues after the location tests. Cover per role:
- the gate (no consent, no approval, wrong jurisdiction → no data);
- history content and minimisation (forbidden fields absent);
- audit on match and no match;
- rate limits;
- route sweeps (CSRF, auditor read-only, navigation).
