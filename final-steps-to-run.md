# POTVMS: set up and run on a new Windows laptop

This folder holds **only the source**. Everything else is downloaded or generated on the new machine:
- the PHP libraries (`vendor/`);
- the Node packages (`node_modules/`);
- the compiled contracts;
- the database and demo data;
- the secrets file `config/env.php`.

Plan about 30–45 minutes, and have internet on for the first setup.

---

## Quick start: one click (`start.bat`)

Install **XAMPP for PHP 8.2** (into `C:\xampp`) and **Node.js 22 or later**, copy this folder to the laptop, then **double-click `start.bat`**. That is all:

- **First run** (10–20 minutes, needs the internet):
  - installs the PHP and Node packages;
  - creates `config\env.php` with new keys;
  - starts MariaDB and creates the database with the demo data;
  - builds the demo blockchain;
  - starts the web server, the worker and the scheduler, and opens http://localhost:8000.
- **Every later run** (seconds): it sees that setup is complete, checks it, and repairs only what is missing (for example a stopped MariaDB, a deleted `vendor\` or a new migration). Then it starts everything again.

If PHP 8.2 or Node.js is missing, `start.bat` offers to install it with `winget`. Without Node.js, POTVMS starts without the blockchain layer and says why.

| Command | What it does |
|---|---|
| `start.bat` | Set up if needed, start everything, open the browser |
| `start.bat stop` | Stop everything the launcher started |
| `start.bat status` | Show what is running |
| `start.bat --no-chain` | Start without the blockchain layer |
| `start.bat --reset-chain` | Build a new demo chain instead of resuming the saved one |
| `start.bat --fresh-db` | Delete every record and load the demo data again (asks you to type YES) |
| `start.bat help` | Every option |

The web server, worker and scheduler run in three minimised windows: "POTVMS Web server", "POTVMS Worker" and "POTVMS Scheduler". Closing one stops that part. Logs are in `storage\launcher\`.

**Back up `config\env.php`:** it holds the keys, and without them the data cannot be read.

When an error stops the launcher, it prints the reason and what to do. Fix it and double-click `start.bat` again: it continues where it stopped. In a terminal, type `start.bat` in full, because a bare `start` is the Windows START command.

The manual steps below do the same thing by hand.

---

## 1. Install the tools (once)

| Tool | Where | Notes |
|---|---|---|
| **XAMPP with PHP 8.2** | https://www.apachefriends.org (the 8.2.x installer) | It gives you PHP 8.2 and **MariaDB 10.4**. Install to `C:\xampp`. |
| **Composer** | https://getcomposer.org/Composer-Setup.exe | When it asks for PHP, point it at `C:\xampp\php\php.exe`. |
| **Node.js 24 LTS** | https://nodejs.org | Only needed for the blockchain layer. |
| **Git for Windows** | https://git-scm.com | Gives you **Git Bash**. |
| **Google Chrome + MetaMask extension** | https://metamask.io | Only needed for the blockchain layer. |

**Add PHP to PATH:** Windows search → "Environment variables" → *Path* → **New** → `C:\xampp\php`. Then open a **new** terminal and check:

```bash
php -v            # PHP 8.2.x
composer -V
node -v           # v24.x
```

**PHP extensions:** open `C:\xampp\php\php.ini` and make sure these lines have **no** `;` in front:

```
extension=gd
extension=mbstring
extension=openssl
extension=pdo_mysql
extension=zip
```

Also raise the upload limit (documents are up to 5 MB):

```
upload_max_filesize = 10M
post_max_size = 12M
```

Check with `php -m`: it should list `gd`, `mbstring`, `openssl`, `pdo_mysql` and `zip`.

---

## 2. Copy the project

Copy this whole folder to the new laptop, e.g. to `C:\POTVMS`. All commands below run in **Git Bash** from inside that folder:

```bash
cd /c/POTVMS
```

---

## 3. Install the dependencies

```bash
composer install                    # PHP libraries → vendor/

cd contracts && npm ci && npx hardhat compile && cd ..   # smart contracts (downloads the Solidity compiler once)
cd bridge    && npm ci && cd ..                          # signing bridge
cd indexer   && npm ci && cd ..                          # event indexer
```

> Skip the three `npm` lines if you only want the app without the blockchain layer.

---

## 4. Create the settings file

```bash
php bin/generate-keys.php
```

This creates `config/env.php` with a new `APP_KEY` and `HASH_PEPPER`. **Keep this file private and back it up; never share or commit it.** Without its keys the encrypted data can't be read.

Open `config/env.php` in a text editor and check or add:

```php
'DB_HOST' => '127.0.0.1',
'DB_USER' => 'root',
'DB_PASSWORD' => '',                     // XAMPP's default root has no password
'MYSQLDUMP_PATH' => 'C:/xampp/mysql/bin/mysqldump.exe',
'MYSQL_PATH' => 'C:/xampp/mysql/bin/mysql.exe',
'MAIL_DRIVER' => 'log',                  // 'smtp' + your MAIL_* settings to send real email
'CHAIN_BRIDGE_SECRET' => 'PASTE-A-64-CHARACTER-RANDOM-VALUE-HERE',
```

Make the bridge secret with:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

---

## 5. Create the database and demo data

Start **MySQL** in the XAMPP Control Panel. Apache is not needed. Then:

```bash
php database/migrate.php --create-database   # creates the 'potvms' database and all tables
php database/seed.php                        # demo accounts + ~18 months of demo history
php bin/smoke-test.php                       # must end with "Smoke test passed."
```

Every demo account's password is **`Demo-Pass-2026`**.

The seed also loads the **household** demo (Tendai heads a verified household) and the **analytics** demo (extra households, wards and today's analytics snapshot). To recompute the analytics later, run:

```bash
ANALYTICS_FORCE=1 php bin/cron.php analytics-refresh
```

Pages worth opening:
- `/tenant/household` as `tendai@potvms.test`;
- `/admin/households` as admin;
- the Insights dashboards: `/landlord/insights`, `/institution/insights` (as `verifier@cbz.test` or `verifier@zimra.test`), `/council/insights`, `/zrp/insights` and `/admin/analytics`.

Every insights page also has a **location filter** (province → district → city → ward) with drill-down.

**Lookups:** one per role, each with its own gate. Steps are in `test-acc.md` under "Lookups".

| Page | Account / how to unlock |
|---|---|
| `/zrp/lookup` | ZRP officer; approved demo case **IA-2026-DEMO05** |
| `/institution/lookup` | bank, with consent code **`TNDA-HSTY`** on certificate `POR-2026-DEMO01`; or ZIMRA |
| `/council/lookup` | council |
| `/landlord/tenant-lookup` | landlord |
| `/admin/lookup` | admin |
| `/audit/lookups` | auditor |

**Households:** on `/tenant/household` (as `tendai@potvms.test`) you can download the **household proof of residence**. Each member row also has **Generate / Download / Print** for that member's **individual proof of residence**, which states their relationship to the head of household. Household details also appear on every stakeholder's tenant and tenancy pages.

See `new-upgrade/` for the plans and notes of every upgrade: households, analytics, location analytics and lookups.

---

## 6a. Run it WITHOUT the blockchain layer (simplest)

Open **two** Git Bash windows in the project folder:

```bash
# Window 1: the website
php -S localhost:8000 -t public public/index.php
```

```bash
# Window 2: the background worker (always needed: registrations, password resets, email)
php bin/worker.php
```

Open **http://localhost:8000** and sign in, e.g. as `admin@potvms.test`, `landlord@kopje.test` or `tendai@potvms.test`. Choose the matching role on the form.

The admin and ZRP supervisor accounts must set up two-step sign-in with an authenticator app the first time they sign in.

---

## 6b. Run it WITH the blockchain layer

**1. Create an overlay file (once).** It switches the chain layer on without editing `config/env.php`. Create `C:\tmp\env-chain.php` and replace `C:/POTVMS` with your project folder:

```php
<?php
return array_merge(require 'C:/POTVMS/config/env.php', [
    'CHAIN_ENABLED'   => true,
    'CHAIN_DEMO_MODE' => true,
    'MAIL_DRIVER'     => 'log',
]);
```

**2. Every session:** set the overlay in **every** window before running anything:

```bash
export POTVMS_ENV_FILE=C:/tmp/env-chain.php
```

(In PowerShell: `$env:POTVMS_ENV_FILE = 'C:\tmp\env-chain.php'`.)

**3. The first time, and whenever you want a fresh chain**, reset the demo chain and put the demo register on it. This takes about 2 minutes:

```bash
php bin/demo-reset.php
```

It starts the local chain (Ganache), deploys the contracts, anchors the demo data, and starts the bridge and the indexer.

**4. Next time, to resume the same chain instead of resetting it:**

```bash
php bin/chain-demo.php up --persist bridge-up indexer-up
```

**5. Start the website and the worker**, each in its own window with the same `export` first:

```bash
export POTVMS_ENV_FILE=C:/tmp/env-chain.php
php -S localhost:8000 -t public public/index.php
```

```bash
export POTVMS_ENV_FILE=C:/tmp/env-chain.php
php bin/worker.php
```

**6. Check it:** sign in as `admin@potvms.test` and open **http://localhost:8000/admin/chain**. It should say **Healthy**.

**7. MetaMask:** add a network with RPC `http://127.0.0.1:8545`, chain ID `1337` and currency `ETH`. Then import the demo wallets. Print their public test keys with:

```bash
cd bridge
node -e "const {ethers}=require('ethers'); const m='myth like bonus scare over problem client lizard pioneer submit female collect'; for (let i=0;i<10;i++){const w=ethers.HDNodeWallet.fromPhrase(m, undefined, \"m/44'/60'/0'/0/\"+i); console.log(i, w.address, w.privateKey)}"
```

Wallet 0 is the admin, 1 the council, 2 Landlord A (`landlord@kopje.test`), 3 Landlord B, 4 Tenant A (`tendai@potvms.test`), 5 Tenant B, 6 the bank verifier, 7 the ZRP officer, 8 the ZRP supervisor and 9 the auditor. After every chain reset, clear MetaMask's activity data (**Settings → Advanced → Clear activity tab data**).

Hands-on test tasks are in `CHAIN-TEST-TASKS.md`. Full MetaMask guide: `docs/METAMASK-SETUP.md`.

**To stop the chain services:**

```bash
php bin/chain-demo.php down
```

Close the website and worker windows with `Ctrl+C`.

---

## 7. Optional: Docker instead of XAMPP

If Docker Desktop is installed, you can skip steps 1–6:

```bash
docker compose up --build                     # app only
docker compose --profile chain up --build     # app + blockchain layer
```

Then open http://localhost:8000. See `docs/setup-docker.md`.

---

## 8. Optional: run the tests

```bash
php bin/lint.php && vendor/bin/phpcs
vendor/bin/phpunit --testsuite Unit,Feature        # creates a separate potvms_test database
cd contracts && npx hardhat test && cd ..
node --test tests/js/
```

---

## Troubleshooting

| Problem | Fix |
|---|---|
| `php` not found | Add `C:\xampp\php` to PATH and open a new terminal. |
| `could not find driver` / `SQLSTATE[HY000] [2002]` | Enable `extension=pdo_mysql` in php.ini, and start MySQL in XAMPP. |
| `config/env.php is missing` | Run `php bin/generate-keys.php`. |
| Port 8000 already in use | Use `php -S localhost:8080 …` and set `'APP_URL' => 'http://localhost:8080'` in `config/env.php`. |
| `/admin/chain` says "switched off" | That window was missing `export POTVMS_ENV_FILE=C:/tmp/env-chain.php`. Stop the server and start it again with it. |
| Chain pages stay "pending" | The indexer or worker isn't running: `php bin/chain-demo.php indexer-up`, and keep `php bin/worker.php` running. |
| MetaMask transaction fails with a nonce error | Clear its activity data (see 6b.7). |
| `EADDRINUSE 127.0.0.1:8545` | A chain is already running. Don't start Ganache by hand; use `php bin/chain-demo.php` only. |
| A registration never becomes an account | The worker isn't running. |
| `Missing contracts/node_modules/hardhat/...`, or the bridge says `DEPLOYMENT_UNAVAILABLE` / "deploy the contracts first" | The npm install in `contracts/` is incomplete, so the contracts were never deployed. Run `php bin/chain-demo.php down`, then in `contracts/` delete `node_modules` and run `npm ci` and then `npx hardhat compile`. Then run `php bin/demo-reset.php`. |

**More documentation:** `SYSTEM-OVERVIEW.md` (what the system is), `README.md`, `docs/CHAIN-ARCHITECTURE.md`, `docs/DEMO-SCRIPT.md`.
