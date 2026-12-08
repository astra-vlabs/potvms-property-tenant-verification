<?php

declare(strict_types=1);

/*
 * Docker only: write the settings file POTVMS_ENV_FILE (kept in the potvms-state volume) from
 * config/env.example.php, the values already in that file, and the container's environment
 * (DB_*, MAIL_*, APP_URL, CHAIN_*, …), in that order of precedence.
 *
 * APP_KEY and HASH_PEPPER are generated on the first run and then never changed here: losing
 * them makes every encrypted field and lookup hash unreadable (POTVMS.md §5.15). Rotate them
 * only with bin/rotate-keys.php, which rewrites this same file.
 *
 * The blockchain integrity layer (docs/setup-docker.md, profile "chain"):
 *   - CHAIN_BRIDGE_SECRET is generated once, like the keys, and also written to chain-bridge.env next to the
 *     settings file (BRIDGE_SECRET=…, readable by its owner only) for the bridge container, which cannot read PHP;
 *   - CHAIN_ENABLED is never taken from a plain start. `php docker/make-env.php --chain=on` (the chain-setup
 *     service, once it has deployed, seeded and indexed the chain) switches the layer on, `--chain=off` off. A
 *     plain start (the web role) keeps it on only while the chain it points at still answers, so after a run
 *     with the chain profile, `docker compose up` without it is exactly the application as before.
 */

$target = (string) getenv('POTVMS_ENV_FILE');
if ($target === '') {
    fwrite(STDERR, "POTVMS_ENV_FILE is not set.\n");
    exit(1);
}
$chainSwitch = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--chain=(on|off)$/D', $arg, $m) !== 1) {
        fwrite(STDERR, "Usage: php docker/make-env.php [--chain=on|off]\n");
        exit(2);
    }
    $chainSwitch = $m[1] === 'on';
}

/** @var array<string, mixed> $settings */
$settings = require dirname(__DIR__) . '/config/env.example.php';
if (is_file($target)) {
    /** @var array<string, mixed> $existing */
    $existing = require $target;
    $settings = array_replace($settings, $existing);
}

// Environment values win (empty ones are ignored), cast to the example file's types.
$fromEnvironment = [
    'APP_ENV', 'APP_DEBUG', 'APP_URL', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_TEST_NAME', 'DB_USER', 'DB_PASSWORD',
    'SESSION_SECURE_COOKIE', 'MYSQLDUMP_PATH', 'MYSQL_PATH', 'MAIL_DRIVER', 'MAIL_HOST', 'MAIL_PORT',
    'MAIL_USERNAME', 'MAIL_PASSWORD', 'MAIL_ENCRYPTION', 'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME', 'MAIL_REPLY_TO',
    'CHAIN_RPC_URL', 'CHAIN_ID', 'CHAIN_BRIDGE_URL', 'CHAIN_BRIDGE_PRIVATE_NETWORK', 'CHAIN_DEMO_MODE',
    'CHAIN_DEPLOYMENT_PATH', 'CHAIN_WALLET_RPC_URL', 'CHAIN_NETWORK_NAME', 'CHAIN_AUDIT_BATCH_SECONDS',
];
foreach ($fromEnvironment as $name) {
    $value = getenv($name);
    if ($value === false || $value === '') {
        continue;
    }
    $settings[$name] = match (true) {
        is_bool($settings[$name] ?? null) => filter_var($value, FILTER_VALIDATE_BOOLEAN),
        is_int($settings[$name] ?? null) => (int) $value,
        default => $value,
    };
}

$created = [];
if (($settings['APP_KEY'] ?? '') === '') {
    $settings['APP_KEY'] = 'base64:' . base64_encode(random_bytes(32));
    $created[] = 'APP_KEY';
}
if (($settings['HASH_PEPPER'] ?? '') === '') {
    $settings['HASH_PEPPER'] = bin2hex(random_bytes(32));
    $created[] = 'HASH_PEPPER';
}
if (strlen((string) ($settings['CHAIN_BRIDGE_SECRET'] ?? '')) < 32) {
    $settings['CHAIN_BRIDGE_SECRET'] = bin2hex(random_bytes(32));
    $created[] = 'CHAIN_BRIDGE_SECRET';
}

/** Whether something listens where CHAIN_RPC_URL points (a plain start: is the chain profile running?). */
$chainAnswers = static function (string $url): bool {
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['host'])) {
        return false;
    }
    $socket = @fsockopen((string) $parts['host'], (int) ($parts['port'] ?? 80), $errno, $errstr, 1.5);
    if (!is_resource($socket)) {
        return false;
    }
    fclose($socket);

    return true;
};
$settings['CHAIN_ENABLED'] = $chainSwitch
    ?? (($settings['CHAIN_ENABLED'] ?? false) === true && $chainAnswers((string) ($settings['CHAIN_RPC_URL'] ?? '')));

/** Writes $content next to $file and renames it into place, so a reader never sees a half-written file. */
$write = static function (string $file, string $content): bool {
    $temporary = $file . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($temporary, $content) === false || !chmod($temporary, 0600) || !rename($temporary, $file)) {
        @unlink($temporary);

        return false;
    }

    return true;
};

$php = "<?php\n\ndeclare(strict_types=1);\n\n"
    . "// Written by docker/make-env.php. Keep APP_KEY and HASH_PEPPER: without them the data cannot be read.\n\n"
    . 'return ' . var_export($settings, true) . ";\n";
if (!$write($target, $php)) {
    fwrite(STDERR, "Could not write {$target}.\n");
    exit(1);
}
$bridgeFile = dirname($target) . '/chain-bridge.env';
$secret = (string) $settings['CHAIN_BRIDGE_SECRET'];
if (preg_match('/^[\x21-\x7e]+$/D', $secret) !== 1 || str_contains($secret, "'") || !$write($bridgeFile, "BRIDGE_SECRET='" . $secret . "'\n")) {
    fwrite(STDERR, "Could not write {$bridgeFile} (CHAIN_BRIDGE_SECRET must be printable ASCII without quotes).\n");
    exit(1);
}

echo ($created === []
    ? "Settings updated in {$target} (keys kept)"
    : 'Settings written to ' . $target . '; generated ' . implode(' and ', $created))
    . '; blockchain layer ' . ($settings['CHAIN_ENABLED'] ? 'ON' : 'off') . ".\n";
