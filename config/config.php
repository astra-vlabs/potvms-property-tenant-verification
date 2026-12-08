<?php

declare(strict_types=1);

/*
 * Application configuration. Secrets come from config/env.php (git-ignored; copy
 * config/env.example.php and run `php bin/generate-keys.php`). Set the environment
 * variable APP_ENV=testing to point the app at the test database.
 */

// POTVMS_ENV_FILE points elsewhere when the secrets file must live outside the code (Docker keeps it in a volume).
$envFile = (string) (getenv('POTVMS_ENV_FILE') ?: __DIR__ . '/env.php');
if (!is_file($envFile)) {
    throw new RuntimeException('config/env.php is missing. Copy config/env.example.php and run php bin/generate-keys.php.');
}
/** @var array<string, mixed> $env */
$env = require $envFile;

$appEnv = getenv('APP_ENV') ?: (string) ($env['APP_ENV'] ?? 'production');
$testing = $appEnv === 'testing';

// A boolean env value written as true/false, 1/0 or "1"/"0"/"true"/"false"/"yes"/"no" ("false" is false).
$flag = static fn (mixed $value): bool => is_bool($value)
    ? $value
    : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;

return [
    'app' => [
        'name' => 'POTVMS',
        'env' => $appEnv,
        'debug' => (bool) ($env['APP_DEBUG'] ?? false),
        'url' => (string) ($env['APP_URL'] ?? ''),
        'key' => (string) ($env['APP_KEY'] ?? ''),
        // Retired APP_KEYs (base64:...) kept only to DECRYPT data/backups written before a key
        // rotation (bin/rotate-keys.php appends the old key here). New data uses 'key'.
        'previous_keys' => array_values(array_filter((array) ($env['APP_PREVIOUS_KEYS'] ?? []), 'is_string')),
        'hash_pepper' => (string) ($env['HASH_PEPPER'] ?? ''),
        'timezone' => 'Africa/Harare',
    ],

    'database' => [
        'host' => (string) ($env['DB_HOST'] ?? '127.0.0.1'),
        'port' => (int) ($env['DB_PORT'] ?? 3306),
        // Under test, the DB_TEST_NAME environment variable wins, so parallel runs can each use their own database.
        'name' => $testing
            ? (string) (getenv('DB_TEST_NAME') ?: ($env['DB_TEST_NAME'] ?? 'potvms_test'))
            : (string) ($env['DB_NAME'] ?? 'potvms'),
        'user' => (string) ($env['DB_USER'] ?? 'root'),
        'password' => (string) ($env['DB_PASSWORD'] ?? ''),
        'time_zone' => '+02:00', // Africa/Harare, no DST
    ],

    'session' => [
        'cookie_name' => 'POTVMSSESSID',
        'secure_cookie' => (bool) ($env['SESSION_SECURE_COOKIE'] ?? true),
        'idle_timeout' => 1800,      // 30 minutes without activity
        'absolute_timeout' => 28800, // 8 hours after login regardless of activity
        'save_path' => dirname(__DIR__) . '/storage/sessions',
    ],

    // Rate limits (TC26). "failures" buckets count failed attempts; "requests" count every hit.
    'throttle' => [
        'login' => ['max' => 5, 'window' => 900, 'mode' => 'failures'],
        'login_ip' => ['max' => 20, 'window' => 900, 'mode' => 'failures'],
        'recovery' => ['max' => 5, 'window' => 900, 'mode' => 'failures'],
        'recovery_ip' => ['max' => 20, 'window' => 900, 'mode' => 'failures'],
        'verify' => ['max' => 30, 'window' => 60, 'mode' => 'requests'],
        'consent' => ['max' => 10, 'window' => 900, 'mode' => 'failures'],
        'consent_ip' => ['max' => 30, 'window' => 900, 'mode' => 'failures'],
        // Landlord tenant lookups by national ID / TVMS reference: every lookup counts (keyed by user).
        'lookup' => ['max' => 30, 'window' => 3600, 'mode' => 'failures'],
        'lookup_ip' => ['max' => 60, 'window' => 3600, 'mode' => 'failures'],
        'password_change' => ['max' => 5, 'window' => 900, 'mode' => 'failures'],
        'mfa' => ['max' => 5, 'window' => 900, 'mode' => 'failures'],
        'mfa_ip' => ['max' => 20, 'window' => 900, 'mode' => 'failures'],
        'register' => ['max' => 5, 'window' => 3600, 'mode' => 'failures'],
        'register_ip' => ['max' => 10, 'window' => 3600, 'mode' => 'failures'],
        // Global (IP-independent) registration limits, keyed by the typed email and by the
        // identity number's lookup hash: stops probing one number from many addresses/IPs.
        'register_email' => ['max' => 5, 'window' => 86400, 'mode' => 'failures'],
        'register_identity' => ['max' => 3, 'window' => 86400, 'mode' => 'failures'],
        'password_change_ip' => ['max' => 20, 'window' => 900, 'mode' => 'failures'],
        // Chain layer (docs/CHAIN-ARCHITECTURE.md §16), keyed by the signed-in user (from any IP):
        // wallet-binding challenges issued, binding attempts that failed verification, and Path A
        // transaction hashes posted back by the browser (review F7: a pile of unknown hashes).
        'wallet_nonce' => ['max' => 10, 'window' => 900, 'mode' => 'failures'],
        'wallet_bind' => ['max' => 5, 'window' => 900, 'mode' => 'failures'],
        'chain_tx' => ['max' => 30, 'window' => 900, 'mode' => 'failures'],
        // Households: every attempt by a head of household to register someone by identity number
        // counts (keyed by the head's account + IP, and by IP), so the duplicate answer is no oracle.
        'household_member' => ['max' => 20, 'window' => 3600, 'mode' => 'failures'],
        'household_member_ip' => ['max' => 40, 'window' => 3600, 'mode' => 'failures'],
        // Stakeholder lookups with history (new-upgrade/LOOKUPS-PLAN.md): every ZRP, verifier, ZIMRA, council and
        // admin lookup counts, matched or not, per user (from any IP) and per institution (all its staff together).
        'stakeholder_lookup' => ['max' => 30, 'window' => 3600, 'mode' => 'failures'],
        'stakeholder_lookup_institution' => ['max' => 200, 'window' => 3600, 'mode' => 'failures'],
    ],

    // Business defaults; the live values are editable by the platform admin in the settings table.
    'defaults' => [
        'certificate_validity_days' => 90,
        'zrp_max_access_days' => 30,
        'rating_retention_months' => 24,
        'inactive_account_days' => 90,
        'consent_token_hours' => 72,
        'registration_verify_hours' => 48,
        'zrp_tenant_notice_days' => 30,
        'zrp_notice_max_deferral_days' => 90,
        'household_por_validity_days' => 180,
        'mfa_pending_seconds' => 300,
    ],

    'uploads' => [
        'max_bytes' => 5 * 1024 * 1024,
        'allowed_mime' => ['application/pdf', 'image/jpeg', 'image/png'],
    ],

    // Multi-factor authentication (TOTP, RFC 6238) — §5.1: mandatory for these role keys.
    'mfa' => [
        'required_roles' => ['platform_admin', 'institution.supervisor'],
        'issuer' => 'POTVMS',
        'recovery_codes' => 10,
    ],

    // Deferred account actions (registration, password recovery, registration link resend). Each action takes
    // at least slot_ms in the worker / cron / PHP-FPM path, so a handler that finds an account
    // (and writes a link and a queued email) costs the same wall time as one that finds nothing.
    'deferred_actions' => [
        'slot_ms' => 250,
    ],

    // Outgoing mail (§5.1 recovery, registration, §5.9 notices). Tests never touch the network.
    'mail' => [
        'driver' => $testing ? 'array' : (string) ($env['MAIL_DRIVER'] ?? 'log'),
        'host' => (string) ($env['MAIL_HOST'] ?? ''),
        'port' => (int) ($env['MAIL_PORT'] ?? 465),
        'username' => (string) ($env['MAIL_USERNAME'] ?? ''),
        'password' => (string) ($env['MAIL_PASSWORD'] ?? ''),
        'encryption' => (string) ($env['MAIL_ENCRYPTION'] ?? 'ssl'),
        'from_address' => (string) ($env['MAIL_FROM_ADDRESS'] ?? 'POTVMS@syndicated.co.zw'),
        'from_name' => (string) ($env['MAIL_FROM_NAME'] ?? 'POTVMS'),
        'reply_to' => (string) ($env['MAIL_REPLY_TO'] ?? ''),
        // Test runs log to their own file so the dev mail log only ever shows real activity.
        'log_path' => $testing
            ? dirname(__DIR__) . '/storage/logs/mail-testing.log'
            : dirname(__DIR__) . '/' . ltrim((string) ($env['MAIL_LOG_PATH'] ?? 'storage/mail.log'), '/'),
        'timeout' => 15,
        // Queued messages are each delivered in their own child process, up to this many at once,
        // so one message's SMTP session never delays another's (OutboxDispatcher::dispatchIsolated).
        // Message counts never depend on whether an account exists (decoys fill in), so a full pool
        // reveals nothing; a real SMTP session still holds a slot longer than a decoy, so the pool is
        // kept above what ONE client can queue at once — recovery_ip + register_ip immediate messages
        // (registrations' second messages are spread over 5–30 minutes) — see MailPoolSizingTest.
        'concurrency' => 32,
        // Never deliver to reserved/test domains (RFC 2606/6761): demo accounts use them.
        'suppress_domains' => ['test', 'local', 'localhost', 'example', 'invalid', 'example.com', 'example.org', 'example.net'],
    ],

    // Blockchain integrity layer (docs/CHAIN-ARCHITECTURE.md §7, §13). Off by default: with 'enabled'
    // false nothing in the application touches a chain. Under APP_ENV=testing config/env.php's
    // CHAIN_ENABLED is ignored (every existing test runs with the layer off); a test process opts in
    // with the CHAIN_ENABLED environment variable. The Node bridge and indexer get these values
    // through `php bin/chain-env.php`, which writes bridge/.env and indexer/.env (one source of truth).
    'chain' => [
        'enabled' => $testing ? $flag(getenv('CHAIN_ENABLED') ?: false) : $flag($env['CHAIN_ENABLED'] ?? false),
        'rpc_url' => (string) ($env['CHAIN_RPC_URL'] ?? 'http://127.0.0.1:8545'),
        // 1337 = the Ganache development chain. Any other id is refused unless allow_production_chain.
        'chain_id' => (int) ($env['CHAIN_ID'] ?? 1337),
        // The localhost-only Node signing bridge (Path B) and the shared secret it requires (X-Bridge-Secret).
        'bridge_url' => (string) ($env['CHAIN_BRIDGE_URL'] ?? 'http://127.0.0.1:3001'),
        'bridge_secret' => (string) ($env['CHAIN_BRIDGE_SECRET'] ?? ''),
        // Docker only (docs/setup-docker.md, CHAIN-ARCHITECTURE.md §19): the bridge URL may name a compose service
        // (http://bridge:3001) instead of localhost, the bridge running in its own container network mode.
        'bridge_private_network' => $flag($env['CHAIN_BRIDGE_PRIVATE_NETWORK'] ?? false),
        // Demo-only controls (e.g. "Simulate tampering"); honoured only when APP_ENV=local.
        'demo_mode' => $flag($env['CHAIN_DEMO_MODE'] ?? false),
        'allow_production_chain' => $flag($env['ALLOW_PRODUCTION_CHAIN'] ?? false),
        // storage/chain/deployment.json, written by contracts/scripts/deploy.js (addresses + ABIs).
        'deployment_path' => (static function (string $path): string {
            return preg_match('#^([A-Za-z]:)?[\\\\/]#', $path) === 1 ? $path : dirname(__DIR__) . '/' . ltrim($path, '/');
        })((string) ($env['CHAIN_DEPLOYMENT_PATH'] ?? 'storage/chain/deployment.json')),
        // Written to indexer/.env by bin/chain-env.php (INDEXER_POLL_MS, INDEXER_CONFIRMATIONS).
        'indexer_poll_ms' => 1000,
        'indexer_confirmations' => 0,
        // What MetaMask is told when it adds the network (wallet_addEthereumChain): the browser reaches the
        // chain through the dev-chain guard on CHAIN_RPC_URL's port (§15 F8), never Ganache directly.
        'wallet_rpc_url' => (string) ($env['CHAIN_WALLET_RPC_URL'] ?? ($env['CHAIN_RPC_URL'] ?? 'http://127.0.0.1:8545')),
        'network_name' => (string) ($env['CHAIN_NETWORK_NAME'] ?? 'POTVMS development chain'),
        // The anchor-chain job builds the next audit Merkle batch at most this often (seconds), and only
        // once the previous batch has settled on chain (§16).
        'audit_batch_seconds' => (int) ($env['CHAIN_AUDIT_BATCH_SECONDS'] ?? 300),
        'audit_batch_max' => 2000,
        // The chain health dashboard's INDICATIVE cost of the gas the register used (/admin/chain; dissertation
        // Chapter 1.8): an assumed gas price (gwei) and ETH price (US dollars), not a quote. The development chain
        // charges nothing real. The scenarios are the gas prices of its sensitivity rows.
        'cost_gas_price_gwei' => (float) ($env['CHAIN_COST_GAS_PRICE_GWEI'] ?? 10),
        'cost_eth_usd' => (float) ($env['CHAIN_COST_ETH_USD'] ?? 2500),
        'cost_scenarios_gwei' => [1, 10, 50],
    ],

    'backup' => [
        'mysqldump' => (string) ($env['MYSQLDUMP_PATH'] ?? 'mysqldump'),
        'mysql' => (string) ($env['MYSQL_PATH'] ?? 'mysql'),
        'directory' => dirname(__DIR__) . '/storage/backups',
        'keep_days' => 14,
    ],
];
