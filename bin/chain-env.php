<?php

declare(strict_types=1);

/*
 * Writes bridge/.env and indexer/.env (both git-ignored) from the PHP configuration, so config/env.php
 * stays the one source of truth for the chain layer (docs/CHAIN-ARCHITECTURE.md §13). Re-run it after
 * changing any CHAIN_* key or the database settings.
 *
 *   php bin/chain-env.php                    write both files
 *   php bin/chain-env.php --print            show what would be written (secrets masked), write nothing
 *   php bin/chain-env.php --bridge=<file> --indexer=<file>   write elsewhere
 *
 * bridge/.env    CHAIN_RPC_URL, CHAIN_ID, DEPLOYMENT_PATH, ALLOW_PRODUCTION_CHAIN,
 *                BRIDGE_PORT (from CHAIN_BRIDGE_URL), BRIDGE_SECRET (CHAIN_BRIDGE_SECRET), BRIDGE_SIGNER_KEY
 * indexer/.env   CHAIN_RPC_URL, CHAIN_ID, DEPLOYMENT_PATH, ALLOW_PRODUCTION_CHAIN,
 *                DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD, INDEXER_POLL_MS, INDEXER_CONFIRMATIONS
 *
 * Rules:
 *   - config/env.php is never written. An empty or short CHAIN_BRIDGE_SECRET is not invented here: the
 *     script prints how to set one and leaves bridge/.env alone (exit 1).
 *   - BRIDGE_SIGNER_KEY is not PHP configuration. A value already in bridge/.env is kept. Otherwise, on
 *     the development chain (1337) only, it is Ganache's published account 0 key, derived from the public
 *     mnemonic by contracts/scripts/dev-accounts.js (so the repository holds no key). On any other chain
 *     the operator puts the key in bridge/.env by hand, and a published Ganache key is refused.
 *   - A chain id other than 1337 is refused unless ALLOW_PRODUCTION_CHAIN is set; the bridge URL must be
 *     localhost (the bridge never listens beyond 127.0.0.1).
 */

use App\Core\Config;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$options = getopt('', ['print', 'bridge:', 'indexer:', 'help']);
if (isset($options['help'])) {
    echo "Usage: php bin/chain-env.php [--print] [--bridge=<file>] [--indexer=<file>]\n";
    exit(0);
}
$print = isset($options['print']);
$bridgeFile = (string) ($options['bridge'] ?? $basePath . '/bridge/.env');
$indexerFile = (string) ($options['indexer'] ?? $basePath . '/indexer/.env');

$config = Config::load($basePath . '/config');
$chain = (array) $config->get('chain', []);
$database = (array) $config->get('database', []);
$chainId = (int) ($chain['chain_id'] ?? 1337);
$allowProduction = (bool) ($chain['allow_production_chain'] ?? false);
$problems = [];

try {
    ChainDeployment::assertChainAllowed($chainId, $allowProduction);
} catch (ChainDeploymentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

$rpcUrl = (string) ($chain['rpc_url'] ?? '');
if (preg_match('#^https?://[^\s]+$#i', $rpcUrl) !== 1) {
    fwrite(STDERR, "CHAIN_RPC_URL must be an http(s) URL.\n");
    exit(1);
}
$bridgeUrl = parse_url((string) ($chain['bridge_url'] ?? ''));
if (!is_array($bridgeUrl) || !in_array(strtolower((string) ($bridgeUrl['host'] ?? '')), ['127.0.0.1', 'localhost', '[::1]'], true)) {
    fwrite(STDERR, "CHAIN_BRIDGE_URL must point at localhost (e.g. http://127.0.0.1:3001): the bridge is never exposed.\n");
    exit(1);
}
$bridgePort = (int) ($bridgeUrl['port'] ?? 3001);

// A deployment file inside the repository is written relative (both services resolve it against the root).
$deployment = str_replace('\\', '/', (string) ($chain['deployment_path'] ?? $basePath . '/storage/chain/deployment.json'));
$root = str_replace('\\', '/', $basePath) . '/';
if (str_starts_with($deployment, $root)) {
    $deployment = substr($deployment, strlen($root));
}

$common = [
    'CHAIN_RPC_URL' => $rpcUrl,
    'CHAIN_ID' => (string) $chainId,
    'DEPLOYMENT_PATH' => $deployment,
    'ALLOW_PRODUCTION_CHAIN' => $allowProduction ? '1' : '0',
];

/**
 * KEY=VALUE pairs of an existing .env file (simple form: what this script writes).
 *
 * @return array<string, string>
 */
$readEnv = static function (string $file): array {
    $out = [];
    if (!is_file($file)) {
        return $out;
    }
    foreach (preg_split('/\r?\n/', (string) file_get_contents($file)) ?: [] as $line) {
        if (preg_match('/^\s*([A-Z_][A-Z0-9_]*)\s*=\s*(.*)$/', $line, $m) !== 1) {
            continue;
        }
        $value = trim($m[2]);
        if (strlen($value) >= 2 && $value[0] === "'" && str_ends_with($value, "'")) {
            $value = substr($value, 1, -1);
        }
        $out[$m[1]] = $value;
    }

    return $out;
};

/**
 * One .env line: bare when the value is plain, single-quoted (literal) otherwise.
 */
$line = static function (string $key, string $value): string {
    if (preg_match('/^[A-Za-z0-9_.:\/@+=,-]*$/', $value) === 1) {
        return $key . '=' . $value;
    }
    if (!str_contains($value, "'") && preg_match('/[\r\n]/', $value) !== 1) {
        return $key . "='" . $value . "'";
    }
    throw new InvalidArgumentException($key . ' contains both a quote and characters that need quoting; choose another value.');
};

$render = static function (string $title, array $values) use ($line): string {
    $text = "# Generated by `php bin/chain-env.php` from config/env.php ({$title}). Do not edit: change\n"
        . "# config/env.php and re-run the script. Git-ignored; readable by its owner only.\n";
    foreach ($values as $key => $value) {
        $text .= $line($key, (string) $value) . "\n";
    }

    return $text;
};

$mask = static fn (array $values): array => array_map(
    static fn (string $key, string $value): string => in_array($key, ['BRIDGE_SECRET', 'BRIDGE_SIGNER_KEY', 'DB_PASSWORD'], true) && $value !== ''
        ? '(set, ' . strlen($value) . ' characters)' : $value,
    array_keys($values),
    array_values($values),
);

/** Ganache account 0's published key, derived by contracts/scripts/dev-accounts.js (null if Node is unavailable). */
$devKey = static function () use ($basePath): ?string {
    $script = $basePath . '/contracts/scripts/dev-accounts.js';
    if (!is_file($script) || !is_dir($basePath . '/contracts/node_modules/ethers')) {
        return null;
    }
    $output = [];
    exec('node ' . escapeshellarg($script) . ' --private-key=0 2>&1', $output, $code);
    $key = trim(implode('', $output));

    return $code === 0 && preg_match('/^0x[0-9a-f]{64}$/', $key) === 1 ? $key : null;
};

// ------------------------------------------------------------------ indexer/.env
$indexer = $common + [
    'DB_HOST' => (string) ($database['host'] ?? '127.0.0.1'),
    'DB_PORT' => (string) ($database['port'] ?? 3306),
    'DB_NAME' => (string) ($database['name'] ?? 'potvms'),
    'DB_USER' => (string) ($database['user'] ?? 'root'),
    'DB_PASSWORD' => (string) ($database['password'] ?? ''),
    'INDEXER_POLL_MS' => (string) ($chain['indexer_poll_ms'] ?? 1000),
    'INDEXER_CONFIRMATIONS' => (string) ($chain['indexer_confirmations'] ?? 0),
];

// ------------------------------------------------------------------ bridge/.env
$secret = (string) ($chain['bridge_secret'] ?? '');
$existing = $readEnv($bridgeFile);
$signerKey = (string) ($existing['BRIDGE_SIGNER_KEY'] ?? '');
$bridge = null;
if (strlen($secret) < 32) {
    $problems[] = 'CHAIN_BRIDGE_SECRET is ' . ($secret === '' ? 'empty' : 'shorter than 32 characters')
        . ". Add a random one to config/env.php, e.g.\n"
        . "      'CHAIN_BRIDGE_SECRET' => '" . bin2hex(random_bytes(32)) . "',\n"
        . "    then run php bin/chain-env.php again. bridge/.env was not written.";
} else {
    if ($chainId === ChainDeployment::DEV_CHAIN_ID) {
        if ($signerKey === '') {
            $signerKey = $devKey() ?? '';
            if ($signerKey === '') {
                $problems[] = 'Could not derive the development signer key (run npm install in contracts/, then re-run). '
                    . 'BRIDGE_SIGNER_KEY left empty.';
            }
        }
    } else {
        $dev = $devKey();
        if ($signerKey !== '' && $dev !== null && strtolower($signerKey) === $dev) {
            fwrite(STDERR, "Refusing: bridge/.env holds Ganache's PUBLISHED account 0 key, and CHAIN_ID is {$chainId}, not 1337.\n");
            exit(1);
        }
        if ($signerKey === '') {
            $problems[] = "CHAIN_ID {$chainId} is not the development chain: put the system signer key in bridge/.env as BRIDGE_SIGNER_KEY yourself "
                . "(never commit it), then re-run.";
        }
    }
    $bridge = $common + [
        'BRIDGE_PORT' => (string) $bridgePort,
        'BRIDGE_SECRET' => $secret,
        'BRIDGE_SIGNER_KEY' => $signerKey,
    ];
}

// ------------------------------------------------------------------ write / print
$targets = ['indexer' => [$indexerFile, $indexer]];
if ($bridge !== null) {
    $targets = ['bridge' => [$bridgeFile, $bridge]] + $targets;
}
if ($chainId === ChainDeployment::DEV_CHAIN_ID) {
    echo "=== DEVELOPMENT CHAIN 1337: public Ganache test keys, no real value ===\n";
}
foreach ($targets as $name => [$file, $values]) {
    try {
        $text = $render($name, $values);
    } catch (InvalidArgumentException $e) {
        $problems[] = $e->getMessage() . ' ' . $name . '/.env was not written.';
        continue;
    }
    if ($print) {
        echo "--- {$file}\n";
        foreach ($mask($values) as $i => $shown) {
            echo array_keys($values)[$i] . '=' . $shown . "\n";
        }
        continue;
    }
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0775, true);
    }
    file_put_contents($file, $text);
    if (DIRECTORY_SEPARATOR === '/') {
        chmod($file, 0600);
    }
    echo "Wrote {$file}\n";
}
foreach ($problems as $problem) {
    fwrite(STDERR, 'NOTE: ' . $problem . "\n");
}
exit($problems === [] ? 0 : 1);
