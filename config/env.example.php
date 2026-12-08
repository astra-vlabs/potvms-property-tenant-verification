<?php

declare(strict_types=1);

/*
 * Copy to config/env.php (git-ignored) and run `php bin/generate-keys.php` to fill APP_KEY
 * and HASH_PEPPER. env.php must be readable only by the PHP process user.
 *
 * Losing APP_KEY makes every encrypted field unreadable; losing HASH_PEPPER breaks every
 * lookup hash. Back both up separately from the database (POTVMS.md §5.15).
 */

return [
    'APP_ENV' => 'local',          // local | production (APP_ENV=testing env var overrides for tests)
    'APP_DEBUG' => true,           // must be false in production
    'APP_URL' => 'http://localhost:8000',
    'APP_KEY' => '',               // base64:<32 random bytes>, AES-256-GCM field encryption key
    'APP_PREVIOUS_KEYS' => [],     // retired APP_KEYs, kept by bin/rotate-keys.php to read old data/backups
    'HASH_PEPPER' => '',           // >= 32 random bytes, HMAC key for lookup hashes

    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => 3306,
    'DB_NAME' => 'potvms',
    'DB_TEST_NAME' => 'potvms_test',
    'DB_USER' => 'root',
    'DB_PASSWORD' => '',

    'SESSION_SECURE_COOKIE' => false, // true in production (HTTPS only)
    'MYSQLDUMP_PATH' => 'mysqldump',      // full path if not on PATH, e.g. C:/xampp/mysql/bin/mysqldump.exe
    'MYSQL_PATH' => 'mysql',              // mysql client used by bin/restore.php

    // ─── Mailer (SMTP) ─────────────────────────────
    // MAIL_PASSWORD comes from your secret store — never commit it.
    'MAIL_DRIVER' => 'log',               // smtp | log (APP_ENV=testing always uses an in-memory driver)
    'MAIL_HOST' => 'mail.spacemail.com',
    'MAIL_PORT' => 465,
    'MAIL_USERNAME' => '',
    'MAIL_PASSWORD' => '',
    'MAIL_ENCRYPTION' => 'ssl',           // ssl (SMTPS, port 465) | tls (STARTTLS, port 587)
    'MAIL_FROM_ADDRESS' => 'POTVMS@syndicated.co.zw',
    'MAIL_FROM_NAME' => 'POTVMS — Verified Residence, Trusted Records',
    'MAIL_REPLY_TO' => 'info@astraminds.co.zw',
    'MAIL_LOG_PATH' => 'storage/mail.log',

    // ─── Blockchain integrity layer (docs/CHAIN-ARCHITECTURE.md §7, §13) ───
    // Off by default; nothing touches a chain while CHAIN_ENABLED is false. After changing any of
    // these, run `php bin/chain-env.php` to regenerate bridge/.env and indexer/.env for the Node
    // services (the PHP config stays the one source of truth).
    'CHAIN_ENABLED' => false,
    'CHAIN_RPC_URL' => 'http://127.0.0.1:8545',   // Ganache: npx ganache@7.9.2 -d --chain.chainId 1337 --chain.hardfork shanghai
    'CHAIN_ID' => 1337,                           // 1337 = development chain (public Ganache test keys, no real value)
    'CHAIN_BRIDGE_URL' => 'http://127.0.0.1:3001', // the Node signing bridge; localhost only, never exposed
    'CHAIN_BRIDGE_SECRET' => '',                  // >= 32 random characters, e.g. php -r "echo bin2hex(random_bytes(32));"
    'CHAIN_DEMO_MODE' => false,                   // demo controls such as "Simulate tampering" (APP_ENV=local only)
    'ALLOW_PRODUCTION_CHAIN' => false,            // must stay false unless deliberately targeting a chain id other than 1337
    'CHAIN_DEPLOYMENT_PATH' => 'storage/chain/deployment.json', // written by contracts/scripts/deploy.js
    // Optional (docs/CHAIN-ARCHITECTURE.md §16, docs/METAMASK-SETUP.md): the RPC URL MetaMask is given when it
    // adds the network (default CHAIN_RPC_URL, the dev-chain guard's port), the network's display name, and how
    // often the anchor-chain job builds an audit Merkle batch (seconds).
    // 'CHAIN_WALLET_RPC_URL' => 'http://127.0.0.1:8545',
    // 'CHAIN_NETWORK_NAME' => 'POTVMS development chain',
    // 'CHAIN_AUDIT_BATCH_SECONDS' => 300,
    // Docker only (docs/setup-docker.md): the bridge is reached by its compose service name, http://bridge:3001.
    // 'CHAIN_BRIDGE_PRIVATE_NETWORK' => false,
    // Optional: the assumptions behind the chain health dashboard's INDICATIVE cost of the register's gas
    // (/admin/chain): a gas price in gwei and an ETH price in US dollars. Not a quote; the dev chain charges nothing.
    // 'CHAIN_COST_GAS_PRICE_GWEI' => 10,
    // 'CHAIN_COST_ETH_USD' => 2500,
];
