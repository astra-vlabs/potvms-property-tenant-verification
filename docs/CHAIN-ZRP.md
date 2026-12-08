# ZRP investigative access on chain

Scope: the chain-zrp module of the blockchain layer. It builds on `docs/CHAIN-ARCHITECTURE.md` (§5.6 the
`InvestigativeAccess` contract, §12 F1 digest-pinned decisions, §12 F5/F7 pause and officer rules, §16 the core
contracts). With `config('chain.enabled')` false nothing here runs and the ZRP module behaves exactly as before.

## 1. Who signs what

Every ZRP write is **Path A**: the person's own wallet signs it through MetaMask (`partials/chain-action.php`).

| Step | Signer | Contract call | When the request row changes |
|---|---|---|---|
| Request | the officer | `requestAccess(key, docketHash, scopeMask, expiresAt)` | never: the row is stored first, as today |
| Decision | a supervisor of the same institution | `decide(key, requestDigest, approved, narrowedScope, narrowedExpiry)` | only when ChainSyncService applies the **confirmed** anchor (`DecideAccessEffect`) |
| Extension | a supervisor | `extend(key, newExpiresAt)` | only when the confirmed anchor is applied (`ExtendAccessEffect`) |
| Revocation | a supervisor | `revoke(key)` | **at once** in POTVMS; the chain signature follows (`RevokeAccessEffect` then finds it done) |
| Expiry notice | anyone (Path B housekeeping) | `expire(key)` | `ExpireAccessEffect`: expires the row if the expiry job has not yet |

- `docketHash` is the request's salted RCS-1 commitment (`zrp_request` schema v2: id, reference, officer,
  institution, docket, lawful purpose, requested scope, requested expiry, and since the second review the
  **subjects**, each `national_id:<normalised>` or `passport:<normalised>`; CHAIN-ARCHITECTURE.md §18.1). The docket
  number, the purpose and the subjects never leave MySQL: they are only inside the salted hash. The calldata and
  the audit context carry only the key, the commitment, scope bits and times.
- So the officer's signature, and the supervisor's decision that pins the request digest, cover **who** the grant
  is about, not only what it is for.
- The decision pins the request digest `keccak256(abi.encode(officer, docketHash, scopeMask, expiresAt))` computed
  from POTVMS's own row (§12 F1), so a supervisor approves exactly the request they reviewed.
- A decision's written reason and an extension's note are not on chain. They wait, encrypted, in
  `investigative_chain_steps` (migration 176) until the effect applies the confirmed step.
- A grant never runs longer than the contract's 30 days: `maxAccessDays()` is capped at 30 while the layer is on.

**Why a revocation does not wait for the chain.** Revoking only removes access. Investigative access needs both
POTVMS and the chain to say yes (§3), so POTVMS saying no is already enough to stop every release; the on-chain
revocation makes the public record match. A decision or an extension creates or widens access, so it waits for the
chain (the TC29 rule: never on a posted hash, never on a reverted transaction).

**Who a grant covers is fixed on chain (§18.1).** With the layer on, no one can be added to a grant: the officer's
"request subject" is refused (`zrp.subject.request` denied, `chain_subjects_fixed`) and a supervisor cannot approve
an addition that exists anyway (made before the layer was on, or by SQL); a denial still works. The contract has no
step that widens a grant's people, so another person needs a new request, signed and decided on chain. A pending or
denied addition stays part of the request as POTVMS holds it, so the gate withholds the case until the officer
submits a new request: a request that no longer recomputes to its commitment is never released.

**A request the chain does not hold** (the officer has no wallet yet, the chain was down) is kept in POTVMS as
pending. The officer can prepare the signature again from the request page
(`POST /zrp/requests/{id}/chain/request`). Such a request can be denied in POTVMS (a denial grants nothing) but
never approved: with the layer on, a grant exists only once the chain holds the request.

**A grant that ended in POTVMS but still runs on chain** (a case the officer closed, a revocation whose signature
was never sent) is flagged on the request page, and a supervisor can revoke it on chain
(`POST /zrp/requests/{id}/chain/revoke`).

## 2. Separation of duties, twice (TC32)

1. POTVMS: the `role:` middleware and `InvestigativeAccessGuard` refuse the officer; the CHECK constraint
   `chk_iar_not_self_decided` refuses the row even to raw SQL.
2. The chain: `decide`, `extend` and `revoke` revert with `SelfDecision` when `msg.sender` is the wallet that made the
   request, whoever holds that wallet now (the contract's Hardhat tests cover it, including a re-granted wallet).

Before offering a supervisor's step, `ZrpChainService` refuses it when the supervisor's linked wallet **is** the
requesting wallet (as the indexed `AccessRequested` event names it), then preflights the exact prepared call with
`eth_call` from the signer's wallet. A transaction the contract would revert is never offered; the refusal is
audited (`zrp.chain.refused`) and shown in plain words. `ZrpChainService::preflight(AnchorRequest)` is public so the
end-to-end stage can assert the real contract's answer. Even a confirmed self-decision could not be applied: the
effect runs the guard as the signer (`forbidden`), and the CHECK constraint stands behind it.

Tests: `tests/Feature/Chain/zrp/ZrpChainSeparationOfDutiesTest.php`.

## 3. Gating: the chain's say before case data is released

`InvestigativeCaseService::viewCase` keeps its own checks (the officer's own, approved, open, unexpired grant). With
the layer on, `ZrpChainGate` then asks `InvestigativeAccess.isAccessActive(key, requiredScope)` live, with the scope
bits POTVMS is about to show:

- `true`: the case is shown; every `zrp.access.view` entry carries `chain_verified: true`;
- `false`: withheld (HTTP 403), even though POTVMS says approved. A best-effort second read (`paused`, `statusOf`,
  `grantOf`) says why: `not_on_chain`, `pending`, `denied`, `revoked`, `expired`, `paused`, `officer_inactive`, `scope`;
- no answer (node down, RPC error, no deployment): withheld too, reason `unreachable`.

After a `true`, the gate also checks **who** the grant covers (§18.1): the request's confirmed `requestAccess`
anchor on the running chain instance must hold the grant's `docketHash` as read live (`grantOf`), and the request
as stored now, its subjects included, must recompute to it with that anchor's salt. Otherwise nothing is shown:
`record_changed` (a subject added, removed or repointed since the officer signed, by the app or by SQL), or
`subjects_unpinned` (a request committed under schema v1, before subjects were pinned). Only the subject rows that
commitment covers are ever released, each resolved from its committed identifier (never from the stored lookup
hash alone), and only those views carry `chain_verified: true`.

Every refusal is audited as `zrp.access.denied_by_chain` (reason, record key, the scope bits asked for, the chain
status; never personal data) and shown on `zrp/cases/withheld.php` without any subject data.

**Why this fails closed while certificates degrade open.** A certificate check tells a verifier yes or no about a
document its holder chose to show them; refusing to answer would hurt the tenant it serves, and POTVMS's own
answer stays correct and audited. Releasing investigative data discloses a person's identity and address to the
police without their knowledge: a wrong release cannot be taken back, a withheld one is only a delay. So access
needs both POTVMS and the chain to say yes, and either one saying no, or not answering, is enough to withhold it.

## 4. Effects (ChainEffects::ZRP)

| Action | Effect | Idempotent | Conflict (`state_conflict`, never retried) |
|---|---|---|---|
| `decide_access` | `DecideAccessEffect` → `applyChainDecision` | a request already showing that decision | POTVMS decided the other way; `record_changed` when the request (its subjects included) no longer recomputes to the commitment the decision pinned |
| `extend_access` | `ExtendAccessEffect` → `applyChainExtension` | an extension already approved, or an expiry already that late | the extension was denied, or the grant ended in POTVMS |
| `revoke_access` | `RevokeAccessEffect` → `applyChainRevocation` | a grant already revoked, expired or closed | a request that was never approved |
| `expire_access` | `ExpireAccessEffect` → `applyChainExpiry` | a grant already expired or ended | POTVMS's expiry is still ahead |

`request_access` has no effect (it changes no row) and is simply marked applied. Each effect reads what the chain did
from the event (`scopeMask`, `expiresAt`, `approved`), never from the browser, and changes the row through
`InvestigativeAccessService` as the anchor's signer: its guard and its audit entry (`signed_on_chain: true`, the
anchor id, transaction and block). The demo seed re-enacts history MySQL already holds; those anchors apply as
"unchanged".

## 5. Pages and markup

- **Request page** (`/zrp/requests/{id}`, officer and supervisors): the viewer's own step to sign
  (`zrp/partials/chain_step.php`), then the on-chain record (`zrp/partials/chain_record.php`): state, where POTVMS
  and the chain disagree, request key, scope bitmask, chain expiry, wallets, blocks and the on-chain steps.
- **Review page**: the prepared decision to sign above the request, the forms folded under "Change your decision",
  the record below them. An approval of a request the chain does not hold is explained before it is tried.
- **Grants page**: "Awaiting your signature" (the supervisor's unsent steps) and a chain strip on every grant card.
  The review queue shows the same strip, compact.
- **Withheld case page** (`zrp/cases/withheld.php`): the honest reason, the call POTVMS made, and why it fails closed.

The stage 7 grant monitor (live countdown ring) reads this markup contract; nothing else is needed from PHP:

```
[data-zrp-grant] (grant cards, review queue)   [data-zrp-chain] (the record on a request page)
  data-zrp-key      the request key (bytes32)
  data-zrp-state    not_on_chain | pending | active | suspended | denied | revoked | expired
  data-zrp-expires  unix seconds of the chain's expiry (empty when none)
  data-zrp-start    unix seconds of the decision's block (empty when none)
  data-zrp-now      the server's unix time at render
  data-zrp-scope    the scope bits (1 identity summary, 2 current residence, 4 tenancy history)
[data-zrp-ring]     an empty slot inside [data-zrp-grant] for the ring (hidden while empty)
```

The states come from the indexed anchors (`ZrpChainRecord`, pure), so pages never call the node. `suspended` is an
active grant whose officer's wallet no longer holds ZRP_OFFICER as the indexer last saw it (`chain_accounts`).

Styles: `public/assets/css/chain.css` §4 (`.zrp-chain`, `.zrp-mask`, `.zrp-chain-strip`, `.zrp-withheld`).

### 5.1 The grant monitor (stage 7, prompt feature 9)

`/zrp/monitor` (supervisors; linked from the dashboard, the grants page and the menu) shows every grant of the
supervisor's institution as the InvestigativeAccess contract answers for it (`ZrpGrantMonitorService`):

- **Live.** Each grant's state is `isAccessActive(key, its scope bits)`, read from the node at render (one `eth_call`
  per grant), and `statusOf(key)` when the answer is no. No job enforces an expiry: the contract stops answering true
  at `expiresAt`, so an expired grant greys out on its own ("No longer active on chain"). Grants that ended in the last
  14 days stay on the page, greyed out. A grant POTVMS still counts as active that the contract no longer confirms is
  flagged as a disagreement (no case data is released for it, ZrpChainGate).
- **Countdown ring.** The part of the grant's own window still open, from the decision's block to the expiry the
  chain holds (`GrantCountdown`, drawn as SVG attributes: `pathLength="100"`, the dash is the percentage left). Ink
  while it runs, the warning status (gold, with its glyph and label) within 72 hours, grey once lapsed.
  `public/assets/js/chain/zrp-monitor.js` ticks it down from the server's clock at render plus the time since load;
  at zero it greys the card and asks `GET /zrp/monitor/live?ids=…` (JSON `{checked_at, grants: [{id, active,
  status}]}`, audited `zrp.monitor.live`), which asks the contract again. Reduced motion: no easing on the arc.
  The same script draws a small ring into the grants page's `[data-zrp-ring]` slots (§5's markup contract).
- **The chain's clock.** When the chain's latest block runs more than two minutes ahead of this server (a
  development chain moved forward with `evm_increaseTime`), the countdowns run on the chain's clock and the page says
  so, since that is the clock the contract decides by.
- **Scope and people.** The scope as the bitmask badge (`partials/chain_mask.php`); who it covers as a count, with the
  subjects' display labels exactly as the request page shows them to a supervisor (never an identifier).
- **Every on-chain step** with its block, transaction and time (`ZrpChainRecord` history, the §4 rail).
- **Revoke.** `POST /zrp/monitor/{id}/revoke` (reason) is `InvestigativeAccessService::revoke`: access ends in POTVMS
  at once, and the on-chain revocation is prepared for the supervisor's own linked wallet (Path A) and signed on the
  card through `partials/chain-action.php`. Without a linked wallet the page says so and nothing is sent. A grant that
  ended in POTVMS but still runs on chain gets a one-click `POST /zrp/monitor/{id}/chain-revoke`
  (`prepareChainRevocation`). The guard refuses a supervisor's own request (the contract would revert
  `SelfDecision` too) and any other institution's grant.
- **Chain off:** an honest page ("POTVMS alone enforces your grants") that reads nothing from any chain; audited
  `zrp.monitor.view` with `chain: false`.

Tests: `tests/Feature/Chain/zrp/ZrpGrantMonitorTest.php`, `ZrpGrantMonitorOffTest.php`,
`tests/Unit/Chain/GrantCountdownTest.php`, `tests/js/network-zrp.test.mjs`. The design gallery shows every card state
at `/_design?only=zrp-monitor` (live, ending soon, signing a revocation, lapsed).

## 6. Audit actions

| Action | Subject | Context (no personal data) |
|---|---|---|
| `zrp.chain.prepare` | the request | step (request, decide, extend, revoke), anchor id, scope, expiry |
| `zrp.chain.refused` | the request | step, reason (an AnchorService code, a decoded contract error, `self_decision`, `not_on_chain`, `chain_unreachable`) |
| `zrp.access.denied_by_chain` | the request | reason, record key, required scope bits, chain status |
| `zrp.request.decide`, `zrp.extension.decide`, `zrp.request.revoke`, `zrp.request.expire` | the request | as without the chain, plus `signed_on_chain` / `announced_on_chain`, anchor id, tx, block |
| `zrp.monitor.view` | none | `chain` (on or off), grants shown, how many the contract confirms, whether the chain answered |
| `zrp.monitor.live` | none | how many grants were asked about, how many the contract confirms |

`chain.anchor.prepare` and `chain.anchor.apply` (core) record the anchors themselves.

## 7. Known limits

- **No per-grant admin emergency revoke.** The contract lets the platform admin revoke any grant (§12 F5), but POTVMS
  gives the admin no access to investigative records, and the bridge's allow-list keeps every ZRP write except the
  permissionless `expire` off Path B.
  The protective emergency path that exists is `pause`: `isAccessActive` fails closed for every grant at once, and
  this gate then withholds all case data (reason `paused`). A per-grant admin revoke would need a new admin view of
  police grants, `InvestigativeAccess.revoke` on the bridge's `/call` allow-list and a Path B action in
  `ChainActions`; it is left as future work.
- Closing a case ends access in POTVMS only; the grant keeps running on chain until its expiry or a supervisor's
  on-chain revocation (flagged on the request page). No data is released meanwhile: POTVMS says no.
- The chain states on lists are the indexer's last word, not a live read; only the gate reads the node live.
