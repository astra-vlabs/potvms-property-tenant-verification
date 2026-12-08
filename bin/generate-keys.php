<?php

declare(strict_types=1);

/*
 * Create config/env.php from env.example.php (if missing) and fill in APP_KEY and
 * HASH_PEPPER with fresh random values if they are empty. Never overwrites existing keys.
 *
 *   php bin/generate-keys.php
 */

$configDir = dirname(__DIR__) . '/config';
$envFile = (string) (getenv('POTVMS_ENV_FILE') ?: $configDir . '/env.php'); // POTVMS_ENV_FILE: see config/config.php

if (!is_file($envFile)) {
    copy($configDir . '/env.example.php', $envFile);
    echo "Created {$envFile} from env.example.php\n";
}

$contents = (string) file_get_contents($envFile);
$changed = false;

$replacements = [
    'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
    'HASH_PEPPER' => bin2hex(random_bytes(32)),
];
foreach ($replacements as $name => $value) {
    $pattern = "/('" . $name . "'\\s*=>\\s*)''/";
    if (preg_match($pattern, $contents)) {
        $contents = (string) preg_replace($pattern, '${1}\'' . $value . '\'', $contents);
        echo "Generated {$name}\n";
        $changed = true;
    } else {
        echo "{$name} already set; left unchanged\n";
    }
}

if ($changed) {
    file_put_contents($envFile, $contents);
    @chmod($envFile, 0600);
}
