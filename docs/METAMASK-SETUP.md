# MetaMask setup for the POTVMS development chain

This is how to point MetaMask at the local POTVMS chain and use the ten demo accounts. The binding design is in
`docs/CHAIN-ARCHITECTURE.md`: §10 for the accounts, §15 (F8) for the chain guard and §16 for wallet binding.

> **WARNING: these are public test keys.**
> The ten demo accounts come from Ganache's published deterministic mnemonic. Every one of their private keys
> is known to the whole internet, and they hold only worthless test ETH on the local chain.
> - Use them **only** on chain id **1337**, the local development chain.
> - **Never** send real funds to these addresses on any network, and never use them for anything real.
> - Import them into a **separate MetaMask profile** (or a browser profile kept for the demo), never into the
>   wallet you use for real assets.
>
> POTVMS refuses them anywhere else: the bridge will not start with a published key on any chain id other than
> 1337, and PHP refuses any chain id other than 1337 unless `ALLOW_PRODUCTION_CHAIN` is set.

## 1. Start the chain

From the repository root:

```
php bin/chain-demo.php fresh --persist   # a new chain, the contracts, the demo register, the bridge and one indexer pass
php bin/chain-demo.php bridge-up indexer-up   # the bridge, and the indexer following the chain
php bin/worker.php                       # applies confirmed anchors and sends queued system anchors (CHAIN_ENABLED)
```

With `--persist` the chain is kept in `storage/chain/ganache-db`: `php bin/chain-demo.php chain-down` stops it and
`php bin/chain-demo.php up --persist` brings back the SAME chain, so MetaMask needs no reset (section 5). Without
`--persist` every start is a new chain.

`chain-demo up` runs Ganache behind a **guard** on the `CHAIN_RPC_URL` port (default `http://127.0.0.1:8545`).
MetaMask always talks to the guard, never to Ganache directly:
- a browser extension such as MetaMask is let through, except for methods a wallet never needs
  (`evm_*`, `miner_*`, `personal_*`, `debug_*`, `admin_*`, `txpool_*` and node-side signing);
- any web page is refused with 403, so no site open in the demo browser can drive the chain;
- time travel (`evm_increaseTime`) is run from the command line only, never from a page;
- the guard keeps the chain's clock current: an idle Ganache mines no blocks, so before MetaMask's (or POTVMS's)
  preflight `eth_call` it mines one empty block when the last one is from an earlier second. Otherwise a check
  such as "at most 30 days from now" would be judged against a block minutes old.

The defence demo's one-command version of all this is `php bin/demo-reset.php` (`docs/DEMO-SCRIPT.md`). In Docker,
`docker compose --profile chain up --build` publishes the same guard on `http://127.0.0.1:8545`
(`POTVMS_CHAIN_PORT` changes the port; `docs/setup-docker.md`).

No MetaMask at hand (a test, a scripted demo)? `contracts/scripts/wallet-sim.js` signs the step a page offers with
the demo account's key, from the command line, through the same guard and the same `wallet.js`
(`docs/CHAIN-E2E.md` §2.1).

## 2. Add the network

Open MetaMask, then **Settings → Networks → Add a network → Add a network manually**:

| Field | Value |
|---|---|
| Network name | `POTVMS development chain` |
| New RPC URL | `http://127.0.0.1:8545` (the guard's port: your `CHAIN_RPC_URL`) |
| Chain ID | `1337` |
| Currency symbol | `ETH` |
| Block explorer URL | leave empty |

You can also skip this step: the first time a POTVMS page needs your wallet, it asks MetaMask to switch to
chain 1337 and, if MetaMask does not know it, to add it with exactly these values (`wallet_addEthereumChain`).
Approve the request in MetaMask.

The wallet page (`/account/wallet`) shows the same values under "Network in MetaMask". An installation that
serves MetaMask another RPC URL sets `CHAIN_WALLET_RPC_URL` in `config/env.php`.

## 3. Import the demo accounts

| # | Address | POTVMS account | Role on chain |
|---|---|---|---|
| 0 | `0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1` | admin@potvms.test | PLATFORM_ADMIN (deployer; the bridge signs system writes with it) |
| 1 | `0xFFcf8FDEE72ac11b5c542428B35EEF5769C409f0` | council@hararecity.test | COUNCIL (Harare City Council) |
| 2 | `0x22d491Bde2303f2f43325b2108D26f1eAbA1e32b` | landlord@kopje.test | LANDLORD (Landlord A) |
| 3 | `0xE11BA2b4D45Eaed5996Cd0823791E0C93114882d` | chipo.landlord@potvms.test | LANDLORD (Landlord B) |
| 4 | `0xd03ea8624C8C5987235048901fB614fDcA89b117` | tendai@potvms.test | TENANT (Tenant A) |
| 5 | `0x95cED938F7991cd0dFcb48F0a06a40FA1aF46EBC` | farai.mazarura@inbox.test | TENANT (Tenant B) |
| 6 | `0x3E5e9111Ae8eB78Fe1CC3bb8915d5D461F3Ef9A9` | verifier@cbz.test | INSTITUTION, level 2 |
| 7 | `0x28a8746e75304c0780E011BEd21C72cD78cd535E` | officer@zrp.test | ZRP_OFFICER |
| 8 | `0xACa94ef8bD5ffEE41947b4585a84BdA5a3d3DA6E` | supervisor@zrp.test | ZRP_SUPERVISOR |
| 9 | `0x1dF62f291b2E969fB0849d99D9Ce41e2F137006e` | auditor@oversight.test | AUDITOR (read-only) |

The demo seed already links each of these wallets to its account (`database/seeds/chain_accounts.sql`,
source "demo key"). The wallet page tells a demo account which of them to select.

### Option A: by private key (one account at a time)

This repository holds **no private key** (`docs/CHAIN-ARCHITECTURE.md` §7). Print the published keys on your own
machine from the mnemonic, with the ethers library the bridge already installed:

```
cd bridge
node -e "const {ethers}=require('ethers'); const m='myth like bonus scare over problem client lizard pioneer submit female collect'; for (let i=0;i<10;i++){const w=ethers.HDNodeWallet.fromPhrase(m, undefined, \"m/44'/60'/0'/0/\"+i); console.log(i, w.address, w.privateKey)}"
```

It prints the account number, the address (it must match the table above) and the private key. Then, in
MetaMask: **account menu → Add account or hardware wallet → Import account → Private key**, paste the key,
**Import**. Rename the account after its role ("POTVMS Tenant A", …) so the demo is easy to follow. Do not save
the printed keys in a file in the repository.

### Option B: by the mnemonic (all accounts)

In a **fresh** MetaMask profile, choose **Import an existing wallet** and enter the twelve words
`myth like bonus scare over problem client lizard pioneer submit female collect`. MetaMask opens account 0;
**Add account → Add a new Ethereum account** nine times gives accounts 1 to 9 in order (the HD path
`m/44'/60'/0'/0/{index}`). Never do this in a profile that holds a real wallet: importing a phrase replaces it.

## 4. Sign in and link

1. Sign in to POTVMS as the demo account (password in `database/seeds/00_base.php`).
2. Select that account's wallet in MetaMask.
3. Use the page's chain step (for example "Confirm on chain"), or open **Wallet** in the account menu to link a
   wallet you hold: **Connect MetaMask**, approve the network switch, then **Sign** the one-time message. Before
   signing, check the message's `URI:` line (this site) and its `Account:` line: it must be the account code the
   Wallet page shows (`AC-XXXX-XXXX`), or you would be linking your wallet to someone else's account
   (`docs/CHAIN-ARCHITECTURE.md` §18.6). Signing costs nothing and sends no transaction; POTVMS checks the signature
   (the bridge recovers the signer) and links the wallet only if it is the address the challenge was issued for. A
   tenant's TENANT role is then granted on chain by the system; the page shows it as "Being granted" until the
   chain has confirmed it.

The demo accounts are already linked, so step 3's linking is only needed to link another wallet.

## 5. After every Ganache restart: clear MetaMask's activity

A restarted Ganache is a new chain whose account nonces start again at 0, but MetaMask remembers the nonces
and transactions of the old one. Transactions then fail silently or stay pending ("nonce too high").
After every `chain-demo down/up` or `fresh`, for **each** imported account (not needed after `chain-down` and
`up --persist`, which resume the same chain):

**MetaMask → Settings → Advanced → Clear activity tab data** (older versions: "Reset account").

This forgets the local history only; it never touches keys or balances.

## Troubleshooting

| Symptom | Cause and fix |
|---|---|
| The page says "MetaMask is not available in this browser" | The extension is not installed, disabled, or not allowed on this site (extension settings → site access). Without MetaMask, every chain step has "Sign without MetaMask": send the shown call from any wallet and paste the hash. |
| A transaction stays "Pending" for ever, or MetaMask says "nonce too high" | Ganache was restarted: clear the activity data (section 5), then press "Try again". |
| "MetaMask is using 0x…; switch it to the wallet linked to your account" | Another account is selected in MetaMask. Select the linked one (the page names it) and try again. |
| "The contract refused this (…)" before MetaMask opens | POTVMS asked the chain first (a free `eth_call`) and it would revert; the reason is shown in words and nothing was sent. For example the property is not endorsed yet, or the tenancy overlaps another. |
| "Your wallet is linked, but its role is still being granted" | The TENANT/LANDLORD/… grant is queued. It goes out when the worker (`php bin/worker.php`) or the `anchor-chain` cron job runs, and counts once the indexer confirms it (`php bin/chain-demo.php indexer-up`). |
| The status stays "Confirmed on chain. POTVMS is recording it now." | The worker (or the `chain-sync` job) is not running: start `php bin/worker.php`. |
| The banner says "Chain unreachable" | The indexer cannot reach the node. Start the chain (`php bin/chain-demo.php up`); records keep saving in POTVMS and wait to be anchored. |
| MetaMask shows 0 ETH | The account is on another network: select "POTVMS development chain". |
| MetaMask warns that the chain id does not match | The RPC URL is not the POTVMS guard (another node on that port), or Ganache was started without `--chain.chainId 1337`. Use `php bin/chain-demo.php up`. |
| A web page cannot reach `127.0.0.1:8545` (403) | By design: only local programs and wallet extensions may use the development chain (§15 F8). |
| "This challenge was already used" / "expired" when linking | Challenges are single-use and last ten minutes. Start the link again. |
| "This challenge was issued for another wallet" | A challenge links only the address it was issued for. Select that account in MetaMask, or start again with the one selected. |
