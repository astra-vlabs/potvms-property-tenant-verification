# Run POTVMS with Docker (one command)

The only thing to install is **Docker Desktop** (Windows or macOS, Intel or Apple Silicon) or Docker Engine on Linux. You don't need PHP, MariaDB, Composer or XAMPP.

```bash
cd POTVMS
docker compose up --build
```

Then open **http://localhost:8000** and sign in with any demo account, for example `admin@potvms.test`, `landlord@kopje.test` or `tendai@potvms.test`. The password is `Demo-Pass-2026`, and you choose the matching role on the sign-in form.

The first start takes a few minutes: it builds the image, creates the database and loads the demo data. Later starts take seconds.

## What starts

| Container | What it does | Windows/Mac equivalent |
|---|---|---|
| `db` | MariaDB 10.11 | Start MySQL in XAMPP |
| `app` | Creates the settings and keys on first run, migrates, loads the demo data once, then serves the site on port 8000 | `php -S localhost:8000 -t public public/index.php` |
| `worker` | Registrations, password resets and all email | `php bin/worker.php` |
| `scheduler` | `php bin/cron.php all` every 15 minutes: expiries, notices, statistics and encrypted backups | system cron |

Your data survives restarts in three Docker volumes:
- `db-data`: the database.
- `potvms-state`: the settings file with **APP_KEY and HASH_PEPPER**. Without them the encrypted data can't be read.
- `potvms-storage`: documents, certificate PDFs, backups and logs.

## Everyday commands

```bash
docker compose up -d                      # start in the background
docker compose logs -f app worker         # watch the logs
docker compose down                       # stop (keeps all data)
docker compose down -v                    # stop and DELETE everything (database, keys, uploads)
docker compose up --build -d              # rebuild after changing the code
POTVMS_PORT=8080 docker compose up -d     # use another port if 8000 is taken (then open :8080)
```

Run the project tools inside the container:

```bash
docker compose exec app php bin/smoke-test.php
docker compose exec app vendor/bin/phpunit --testsuite Unit,Feature
docker compose exec app php bin/demo-stats.php
```

## Real email (optional)

By default mail is only written to `storage/mail.log` inside the container. To send real mail, create a file named `.env` next to `docker-compose.yml`. It is git-ignored; never commit it.

```
MAIL_DRIVER=smtp
MAIL_USERNAME=info@example.co.zw
MAIL_PASSWORD=your-smtp-password
```

Then restart with `docker compose up -d`. The other `MAIL_*` defaults come from `config/env.example.php`.

## The blockchain integrity layer (optional)

The chain layer (`docs/CHAIN-ARCHITECTURE.md`) is **opt-in**, through a Compose profile:

```bash
docker compose --profile chain up --build
```

Without `--profile chain` none of it starts, and the application runs exactly as described above, with the
chain layer off.

The first run builds four more images. On a warm Docker cache this takes about 4 minutes; after that the whole
stack is ready in about a minute and a half. When the `chain-setup` container prints
`=== chain-setup: done`, sign in as `admin@potvms.test` and open **Chain health** (`/admin/chain`).

| Container | What it does | Without Docker |
|---|---|---|
| `ganache` | The development chain: Ganache 7.9.2 (`-d`, chain 1337, accounts locked) behind the JSON-RPC guard `bridge/scripts/dev-chain.js`. It is persisted in the `chain-data` volume, so a later `up` resumes the **same** chain, and it is published on this machine's loopback only, for MetaMask | `php bin/chain-demo.php up --persist` |
| `chain-setup` | One-shot, after the app has loaded its demo data: deploys the contracts, seeds the demo register on chain, runs one indexer pass, then switches the chain layer on in the shared settings file. It is idempotent: a later start finds everything in place and only checks it | `php bin/chain-demo.php deploy seed index` |
| `bridge` | The Path B signing bridge (system transactions: certificates, audit batches, role grants). It is never published | `php bin/chain-demo.php bridge-up` |
| `indexer` | Mirrors contract events into MariaDB and confirms submitted anchors | `php bin/chain-demo.php indexer-up` |

`worker` and `scheduler` then do the chain work (applying confirmed anchors, sending queued anchors and audit
batches) exactly as `php bin/worker.php` does on a PC.

**MetaMask.** Add the network with RPC URL `http://127.0.0.1:8545`, chain id `1337` and currency `ETH`, then
import the demo accounts (`docs/METAMASK-SETUP.md`). If port 8545 is taken, use
`POTVMS_CHAIN_PORT=8645 docker compose --profile chain up -d` and `http://127.0.0.1:8645` in MetaMask. The chain
is a new one after every `down -v`, so clear MetaMask's activity data then (METAMASK-SETUP §5).

**Switching it off again.** Run `docker compose --profile chain down` (the data is kept), then
`docker compose up -d`. The app turns the layer off by itself when the chain it points at no longer answers. To
start over with a new chain and a new register, run `docker compose --profile chain down -v`.

**What is different from a PC (and why).** Inside a container, `127.0.0.1` means the container itself. So the
bridge and the guard, which listen on loopback only on a PC, get an explicit container network mode here
(`docs/CHAIN-ARCHITECTURE.md` §19):
- The bridge (`BRIDGE_CONTAINER_NETWORK=1`) listens inside its own container and is never published. It accepts
  only callers from the private Compose network, the `Host` name `bridge`, requests without an `Origin`, and the
  `X-Bridge-Secret`.
- The PHP containers reach the bridge as `http://bridge:3001`, which `CHAIN_BRIDGE_PRIVATE_NETWORK` allows (a
  one-label service name only).
- The guard (`--host=0.0.0.0 --allow-host=…`) also answers the service name `ganache` and the published port.
  Web pages are still refused, and wallet extensions still cannot call `evm_*`.

Each of these switches refuses to work outside a container.

`CHAIN_BRIDGE_SECRET` is generated once into the `potvms-state` volume, as `APP_KEY` is. The bridge reads it
from there, so it appears neither in `docker-compose.yml` nor in `docker inspect`. The bridge's signing key is
Ganache's published account 0 key, derived from the public mnemonic when the container starts. The images hold
no key.

**Useful commands:**

```bash
docker compose --profile chain logs -f chain-setup worker bridge indexer
docker compose --profile chain ps                            # which services run (ganache, bridge, indexer, worker)
docker compose exec app php bin/chain-demo.php status        # the node, the deployment, the indexer, anchors per instance
docker compose exec -e INTEGRITY_FORCE=1 app php bin/cron.php integrity-check   # the integrity heartbeat, now
docker compose logs app | grep "verify URL"                  # the demo certificate's public verify link
```

Inside a container `chain-demo.php status` does not list the processes: Ganache, the bridge and the indexer are
compose services it cannot see, so ask `docker compose --profile chain ps` for them.

Time travel (`evm_increaseTime`, the TC34 expiry demonstration) runs from the command line, never from a page.
Send it to `http://127.0.0.1:8545` without an `Origin` header, as `docs/CHAIN-E2E.md` describes. It moves this
chain's clock forward for good, so run `docker compose --profile chain down -v` afterwards.

## Notes

- The database is also reachable from your machine at `127.0.0.1:3307` (user `potvms`, password `potvms-dev`), for a tool such as TablePlus or DBeaver.
- These passwords are for local use only. For a real deployment, see `docs/operations.md`.
- Your own `config/env.php` is never copied into the image; Docker keeps its settings file in the `potvms-state` volume.
- No `node_modules` folder, `.env` file or compiled contracts from your machine goes into an image either (`.dockerignore`): the chain profile's images install their own packages from each `package-lock.json` and compile the contracts themselves.
