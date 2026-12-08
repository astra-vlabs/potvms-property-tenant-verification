# Provenance timeline and independent verification

Stage 7 of `POTVMS-blockchain-prompt.md`, "Visual and interactive features" 1 (the Certificate Provenance Timeline)
and 8 (public QR verification with on-chain proof). It builds on `docs/CHAIN-ARCHITECTURE.md` §12–§18, which stays
binding. Styles are in `public/assets/css/chain.css` §5a. The gallery at `/_design?only=provenance` shows every state
with sample data.

## 1. The timeline

`App\Services\Chain\ProvenanceService` builds a record's chain of custody, and the partial
`app/Views/chain/provenance/_timeline.php` draws it as a vertical SVG timeline. For a certificate the steps are:

```
Property anchored    ●  block 28  · 0x8e08…233e · Landlord · Kopje Property Managers
Council endorsed     ●  block 55  · 0x2980…b0e6 · Harare City Council
Tenancy proposed     ●  block 70  · 0x8371…e37b · Landlord · Kopje Property Managers
Tenancy confirmed    ◉  block 71  · 0x8b43…e4dc · Tenant                 Both parties signed
Certificate issued   ●  block 238 · 0xc3c7…e43b · POTVMS
Integrity verified   ◈  checked 08:02 · hashes match
```

Everything else the chain holds under the same keys is included too: re-commits, management transfers, renewals,
ends, rejections, revocations and imports.

**Source of truth.** The steps come from the indexed contract events (`chain_events`), which hold only the running
chain instance, in block and log order. They are joined to POTVMS's own anchors by transaction hash to find the
actor. Anchors of another instance (`orphaned`, or a different `genesis_hash`) never appear.

**Kinds of step.**

| State | Node | Meaning |
|---|---|---|
| `confirmed` | ink disc, check | a transaction the chain mined, with its event |
| `confirmed` + both parties | ink disc, linked rings, gold ring, gold pill | `TenancyConfirmed`: the tenant's own wallet signed the landlord's proposal |
| `imported` | hollow disc, arrow | pre-chain history imported by the platform: "Imported record (pre-chain)", pill "Pre-chain history" |
| `pending` | gold disc, clock, pulsing ring | an anchor still on its way: awaiting a signature (Path A, prepared), queued (Path B) or sent and not mined |
| `failed` | red disc, cross | a system write (Path B) refused for good, with nothing after it: "… not anchored" and the reason in plain words (`ChainErrorText`). Superseded steps and steps of another chain are left out |
| `derived` | hollow disc, clock | what `CertificateRegistry.verify` answers from the clock alone (§2 C11): "Expired on chain", or "Revoked on chain" once its tenancy ended. There is no transaction |
| `verified` / `mismatch` / `unchecked` | green shield / red "!" / hollow dash | the integrity step (below) |

Every state that is not "signed on chain" carries a pill with a word, so colour never carries the meaning alone. A
key under the list names the states shown.

**Actors, by role and never by person.**
- A landlord's step reads "Landlord · <agency>". An individual landlord's institution bears a person's name, so it
  reads "Individual landlord".
- A council's step reads the council's name ("Harare City Council").
- A tenant's step reads "Tenant", an administrator's Path A step "POTVMS administrator", and a system write or an
  import "POTVMS".
- A wallet POTVMS cannot attribute reads "Unattributed wallet".
- The viewer's own steps add "(you)".
- The details show the sending wallet, except a tenant's wallet. That one is shown only to that tenant and to the
  administrator, because it links the tenant's tenancies (§18.3).

**Demo re-enactment (§15 F1).** A step a person signs (Path A) from a wallet whose binding is `demo_seed` carries the
pill "Demo re-enactment". The panel's badge and foot say what it means. System writes are never labelled, because
they are not attestations.

**Details.** Each step has a `<details>` that needs no JavaScript. It leads with the exact hash the step committed,
or, for an endorsement or a confirmation, the commitment it pins. Then it lists the transaction hash, the block and
its time, the gas used, the contract and its address, the event, the record key and the sender. Where they apply, it
adds the blinded stand hash, the space key, the reason code and the previous commitment.

**The integrity step.** Each committed record is recomputed from the register now, with its commitment's salt, and
compared with the anchored commitment (`IntegrityChecker::inspect(type, id, onChain: false)`: database only, no node
call). The step also names the last whole-register run on this chain instance (`integrity_checks`, cron or manual)
and whether it flagged these records. Only states go on the page, never field values. The administrator gets links
to `/admin/chain/integrity/{type}/{id}` for the full comparison with the chain.

**Summary band.** Steps on chain (and how many are on the way), the block range, the tenancy's attestation (or the
council endorsement, for a property) and the integrity state.

## 2. Where it appears, and who sees it

| Page | Timeline | Records |
|---|---|---|
| `/tenant/certificates/{id}` (the holder) | full, `#provenance` | property, tenancy, certificate |
| `/admin/verification-requests/{id}` (the administrator's certificate page) | full, under "Issued certificate" | property, tenancy, certificate |
| `/landlord/tenancies/{id}` | full, after the actions | property, tenancy |
| `/council/properties/{id}` | full | property |
| `/tenant` (dashboard) | compact rail on the certificate hero, "See its provenance" | property, tenancy, certificate |

`App\Services\Guards\ProvenanceGuard` shows the timeline to exactly who may see the record:
- `certificate`: the holder (`CertificateGuard` `view`) or the platform administrator;
- `tenancy`: `TenancyGuard` `view` (the tenancy's landlords, its tenant once it is sent, the administrator);
- `property`: `PropertyGuard` `view` or `council_view`.

The pages already audit their own view, so the timeline adds no audit entry. It holds keys, hashes, blocks, codes and
roles only. The controllers compose it as a second, read-only service call next to the page's own.

**Chain layer off:** every method returns null, reads nothing, and nothing renders. The pages are exactly as before.

## 3. Live settle

`GET /chain/provenance/{type}/{id}` (roles tenant, landlord, institution.endorser, platform_admin; ProvenanceGuard per
record; 404 while the layer is off) answers `{signature, pending, html}`. The `html` is the timeline's live part
(`_timeline-live.php`) rendered again.

`public/assets/js/chain/provenance.js` works only on a timeline with a step on its way (`data-pv-pending="1"`):
1. It asks every 4 s for the first minute, then every 10 s, and stops after 10 minutes, and while the tab is hidden.
2. When the signature changes, it swaps the live part in place. A node that was pending and is now on chain settles
   (`is-settled`: the disc lands and a ring fades), new nodes rise, and the others stay put. Open details stay open.
3. A polite live region says "A step was confirmed on chain."

Node ids stay stable from pending to confirmed (`a-<anchor id>`). Motion runs only on screen under
`prefers-reduced-motion: no-preference`, and printing shows the final state.

## 4. Verify independently (public, feature 8)

`app/Views/verify/_chain-proof.php`, under the register's answer on `/verify/{token}`, from
`PublicChainVerification::forToken()`:
- the register's answer and the contract's answer side by side, joined by a check (they agree) or a "!" (they
  disagree: rely on the stricter);
- the anchoring block and its time, the full transaction hash, and the expiry the chain holds;
- how it was attested, in plain words:
  - **Two-party attested:** the landlord proposed and the tenant confirmed, each with their own wallet; enrolled
    by the platform, so it holds against a lone party, not against the operator;
  - **Imported record (pre-chain):** history brought on chain, not signed by the parties;
  - **Demo re-enactment:** signed with the published demo keys;
- **Check it yourself** in four steps:
  1. the key, `keccak256("potvms:certificate:" + code)`, and its value;
  2. the contract address and chain, and the ABI fragment of `verify(bytes32)`;
  3. the exact `eth_call` JSON-RPC body, plus a `curl` line on the development chain;
  4. the answer to expect, word by word (status, issuedAt, expiresAt, blockNumber), and the raw result. The raw
     result is the ABI encoding of what the contract returned, checked byte for byte against ethers' encoding in
     `PublicChainVerificationTest`. The step ends with the `provenanceOf` call.

  Every value is copyable: the copy buttons stay hidden until provenance.js runs, and without it the values are
  still selectable text;
- **What the public chain still shows about this code** (§18.3): the tenancy's dates and the two pseudonymous
  wallets that signed it, and that a tenant's wallet links that person's tenancies. The chain never holds a name,
  an ID number or an address, and the stand hash is blinded. "Tamper-evident, with no personal data on chain",
  never "unlinkable".

When the chain cannot be read, the page says "On-chain check unavailable" with the reason, the register's answer
stands, and the key and calls are still given. The page never shows a name, an address, a wallet, the tenancy key or
the property key.

## 5. Tests

- `tests/Feature/Chain/provenance/ProvenanceTimelineTest.php` covers:
  - chain order and actors by role;
  - every page that shows the timeline;
  - a pending step that settles through the JSON endpoint;
  - imported history and demo re-enactments;
  - the derived expiry and a failed system write;
  - who may see which timeline (TC15);
  - no tenant name or tenant wallet through a landlord's or the council's view;
  - the public panel's privacy (TC31);
  - chain-off rendering.
- `tests/Feature/Chain/integrity/PublicChainVerificationTest.php` (updated) covers the panel's kit, and checks the
  expected answer words against the ethers fixture.
- `tests/js/provenance.test.mjs` checks that the script loads as a plain script, and tests the settle decision.
