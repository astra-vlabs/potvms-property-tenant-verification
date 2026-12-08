# End-to-end chain runs (TC29–TC35 on a real chain)

This is how POTVMS's blockchain layer is run end to end: through the real app, the real development chain, the
bridge, the indexer and the worker, with every attestation signed by the acting demo account's own wallet. The
binding amendments that came out of it are in `docs/CHAIN-ARCHITECTURE.md` §17 (and §18 for the second security
review, whose fixes the `recommit` step and the `zrp` step exercise on the real chain). The module guides are
`docs/CHAIN-INTEGRITY.md` and `docs/CHAIN-ZRP.md`; MetaMask itself is in `docs/METAMASK-SETUP.md`.

## 1. What a run proves

| Step | What happens, as people do it | Proves |
|---|---|---|
| `binding` | verifier@cbz.test unlinks its wallet, then links it again by `personal_sign`. The bridge recovers the signer, then revokes and grants the role (Path B), and the grant carries the wallet's own signature. | §15 F1, §16.7 |
| `property` | landlord@kopje.test registers a NEW property and anchors it from their wallet. council@hararecity.test endorses it from the council's wallet (Path A). MySQL shows "endorsed" only after chain-sync. | §6 Path A, §2 C9 |
| `recommit` | The landlord corrects the endorsed property's address; the register resets its endorsement. The administrator re-commits the property from the review page with the deployer wallet, and the chain resets the endorsement too. A post-back of the council's mined endorsement hash to the administrator's step is refused (`tx_mismatch`) and the council's anchor keeps its transaction. The council then endorses the corrected details. | §18.2, §18.4 |
| `tenancy` | The landlord proposes a NEW tenancy for tendai@potvms.test. Another tenant's wallet sending her confirmation reverts (`NotTenancyTenant`). Tendai confirms from her own wallet. MySQL says "awaiting confirmation" after the post-back and after the indexer's confirmation, and "active" only once chain-sync has applied the event. | **TC29** |
| `certificate` | The tenant asks for a certificate and the admin approves it. The issue goes out through the anchor-chain job and the bridge (Path B). Anyone can then verify it: one raw `eth_call` of `verify(keccak256("potvms:certificate:" + token))` with no session, no wallet and no Origin; the public `/verify/{token}` page shows the same proof. | **TC31** |
| `tamper` | The tenancy's start date is moved back 90 days behind POTVMS's back (the demo control, or raw SQL in the sandbox). Its integrity page says "Tampered" and names `start_date`, and the integrity run reports a mismatch without the values. It matches again once restored. | **TC30** |
| `zrp` | officer@zrp.test requests access and signs it (the request's commitment, schema v2, pins its subject, §18.1). POTVMS refuses the officer the review (403). The officer's own wallet sending the decision the supervisor was offered is refused in the preflight, decoded as `SelfDecision`; sent anyway, the chain reverts it with `SelfDecision`. supervisor@zrp.test then signs, and the case data opens after a live `isAccessActive`. | **TC32** |
| `audit` | An audit entry in an anchored batch: `GET /chain/proofs/audit/{id}` recomputes the leaf from the row, and `AuditAnchor.verifyEntry` accepts the proof. A tampered leaf is refused. The oversight auditor can check it too. | **TC33** |
| `revoked` | The admin revokes the certificate (Path B); `verify()` says REVOKED. | **TC34** |
| `outage` | The chain stops. A property still registers, and its Path A step is prepared but cannot be sent. A certificate is still issued, and its anchor waits with back-off. Pages say "Chain unreachable" and "On-chain check unavailable", and the admin sees "queued". The SAME chain comes back: the queue drains, and the step prepared during the outage is signed. With `--reset`, a NEW chain instance follows and the register is recovered on it. | **TC35** |
| `expired` | The chain's clock is moved past the certificate's expiry with `evm_increaseTime`, from the command line through the guard; a wallet extension is refused `evm_*`. `verify()` says EXPIRED, and the public page shows the stricter answer. | **TC34** |

`expired` moves the chain's clock forward for good, so it always runs last. Afterwards the chain should be
thrown away (`php bin/chain-demo.php fresh`).

## 2. The pieces

### 2.1 `contracts/scripts/wallet-sim.js`: the MetaMask stand-in

wallet-sim does not re-implement the browser flow. It loads the real `public/assets/js/chain/wallet.js` into a
window-like realm, as the browser does, and drives wallet.js's own primitives: `connect`, `ensureChain`,
`preflight`, `sendTransaction`, `personalSign`, `postForm`, `getJson` and `describeError`. It gives them:
- **`window.ethereum`**: an EIP-1193 provider holding ONE development key.
  - It signs locally and sends `eth_sendRawTransaction`.
  - It answers `personal_sign`, and switches or adds chain 1337 only.
  - It forwards every other call to the node with a browser-extension `Origin`, so the dev-chain guard treats it
    exactly like MetaMask: `evm_*`, `personal_*` and node-side signing are refused to it.
- **`window.fetch`**: the POTVMS app, with the session cookie, and redirects not followed.

```
node contracts/scripts/wallet-sim.js accounts
node contracts/scripts/wallet-sim.js sign   --app=http://localhost:8000 --as=tendai@potvms.test --anchor=<anchor id>
node contracts/scripts/wallet-sim.js sign   --app=… --as=… --page=/tenant/tenancies/<id>
node contracts/scripts/wallet-sim.js sign   --json=<anchor JSON or seed-plan step> [--app=… --as=…]
node contracts/scripts/wallet-sim.js bind   --app=… --as=verifier@cbz.test [--account=6]
node contracts/scripts/wallet-sim.js unbind --app=… --as=…
```

**Where the step comes from:**
- `GET /chain/anchors/{id}`: its `offer` (§17.2);
- the record page's `[data-chain-action]` markup, which is exactly what wallet.js binds, with the contract's error
  texts;
- a saved anchor JSON, or a step of `storage/chain/seed-plan.json`.

**What `sign` does, like wallet.js:**
1. It checks that the offer's linked wallet is the key it holds.
2. It switches to chain 1337.
3. It preflights with `eth_call`. A revert is decoded and nothing is sent: exit 3.
4. It sends exactly `data` with value 0 and waits for the receipt. A mined revert is decoded by replaying the call
   on the block before: exit 4.
5. It posts the hash to `POST /chain/anchors/{id}/tx`. A refusal gives exit 5.

**Options:**
- `--wait=pending|confirmed|applied` polls the status after the post.
- `--signer=<0-9|0x…>` signs with another development account; TC32 uses it for the officer's key.
- `--force` sends despite a failed preflight.
- `--no-post` skips the post-back.
- `--rpc`, `--deployment` and `--session` point it at another chain, deployment file or session.

The output is one JSON object on stdout; progress goes to stderr.

**Security.** wallet-sim uses chain 1337 only. It refuses any other chain id, any offer for another chain, and any
signer that is not one of the ten published Ganache accounts (§10). It never writes a key anywhere. The keys come
from the public mnemonic in `contracts/scripts/dev-accounts.js`.

### 2.2 Signing in: `bin/chain-session.php`

```
php bin/chain-session.php --as=supervisor@zrp.test
{"cookie":"POTVMSSESSID","session":"…","csrf":"…","user_id":"…","role":"institution","institution_role":"supervisor"}
```

The run creates a REAL signed-in session in the app's own store (`storage/sessions`, the same store `php -S` and
Apache read). It uses the in-process sign-in of the snapshot tool (`bin/snapshot.php`) and
`FeatureTestCase::actingAs()`, persisted to that store. Every request made with the cookie then passes the whole
kernel, as a browser's would: throttle, CSRF (the printed token), auth, active account, role, and the record
guards.

**Why not the login form?** Two of the roles (platform_admin and institution.supervisor) must enrol a second
factor before their first sign-in (POTVMS.md §5.1, `config('mfa.required_roles')`). A password alone cannot drive them.

**Safeguards** (tightened by the second review, `docs/CHAIN-ARCHITECTURE.md` §18.8).
- The script runs only with `APP_ENV` `local` or `testing`, and only with the chain layer on against chain 1337.
  Any other environment (staging, a misconfigured server, a missing `APP_ENV`) is refused.
- It refuses an account that is not active.
- Every session it makes is audited as `auth.login` with `via: dev_tool`, so these sign-ins stand out in the audit
  trail. Besides that entry it writes only the session file.
- The environment picks the database, as for the app it will talk to: `POTVMS_ENV_FILE`, or `APP_ENV=testing`
  with `DB_TEST_NAME`.

### 2.3 One scenario, two drivers

The steps live in `tests/Support/ChainE2E/Scenario.php`. `Client.php` is the browser, the wallet and the worker,
and `Target.php` is the system it talks to. Two drivers run them:
- **`php bin/chain-e2e.php`** runs them against **your running development environment** (section 3).
- **`tests/Integration/Chain/ChainEndToEndTest.php`** runs them in a **private sandbox**
  (`tests/Support/ChainE2E/Sandbox.php`, section 4).

The scenario runs one worker pass at a time (`php bin/worker.php --once`), rather than leaving a worker running.
That is how it can look at MySQL between the indexer's confirmation and chain-sync (TC29).

## 3. Running it against the development app

The chain layer must be on for the app, the worker and the tools. `config/env.php` is never edited for this.
Instead, an overlay file adds to it, for the processes started with `POTVMS_ENV_FILE` pointing at the overlay:

```php
<?php // e.g. C:/tmp/env-chain.php (anywhere outside the repository)
return array_merge(require 'D:/MSU/potvms-property-tenant-verification/config/env.php', [
    'CHAIN_ENABLED' => true,
    'CHAIN_DEMO_MODE' => true,   // the "Simulate tampering" control (APP_ENV=local only)
    'MAIL_DRIVER' => 'log',      // nothing leaves the machine during the run
]);
```

To switch the layer on for good instead, set `'CHAIN_ENABLED' => true` in `config/env.php` itself, and
`'CHAIN_DEMO_MODE' => true` for the tamper control. `CHAIN_BRIDGE_SECRET` must already be set (32+ characters).

**Git Bash:**

```
export POTVMS_ENV_FILE=C:/tmp/env-chain.php
php database/migrate.php                              # 173–176 (chain apply state, tenancy intents, ZRP steps)
php bin/chain-demo.php fresh --persist                # a new chain, persisted, with the demo register on it
php bin/chain-demo.php bridge-up indexer-up           # the bridge and the following indexer
php -S localhost:8000 -t public public/index.php &    # the app (same environment)
php bin/chain-e2e.php --reset                         # every step, including the chain-reset recovery
php bin/chain-demo.php down                           # stop what chain-demo started; stop php -S too
```

**PowerShell:** set the variable with `$env:POTVMS_ENV_FILE = 'C:\tmp\env-chain.php'` instead.

`--steps=binding,property,…` runs a subset. A step uses what an earlier one made, so keep the order.
`--report=<file>` changes where the JSON report goes; the default is `e2e-report.json` in the chain state
directory (`storage/chain`, or a second instance's own: `docs/CHAIN-ARCHITECTURE.md` §19.2). The first
failed check stops the run and prints its evidence.

A run adds demo records to the database:
- properties `E2E-<run>`, `E2E-OUT-<run>` and `E2E-RST-<run>`;
- a tenancy for Tendai, certificates, and a ZRP request;
- a signature binding for verifier@cbz.test.

They are ordinary records, made through the app.

## 4. The Integration test (the sandbox)

`vendor/bin/phpunit tests/Integration/Chain/ChainEndToEndTest.php` builds everything privately and tears it down
again. It takes about 2 to 3 minutes, most of it seeding the demo register on chain.

**What it builds:**
- **A scratch database** `<DB_TEST_NAME>_chain`: created, migrated, seeded with the demo data, and **dropped** at
  the end.
- **The dev chain** (`bridge/scripts/dev-chain.js`) on a random port, persisted in a scratch directory.
- **The contracts**, deployed to a scratch `deployment.json`, with the demo register seeded on chain.
- **The bridge and a following indexer.** Their chain and database settings are in the process environment
  (`bridge/.env` and `indexer/.env` are never written).
- **The app under `php -S`**, with `APP_ENV=testing` and `CHAIN_ENABLED=1`. A `POTVMS_ENV_FILE` overlay holds the
  chain settings.

Nothing is put into PHPUnit's own environment, so the other tests keep running with the chain layer off. The
sandbox has no demo mode, so TC30 tampers with raw SQL, exactly what the test case describes.

It is skipped cleanly when a real chain cannot run: when `bridge/`, `contracts/` or `indexer/` has no
`node_modules`, when the contracts are not compiled, or when node is missing. `CHAIN_E2E=0` switches it off. Like
every Integration test, it must not run in parallel with other users of the test server.

The Node test of wallet-sim is `contracts/test/wallet-sim.test.js`, run by `npx hardhat test`. It uses a real
dev chain (the guard) with POTVMSRegistry deployed on it, and a stand-in app.

## 5. What the run found, and the fixes

**E1. On an idle development chain, "now" was minutes old.**

Ganache mines only when a transaction arrives. `eth_call` and `eth_estimateGas` run with the LATEST block's
timestamp as `block.timestamp`, and on an idle chain that block can be minutes old. That broke three things:
- **Certificate issues.** The bridge's preflight refused a certificate approved a moment ago with
  `InvalidValidity` (issuedAt later than block.timestamp). The anchor-chain job then failed it for good, so the
  certificate never reached the chain.
- **ZRP requests.** A 30-day ZRP expiry looked "more than 30 days out" in MetaMask's preflight.
- **Expiry.** An expired certificate still read VALID.

Two fixes:
1. The dev-chain guard now keeps the clock current. Before it forwards a simulation, it mines one empty block when
   the latest block is from an earlier second. A clock moved ahead with `evm_increaseTime` is left alone.
2. The anchor-chain job treats that refusal as "not yet": the anchor stays pending as `chain_clock_behind`, so a
   live chain's next block settles it.

Tests: `bridge/test/dev-chain.test.js` and `AnchorChainJobTest::testAnIssueAheadOfTheChainsClock…`.

**E2. A wallet without the page could not learn what to sign.**

`GET /chain/anchors/{id}` now carries an `offer` ({to, data, from, chain_id}), for the acting user only, while a
transaction may be sent (§17.2). Test: `AnchorLifecycleTest::testTheActorsStatusOffers…`.

**E3. No way to stop only the chain, or to bring the SAME chain back.**

Two new chain-demo options:
- `chain-down` stops Ganache and leaves the bridge and the indexer running, so they see the outage.
- `--persist` (dev-chain `--db`) keeps the chain on disk, so `up --persist` resumes the same instance and an outage
  is not a reset.

Everything else (the effects, the lifecycle, TC29–TC35 behaviour, the pages) worked end to end as specified on
the first real run.

## 6. TC35: the exact recovery paths

### 6.1 An outage of the same chain (persisted)

**While the node is down:**
- **The indexer** records `chain_state.rpc_error_since`. Its lag is "unknown", never 0 (§15 F3).
- **The banner** says "Chain unreachable" on every page.
- **MySQL writes carry on.** Registrations, approvals, revocations and ZRP submissions still save.
- **Path B anchors** are queued with `next_attempt_at`. Every worker pass tries the bridge; the bridge answers 503,
  so the anchor stays `pending` (`bridge_unavailable`) and backs off 15 s, 30 s, 1 min, 2 min, 5 min, 10 min,
  30 min, then hourly.
- **Path A steps** can be prepared, but no wallet can send them. MetaMask, wallet.js and wallet-sim all fail to
  reach the node, so nothing is posted and the anchor stays `pending` (stage "signing").
- **The public verify page** gives the register's answer with "On-chain check unavailable".
- **ZRP case data** is withheld: the gate fails closed (`docs/CHAIN-ZRP.md` §3).

**To recover:**
1. `php bin/chain-demo.php up --persist` brings back the SAME instance: same genesis, blocks and contracts.
2. If the bridge or the indexer were stopped too, run `php bin/chain-demo.php bridge-up indexer-up`.
3. Let the worker run (`php bin/worker.php`, or `php bin/worker.php --once` passes).

**What then happens by itself:**
- The indexer resumes from its cursor.
- Each Path B anchor goes out at its next attempt, at most one back-off interval later. The indexer confirms it,
  and chain-sync applies it.
- The Path A steps prepared during the outage are still offered on their pages, and are simply signed now.

Nothing has to be redone. MetaMask needs no reset: the chain did not change.

### 6.2 A chain reset (a new instance)

An in-memory chain that restarts, or a persisted directory that is lost, gives a new genesis.

**What happens by itself:**
- The indexer detects the reset on its next pass (§14).
- It clears `chain_events` and orphans the old instance's anchors (`chain_reset`). They stay as history and are
  never confirmed again.
- Anchors prepared for the old instance and never sent are closed as `failed / stale_chain`, whether the
  anchor-chain job or a post-back reaches them.

**To recover:**
1. `php bin/chain-demo.php deploy env seed index bridge-check` redeploys and seeds. With a persisted chain, run
   `php bin/chain-demo.php fresh --persist` instead: it discards the dead instance and does all of it.
2. `php bin/chain-demo.php bridge-up indexer-up`.
3. Let the worker run. chain-sync applies the re-seeded anchors, and every effect is idempotent against rows
   already in that state.
4. In MetaMask, "Clear activity tab data" for each demo account (`docs/METAMASK-SETUP.md` §5).

**What the seed does.** `seed` plans afresh from MySQL, with new salts and commitments, so records created while
the chain was gone are included:
- properties, tenancies and certificates whose actors hold demo wallets are re-enacted by those wallets;
- the rest is imported and labelled "Imported record (pre-chain)".

`bridge-check` (or the anchor-chain job) re-anchors every audit batch, in seq order, under its stored root.

**Limit.** On the development chain a reset re-enacts attestations with the published demo keys. A real chain is
never reset, which is why the outage path in 6.1 is the one that matters.

## 7. Known limits

- **No real extension.** wallet-sim drives wallet.js's primitives, not its DOM binding (`bindAction`). The
  rendering of the indicator is covered by the design gallery and the feature tests. No run uses a real MetaMask
  extension.
- **Demo sign-in only.** `bin/chain-session.php` skips the password and the second factor by design; it is
  refused outside a local or test environment on the development chain, and audited (§2.2).
- **`expired` moves the clock for good.** Throw the chain away afterwards: `php bin/chain-demo.php fresh --persist`.
- **The run's records stay.** The E2E property, the tenancy and certificates it gives `tendai@potvms.test` and the ZRP
  request are not deleted afterwards: the chain holds their anchors, and a row deleted behind an anchor is what the
  integrity check reports as `record_missing`. They show on Tendai's dashboard, in the explorer and in the cost figure
  on `/admin/chain`. Run `php bin/demo-reset.php --db --yes` before any demonstration (`docs/DEMO-SCRIPT.md`).
- **Extra empty blocks.** The dev chain's clock keeping adds an empty block before a simulation after at least a
  second of idleness. Block numbers therefore grow a little faster than transactions, which is harmless on a
  development chain.
