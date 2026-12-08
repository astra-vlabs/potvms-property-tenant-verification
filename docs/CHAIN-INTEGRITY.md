# Chain integrity: certificates on chain, integrity checks, audit proofs

Stage 5, module "chain-integrity". It builds on `docs/CHAIN-ARCHITECTURE.md` (binding; §2, §9, §12, §15, §16) and
changes nothing while `config('chain.enabled')` is false. Test cases: TC30, TC31, TC33, TC34, TC35.

## 1. Certificates on chain (`App\Services\Chain\CertificateAnchoring`)

`CertificateService` calls these hooks inside its own transaction, after its guard, its write and its audit entry.
The certificate is always saved in MySQL first; its chain write is queued with it (Path B, the bridge) or not at all.

| POTVMS event | Chain write | Reason code |
|---|---|---|
| Admin approval issues a certificate (`issueForRequest`) | `CertificateRegistry.issueCertificate` | none |
| The administrator revokes it (`revokeByAdmin`) | `revokeCertificate` | 3 `ADMIN_REVOKED` |
| The property's address or city changes (`revokeForProperty`) | `revokeCertificate` | 2 `ADDRESS_CHANGED` |
| The tenancy ends, is terminated or lapses (`revokeForTenancy`) | **none** (§2 C11) | none |
| The certificate expires (`expireDue`) | **none** | none |

- **The key** is `keccak256("potvms:certificate:" ‖ verify token)` (§2 C2): what a bank officer can compute from the QR
  code alone. The commitment is the salted RCS-1 record of what the certificate froze at issue (migration 132).
- **Tenancy-end revocations are derived by the chain, not sent.** `CertificateRegistry.verify` reads REVOKED as soon as
  the certificate's tenancy is ENDED on chain (the tenancy's own `endTenancy` attestation) or past its end date, and
  EXPIRED instead when the certificate had expired first. No transaction is needed and no job can forget it. Until the
  tenancy's end is on chain, POTVMS says "revoked" while the chain still says "valid": the integrity checker reports
  that as `status_pending` while an anchor of the tenancy is unsettled (`status_mismatch` otherwise), and the public
  page shows both answers, telling the reader to rely on the stricter one.
- **Only what is on chain is revoked there.** A certificate never anchored (issued while the layer was off, or whose
  issue failed) gets no revocation. A certificate revoked while its issue is still unsent has that issue withdrawn
  (`failed / superseded`, audited `chain.anchor.supersede`), so the chain never holds it as valid: two anchors made in
  the same second have no reliable order, and a revocation sent before its issue would fail.
- **Refusals never undo a certificate** (TC35): no deployment, an unencodable row and the like are audited as
  `chain.anchor.refused` with the fixed reason code, and the record shows as "not anchored" in the integrity panel.
- **Effects** (registered in `ChainEffects::INTEGRITY`): `CertificateIssuedEffect` (issue and import) checks that the
  certificate still exists and that the event names the anchored key (`record_missing`, `key_mismatch`); nothing else
  changes, because the certificate was issued first. `CertificateRevokedEffect` revokes a certificate the chain has
  revoked while the register still holds it valid (`CertificateService::revokeConfirmedOnChain`, audited
  `certificate.revoke` with reason `chain_revocation`); normally the row is already revoked and nothing changes.
- The admin's certificate request page shows the newest chain write of the certificate ("Issue queued for the chain",
  "Issue anchored in block N", or why it was not anchored) with a link to its integrity comparison.

## 2. Public verification with an on-chain proof (`PublicChainVerification`, TC31)

`PublicVerificationService::lookup()` records the register's answer first (anonymous audit, as before), then, outside
the transaction, adds `chain`: the proof read with plain `eth_call`s through `ChainReader` (no session, no wallet, no
bridge): `verify(key)`, `provenanceOf(key)` and `recordOf(key)`, plus the anchoring and revoking transactions from
`chain_events`, whether a party attested with a published demo key ("Demo re-enactment", §15 F1) and whether the chain
agrees with the register. It also returns, whether or not the node answers, everything a sceptical verifier needs:
the key formula and value, the contract address and chain id, the ABI fragments and the exact JSON-RPC bodies (with a
`curl` line on the development chain). When the indexer already knows the node is down, no call is made at all.

The page (`verify/_chain-proof.php`, styled in `chain.css` §3) shows "On-chain proof": the chain's answer, block,
transaction, attestation, and "Check it yourself". Keys, hashes, addresses, block numbers and codes only.

`tests/fixtures/chain-verify/public-verify.json` is encoded by ethers v6 (`node tests/js/generate-verify-fixture.mjs`,
`--check` to verify); the TC31 tests answer the page's calls with those bytes.

## 3. The integrity checker (`IntegrityChecker`, `ChainProbe`) and its job

For every record whose content is committed (property, tenancy, certificate, ZRP request, institution), the current
commitment is its latest **confirmed** committing anchor. For each:

1. the commitment is recomputed from the current row with that anchor's salt (encrypted columns decrypted) and
   compared with the anchor. A difference is `commitment_mismatch` (with the changed field NAMES from the encrypted
   snapshot), unless a newer, still unsettled commitment of the record hashes to the row (`awaiting_anchor`, pending).
   A row that breaks an RCS-1 rule is `unencodable`: a mismatch, never an error (§12);
2. the chain's value under the key is compared with the anchor (`chain_commitment_mismatch`, `not_on_chain`), and a
   tenancy's property and space keys, a property's stand hash and a certificate's tenancy key with the row;
3. the chain's derived status is compared with the database's (certificate VALID / EXPIRED / REVOKED, tenancy state,
   endorsement, ZRP grant). With an anchor of the record (or of a certificate's tenancy) still unsettled it is
   `status_pending`; otherwise `status_mismatch`.

Then, for the whole register: every anchored audit batch's root is recomputed from **all** its leaves in seq order, with
the count, and compared with `AuditAnchor.batchOf` (range, count, voided); and anomalies are listed: a role on chain
for a wallet no account is linked to (`unbound_role_grant`, §15 F1; the deployer is expected), an event on a record
contract that no POTVMS anchor sent (`unanchored_event`; the permissionless `AccessExpired` is expected), a sender other
than the anchor's expected one (`sender_mismatch`), an event for another space than the tenancy's
(`space_key_mismatch`, §12 F3), and anchors confirmed on chain that POTVMS could not apply (`unapplied_anchor`).

`run()` writes `integrity_checks` (`status`: `clean`, `pending`, `mismatch`, or `error` when the chain half could not
run) and audits `chain.integrity.check`. `report_json` holds record types, ids, keys, fixed codes, status names and
field NAMES only, never a value. When the node cannot be reached, the database half still runs and a mismatch it finds
is still a mismatch.

**`integrity-check` job** (`php bin/cron.php integrity-check`): at most once a day (20 h after the last scheduled run),
one hour after a run that could not read the chain (TC35), or at once with `INTEGRITY_FORCE=1`.

## 4. The admin panel (`/admin/chain/integrity`, platform admin)

- `GET /admin/chain/integrity`: the focal answer, counts, the last seven runs, the last whole-register run's batch and
  anomaly findings, and every record with a commitment, recomputed live from the register (no chain call), what needs a
  person first. Records not on chain yet are "Awaiting anchor"; those whose only attempts failed are "Not anchored".
- `GET /admin/chain/integrity/{type}/{id}`: one record against the chain: the key, the anchored and recomputed
  commitments, what the chain holds, the findings, the **field-level diff with the committed and current values**
  (advisory: the proof is the hash; values appear only here; the audit entry `chain.integrity.inspect` has the field
  names) and every anchor of the record.
- `POST /admin/chain/integrity/run`: the full check now (trigger `manual`).
- **Demo mode only** (`APP_ENV=local` and `CHAIN_DEMO_MODE`, `ChainMode::demoMode()`; otherwise 404):
  `POST …/tenancy/{id}/tamper` moves an anchored tenancy's `start_date` back 90 days with a raw SQL UPDATE
  (`ChainDemoTamperRepository`, used by `TamperSimulationService` only) and runs a targeted check (trigger `demo`);
  `POST …/tenancy/{id}/restore` puts the value back from the anchored snapshot. Both are audited
  (`chain.demo.tamper`, `chain.demo.restore`) with the field name, never a value (TC30). With
  `Accept: application/json` both answer JSON to the live panel's script (§7.1).
- Stage 7 redesigned both pages around the live tamper-detection panel, and added its live check
  `GET …/{type}/{id}/check`: §7.1.

## 5. Audit proofs (`ProofService`, TC33)

`GET /chain/proofs/audit/{id}` (the platform admin and oversight auditors; JSON) and
`ProofService::forAuditEntry()`: the leaf recomputed from the audit row (never the stored one), the stored path, each
recomputation step (level, node, sibling, side, parent; promoted odd nodes included), the batch root and range, the
anchoring transaction and block, and `AuditAnchor.verifyEntry(leaf, proof, root)`'s answer. `prove()` and
`verifyOnChain()` are the pure halves for the Merkle visualiser. An entry edited after batching, or a tampered path,
fails both locally and on chain; a voided root fails on chain. The visualiser page itself is
`GET /audit/proofs/{id}` (§7.2).

## 6. Known limits

- The anchor-chain job orders one record key's Path B writes by `created_at` (one-second resolution) and then the
  random id, so two anchors made in the same second have no reliable order. Certificates avoid depending on it
  (section 1); other modules should know it.
- A revoke that supersedes an unsent issue can race with the anchor-chain job sending that issue at the same moment;
  the transaction would then land without its anchor and the checker reports it as `unanchored_event`.
- The live panel list compares with the anchors only; the chain half runs in the full check and on a record's page.

## 7. Stage 7: the live tamper-detection panel and the Merkle visualiser (module "integrity-viz")

Two of the prompt's visual features, built on the services above (nothing here changes what is checked or proven).
Styles: `chain.css` §5c (`iv-*`, `mv-*`); scripts: `public/assets/js/chain/integrity-live.js` and `merkle-viz.js`,
linked by their pages only. Every page reads fully without JavaScript; motion respects `prefers-reduced-motion`. The
gallery shows the panel in each state at `/_design?only=integrity`.

### 7.1 Live tamper-detection panel (feature 2; TC30)

- **The panel** (`chain/integrity/_panel.php`, `IntegrityPanelService::panel()`): one record against the chain, as a
  verdict. *Matches*: a green shield, "Verified against block N", and the commitment three ways (recomputed from the
  register now, anchored in block N, held on chain now, read at the head block), each 32-byte hash in eight groups of
  eight so a person can compare them by eye, joined by "=" or "≠". *Tampered*: a red panel, the recomputed hash in
  red with "≠", and "What changed": each field with its value at anchor time (the encrypted snapshot, dated) against
  the register now; values for the platform administrator only, withheld for an investigative record; advisory, the
  proof is the hash. *Awaiting anchor*: gold, the newer version on its way. *Not anchored*: neutral. It runs in its
  own scope, so any admin page can include it.
- **Live** (the record page, `/admin/chain/integrity/{type}/{id}`): the page polls
  `GET /admin/chain/integrity/{type}/{id}/check` every 3 s while the tab is visible (JSON: state, a 24-hex fingerprint,
  both hashes, finding codes and field NAMES; never a value; register side only, so a poll is quick while the node is
  down; not audited per poll). When the fingerprint changes (the demo control, or an UPDATE typed in a SQL console),
  it fetches `?panel=1` (the panel's HTML in JSON, audited as `chain.integrity.inspect`, view `page`) and swaps the
  panel in place; a short log under it says what the check saw ("Tamper detected: the register now hashes to …, not
  to … anchored in block N. Changed: start_date."). It pauses on request, after 20 minutes and after three failed
  checks.
- **Demo mode** (`ChainMode::demoMode()`): "Simulate tampering" and "Restore the anchored value" sit in the panel's
  foot. The script sends them with `Accept: application/json` (`{ok, action, field, days, check, message}`; a refusal
  is `422 {ok: false, message}`) and runs the check at once, so the panel turns red within about a second and green
  again after the restore; without JavaScript they are the plain forms of §4.
- **The integrity page** (`/admin/chain/integrity`) leads with an ink verdict panel: the register recomputed just now
  and what the latest full run found. Findings only a run with the chain can re-check (a certificate's or tenancy's
  status on chain, the commitment or keys the chain holds, batches, anomalies) keep the verdict red ("The last full
  check found N problems with the chain") until the next full run; a record the run found altered in the register and
  that matches again now is said so. Then every anchored record as one square, grouped by type (`Chart::waffle`;
  a red cross is a tampered record; each type opens the list filtered by `?type=`), the latest full check's findings
  and the recent runs, and the list. In demo mode a spotlight opens the live demonstration on a tenancy (one the demo
  already tampered with first, so it can be restored).
- **Embedded** (`IntegrityPanelService::embed()`, mode `embed`): on a property's review page and a certificate's
  request page, the register against the anchored commitment without a chain call, with "Open the live comparison with
  the chain". Nothing while the layer is off or the record was never anchored; audited only when it shows values.

### 7.2 Merkle visualiser (feature 4; TC33)

- **`GET /audit/proofs/{id}`** (`MerkleVisualiserService::page()`, guard `proof.view`: the platform admin and
  oversight auditors; audited `chain.proof.view` with view `visualiser` and the state). The verdict: *proven* (the
  path leads to the root anchored in block N, with `AuditAnchor.verifyEntry`'s answer), *awaiting its anchor*, *not
  batched yet*, *altered after batching*, *the stored proof does not verify*, or *the chain does not accept the root*.
  With the layer off it says the root was checked in POTVMS only.
- **The tree** (`MerklePathLayout`, `chain/proofs/_tree.php`): the root on top, the leaf at the bottom, the recomputed
  node of each level on a spine with its sibling beside it (each sibling says which entries of the batch it stands
  for), a promoted node "carried up unchanged". Percent x and pixel y, so it reads at 320 px and on a wide screen alike.
  The steps in words beside it, the entry as it is hashed (every column in canonical order; internal identifiers are
  part of the hash and never shown, as on the audit log), and its place in the batch.
- **Recomputed in the browser** (`merkle-viz.js`): the page hands the script the entry as its RCS-1 record, the stored
  path, the position and the anchored root. The script hashes the entry with the vendored keccak and `canonical.js`,
  then climbs level by level with `merkle.js` (sorted pairs), filling in each node and step, and ends with a green tick
  when its root equals the anchored one. "Tamper with this entry" flips one character (the last digit of
  `created_at`'s seconds) in the browser only, marks it in the entry, and the same recomputation turns red all the way
  up. A link ending in `#tamper` opens it tampered.
- **The audit log** shows, while the layer is on, a "Proof" link under each entry's time: anchored, "Proof ·
  anchoring" (batched, root not confirmed) or "Awaiting batch" (`AuditProofIndex`; `IntegrityRepository::proofStatesOf`).

### 7.3 Tests

`tests/Feature/Chain/integrity/IntegrityLivePanelTest.php` (the live check's shape, audit and role boundaries, the
demo JSON, the verdict, the type filter, the embeds, chain off), `MerkleVisualiserTest.php` (roles, the page's data and
that it recomputes to the anchored root in PHP, the pending, awaiting and altered states, chain off, the audit log's
links), `tests/Unit/Chain/MerklePathLayoutTest.php` (every leaf of every Merkle fixture: the tree fragment covers the
whole batch exactly once) and `tests/js/merkle-viz.test.mjs` (the step function reproduces each fixture tree's root
from the entry itself; one changed character makes the proof fail; it runs as a plain script tag).

Evidence for the dissertation (Chapter 5, the tamper-detection demonstration): `docs/evidence/integrity-viz/`, captured
in a real browser on the development chain: the record verified, turned red by "Simulate tampering" (with the live
log), and green again after "Restore"; a Merkle proof recomputed in the browser, and the same proof failing with one
character of the entry changed; and the integrity page's verdict.
