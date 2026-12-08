# Defence demo script: the blockchain integrity layer (about 10 minutes)

This is the script for showing the examiners the blockchain integrity layer: what to open, what to click and what to
say, scene by scene, with a clock. Each scene proves one of TC29 to TC35 live instead of asserting it. The binding
design is `docs/CHAIN-ARCHITECTURE.md`, the automated proof of the same steps is `docs/CHAIN-E2E.md`, and MetaMask is
`docs/METAMASK-SETUP.md`.

**The one sentence to keep coming back to:** the chain holds commitments, never content. That makes a record
*tamper-evident*: an edit is detected. It does not make it *tamper-proof*: an edit is still possible.

## 0. Preparation (the day before, and 15 minutes before)

### The day before

1. Do one full rehearsal with the exact machine, browser and MetaMask profile you will use.
2. `admin@potvms.test` and `supervisor@zrp.test` must pass a second factor (TOTP). Sign in as each once, enrol the
   authenticator app, and keep the phone at hand. `php bin/demo-reset.php --db --yes` reseeds the database and wipes
   these enrolments. So: after the last rehearsal and after any `php bin/chain-e2e.php` run, **run
   `php bin/demo-reset.php --db --yes` once, then enrol both accounts**, and use nothing but the demo script
   afterwards. This rebuild is required: rehearsals and the end-to-end run leave records behind (extra tenancies on
   Tendai's dashboard, extra anchors in the cost figure, extra integrity runs) that only it removes. On the day,
   plain `php bin/demo-reset.php` keeps the database and the enrolments and replaces only the chain.
3. MetaMask (`docs/METAMASK-SETUP.md`): use a separate browser profile holding only the ten public demo accounts,
   the network "POTVMS development chain" (`http://127.0.0.1:8545`, chain id 1337), and each account renamed after
   its role. This script uses accounts **1** (council), **2** (Landlord A), **4** (Tenant A) and **8** (ZRP
   supervisor).
4. Prepare one browser profile or private window per role, so that no sign-in replaces another: admin, landlord,
   tenant, council, supervisor. The public verify page needs one extra private window with nobody signed in.

### 15 minutes before

Terminal 1 is for commands; keep it large and readable. Git Bash (PowerShell: `$env:POTVMS_ENV_FILE = '…'`):

```
export POTVMS_ENV_FILE=C:/tmp/env-chain.php     # the chain overlay: CHAIN_ENABLED, CHAIN_DEMO_MODE, MAIL_DRIVER log (CHAIN-E2E §3)
php bin/demo-reset.php                          # about 2 min: a new chain, the demo register seeded, bridge + indexer up, integrity CLEAN
```

This keeps the database the day-before `--db --yes` rebuilt (§0 step 2). If anything but the demo script touched it
since (a rehearsal, `php bin/chain-e2e.php`, manual testing), run `php bin/demo-reset.php --db --yes` instead and
enrol the two second factors again: otherwise leftover records are on screen. On the development laptop the reset
takes about two minutes (the chain step alone about 100 seconds), and up to three on a slower machine; `--db` adds
the migration and seeding.

It ends with **"POTVMS demo is READY"**. That summary shows the chain, the anchors (all applied), today's integrity
run, the pages and the accounts with their wallet numbers. Then:

```
php -S localhost:8000 -t public public/index.php   # terminal 2 (same POTVMS_ENV_FILE)
php bin/worker.php                                  # terminal 3 (same POTVMS_ENV_FILE): applies chain events, sends anchors
```

In MetaMask, for accounts 1, 2, 4 and 8: **Settings → Advanced → Clear activity tab data**. `demo-reset` made a NEW
chain, and a stale nonce is the most common reason a live transaction "does nothing".

**Pre-stage the property (about 2 minutes, before the audience arrives):**
1. Sign in as `landlord@kopje.test` → **Properties → Register a property**: stand `STAND 100 DEMO`, any address in
   Harare, single occupancy. On the property page choose **Anchor on chain** and sign with MetaMask account 2.
2. Sign in as `council@hararecity.test` → **Council** (`/council`) → the property → **Endorse on chain** → sign with
   account 1.
3. Wait until both pages say the step is confirmed. The worker applies it, and the property shows *Endorsed*.

Open these tabs, signed in and in this order: tenant `/tenant/certificates` (POR-2026-DEMO01), admin
`/admin/chain/integrity`, admin `/audit`, admin `/admin/chain/explorer`, admin `/admin/chain/network`, supervisor
`/zrp/review` (IA-2026-DEMO01), and the landlord `/landlord/tenancies/new`.

Last checks: `php bin/chain-demo.php status` shows the node reachable, lag 0 and every anchor confirmed.
`/admin/chain` says **Healthy**.

## 1. The clock

| Time | Scene | Proves |
|---|---|---|
| 0:00 | Opening | The claim, and its limit |
| 0:45 | 1. A tenancy needs both parties | TC29 |
| 3:00 | 2. The provenance timeline | Chain of custody, readable |
| 4:00 | 3. Simulate tampering, then restore | TC30 |
| 5:15 | 4. The Merkle visualiser | TC33 |
| 6:05 | 5. Block explorer and chain health | Cost and operations |
| 6:50 | 6. The attestation network | The register as a web of attestations |
| 7:20 | 7. ZRP: a supervisor cannot approve their own request | TC32 |
| 8:30 | 8. Kill the chain, keep working, recover | TC35 |
| 9:20 | 9. Verify a certificate without trusting POTVMS | TC31 (and TC34) |
| 10:00 | Close | Limitations, stated plainly |

## 2. The scenes

### Opening (0:00 to 0:45): no clicks

**Say:** "An affidavit is a document nobody can check once it is signed. POTVMS replaced it with a certificate
anyone can verify. But that still leaves one party the examiners should not have to trust: us, the operators of
the database. This layer writes a fingerprint of every consequential record to a blockchain, never the record
itself. No name, ID number or address goes on chain, because the Data Protection Act gives people a right to
correction that an immutable ledger cannot honour. What it buys is detection: if anyone, including me, edits a
record behind the system's back, it shows."

### Scene 1 (0:45 to 3:00): a tenancy needs both parties (TC29)

1. **Landlord tab** (`landlord@kopje.test`, MetaMask account 2): **Tenancies → New tenancy**. Property:
   `STAND 100 DEMO`. Identify the tenant by reference `TV-TEND-AI01` (Tendai). Start today, end in 11 months.
   **Create and send invitation**.
2. On the tenancy page choose **Propose on chain**, and **Sign in your wallet** in MetaMask. Point at the
   **Transaction Lifecycle Indicator**: *sign → submitted → pending → confirmed*, with the block number appearing.
   **Say:** "The landlord has proposed. Look at the status: *awaiting tenant confirmation*. On its own, a proposal
   activates nothing."
3. **Tenant tab** (`tendai@potvms.test`, MetaMask account **4**): **Tenancies** → the invitation → **Confirm on
   chain** → sign.
   **Say:** "The contract accepts this confirmation only from the wallet the landlord named, and only for the exact
   proposal Tendai was shown: the digest of the property, the dates and the parties is part of what she signs."
4. Wait for the last step, **Confirmed: Recorded in POTVMS** ("Done. The chain holds this, and POTVMS has recorded
   it."). The status turns **Active** only when the worker has applied the confirmed event.
   **Say:** "POTVMS never activates a tenancy on the strength of a transaction hash. It waits for the mined event.
   A landlord acting alone cannot create a residence record, and neither can a tenant. That is the affidavit
   problem, closed by code instead of by policy."

**Optional, for a sceptical examiner (30 s):** another tenant's wallet cannot confirm it. In terminal 1, with the
tenancy id from the tenant's address bar:

```
node contracts/scripts/wallet-sim.js sign --app=http://localhost:8000 --as=tendai@potvms.test --page=/tenant/tenancies/<id> --signer=5 --force --no-post
```

The preflight already decodes the contract's refusal, and `--force` sends the transaction anyway: the chain reverts
it (`NotTenancyTenant`) and nothing changes. Run this **before** step 3; after it, the tenancy is already active.

### Scene 2 (3:00 to 4:00): the provenance timeline

**Tenant tab** → **Certificates** → `POR-2026-DEMO01` (`/tenant/certificates/{id}`). Scroll to the timeline:

- *Property anchored* (Landlord A), *Council endorsed* (Harare City Council);
- *Tenancy proposed*, *Tenancy confirmed* (both parties);
- *Certificate issued* (POTVMS);
- *Integrity verified* (the latest check).

Open one node: it shows the transaction hash, the block, the gas used and the exact commitment written.

**Say:** "This is the chain of custody of one certificate, read from the chain's events. Every node is a
transaction a different party signed. The label *Demo re-enactment* is deliberate: the demo register was
re-enacted with Ganache's published test keys, so the timeline says so instead of pretending those signatures
belong to real people." The tenancy from Scene 1 has the same timeline, *Imported* or *Demo re-enactment*
excepted: its property, proposal and confirmation happened live.

### Scene 3 (4:00 to 5:15): simulate tampering, then restore (TC30)

1. **Admin tab** → **Integrity** (`/admin/chain/integrity`) → **Open the live demonstration**. The record page
   (`/admin/chain/integrity/tenancy/{id}`) is green: the stored commitment and the one recomputed from the row now
   agree with the chain, verified against a named block, with the hash in monospace.
2. Click **Simulate tampering**.
   **Say:** "This runs one raw SQL UPDATE, as someone with database access could: it moves the tenancy's start
   date back 90 days, bypassing every service, guard and audit hook."
   The panel turns **red**: *Tampered*, with the field-level diff showing `start_date`, the committed value, the
   current value, and when the commitment was anchored.
   **Say:** "The chain never changed. The register did, and the fingerprint no longer matches. The diff is
   advisory; the proof is the hash."
3. Click **Restore the anchored value**: green again.
4. Mention the heartbeat: **Chain health** (`/admin/chain`) shows the nightly integrity check as a calendar
   (green clean, amber pending, red mismatch). "It is a permanent, visible claim that the register has not been
   quietly edited."

(Demo mode only: `APP_ENV=local` and `CHAIN_DEMO_MODE`. Both actions are audited as `chain.demo.tamper` and
`chain.demo.restore`.)

### Scene 4 (5:15 to 6:05): the Merkle visualiser (TC33)

**Admin tab** → **Audit log** (`/audit`) → any entry older than a few minutes, whose **Proof** mark is anchored
(new entries wait for the next batch, built every 5 minutes) → the audit entry proof page (`/audit/proofs/{id}`).
Click **Recompute step by step**: leaf, hash with its sibling, the next level, and the root, which matches the
root anchored in block *n*: a green tick. Then **Tamper with this entry** (in the browser only): the recomputed
root no longer matches.

**Say:** "Anchoring every audit row would be absurdly expensive, so the rows are batched and only the batch's
Merkle root goes on chain. An administrator can still edit or delete an audit row. They cannot do it without
breaking this proof against a root already written to a chain they do not control. Tampering becomes detectable,
and that is the honest claim."

### Scene 5 (6:05 to 6:50): block explorer and chain health

**Block explorer** (`/admin/chain/explorer`): the latest blocks, each expandable. Find Scene 1's confirmation. The
decoded sentence reads *Tenant A confirmed tenancy …*, not a bare hex address. Paste its transaction hash into the
search box to show search by hash, block, address or record hash.

**Chain health** (`/admin/chain`): block height, indexer lag, pending anchors, gas per anchor type, transactions per
hour, and **Indicative cost**: the gas of the whole demo register at a stated gas price and ETH price.
**Say:** "That figure answers the feasibility question in Chapter 1.8. It is indicative, and the assumptions are on
the page."

### Scene 6 (6:50 to 7:20): the attestation network

**Attestation network** (`/admin/chain/network`): institutions, properties, landlords and tenants as nodes, and
on-chain attestations as edges. Press **Replay the growth**, or drag the date scrubber, to watch the register grow.
Click a node: it opens that record's provenance.
**Say:** "One picture of a centralised but auditable register: every line is an attestation someone signed."

### Scene 7 (7:20 to 8:30): ZRP, a supervisor cannot approve their own request (TC32)

1. **Supervisor tab** (`supervisor@zrp.test`, MetaMask account **8**) → **Pending requests** (`/zrp/review`) →
   `IA-2026-DEMO01` (the officer submitted it and signed it on chain) → **Approve**, with a narrowed scope. The
   decision is prepared and offered for signature on `/zrp/review/{id}`. Do not sign yet.
2. **Terminal 1**: the requesting officer's own wallet (account 7) tries to send exactly that decision:
   ```
   node contracts/scripts/wallet-sim.js sign --app=http://localhost:8000 --as=supervisor@zrp.test --page=/zrp/review/<id> --signer=7 --force --no-post
   ```
   The preflight decodes `SelfDecision`. Sent anyway (`--force`), the chain reverts it with `SelfDecision`.
   **Say:** "Separation of duties twice: POTVMS refuses the officer the review page (403), and the contract reverts
   if the signer is the requesting officer, whoever holds that wallet. It is the chain's rule, not a policy class."
3. Back in the supervisor tab, **Sign in your wallet** (account 8) → confirmed. Open the **Grant monitor**
   (`/zrp/monitor`): the grant as a card with a live countdown ring to its on-chain expiry, and the scope as a bitmask
   badge. "When the ring reaches zero the contract stops returning true: no background job is needed to enforce
   expiry."

### Scene 8 (8:30 to 9:20): kill the chain, keep working, recover (TC35)

1. **Terminal 1:** `php bin/chain-demo.php chain-down`. This stops Ganache only; the bridge and the indexer keep
   running and see the outage.
2. Within seconds every page shows the banner **Chain unreachable**. **Say:** "A verification system that stops
   when a node goes down is worse than one with no chain at all."
3. Keep working. As the admin, approve a pending certificate request (**Certificate requests**, `/admin/verification-requests`). It is issued in
   POTVMS at once, and its anchor waits (*queued*, backing off). The public verify page for it gives the register's
   answer and says **On-chain check unavailable**. ZRP case data is withheld: that gate fails closed.
4. **Terminal 1:** `php bin/chain-demo.php up --persist`. The SAME chain comes back: same genesis, same blocks.
   Within a worker pass or two the queued anchor goes out, the indexer confirms it, and the banner clears. MetaMask
   needs no reset, because this is the same chain.

### Scene 9 (9:20 to 10:00): verify a certificate without trusting POTVMS (TC31)

1. **Tenant tab**, POR-2026-DEMO01: copy the verification link and open it in the **private window** (nobody
   signed in). The page shows validity and no personal data. Below it is **On-chain proof**: the chain's answer,
   the anchoring block and transaction, *Two-party attested*, and **Check it yourself**.
2. Copy the `curl` line from **Check it yourself** into terminal 1. It is one raw `eth_call` of
   `CertificateRegistry.verify(keccak256("potvms:certificate:" + code))`: no session, no wallet, no POTVMS server.
   The first 32-byte word of the answer is the status: `…01` means VALID (2 EXPIRED, 3 REVOKED), followed by
   issuedAt, expiresAt and the anchoring block.
   **Say:** "A bank officer who does not trust our website can ask the contract directly, with the code printed on
   the certificate."
3. (TC34, if asked:) a revoked certificate answers `…03` at once. As the admin, revoke a certificate and run its own
   curl line. Expiry is computed from the block time at the moment of the call; no transaction is needed. Time
   travel (`evm_increaseTime`) proves that, but only from the command line (never from a page: the guard refuses
   it to wallets and web pages), and it moves this chain's clock forward for good. Leave it for after the defence,
   then run `php bin/demo-reset.php`.

### Close (10:00 to 10:20)

**Say:** "Three limits, stated plainly.
- This runs on a development chain with published keys, so it demonstrates the mechanism, not a production trust
  model. A real deployment needs a permissioned consortium chain (the council, ZIMRA, ZRP and banks as validators)
  or a public chain with costed gas.
- The claim is tamper-evident, not tamper-proof.
- Two-party means two distinct wallets the platform enrolled. That protects against a lone landlord or tenant, not
  against the operator."

## 3. When something misbehaves

### MetaMask

| Symptom | Fix, in order |
|---|---|
| The transaction stays pending, or "nonce too high" | MetaMask **Settings → Advanced → Clear activity tab data** for that account, then **Try again** on the page. |
| "MetaMask is using 0x…; switch it to the wallet linked to your account" | Select the account the page names (Scene 1: account 2 for the landlord, 4 for the tenant; Scene 7: 8). |
| The pop-up never appears | Click the MetaMask icon: the request is waiting there. Otherwise reload the page; the prepared step is offered again. |
| MetaMask asks to add or switch the network | Approve it: chain 1337, `http://127.0.0.1:8545`. |
| "The contract refused this (…)" before MetaMask opens | That is the preflight doing its job; read the reason out. For a step that should work, the usual cause is that the previous step is not applied yet: check that the worker is running. |

### Fallback A: wallet-sim instead of MetaMask (keeps the demo live)

`contracts/scripts/wallet-sim.js` signs exactly the step the page offers, with the demo account's published key. It
uses the same `wallet.js`, the same guard and the same post-back, and the page's indicator moves as if MetaMask had
signed (`docs/CHAIN-E2E.md` §2.1). Take the id from the address bar:

```
node contracts/scripts/wallet-sim.js sign --app=http://localhost:8000 --as=landlord@kopje.test   --page=/landlord/tenancies/<id>
node contracts/scripts/wallet-sim.js sign --app=http://localhost:8000 --as=tendai@potvms.test    --page=/tenant/tenancies/<id>
node contracts/scripts/wallet-sim.js sign --app=http://localhost:8000 --as=council@hararecity.test --page=/council/properties/<id>
node contracts/scripts/wallet-sim.js sign --app=http://localhost:8000 --as=supervisor@zrp.test   --page=/zrp/review/<id>
```

**Say:** "Same code path, same contract, same checks; the key is held by a script instead of a browser extension.
The extension is a user-interface convenience, not part of the trust argument."

### Fallback B: no wallet at all

Every chain step has **Sign without MetaMask**, the no-JavaScript path. It shows the exact `to` and `data` to send
from any wallet, and a field to paste the transaction hash. POTVMS then checks with the node that the hash really is
that call from the linked wallet.

### Fallback C: the chain is in a bad state

`php bin/demo-reset.php` takes about two minutes (the chain step alone about 100 seconds; up to three minutes on a
slower machine). Talk through the architecture while it runs (the fourth tier,
commitments not content, the two signing paths). Then clear MetaMask's activity data again. If a reset is
interrupted (Ctrl+C, a closed window), `php bin/demo-reset.php --resume` continues where it stopped.

### Fallback D: the laptop's local setup fails

`docker compose --profile chain up --build` (`docs/setup-docker.md`) runs the whole stack with the chain layer in
about a minute and a half once the images are built. The app is on `http://localhost:8000` and MetaMask on
`http://127.0.0.1:8545`. The public verify link is in `docker compose logs app`.

## 4. After the demo

- `php bin/chain-demo.php down` stops the chain, the bridge and the indexer. `php bin/demo-reset.php` gives a clean
  chain for the next run (`--db --yes` also resets the database).
- The records made live (the `STAND 100 DEMO` property, Tendai's second tenancy, the certificate issued during the
  outage) stay in the database. They are ordinary records made through the app.
