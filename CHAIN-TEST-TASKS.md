# Blockchain test tasks (MetaMask auto-opens on save)

Hands-on checks for the chain layer. After each save, POTVMS stores the record in MySQL first. You then land on the record page, and **MetaMask opens by itself** with the transaction. The progress panel walks through: *Awaiting your signature → Submitted → Pending (block n) → Confirmed → Recorded in POTVMS*.

The password for every POTVMS account is `Demo-Pass-2026`. Choose the matching role on the sign-in form.

---

## 0. Before you start (once per session)

1. **Chain services:** `php bin/chain-demo.php up --persist bridge-up indexer-up`
2. **Website and worker:** run each in its own PowerShell window, and set the overlay in every window first:
   ```powershell
   $env:POTVMS_ENV_FILE = 'C:\tmp\env-chain.php'
   php -S localhost:8000 -t public public/index.php     # window 1
   php bin/worker.php                                   # window 2
   ```
3. **Check the chain:** sign in as `admin@potvms.test` and open `/admin/chain`. It must say **Healthy**, **Chain node reachable** and **Indexer following**.
4. **MetaMask network:** `Localhost 8545`, chain id `1337`.
5. **Import the demo wallets:** print the keys, which are public test keys on chain 1337 only:
   ```powershell
   cd bridge
   node -e "const {ethers}=require('ethers'); const m='myth like bonus scare over problem client lizard pioneer submit female collect'; for (let i=0;i<10;i++){const w=ethers.HDNodeWallet.fromPhrase(m, undefined, \"m/44'/60'/0'/0/\"+i); console.log(i, w.address, w.privateKey)}"
   ```
   Import them in MetaMask (**Add account → Import account → Private key**) and rename each one after its role.
6. **After any chain reset:** in MetaMask, for each account, go to **Settings → Advanced → Clear activity tab data**.

**Rule for every task: switch MetaMask to the wallet of the person signed in.** A different wallet is refused with a clear "MetaMask is using 0x… switch to …" message. Testing that on purpose is task 9.

| # | Wallet address | POTVMS account | Role |
|---|---|---|---|
| 0 | 0x90F8…c9C1 | admin@potvms.test | Platform admin (system signer) |
| 1 | 0xFFcf…09f0 | council@hararecity.test | Council endorser |
| 2 | 0x22d4…e32b | landlord@kopje.test | Landlord A (Kopje) |
| 3 | 0xE11B…882d | chipo.landlord@potvms.test | Landlord B |
| 4 | 0xd03e…b117 | tendai@potvms.test | Tenant A |
| 5 | 0x95cE…6EBC | farai.mazarura@inbox.test | Tenant B |
| 6 | 0x3E5e…F9A9 | verifier@cbz.test | Bank verifier |
| 7 | 0x28a8…535E | officer@zrp.test | ZRP officer |
| 8 | 0xACa9…3DA6E | supervisor@zrp.test | ZRP supervisor |
| 9 | 0x1dF6…006e | auditor@oversight.test | Auditor |

The admin and the ZRP supervisor must set up two-step sign-in (TOTP) the first time they sign in.

---

## 1. Link a wallet (all roles)

**Account:** any, e.g. `tendai@potvms.test`. **MetaMask:** wallet 4.

1. Open `/account/wallet` and click **Connect**.
2. MetaMask asks to connect, then asks you to **sign a message**.

**Expected:**
- The message shows `POTVMS wallet binding`, your address, chain 1337, your account code and a nonce.
- After signing, the page shows the address as linked and the role grant goes **Queued → Confirmed**.

**Negative test:** try to link a wallet already linked to another user. It must be refused.

---

## 2. Landlord registers a property → anchor on chain

**Account:** `landlord@kopje.test`. **MetaMask:** wallet 2.

1. Go to `/landlord/properties/new`, fill in the form and **Save**.
2. You land on the property page with the panel **"Anchor this property on chain"**, and **MetaMask pops up automatically**.
3. Check the transaction in MetaMask: *To* is the PropertyAnchor contract. Click **Confirm**.
4. Watch the panel: Submitted (tx hash) → Pending (block) → Confirmed → **Recorded in POTVMS**.

**Expected:** reloading the page does **not** pop MetaMask again; the panel shows *Done*.

**Check:**
- The new block and a `PropertyAnchored` event appear on `/admin/chain/explorer` (as admin).

---

## 3. Council endorses the property

**Account:** `council@hararecity.test`. **MetaMask:** wallet 1.

1. Open `/council`, pick the property from task 2 and click **Endorse on chain**.
2. MetaMask opens by itself. **Confirm** the transaction.

**Expected:**
- The property becomes endorsed in POTVMS only after the transaction is **Confirmed**.
- The explorer shows `PropertyEndorsed` by *Harare City Council*.

---

## 4. Landlord edits a property → re-commit

**Account:** `landlord@kopje.test`. **MetaMask:** wallet 2. Use a property that is **not yet endorsed**.

1. Open `/landlord/properties/{id}/edit`, change the locality and **Save**.
2. MetaMask opens with the re-commit transaction. **Confirm** it.

**Expected:** the panel reaches *Recorded in POTVMS*.

**Endorsed property instead:** the page explains that the platform admin re-commits it (admin → `/admin/properties/{id}` → **Re-commit on chain**, with MetaMask on wallet 0).

---

## 5. Landlord creates a tenancy → propose on chain

**Account:** `landlord@kopje.test`. **MetaMask:** wallet 2.

1. Go to `/landlord/tenancies/new`, choose an **endorsed** property and space, and invite **Tendai Moyo**. Use a start date that doesn't overlap an existing tenancy on that space. Click **Create and send**.
2. MetaMask opens with **proposeTenancy**. **Confirm** it.

**Expected:**
- The tenancy shows *Awaiting tenant confirmation*, and the explorer shows `TenancyProposed`.

**Tenant with no linked wallet:** the record still saves and the page says *"Waiting for the tenant to link a wallet"*. That is correct.

---

## 6. Tenant confirms the tenancy (TC29: the two-party proof)

**Account:** `tendai@potvms.test`. **MetaMask:** wallet 4.

1. Open `/tenant/tenancies` and open the tenancy from task 5.
2. Click **Confirm on chain**. MetaMask opens and shows **confirmTenancy**.
3. Before signing, look at the page: it shows exactly what you attest (property, space, dates). **Confirm** in MetaMask.

**Expected:**
- The tenancy stays *Awaiting* while the transaction is pending.
- It turns **Active** only after *Confirmed → Recorded in POTVMS*.
- The explorer shows "Tenant A confirmed tenancy …".

---

## 7. Admin issues a certificate (system-signed: no MetaMask)

1. As **Tendai**, request a certificate on `/tenant/certificates`.
2. As **admin**, open `/admin/verification-requests/{id}` and click **Approve**.

**Expected:**
- No MetaMask. The page shows *Certificate on chain*: **Queued → Sent → Confirmed** (the worker signs it through the bridge).
- As Tendai, `/tenant/certificates/{id}` shows the **provenance timeline**: property anchored → endorsed → proposed → confirmed → issued.

---

## 8. Public verification with on-chain proof (TC31)

1. **Signed out**, open the certificate's QR link (`/verify/{token}`).

**Expected:**
- The result shows **Valid**.
- The **"Verify independently"** panel shows the contract address, the key and a raw `eth_call`. There is no personal data.

**Optional:** send that `eth_call` with any JSON-RPC tool to `http://127.0.0.1:8545`. Omit the `Origin` header, or the guard refuses it. It returns status 1 (VALID).

---

## 9. Wrong wallet and rejection (negative tests)

1. Repeat task 6's confirm with MetaMask on **wallet 2** (the landlord). The page must refuse with *"MetaMask is using 0x22d4… switch to 0xd03e…"*. Nothing is recorded.
2. Start any step and click **Reject** in MetaMask. The panel shows *"This did not go through"* with a **Try again** button. The record is not changed.

---

## 10. Tenant ends / landlord renews a tenancy

- **Tenant ends:** as **Tendai** (wallet 4), open the active tenancy → **End on chain**. Choose a reason; MetaMask opens; confirm. **Expected:** the tenancy ends only after confirmation, and the certificate then reads **Revoked** on `/verify/{token}` (TC34).
- **Landlord renews:** as **landlord** (wallet 2), open an active fixed-term tenancy and renew it with a later end date. MetaMask opens with the re-commit; confirm.

---

## 11. ZRP officer request and supervisor decision (TC32)

1. **Officer requests access:** as `officer@zrp.test` (wallet 7), go to `/zrp/requests/new`, fill in the docket, purpose, subject and scope, and **Submit**.
   - MetaMask opens with **requestAccess**. **Confirm** it.
2. **Supervisor decides:** as `supervisor@zrp.test` (wallet 8), open `/zrp/review`, then the request, then **Approve**.
   - MetaMask opens with **decide**. **Confirm** it.
3. **Separation of duties:** switch MetaMask to **wallet 7** (the officer) and try to sign the decision.
   - **Expected:** refused. The preflight shows `SelfDecision`; if forced, the chain reverts with `SelfDecision`.
4. **Grant monitor:** open `/zrp/monitor` as supervisor.
   - **Expected:** the grant card has a countdown ring and scope badge. **Revoke** opens MetaMask; after it is confirmed, the card greys out.

---

## 12. Tamper detection (TC30, demo mode)

**Account:** admin.

1. Open `/admin/chain/integrity` and open a `TN-DEMO-*` tenancy.
2. Click **Simulate tampering**.
   - **Expected:** the panel turns **red**, showing the changed field and its old vs new value.
3. Click **Restore**.
   - **Expected:** the panel turns **green**, "Verified against block N".

---

## 13. Audit Merkle proof (TC33)

**Account:** `auditor@oversight.test` or admin.

1. Open `/audit` and click **Proof** on an anchored entry.
   - **Expected:** the tree animates from the leaf to the root and ends with a green tick.
2. Toggle **tamper this leaf**.
   - **Expected:** the proof fails (in the browser only; no data changes).

---

## 14. Chain down, degrades honestly (TC35)

1. In a new window, run `php bin/chain-demo.php chain-down` to stop Ganache only.
2. Save a record, e.g. edit a property.
   - **Expected:** it **still saves**. The chain step shows *waiting / chain unavailable*, with no error page.
   - `/admin/chain` shows **node unreachable** and the lag as unknown.
3. Run `php bin/chain-demo.php up --persist` to bring the chain back.
   - **Expected:** within a few worker passes the queued steps are sent and confirmed.

---

## 15. Admin views to glance at

| Page | What to check |
|---|---|
| `/admin/chain` | Health, indexer lag, anchor success, gas and indicative cost, integrity heartbeat calendar |
| `/admin/chain/explorer` | Search a tx hash, or an 8+ character prefix; decoded events with role names |
| `/admin/chain/network` | Attestation graph: hover to highlight, replay growth over time |

---

## Result sheet

| Task | Pass / Fail | Tx hash / notes |
|---|---|---|
| 1 Link wallet | | |
| 2 Property anchor | | |
| 3 Council endorse | | |
| 4 Property re-commit | | |
| 5 Propose tenancy | | |
| 6 Tenant confirm (TC29) | | |
| 7 Certificate issue | | |
| 8 Public verify (TC31) | | |
| 9 Wrong wallet / reject | | |
| 10 End / renew (TC34) | | |
| 11 ZRP decide + self-decision (TC32) | | |
| 12 Tamper (TC30) | | |
| 13 Merkle proof (TC33) | | |
| 14 Chain down (TC35) | | |

**Reset for a clean run:** `php bin/demo-reset.php`. Add `--db --yes` to also rebuild the database. Then clear MetaMask's activity data again.
