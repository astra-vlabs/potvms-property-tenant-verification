# POTVMS on-chain reason codes

Reason codes are `uint8` values written on chain in place of free text. The free text itself
(an end reason, a revocation reason) stays in MySQL, and never goes on chain: it may identify a
person (docs/CHAIN-ARCHITECTURE.md §1). The PHP mirror is `App\Services\Chain\ReasonCodes`, and
the two lists must stay identical.

`0` always means "no reason" and is rejected wherever a reason is required. Codes are never
renumbered or reused. A new code gets the next free number, and `255` stays "other".

The contracts enforce these lists: `endTenancy`, `revokeCertificate` and the two imports accept only
the codes defined below and revert with `InvalidReasonCode` on any other, so every event carries a
code the PHP mirror can map. Adding a code therefore needs a contract change as well as this file.

## Tenancy end reasons

Used by `TenancyAttestation.endTenancy(key, reasonCode)` and as `endReason` of an ENDED
`TenancyAttestation.importTenancy`. They are emitted in `TenancyEnded` / `TenancyImported`.

| Code | Name | Meaning | PHP source |
|---|---|---|---|
| 1 | `LEASE_COMPLETED` | The agreed term ran out. On chain this needs no transaction, because a fixed term lapses at view time (§2 C11). The code is for an explicit end at or after the end date, and for imported history. | `TenancyService::endExpired` (status `ended`) |
| 2 | `TERMINATED_EARLY` | Ended before the agreed end date, with or without a recorded move-out date. | `TenancyService::terminate` (status `terminated`) |
| 3 | `DISPUTE_ENDED` | A dispute was resolved as ended. | `TenancyService::resolveDispute` with outcome `ended` |
| 255 | `OTHER` | Any other explicit end (the text stays off chain). | – |

A proposal that is declined, withdrawn or cancelled is not an end. `rejectTenancy(key, reasonHash)`
records only a salted commitment of the free-text reason (or zero), and the event's `by` address
tells the three apart: the tenant declines (`TenancyService::reject`), the manager withdraws
(`TenancyService::withdraw`), or the platform admin cancels (for example a proposal made with a
compromised landlord key; there is no PHP equivalent yet).

## Certificate revocation reasons

Used by `CertificateRegistry.revokeCertificate(key, reasonCode)` and as `revokeReason` of
`CertificateRegistry.importCertificate`. They are emitted in `CertificateRevoked` /
`CertificateImported`.

| Code | Name | Meaning | PHP source |
|---|---|---|---|
| 1 | `TENANCY_ENDED` | The tenancy ended. A certificate whose tenancy was ended on chain already reads REVOKED at view time, and `revokeCertificate` refuses it (`CertificateNotValid`). The code is for imports, and for the case where the chain has not yet seen the tenancy end. | `CertificateService::revokeForTenancy` (context `reason = tenancy_ended`) |
| 2 | `ADDRESS_CHANGED` | The endorsed property's address or city changed, so the certificate no longer matches the register. | `CertificateService::revokeForProperty` (context `reason = address_changed`) |
| 3 | `ADMIN_REVOKED` | Revoked by an administrator: fraud, error or a holder's request. The written reason stays off chain. | `CertificateService::revokeByAdmin` |
| 255 | `OTHER` | Any other revocation. | – |

An expired certificate is never "revoked". Expiry is derived from `expiresAt` at view time, and
`revokeCertificate` refuses a certificate that is not VALID.

## Related enumerations (not reason codes)

These are fixed by the contracts, and listed here so that the PHP mirror is complete.

- `POTVMSRegistry.Role`: `0 NONE, 1 PLATFORM_ADMIN, 2 ISSUER, 3 COUNCIL, 4 LANDLORD, 5 TENANT, 6 INSTITUTION, 7 ZRP_OFFICER, 8 ZRP_SUPERVISOR, 9 AUDITOR`.
- Access levels (`POTVMSRegistry.LEVEL_*`): `0 none, 1 validity, 2 confirmation, 3 investigative, 4 oversight`.
- `TenancyAttestation.Status`: `0 NONE, 1 PROPOSED, 2 ACTIVE, 3 REJECTED, 4 ENDED`. "Lapsed" and "upcoming" are derived from the dates by `isActive`.
- `CertificateRegistry.Status`: `0 UNKNOWN, 1 VALID, 2 EXPIRED, 3 REVOKED`.
- `CertificateRegistry.Provenance`: `0 UNKNOWN, 1 TWO_PARTY, 2 IMPORTED` (who attested a certificate, `provenanceOf`).
- `InvestigativeAccess.Status`: `0 NONE, 1 PENDING, 2 APPROVED, 3 DENIED, 4 REVOKED, 5 EXPIRED` (EXPIRED is derived, never stored).
- ZRP scope bits: `1 identity_summary, 2 current_residence, 4 tenancy_history`.
