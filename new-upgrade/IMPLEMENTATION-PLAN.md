# Household hierarchy: implementation plan for POTVMS

Source spec: `new-upgrade/POTVMS_Household_Hierarchy_Specification.md` ("the spec"). This plan is **binding**. Where it differs from the spec, the reason is given in §1. It fits the spec to what POTVMS already guarantees:
- encrypted identity;
- two-sided residence truth;
- minimum disclosure;
- an append-only audit log;
- MariaDB 10.4 and MySQL 8 compatibility.

## 1. Adaptations of the spec (and why)

| # | Spec says | POTVMS does | Why |
|---|---|---|---|
| A1 | A new `citizen` table with a plaintext `national_id_number` | **No plaintext identity numbers.** An account holder is the existing `tenant_profiles` row. A non-account person (a child, a maid) is a `household_persons` row. Names and identity numbers are stored `*_encrypted` (Crypto), and uniqueness uses `*_hash` (`Hasher::lookup`). | docs/architecture-and-domain-rules.md: every PII column is encrypted, and lookups go by HMAC. Key rotation must cover the new columns (add them to the `KeyRotationService` map). |
| A2 | Every person has a national ID | Identity document type: `national_id`, `passport` or `birth_certificate` (children often have only a birth certificate). Uniqueness is per (type, normalised number) hash. | Zimbabwean children under 16 usually hold no national ID. |
| A3 | Household address is free text | The household is anchored to the HOH's **current tenancy** (active or disputed, started). Its address comes from the tenancy's property and unit, and `property_reference` is the tenancy reference. | "Truth comes from two sides": a household can only exist where a landlord-recorded, tenant-confirmed tenancy exists. |
| A4 | A partial unique index `WHERE status='active'` | A separate table `household_active_identities(identity_hash PK, household_id, member_id)`, inserted with the membership and deleted on delist in the same transaction, plus an application check. | MariaDB 10.4 has no partial or functional indexes. A plain PK gives the same DB-level guarantee on both engines. |
| A5 | HOH = "father / primary occupant" | HOH = the **tenant account** holding the current tenancy, identity-checked (trust tier ≥ `identity_checked`). Gender-neutral wording everywhere. | The legal occupant is the tenancy holder. |
| A6 | Roles: verification officer, registry admin | The platform admin acts as the verification and registry officer: verify household, mandate delisting, search by identity number, full history. Other household members have a **limited view** only if they hold a tenant account linked to the membership. | The existing role model. No new role is needed. |
| A7 | REST `/api/v1/...` JSON endpoints | Server-rendered routes (`/tenant/household…`, `/admin/households…`) with the same operations and error codes (shown as validation messages). One public JSON and HTML endpoint for PoR verification. | POTVMS has no JSON API layer, and CSRF and session auth protect forms. |
| A8 | PoR verify returns names and national IDs publicly | The public verify (`/verify/household/{token}`) shows **status, issue date, validity, household reference and member count only**. Names, with *masked* identity numbers, are on the PDF the HOH chooses to present. | Minimum disclosure (blueprint principle 4): the public never sees personal data. |
| A9 | `audit_log` table | The existing append-only `audit_logs` via `Audit::record` (actions `household.*`), with no PII in context. Free-text reasons go in their own encrypted column, and the audit context gets `reason_length` and `reason_digest`. | docs/architecture-and-domain-rules.md audit rules. |
| A10 | "Generated after household verification by authority" | Household status `pending_verification` → `active` (the admin verifies HOH identity, the tenancy and the member list). PoR only for `active` households. Members added after verification are `active`, and the admin is notified in the admin queue. | This keeps the authority step without blocking every family change. |
| A11 | Soft delete everywhere | Memberships are never deleted: status `active`, `delisted` or `transferred`, with dates. Households are `dissolved`, never deleted. | History is never overwritten (blueprint principle 5). |

## 2. Data model (migration range 181+)

**`households`**
- `id` (UUID PK), `reference` (`HH-XXXX-XXXX`), `head_tenant_profile_id`, `tenancy_id`
- `status`: `pending_verification`, `active`, `suspended` or `dissolved`
- `verified_by`, `verified_at`, `created_by`, `dissolved_at`, timestamps
- Index on the HOH; CHECKs on status.

**`household_persons`**: non-account people.
- `id`, `full_name_encrypted`, `date_of_birth_encrypted` (nullable)
- `id_type`, `id_number_encrypted`, `id_hash` (UNIQUE per type via hash prefix)
- `tenant_profile_id` (nullable; linked when the same identity is a checked tenant account)
- `created_by`, timestamps

**`household_members`**
- `id`, `household_id`
- `person_type` (`tenant_profile` or `household_person`) with `tenant_profile_id` / `household_person_id` (exactly one set, enforced by CHECK)
- `relationship`: `head_of_household`, `spouse`, `child`, `extended_family` or `dependent`
- `dependent_role`
- `status`: `active`, `delisted` or `transferred`
- `registered_at`, `registered_by`, `delisted_at`, `delisted_by`, `delisting_reason_encrypted`
- `identity_hash` (copy used for history lookups)
- Indexes on (household_id, status) and on identity_hash.

**`household_active_identities`**: the §1 A4 exclusivity table.
- `identity_hash` PK, `household_id`, `member_id`.

**`household_por`**
- `id`, `reference` (`HPOR-…`), `household_id`, `token_hash`, `token_encrypted`
- `member_snapshot_encrypted` (JSON), `member_count`
- `valid_from`, `valid_to`
- `status`: `generated`, `verified` or `archived`
- `document_sha256`, `pdf_path`
- `issued_by`, `issued_at`, `download_count`, `last_downloaded_at`

Spouse limit: at most one active spouse per household. It is enforced in the service inside the household row lock (`SELECT … FOR UPDATE` on the household).

## 3. Business rules (from the spec, kept)

1. **One active household per person.** This covers the HOH too, via the exclusivity table. A duplicate attempt gives `DUPLICATE_ACTIVE_TENANCY`, telling the HOH that the person must first be delisted. **It never reveals which household or who holds it**, consistent with "forms never reveal whether an identity exists". The attempt is audited, and the admin can see it.
2. **One household per HOH.** The HOH cannot be delisted. To dissolve, delist all other members first; the HOH's membership then becomes `delisted` and the household `dissolved`.
3. **Delist:** HOH or admin, with a reason. It frees the identity for another household, and history is kept.
4. **HOH's tenancy ends:** the household becomes `suspended` (no new PoR; existing PoRs read as *expired* from that date). Hook it into the existing tenancy-end paths and a daily job.
5. **PoR:** a snapshot of active members at generation time. It is immutable, has a default validity of 180 days (admin setting `household_por_validity_days`), a new token and reference each time, and every download is counted and audited.
6. **Admin (officer):** verify household, mandate delisting (reason required), search by identity number (hash lookup, audited like other lookups), see a person's current household and full history.

## 4. Screens

- **Tenant (HOH):** `/tenant/household`.
  - With no household: a focus panel to create one from the current tenancy.
  - With a household: the member list (masked IDs, relationship badges, status), **Add member** (identity type and number, name, DOB, relationship, dependent role), **Delist** (reason), **Dissolve**, PoR generate/download list, and the history.
- **Member with an account (limited view):** their own membership, the household reference and the HOH name.
- **Admin:**
  - `/admin/households`: a queue of households pending verification, and search by identity number or reference;
  - `/admin/households/{id}`: detail, verify, mandate delist, PoR list;
  - a person's history panel.
- **Public:** `/verify/household/{token}`, showing status only (§1 A8).

All screens follow `docs/design-system.md`: premium, tokens only, `status_badge()`, empty states, illustrations.

## 5. Tests (TC36–TC45)

| TC | Verifies |
|---|---|
| TC36 | A household can only be created by an identity-checked tenant with a current tenancy |
| TC37 | A person active in one household cannot be added to another (DB and application), with a non-revealing error |
| TC38 | After delisting, the same identity can join another household; the history is kept |
| TC39 | Maximum one active spouse |
| TC40 | The HOH cannot be delisted; dissolve only after all other members are delisted |
| TC41 | A PoR is an immutable snapshot; later changes don't alter it; downloads are counted and audited |
| TC42 | A PoR can only be generated for an active (verified) household; a suspended household's PoR reads expired |
| TC43 | Public household verify shows no personal data |
| TC44 | Role boundaries: only the HOH or admin manage members; other tenants, landlords and institutions get 403 |
| TC45 | Identity numbers are encrypted at rest, and key rotation covers the new columns |

## 6. Later (not in this first build)

- Anchoring household PoR commitments on the chain (a new contract or a CertificateRegistry extension).
- Institutional (Level 2) consent-based household checks.
- Notifications by email.
