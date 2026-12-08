# How to run POTVMS on this PC (Windows + XAMPP)

Run all commands in **Git Bash** from `D:\MSU\potvms-property-tenant-verification`. Every demo account's password is `Demo-Pass-2026`.

## 1. Start the database (every time)

Start MySQL in the XAMPP control panel, or:

```bash
/c/xampp/mysql/bin/mysqld.exe --defaults-file=C:/xampp/mysql/bin/my.ini --standalone &
```

## 2. First time only

```bash
composer install
php database/migrate.php --create-database   # apply all migrations
php database/seed.php                        # demo accounts and demo history
```

## 3a. Run the app WITHOUT the blockchain layer (simplest)

Two terminals:

```bash
# Terminal 1: the website
php -S localhost:8000 -t public public/index.php
```

```bash
# Terminal 2: background worker (always needed: registrations, password resets, mail)
php bin/worker.php
```

Open http://localhost:8000 and sign in, e.g. as `admin@potvms.test`, `landlord@kopje.test` or `tendai@potvms.test`, choosing the matching role.

## 3b. Run the app WITH the blockchain layer

The chain layer needs Node 24 and the packages in `contracts/`, `bridge/` and `indexer/`. They are already installed on this PC. After a fresh clone, run `npm ci` in each of those three folders.

**One-time: create an overlay settings file.** It switches the chain layer on without editing `config/env.php`. Save it as `C:/tmp/env-chain.php`:

```php
<?php
return array_merge(require 'D:/MSU/potvms-property-tenant-verification/config/env.php', [
    'CHAIN_ENABLED'   => true,
    'CHAIN_DEMO_MODE' => true,   // enables "Simulate tampering" (local only)
    'MAIL_DRIVER'     => 'log',
]);
```

`config/env.php` must contain `CHAIN_BRIDGE_SECRET` (32+ characters). It is already set on this PC.

**Every session:** use the same variable in **every** terminal.

```bash
export POTVMS_ENV_FILE=C:/tmp/env-chain.php

# Terminal 1: reset + start the chain, bridge and indexer with the demo register (about 1–2 min)
php bin/demo-reset.php            # add --db --yes to also rebuild the database from scratch

# Terminal 2: the website
export POTVMS_ENV_FILE=C:/tmp/env-chain.php
php -S localhost:8000 -t public public/index.php

# Terminal 3: the worker (applies confirmed chain events, sends system anchors)
export POTVMS_ENV_FILE=C:/tmp/env-chain.php
php bin/worker.php
```

To resume the existing chain instead of resetting it:

```bash
php bin/chain-demo.php up --persist bridge-up indexer-up
```

Where to look:

| Page | Account |
|---|---|
| `/admin/chain`: chain health, `/admin/chain/explorer`, `/admin/chain/integrity`, `/admin/chain/network` | `admin@potvms.test` |
| `/tenant/certificates`: certificate + provenance | `tendai@potvms.test` |
| `/council`: on-chain endorsement | `council@hararecity.test` |
| `/zrp/monitor`: grant monitor | `supervisor@zrp.test` |
| `/account/wallet`: link a MetaMask wallet | any account |

- **MetaMask:** follow `docs/METAMASK-SETUP.md`.
- **Defence walkthrough:** follow `docs/DEMO-SCRIPT.md`.
- **Status and stopping:**

```bash
php bin/chain-demo.php status     # chain, indexer lag, anchors
php bin/chain-demo.php down       # stop the chain, bridge and indexer started by the scripts
```

## 4. Alternative: Docker (no XAMPP needed)

```bash
docker compose up --build                     # app only
docker compose --profile chain up --build     # app + blockchain layer
```

Then open http://localhost:8000. See `docs/setup-docker.md`.

## 5. Checks (optional)

```bash
php bin/lint.php && vendor/bin/phpcs
vendor/bin/phpunit --testsuite Unit,Feature
(cd contracts && npx hardhat test)
node --test tests/js/
```


The system ran low on memory and stopped the website and the background worker. The code and your data are unaffected. I haven't restarted them in case memory is still short. The chain, bridge and indexer were started separately, so they may still be running.

To start the site again yourself, run each command in its own Git Bash terminal:

`cd /d/MSU/potvms-property-tenant-verification && export POTVMS_ENV_FILE=C:/tmp/env-chain.php && php -S localhost:8000 -t public public/index.php`

`cd /d/MSU/potvms-property-tenant-verification && export POTVMS_ENV_FILE=C:/tmp/env-chain.php && php bin/worker.php`

If the chain was stopped as well, run `php bin/chain-demo.php up --persist bridge-up` 

---