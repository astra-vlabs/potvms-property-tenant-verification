<?php

declare(strict_types=1);

/*
 * One-click launcher for Windows: start.bat (at the repository root) finds PHP 8.2 and runs this script, which sets
 * up whatever POTVMS still needs on the machine and then starts the whole system.
 *
 *   start.bat                    set up what is missing, then start everything and open the browser
 *   start.bat stop               stop everything the launcher started (MariaDB only if the launcher started it)
 *   start.bat status             what is running
 *   start.bat help               every option (--no-chain, --chain, --reset-chain, --fresh-db, --setup-only, ...)
 *   (php bin/launcher.php takes the same arguments.)
 *
 * Every step checks the real state before it does anything, so the first run does the full setup, a later run
 * only checks and starts, and a run after something went missing (vendor/ deleted, MariaDB stopped, a new
 * migration, a half-finished chain build) repairs just that:
 *   1 PHP          PHP 8.2+ with the extensions POTVMS uses; a missing one whose DLL ships with PHP is switched on in
 *                  php.ini (the original is kept as php.ini.potvms-backup) and the launcher restarts itself
 *   2 packages     composer install when vendor/ is missing or composer.lock changed (Composer is downloaded and
 *                  checksum-verified when none is installed)
 *   3 settings     config/env.php from bin/generate-keys.php when missing; an empty CHAIN_BRIDGE_SECRET is generated
 *                  and XAMPP's mysqldump/mysql paths filled in. Existing keys are never replaced.
 *   4 database     MariaDB answering (XAMPP's is started, hidden, when it is local and down), migrations applied
 *   5 demo data    database/seed.php when the database has no accounts; otherwise a check that the keys in
 *                  config/env.php can read the data that is there
 *   6 smoke test   bin/smoke-test.php
 *   7 blockchain   (unless --no-chain; Node 22+) npm ci in contracts/, bridge/ and indexer/ when needed, the
 *                  contracts compiled, then the saved dev chain resumed (chain-demo up --persist bridge-up
 *                  indexer-up) or, the first time or when it is gone, built with bin/demo-reset.php. When it cannot
 *                  be set up, POTVMS starts without it and says why (with --chain, the launcher stops instead).
 *   8 start        the web server, the worker and the scheduler (bin/cron.php all every 15 minutes), each in its own
 *                  minimised window that restarts it if it stops; then the browser
 *
 * config/env.php is never edited to switch the chain on (docs/architecture-and-domain-rules.md): everything the launcher runs gets
 * POTVMS_ENV_FILE=storage/launcher/env-overlay.php, which is config/env.php plus CHAIN_ENABLED and CHAIN_DEMO_MODE.
 * The chain tools get env-overlay-chain.php (the same with the chain on), so the running services switch to the chain
 * only once it is built. The launcher keeps its state, PID records and logs in storage/launcher/ (launcher.log has the full output of every
 * tool it ran; web.log, worker.log and scheduler.log the services'). It uses nothing from vendor/ before step 2.
 * Exit codes: 0 done, 1 failed (the reason is printed), 2 usage, 3 php.ini was changed so run it again (start.bat does
 * that once, with POTVMS_LAUNCHER_RESTARTED=1).
 */

const LAUNCHER_EXTENSIONS = [
    'ctype', 'curl', 'dom', 'filter', 'gd', 'hash', 'iconv', 'json', 'libxml', 'mbstring', 'openssl', 'pdo',
    'pdo_mysql', 'phar', 'simplexml', 'tokenizer', 'xmlwriter', 'zip', 'zlib',
];
const LAUNCHER_NODE_MAJOR = 22;
/** Per Node package: files its tools actually run (an interrupted npm ci leaves folders without them). */
const LAUNCHER_NODE_PACKAGES = [
    'contracts' => ['node_modules/hardhat/internal/cli/bootstrap.js', 'node_modules/@nomicfoundation/hardhat-toolbox/package.json'],
    'bridge' => ['node_modules/ganache/dist/node/cli.js', 'node_modules/ethers/package.json'],
    'indexer' => ['node_modules/mysql2/package.json'],
];
const LAUNCHER_SERVICES = [
    'web' => 'POTVMS Web server',
    'worker' => 'POTVMS Worker',
    'scheduler' => 'POTVMS Scheduler',
];
const LAUNCHER_SCHEDULER_SECONDS = 900;
const LAUNCHER_SERVICE_LOG_BYTES = 5 * 1024 * 1024;

// ------------------------------------------------------------------ helpers

/** Prints a detail line under the current step. */
function launcher_say(string $text): void
{
    echo '      ' . $text . "\n";
}

/** A path as Windows users type it. */
function launcher_win(string $path): string
{
    return str_replace('/', '\\', $path);
}

function launcher_log(string $file, string $text): void
{
    @file_put_contents($file, $text, FILE_APPEND);
}

/**
 * The environment of every program the launcher runs: its own, minus variables that would point the tools
 * elsewhere (another settings file, a test database, forced cron runs), plus what $set adds (kept for later calls).
 *
 * @param array<string, string> $set
 * @return array<string, string>
 */
function launcher_env(array $set = []): array
{
    static $extra = [
        'HARDHAT_DISABLE_TELEMETRY_PROMPT' => 'true',
        'NO_UPDATE_NOTIFIER' => '1',
        'npm_config_update_notifier' => 'false',
        'COMPOSER_NO_AUDIT' => '1',
    ];
    $extra = array_replace($extra, $set);
    $drop = ['POTVMS_ENV_FILE', 'APP_ENV', 'DB_TEST_NAME', 'CHAIN_ENABLED', 'INTEGRITY_FORCE', 'ANALYTICS_FORCE', 'BACKUP_FORCE'];
    $env = [];
    foreach (getenv() as $name => $value) {
        if (!in_array(strtoupper((string) $name), $drop, true)) {
            $env[(string) $name] = (string) $value;
        }
    }

    return array_replace($env, $extra);
}

/**
 * Runs a program in the foreground (input from NUL, errors merged into the output), relaying its output with
 * $indent (nothing when null) and appending all of it to $log. Returns [exit code, its last 40 lines].
 *
 * @param list<string> $cmd
 * @param array<string, string> $extraEnv
 * @return array{0: int, 1: list<string>}
 */
function launcher_run(array $cmd, string $cwd, string $log, ?string $indent = '        ', array $extraEnv = []): array
{
    $handle = @fopen($log, 'ab');
    if ($handle !== false) {
        fwrite($handle, "\n[" . date('Y-m-d H:i:s') . '] $ ' . implode(' ', $cmd) . "\n");
    }
    $process = proc_open(
        $cmd,
        [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $cwd,
        array_replace(launcher_env(), $extraEnv),
    );
    if (!is_resource($process)) {
        if ($handle !== false) {
            fclose($handle);
        }

        return [127, ['Could not run ' . $cmd[0]]];
    }
    $tail = [];
    while (($line = fgets($pipes[1])) !== false) {
        if ($handle !== false) {
            fwrite($handle, $line);
        }
        $line = rtrim($line, "\r\n");
        $cut = strrpos($line, "\r"); // progress output redraws its line: keep what it ended as
        if ($cut !== false) {
            $line = substr($line, $cut + 1);
        }
        $tail[] = $line;
        if (count($tail) > 40) {
            array_shift($tail);
        }
        if ($indent !== null && trim($line) !== '') {
            echo $indent . $line . "\n";
        }
    }
    fclose($pipes[1]);
    $code = proc_close($process);
    if ($handle !== false) {
        fwrite($handle, "[exit {$code}]\n");
        fclose($handle);
    }

    return [$code, $tail];
}

/**
 * Runs a PowerShell script and returns its output lines.
 *
 * @return list<string>
 */
function launcher_powershell(string $script): array
{
    $script = '[Console]::OutputEncoding = [Text.Encoding]::UTF8; $ProgressPreference = "SilentlyContinue"; ' . $script;
    $encoded = base64_encode((string) mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'));
    $process = proc_open(
        ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-EncodedCommand', $encoded],
        [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['file', 'NUL', 'w']],
        $pipes,
        null,
        launcher_env(),
    );
    if (!is_resource($process)) {
        return [];
    }
    $out = trim((string) stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    proc_close($process);

    return $out === '' ? [] : (preg_split('/\r?\n/', $out) ?: []);
}

/**
 * Starts $file with $arguments (one command-line string) in its own window ('Minimized' or 'Hidden') that outlives
 * the launcher, and returns its process id. It goes through PowerShell's Start-Process, so the new process inherits
 * none of the launcher's handles (bin/chain-demo.php's demo_spawn does the same, for the same reason).
 */
function launcher_spawn(string $file, string $arguments, string $cwd, string $style): int
{
    foreach ([$file, $arguments, $cwd] as $part) {
        if (preg_match('/[%!^\r\n]/', $part) === 1) {
            throw new RuntimeException("Cannot start a process with % ! or ^ in its path: {$part}"
                . "\nMove POTVMS to a folder whose path has none of them.");
        }
    }
    $quote = static fn (string $s): string => "'" . str_replace("'", "''", $s) . "'";
    $out = launcher_powershell(
        '$ErrorActionPreference = "Stop"; $p = Start-Process -FilePath ' . $quote($file) . ' -WorkingDirectory ' . $quote($cwd)
        . ' -ArgumentList ' . $quote($arguments) . ' -WindowStyle ' . $style . ' -PassThru; "pid=" + $p.Id',
    );
    foreach ($out as $line) {
        if (preg_match('/^pid=(\d+)\s*$/', $line, $m) === 1) {
            return (int) $m[1];
        }
    }
    throw new RuntimeException('Windows did not start ' . basename($file) . '.');
}

/**
 * The processes among $pids that are running: pid => [name, command line].
 *
 * @param list<int> $pids
 * @return array<int, array{name: string, cmd: string}>
 */
function launcher_processes(array $pids): array
{
    $pids = array_values(array_unique(array_filter($pids, static fn (int $pid): bool => $pid > 0)));
    if ($pids === []) {
        return [];
    }
    $filter = implode(' OR ', array_map(static fn (int $pid): string => 'ProcessId=' . $pid, $pids));
    $found = [];
    $out = launcher_powershell('Get-CimInstance Win32_Process -Filter "' . $filter . '"'
        . ' | ForEach-Object { "{0}`t{1}`t{2}" -f $_.ProcessId, $_.Name, $_.CommandLine }');
    foreach ($out as $line) {
        $cols = explode("\t", $line, 3);
        if (count($cols) === 3 && ctype_digit($cols[0])) {
            $found[(int) $cols[0]] = ['name' => strtolower($cols[1]), 'cmd' => str_replace('\\', '/', $cols[2])];
        }
    }

    return $found;
}

function launcher_port_open(string $host, int $port): bool
{
    $socket = @fsockopen($host, $port, $errno, $errstr, 1.0);
    if (is_resource($socket)) {
        fclose($socket);

        return true;
    }

    return false;
}

/** "name.exe (pid N)" of the program listening on a local TCP port, or null when unknown. */
function launcher_port_owner(int $port): ?string
{
    exec('netstat -ano -p TCP 2>NUL', $out);
    foreach ($out as $line) {
        $cols = preg_split('/\s+/', trim($line)) ?: [];
        if (count($cols) >= 5 && strtoupper($cols[3]) === 'LISTENING' && str_ends_with($cols[1], ':' . $port)) {
            $pid = (int) $cols[4];
            $names = [];
            exec('tasklist /FI "PID eq ' . $pid . '" /FO CSV /NH 2>NUL', $names);
            $cells = str_getcsv($names[0] ?? '');

            return (isset($cells[1]) && (int) $cells[1] === $pid ? $cells[0] . ' ' : '') . "(pid {$pid})";
        }
    }

    return null;
}

/** 'potvms' when POTVMS answers /health at $url, 'other' when something else answers there, null when nothing does. */
function launcher_health(string $url): ?string
{
    $context = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]);
    $body = @file_get_contents($url . '/health', false, $context);
    if ($body === false) {
        return null;
    }
    $json = json_decode($body, true);

    return is_array($json) && isset($json['status'], $json['database']) ? 'potvms' : 'other';
}

/** The genesis block hash of the chain at $rpcUrl, or null when it does not answer. */
function launcher_genesis(string $rpcUrl): ?string
{
    $request = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'eth_getBlockByNumber', 'params' => ['0x0', false]]);
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => $request,
        'timeout' => 3,
        'ignore_errors' => true,
    ]]);
    $json = json_decode((string) @file_get_contents($rpcUrl, false, $context), true);
    $hash = is_array($json) ? ($json['result']['hash'] ?? null) : null;

    return is_string($hash) ? $hash : null;
}

/**
 * The settings array a PHP settings file returns (config/env.php or the overlay).
 *
 * @return array<string, mixed>
 */
function launcher_settings(string $file): array
{
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }
    try {
        $settings = (static fn (string $path): mixed => require $path)($file);
    } catch (Throwable $e) {
        throw new RuntimeException(launcher_win($file) . ' has an error: ' . $e->getMessage()
            . "\nCorrect it (or restore your copy of it) and run start.bat again.");
    }
    if (!is_array($settings)) {
        throw new RuntimeException(launcher_win($file) . " does not return the settings array.\nRestore your copy of it,"
            . ' or delete it so the launcher creates a new one (only if there is no data yet).');
    }

    return $settings;
}

/**
 * $contents with 'NAME' => '<old>' set to $new, or null when the file has no such entry with exactly that value.
 */
function launcher_env_replace(string $contents, string $name, string $old, string $new): ?string
{
    $pattern = "/('" . preg_quote($name, '/') . "'\\s*=>\\s*)'" . preg_quote($old, '/') . "'/";
    if (preg_match($pattern, $contents) !== 1) {
        return null;
    }

    return (string) preg_replace_callback($pattern, static fn (array $m): string => $m[1] . var_export($new, true), $contents, 1);
}

/** The XAMPP folder (the one holding mysql/bin/mysqld.exe), or null. */
function launcher_xampp(): ?string
{
    foreach ([dirname(PHP_BINARY, 2), (string) getenv('XAMPP_HOME'), 'C:/xampp', 'D:/xampp'] as $dir) {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        if ($dir !== '' && is_file($dir . '/mysql/bin/mysqld.exe')) {
            return $dir;
        }
    }

    return null;
}

/** Bytes of a php.ini size such as "40M". */
function launcher_bytes(string $value): int
{
    $value = trim($value);
    $number = (int) $value;

    return match (strtoupper(substr($value, -1))) {
        'G' => $number << 30,
        'M' => $number << 20,
        'K' => $number << 10,
        default => $number,
    };
}

/** Writes $content to $file through a temporary file, so no reader ever sees half of it. */
function launcher_write(string $file, string $content): void
{
    $temporary = $file . '.tmp';
    if (@file_put_contents($temporary, $content) === false || !@rename($temporary, $file)) {
        @unlink($temporary);
        throw new RuntimeException('Cannot write ' . launcher_win($file)
            . ".\nMake sure the POTVMS folder is not read-only, then run start.bat again.");
    }
}

// ------------------------------------------------------------------ arguments

if (PHP_OS_FAMILY !== 'Windows') {
    fwrite(STDERR, "The launcher (start.bat) is for Windows. On macOS see docs/setup-macos.md; anywhere with Docker, docs/setup-docker.md.\n");
    exit(2);
}
date_default_timezone_set('Africa/Harare'); // the application's timezone (config/config.php), whatever php.ini says

$usage = <<<'TXT'
Usage: start.bat [command] [options]        (or: php bin/launcher.php [command] [options])
  (no command)    set up whatever is missing, then start POTVMS and open the browser
  stop            stop everything the launcher started
  status          show what is running
  help            this text
Options for starting:
  --no-chain      start without the blockchain layer
  --chain         the blockchain layer is required: stop if it cannot be set up
  --reset-chain   build a new demo chain (bin/demo-reset.php) instead of resuming the saved one
  --fresh-db      DELETE every record in the database and load the demo data again (asks you to type YES)
  --setup-only    set up, but start nothing
  --no-browser    do not open the browser
  --no-pause      (start.bat) do not wait for a key at the end
The first run takes 10-20 minutes and needs the internet; later runs take seconds.

TXT;

$args = array_slice($argv, 1);
$command = 'start';
$service = null;
$opts = [
    'no-chain' => false, 'chain' => false, 'reset-chain' => false, 'fresh-db' => false,
    'setup-only' => false, 'no-browser' => false, 'no-pause' => false,
];
for ($i = 0; $i < count($args); $i++) {
    $arg = $args[$i];
    if (in_array($arg, ['help', '--help', '-h', '/?'], true)) {
        echo $usage;
        exit(0);
    }
    if (in_array($arg, ['start', 'stop', 'status'], true)) {
        $command = $arg;
        continue;
    }
    if ($arg === 'supervise' && isset(LAUNCHER_SERVICES[$args[$i + 1] ?? ''])) {
        $command = 'supervise';
        $service = $args[++$i];
        continue;
    }
    $name = str_starts_with($arg, '--') ? substr($arg, 2) : '';
    if (!array_key_exists($name, $opts)) {
        fwrite(STDERR, "Unknown argument \"{$arg}\".\n\n" . $usage);
        exit(2);
    }
    $opts[$name] = true;
}
if ($opts['chain'] && $opts['no-chain']) {
    fwrite(STDERR, "--chain and --no-chain contradict each other.\n");
    exit(2);
}

// ------------------------------------------------------------------ paths and state

$base = str_replace('\\', '/', dirname(__DIR__));
$dir = $base . '/storage/launcher';
if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
    fwrite(STDERR, 'Cannot create ' . launcher_win($dir) . ": make sure the POTVMS folder is not read-only.\n");
    exit(1);
}
$paths = [
    'env' => $base . '/config/env.php',
    'overlay' => $dir . '/env-overlay.php',
    'overlay_chain' => $dir . '/env-overlay-chain.php', // the chain tools' settings: the same with the chain on
    'state' => $dir . '/state.json',
    'log' => $dir . '/launcher.log',
    'lock' => $dir . '/launcher.lock',
];
/** A path relative to the project, as Windows users type it. */
$shown = static function (string $path) use ($base): string {
    $path = str_replace('\\', '/', $path);

    return launcher_win(strncasecmp($path, $base . '/', strlen($base) + 1) === 0 ? substr($path, strlen($base) + 1) : $path);
};

$state = json_decode((string) @file_get_contents($paths['state']), true);
$state = is_array($state) ? $state : [];
$writeState = static function () use (&$state, $paths): void {
    launcher_write($paths['state'], json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
};

/**
 * The launcher's processes that still run: service name => pid. A recorded pid only counts while it is still the
 * window the launcher started (a recycled pid belongs to some other program).
 *
 * @return array<string, int>
 */
$runningServices = static function () use (&$state): array {
    $recorded = [];
    foreach ((array) ($state['services'] ?? []) as $name => $entry) {
        $recorded[(string) $name] = (int) ($entry['pid'] ?? 0);
    }
    $alive = launcher_processes(array_values($recorded));
    $running = [];
    foreach ($recorded as $name => $pid) {
        $cmd = $alive[$pid]['cmd'] ?? '';
        if (str_contains($cmd, 'launcher.php') && str_contains($cmd, 'supervise ' . $name)) {
            $running[$name] = $pid;
        }
    }

    return $running;
};

/** The settings every launched process sees: the overlay when it exists, else config/env.php ([] when neither). */
$effectiveSettings = static function () use ($paths): array {
    foreach ([$paths['overlay'], $paths['env']] as $file) {
        if (is_file($file) && is_file($paths['env'])) {
            return launcher_settings($file);
        }
    }

    return [];
};

/** The web server's URL, host and port from APP_URL. */
$appUrl = static function (array $settings): array {
    $url = rtrim((string) ($settings['APP_URL'] ?? 'http://localhost:8000'), '/');
    $host = (string) (parse_url($url, PHP_URL_HOST) ?: 'localhost');
    $port = (int) (parse_url($url, PHP_URL_PORT) ?: 80);

    return [$url, $host, $port];
};

/** The directory the chain tools keep their state in (that of CHAIN_DEPLOYMENT_PATH). */
$chainDir = static function (array $settings) use ($base): string {
    $path = str_replace('\\', '/', (string) ($settings['CHAIN_DEPLOYMENT_PATH'] ?? 'storage/chain/deployment.json'));
    $path = preg_match('#^([A-Za-z]:)?/#', $path) === 1 ? $path : $base . '/' . ltrim($path, '/');

    return dirname($path);
};

/** Prints a failure: the first line of the message as the headline, the others as what to do. */
$report = static function (string $title, Throwable $e) use ($paths, $shown): int {
    $lines = explode("\n", trim($e->getMessage()));
    $headline = (string) array_shift($lines);
    if (!$e instanceof RuntimeException) {
        $headline = get_class($e) . ': ' . $headline . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    }
    echo "\n  " . str_repeat('=', 78) . "\n";
    echo "  {$title}: {$headline}\n";
    foreach ($lines as $line) {
        echo "    {$line}\n";
    }
    echo '  The full output of every step is in ' . $shown($paths['log']) . "\n";
    echo '  ' . str_repeat('=', 78) . "\n";
    launcher_log($paths['log'], '[' . date('Y-m-d H:i:s') . "] {$title}: " . $e->getMessage() . "\n");

    return 1;
};

// ------------------------------------------------------------------ supervise (inside a service window)

if ($command === 'supervise') {
    $overlay = (string) (getenv('POTVMS_ENV_FILE') ?: $paths['overlay']);
    launcher_env(['POTVMS_ENV_FILE' => $overlay]);
    $log = $dir . '/' . $service . '.log';
    $title = LAUNCHER_SERVICES[$service];
    $stamp = static fn (): string => '[' . date('Y-m-d H:i:s') . '] ';
    echo $stamp() . "{$title}. Keep this window open: closing it stops this part of POTVMS (start.bat stop stops all).\n";

    if ($service === 'scheduler') {
        while (true) {
            if (@filesize($log) > LAUNCHER_SERVICE_LOG_BYTES) {
                @rename($log, $log . '.1');
            }
            echo $stamp() . "running the scheduled jobs (php bin/cron.php all)\n";
            [$code] = launcher_run([PHP_BINARY, 'bin/cron.php', 'all'], $base, $log, '  ');
            echo $stamp() . ($code === 0 ? 'done' : "some jobs failed (exit {$code}): see above")
                . '; next run at ' . date('H:i', time() + LAUNCHER_SCHEDULER_SECONDS) . "\n";
            sleep(LAUNCHER_SCHEDULER_SECONDS);
        }
    }

    if ($service === 'web') {
        [, $host, $port] = $appUrl(launcher_settings(is_file($overlay) ? $overlay : $paths['env']));
        // Documents are up to 5 MB (POTVMS.md): raise PHP's upload limits for this server when php.ini keeps them lower.
        $limits = [];
        if (launcher_bytes((string) ini_get('upload_max_filesize')) < 10 << 20) {
            array_push($limits, '-d', 'upload_max_filesize=10M');
        }
        if (launcher_bytes((string) ini_get('post_max_size')) < 12 << 20) {
            array_push($limits, '-d', 'post_max_size=12M');
        }
        $cmd = [PHP_BINARY, ...$limits, '-S', $host . ':' . $port, '-t', 'public', 'public/index.php'];
    } else {
        $cmd = [PHP_BINARY, 'bin/worker.php'];
    }
    $quickFailures = 0;
    while (true) {
        if (@filesize($log) > LAUNCHER_SERVICE_LOG_BYTES) {
            @rename($log, $log . '.1');
        }
        $started = time();
        [$code] = launcher_run($cmd, $base, $log, '');
        if ($code === 0 && $service === 'worker') {
            exit(0); // the worker stops with 0 only when it is told to
        }
        $quickFailures = time() - $started < 30 ? $quickFailures + 1 : 1;
        if ($quickFailures >= 5) {
            echo "\n" . $stamp() . "{$title} keeps stopping (exit {$code}), so it is not restarted again.\n"
                . "  Read the messages above (also in storage\\launcher\\{$service}.log), fix the cause, then run start.bat again.\n"
                . "  Press Enter to close this window.\n";
            fgets(STDIN);
            exit(1);
        }
        echo $stamp() . "{$title} stopped (exit {$code}); restarting it in 5 seconds.\n";
        sleep(5);
    }
}

// ------------------------------------------------------------------ one launcher at a time (start, stop, status)

$lock = fopen($paths['lock'], 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another start.bat is already working (setting POTVMS up, starting or stopping it). Wait for it to finish.\n");
    exit(1);
}

// ------------------------------------------------------------------ status

if ($command === 'status') {
    try {
        $settings = $effectiveSettings();
        echo "POTVMS status\n";
        if ($settings === []) {
            echo "  Not set up yet: run start.bat.\n";
            exit(0);
        }
        $dbHost = (string) ($settings['DB_HOST'] ?? '127.0.0.1');
        $dbPort = (int) ($settings['DB_PORT'] ?? 3306);
        printf(
            "  %-12s %s:%d %s%s\n",
            'Database',
            $dbHost,
            $dbPort,
            launcher_port_open($dbHost, $dbPort) ? 'answering' : 'NOT answering',
            isset($state['mariadb']) ? ' (started by the launcher)' : '',
        );
        [$url] = $appUrl($settings);
        printf("  %-12s %s %s\n", 'Web server', $url, launcher_health($url) === 'potvms' ? 'answering' : 'NOT answering');
        $running = $runningServices();
        foreach (['worker' => 'Worker', 'scheduler' => 'Scheduler'] as $name => $label) {
            printf("  %-12s %s\n", $label, isset($running[$name]) ? "running (window \"" . LAUNCHER_SERVICES[$name] . '")' : 'not running');
        }
        if (($settings['CHAIN_ENABLED'] ?? false) === true) {
            $rpc = (string) ($settings['CHAIN_RPC_URL'] ?? 'http://127.0.0.1:8545');
            $genesis = launcher_genesis($rpc);
            $bridge = (string) ($settings['CHAIN_BRIDGE_URL'] ?? 'http://127.0.0.1:3001');
            printf(
                "  %-12s ON: chain %s %s; bridge %s %s\n",
                'Blockchain',
                $rpc,
                $genesis === null ? 'NOT answering' : 'answering (genesis ' . substr($genesis, 0, 10) . '...)',
                $bridge,
                launcher_port_open((string) parse_url($bridge, PHP_URL_HOST), (int) parse_url($bridge, PHP_URL_PORT)) ? 'answering' : 'NOT answering',
            );
        } else {
            printf("  %-12s off%s\n", 'Blockchain', isset($state['chain_off_reason']) ? ': ' . $state['chain_off_reason'] : '');
        }
        printf("  %-12s %s\n", 'Setup', isset($state['setup_complete_at'])
            ? 'completed ' . date('Y-m-d H:i', (int) strtotime((string) $state['setup_complete_at']))
            : 'not completed yet');
        exit(0);
    } catch (Throwable $e) {
        exit($report('Status failed', $e));
    }
}

// ------------------------------------------------------------------ stop

if ($command === 'stop') {
    try {
        echo "Stopping POTVMS\n";
        $running = $runningServices();
        foreach (LAUNCHER_SERVICES as $name => $title) {
            if (isset($running[$name])) {
                exec('taskkill /PID ' . $running[$name] . ' /T /F 2>NUL');
                launcher_say("{$title}: stopped");
            }
        }
        unset($state['services']);
        $writeState();

        $settings = $effectiveSettings();
        if ($settings !== [] && is_file($base . '/vendor/autoload.php') && (glob($chainDir($settings) . '/*.pid') ?: []) !== []) {
            launcher_say('Blockchain services:');
            $toolSettings = is_file($paths['overlay_chain']) ? $paths['overlay_chain'] : $paths['overlay'];
            launcher_env(['POTVMS_ENV_FILE' => is_file($toolSettings) ? $toolSettings : $paths['env']]);
            launcher_run([PHP_BINARY, $base . '/bin/chain-demo.php', 'down'], $base, $paths['log']);
        }

        if (isset($state['mariadb']) && $settings !== []) {
            $dbHost = (string) ($settings['DB_HOST'] ?? '127.0.0.1');
            $dbPort = (int) ($settings['DB_PORT'] ?? 3306);
            if (launcher_port_open($dbHost, $dbPort)) {
                try {
                    $pdo = new PDO(
                        sprintf('mysql:host=%s;port=%d', $dbHost, $dbPort),
                        (string) ($settings['DB_USER'] ?? 'root'),
                        (string) ($settings['DB_PASSWORD'] ?? ''),
                        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3],
                    );
                    $pdo->exec('SHUTDOWN');
                } catch (PDOException) {
                    // checked below
                }
                for ($i = 0; $i < 40 && launcher_port_open($dbHost, $dbPort); $i++) {
                    usleep(500_000);
                }
                launcher_say(launcher_port_open($dbHost, $dbPort)
                    ? 'MariaDB did not stop: stop it from the XAMPP Control Panel.'
                    : 'MariaDB: stopped');
            }
            unset($state['mariadb']);
            $writeState();
        }
        echo "Done. (MariaDB is left running when the launcher did not start it.)\n";
        exit(0);
    } catch (Throwable $e) {
        exit($report('Stopping did not finish', $e));
    }
}

// ------------------------------------------------------------------ start: set up, then start

$firstRun = !isset($state['setup_complete_at']);
$wantChain = !$opts['no-chain'];
$total = 6 + ($wantChain ? 1 : 0) + ($opts['setup-only'] ? 0 : 1);
$number = 0;
$step = static function (string $title) use (&$number, $total, $paths): void {
    $number++;
    printf("\n[%d/%d] %s\n", $number, $total, $title);
    launcher_log($paths['log'], "\n[" . date('Y-m-d H:i:s') . "] ===== step {$number}/{$total}: {$title}\n");
};

echo "POTVMS launcher\n";
echo $firstRun
    ? "  First run: setting up everything POTVMS needs. The full setup takes 10-20 minutes and needs the internet.\n"
    : '  Setup was completed on ' . date('Y-m-d H:i', (int) strtotime((string) $state['setup_complete_at']))
        . ": checking it and starting POTVMS.\n";
launcher_log($paths['log'], "\n[" . date('Y-m-d H:i:s') . '] ===== start.bat ' . implode(' ', $args) . "\n");
if (getenv('POTVMS_ENV_FILE')) {
    echo "  (POTVMS_ENV_FILE is set in this window; the launcher uses config\\env.php with its own overlay instead.)\n";
}

$chainOn = false;
$chainProblem = null;
$forceChainReset = $opts['reset-chain'];

try {
    // ---------------------------------------------------------------- 1 PHP
    $step('PHP');
    launcher_say('PHP ' . PHP_VERSION . ' at ' . launcher_win(PHP_BINARY));
    if (PHP_VERSION_ID < 80200) {
        throw new RuntimeException("POTVMS needs PHP 8.2 or later.\n"
            . 'Install XAMPP for PHP 8.2 (https://www.apachefriends.org) and run start.bat again.');
    }
    $missing = array_values(array_filter(LAUNCHER_EXTENSIONS, static fn (string $e): bool => !extension_loaded($e)));
    if ($missing !== []) {
        if (getenv('POTVMS_LAUNCHER_RESTARTED') === '1') {
            throw new RuntimeException('PHP still lacks the extension(s) ' . implode(', ', $missing) . ' after switching them on in '
                . launcher_win((string) php_ini_loaded_file())
                . ".\nCheck that file's extension= lines and extension_dir, then run start.bat again.");
        }
        $ini = php_ini_loaded_file();
        $extDir = str_replace('\\', '/', (string) ini_get('extension_dir'));
        if (preg_match('#^([A-Za-z]:)?/#', $extDir) !== 1) {
            $extDir = dirname(PHP_BINARY) . '/' . $extDir;
        }
        $noDll = array_values(array_filter($missing, static fn (string $e): bool => !is_file($extDir . '/php_' . $e . '.dll')));
        if ($noDll !== []) {
            throw new RuntimeException('PHP lacks the extension(s) ' . implode(', ', $noDll) . ', and this PHP has no DLL for them.'
                . "\nUse the PHP that comes with XAMPP for PHP 8.2 (https://www.apachefriends.org), then run start.bat again.");
        }
        if ($ini === false) {
            throw new RuntimeException('PHP lacks the extension(s) ' . implode(', ', $missing) . ' and runs without a php.ini.'
                . "\nCopy php.ini-development to php.ini next to " . launcher_win(PHP_BINARY) . ', then run start.bat again.');
        }
        $text = (string) file_get_contents($ini);
        foreach ($missing as $extension) {
            $pattern = '/^[ \t]*;[ \t]*extension[ \t]*=[ \t]*"?(?:php_)?' . preg_quote($extension, '/') . '(?:\.dll)?"?[ \t]*(\r?)$/mi';
            $text = preg_match($pattern, $text) === 1
                ? (string) preg_replace_callback($pattern, static fn (array $m): string => 'extension=' . $extension . $m[1], $text, 1)
                : rtrim($text) . PHP_EOL . 'extension=' . $extension . PHP_EOL;
        }
        $backup = $ini . '.potvms-backup';
        if ((!is_file($backup) && !@copy($ini, $backup)) || @file_put_contents($ini, $text) === false) {
            throw new RuntimeException('PHP lacks the extension(s) ' . implode(', ', $missing) . ', and ' . launcher_win($ini) . ' cannot be changed.'
                . "\nOpen it in Notepad (as administrator if needed), remove the ; in front of extension="
                . implode(', extension=', $missing) . ', save it, and run start.bat again.');
        }
        launcher_say('Switched on in ' . launcher_win($ini) . ': ' . implode(', ', $missing)
            . ' (the original is kept as ' . basename($backup) . ')');
        launcher_say('PHP loads them when it starts again: start.bat restarts the launcher now'
            . ' (if you ran php bin/launcher.php yourself, run it again).');
        exit(3);
    }
    launcher_say('extensions: all ' . count(LAUNCHER_EXTENSIONS) . ' present');

    // ---------------------------------------------------------------- 2 PHP packages
    $step('PHP packages (Composer)');
    $lockHash = (string) @sha1_file($base . '/composer.lock');
    $installed = is_file($base . '/vendor/autoload.php') && is_file($base . '/vendor/composer/installed.json');
    if ($installed && in_array($state['composer_lock'] ?? null, [null, $lockHash], true)) {
        launcher_say('vendor\\ is installed and up to date');
    } else {
        $composer = null;
        $candidates = [(string) getenv('POTVMS_COMPOSER'), dirname(PHP_BINARY) . '/composer.phar', $dir . '/composer.phar'];
        exec('where composer.phar composer 2>NUL', $found);
        foreach ($found as $path) {
            $candidates[] = str_ends_with(strtolower($path), '.phar') ? $path : dirname($path) . '/composer.phar';
        }
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate)) {
                $composer = $candidate;
                break;
            }
        }
        if ($composer === null) {
            launcher_say('Composer was not found: downloading it from getcomposer.org...');
            $context = stream_context_create(['http' => ['timeout' => 120, 'user_agent' => 'POTVMS-launcher']]);
            $phar = @file_get_contents('https://getcomposer.org/download/latest-stable/composer.phar', false, $context);
            $sum = @file_get_contents('https://getcomposer.org/download/latest-stable/composer.phar.sha256', false, $context);
            if (!is_string($phar) || !is_string($sum) || preg_match('/^[0-9a-f]{64}/i', trim($sum), $m) !== 1) {
                throw new RuntimeException('Composer could not be downloaded.'
                    . "\nCheck the internet connection and run start.bat again, or install Composer from https://getcomposer.org.");
            }
            if (!hash_equals(strtolower($m[0]), hash('sha256', $phar))) {
                throw new RuntimeException('The downloaded composer.phar does not match its published checksum, so it was not used.'
                    . "\nRun start.bat again, or install Composer from https://getcomposer.org.");
            }
            launcher_write($dir . '/composer.phar', $phar);
            $composer = $dir . '/composer.phar';
        }
        launcher_say(($installed ? 'composer.lock changed: updating vendor\\' : 'Installing the PHP packages into vendor\\')
            . ' with ' . launcher_win($composer) . ' (needs the internet)...');
        [$code] = launcher_run(
            [PHP_BINARY, $composer, 'install', '--no-interaction', '--prefer-dist', '--no-progress', '--no-ansi'],
            $base,
            $paths['log'],
        );
        if ($code !== 0 || !is_file($base . '/vendor/autoload.php')) {
            throw new RuntimeException("composer install failed (exit {$code}): see the lines above."
                . "\nCheck the internet connection, then run start.bat again.");
        }
        launcher_say('installed');
    }
    $state['composer_lock'] = $lockHash;
    $writeState();

    // ---------------------------------------------------------------- 3 settings
    $step('Settings (config\\env.php)');
    $createdEnv = false;
    if (!is_file($paths['env']) && is_file($base . '/config/env.example.php')) {
        [$code] = launcher_run([PHP_BINARY, $base . '/bin/generate-keys.php'], $base, $paths['log'], null);
        if ($code !== 0 || !is_file($paths['env'])) {
            throw new RuntimeException("config\\env.php could not be created (bin/generate-keys.php exit {$code}).");
        }
        $createdEnv = true;
        launcher_say('created config\\env.php with new keys (APP_KEY, HASH_PEPPER): back this file up, the data cannot be read without it');
    }
    if (!is_file($paths['env'])) {
        throw new RuntimeException("config\\env.php is missing and config\\env.example.php too."
            . "\nThe copy of POTVMS is incomplete: copy the whole project folder again.");
    }
    $settings = launcher_settings($paths['env']);
    if (($settings['APP_KEY'] ?? '') === '' || ($settings['HASH_PEPPER'] ?? '') === '') {
        launcher_run([PHP_BINARY, $base . '/bin/generate-keys.php'], $base, $paths['log'], null);
        $settings = launcher_settings($paths['env']);
        launcher_say('generated the missing APP_KEY / HASH_PEPPER');
    }
    $original = (string) file_get_contents($paths['env']);
    $text = $original;
    $filled = [];
    if (($settings['CHAIN_BRIDGE_SECRET'] ?? null) === '') {
        $text = launcher_env_replace($text, 'CHAIN_BRIDGE_SECRET', '', bin2hex(random_bytes(32))) ?? $text;
        $filled[] = 'CHAIN_BRIDGE_SECRET (a new random secret)';
    }
    $xampp = launcher_xampp();
    foreach (['MYSQLDUMP_PATH' => 'mysqldump', 'MYSQL_PATH' => 'mysql'] as $name => $tool) {
        $exe = $xampp . '/mysql/bin/' . $tool . '.exe';
        $onPath = [];
        exec('where ' . $tool . ' 2>NUL', $onPath);
        if ($xampp !== null && ($settings[$name] ?? null) === $tool && is_file($exe) && $onPath === []) {
            $text = launcher_env_replace($text, $name, $tool, $exe) ?? $text;
            $filled[] = "{$name} = {$exe}";
        }
    }
    if ($text !== $original) {
        launcher_write($paths['env'], $text);
        try {
            $settings = launcher_settings($paths['env']);
        } catch (RuntimeException $e) {
            launcher_write($paths['env'], $original); // never leave a broken settings file behind

            throw $e;
        }
        launcher_say('filled in: ' . implode('; ', $filled));
    }
    if (($settings['APP_ENV'] ?? 'production') === 'production') {
        throw new RuntimeException('config\\env.php sets APP_ENV to production.'
            . "\nThe launcher is for local and demo use (PHP's built-in server, demo data, the development chain);"
            . "\na production server is set up by hand (docs/operations.md). For local use set APP_ENV to local.");
    }
    /** Writes the settings overlay $file (default: the one every started process reads) with the chain on or off. */
    $writeOverlay = static function (bool $chain, ?string $file = null) use (&$settings, &$state, $paths, $writeState): void {
        $switches = ['CHAIN_ENABLED' => $chain, 'CHAIN_DEMO_MODE' => $chain];
        // config/env.php without a CHAIN_BRIDGE_SECRET entry to fill in (an older file): the overlay supplies one.
        if ($chain && strlen((string) ($settings['CHAIN_BRIDGE_SECRET'] ?? '')) < 32) {
            $state['bridge_secret'] ??= bin2hex(random_bytes(32));
            $writeState();
            $switches['CHAIN_BRIDGE_SECRET'] = $state['bridge_secret'];
        }
        launcher_write($file ?? $paths['overlay'], "<?php\n\ndeclare(strict_types=1);\n\n"
            . "// Written by bin/launcher.php (start.bat) on every start: config/env.php plus the launcher's switches.\n"
            . "// Do not edit it: change config/env.php, or start with or without --no-chain.\n\n"
            . "return array_merge(require __DIR__ . '/../../config/env.php', " . var_export($switches, true) . ");\n");
    };
    // Until step 7 decides, keep the chain switch as it was: a POTVMS already running (start.bat run twice) must not
    // see its chain switched off while the launcher re-checks. A first start keeps it off until the chain is ready.
    $chainWasOn = is_file($paths['overlay']) && (launcher_settings($paths['overlay'])['CHAIN_ENABLED'] ?? false) === true;
    $writeOverlay($wantChain && $chainWasOn);
    launcher_env(['POTVMS_ENV_FILE' => $paths['overlay']]);
    launcher_say('every process the launcher starts reads ' . $shown($paths['overlay']) . ' (config\\env.php plus its switches)');

    // ---------------------------------------------------------------- 4 database
    $step('Database (MariaDB)');
    $db = [
        'host' => (string) ($settings['DB_HOST'] ?? '127.0.0.1'),
        'port' => (int) ($settings['DB_PORT'] ?? 3306),
        'name' => (string) ($settings['DB_NAME'] ?? 'potvms'),
        'user' => (string) ($settings['DB_USER'] ?? 'root'),
        'password' => (string) ($settings['DB_PASSWORD'] ?? ''),
    ];
    $connect = static function (?string $database) use ($db): PDO {
        return new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], $db['port']) . ($database === null ? '' : ';dbname=' . $database),
            $db['user'],
            $db['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3],
        );
    };
    /** Tries to log in until $seconds have passed (at least once); null when it worked, else the last error. */
    $waitForServer = static function (int $seconds, ?int $pid = null) use ($connect): ?PDOException {
        $deadline = microtime(true) + $seconds;
        for ($attempt = 1;; $attempt++) {
            try {
                $connect(null);

                return null;
            } catch (PDOException $e) {
                if (str_contains($e->getMessage(), 'Access denied') || microtime(true) >= $deadline) {
                    return $e;
                }
            }
            if ($pid !== null && $attempt % 3 === 0 && launcher_processes([$pid]) === []) {
                return $e; // the server we started has exited
            }
            sleep(1);
        }
    };
    $where = "{$db['host']}:{$db['port']}";
    $error = $waitForServer(1);
    if ($error !== null && !str_contains($error->getMessage(), 'Access denied')) {
        $local = in_array(strtolower($db['host']), ['127.0.0.1', 'localhost', '::1'], true);
        if (!$local) {
            throw new RuntimeException("The database server at {$where} does not answer."
                . "\nStart it, or correct DB_HOST / DB_PORT in config\\env.php, then run start.bat again.");
        }
        if (launcher_port_open($db['host'], $db['port'])) {
            launcher_say("Something answers on {$where}: waiting for it to accept connections...");
            $error = $waitForServer(30);
        } else {
            if ($xampp === null) {
                throw new RuntimeException('MariaDB is not running, and XAMPP was not found to start it.'
                    . "\nStart MySQL in the XAMPP Control Panel (or your own MariaDB 10.4+ / MySQL 8 server), then run start.bat again.");
            }
            launcher_say('MariaDB is not running: starting it from ' . launcher_win($xampp) . ' (in the background)...');
            $pid = launcher_spawn(
                $xampp . '/mysql/bin/mysqld.exe',
                '--defaults-file="' . launcher_win($xampp . '/mysql/bin/my.ini') . '" --standalone --port=' . $db['port'],
                $xampp,
                'Hidden',
            );
            $state['mariadb'] = ['pid' => $pid, 'started_at' => date('c')];
            $writeState();
            $error = $waitForServer(60, $pid);
            if ($error !== null) {
                $myIni = (string) @file_get_contents($xampp . '/mysql/bin/my.ini');
                $dataDir = preg_match('/^\s*datadir\s*=\s*"?([^"\r\n]+)"?/mi', $myIni, $m) === 1 ? trim($m[1]) : $xampp . '/mysql/data';
                $errorLog = preg_match('/^\s*log_error\s*=\s*"?([^"\r\n]+)"?/mi', $myIni, $m) === 1 ? trim($m[1]) : 'mysql_error.log';
                $errorLog = preg_match('#^([A-Za-z]:)?[\\\\/]#', $errorLog) === 1 ? $errorLog : $dataDir . '/' . $errorLog;
                $lines = array_slice(@file($errorLog, FILE_IGNORE_NEW_LINES) ?: [], -12);
                unset($state['mariadb']);
                $writeState();
                throw new RuntimeException("MariaDB did not start within a minute.\n"
                    . ($lines === [] ? '' : "The end of its log (" . launcher_win($errorLog) . "):\n  " . implode("\n  ", $lines) . "\n")
                    . "Try starting MySQL in the XAMPP Control Panel: its Logs button shows the same log.\n"
                    . 'If the log mentions a crashed or corrupted table, XAMPP keeps a clean copy in mysql\\backup.');
            }
            launcher_say('MariaDB started');
        }
    }
    if ($error !== null) {
        throw new RuntimeException(str_contains($error->getMessage(), 'Access denied')
            ? "The database server at {$where} refuses the login of user \"{$db['user']}\"."
                . "\nCheck DB_USER and DB_PASSWORD in config\\env.php (XAMPP's default is user root with an empty password)."
            : "The database server at {$where} does not accept connections: " . $error->getMessage());
    }
    launcher_say("MariaDB answers at {$where}");
    if ($opts['fresh-db']) {
        if ($runningServices() !== []) {
            throw new RuntimeException("--fresh-db needs POTVMS stopped first, and it is running.\nRun start.bat stop, then start.bat --fresh-db.");
        }
        echo "\n  !!! --fresh-db DELETES every table of the database \"{$db['name']}\" and loads the demo data again.\n"
            . "  Every record made since (registrations, tenancies, certificates, audit entries) is lost.\n"
            . '  Type YES to continue: ';
        if (trim((string) fgets(STDIN)) !== 'YES') {
            throw new RuntimeException("Not confirmed: the database was left as it is.\nRun start.bat without --fresh-db to keep it.");
        }
        launcher_say('Rebuilding the database with the demo data (about a minute)...');
        [$code] = launcher_run([PHP_BINARY, $base . '/database/migrate.php', '--create-database', '--fresh', '--seed'], $base, $paths['log']);
        if ($code !== 0) {
            throw new RuntimeException("Rebuilding the database failed (exit {$code}): see the lines above.");
        }
        $state['seeded_at'] = date('c');
        $forceChainReset = true; // the saved chain holds the old register
    } else {
        [$code] = launcher_run([PHP_BINARY, $base . '/database/migrate.php', '--create-database'], $base, $paths['log']);
        if ($code !== 0) {
            throw new RuntimeException("The database migrations failed (exit {$code}): see the lines above.");
        }
    }

    // ---------------------------------------------------------------- 5 demo data
    $step('Demo data');
    $pdo = $connect($db['name']);
    $accounts = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($opts['fresh-db']) {
        launcher_say("fresh demo data loaded ({$accounts} accounts)");
    } elseif ($accounts === 0) {
        launcher_say('The database is empty: loading the demo data (about a minute)...');
        [$code] = launcher_run([PHP_BINARY, $base . '/database/seed.php'], $base, $paths['log']);
        if ($code !== 0) {
            throw new RuntimeException("Loading the demo data failed (exit {$code}): see the lines above."
                . "\nRun start.bat again to retry (the demo seeds skip what already exists).");
        }
        $state['seeded_at'] = date('c');
        $forceChainReset = true;
    } else {
        // New keys cannot read data written with the old ones: catch that here, not as garbled pages later.
        $wrongKey = $createdEnv ? 'APP_KEY and HASH_PEPPER' : null;
        if ($wrongKey === null) {
            require_once $base . '/vendor/autoload.php';
            $row = $pdo->query(
                'SELECT national_id_encrypted, national_id_hash FROM tenant_profiles'
                . ' WHERE national_id_encrypted IS NOT NULL AND national_id_hash IS NOT NULL LIMIT 1',
            )->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                // One encrypted value and its lookup hash: decrypting it tests APP_KEY, re-hashing it HASH_PEPPER.
                // The plaintext stays in this process; nothing about it is printed or logged.
                try {
                    $plain = \App\Core\Crypto::fromConfig((string) $settings['APP_KEY'], (array) ($settings['APP_PREVIOUS_KEYS'] ?? []))
                        ->decrypt((string) $row['national_id_encrypted']);
                } catch (Throwable) {
                    $plain = null;
                    $wrongKey = 'APP_KEY';
                }
                if ($plain !== null) {
                    try {
                        $hash = (new \App\Core\Hasher((string) $settings['HASH_PEPPER']))->lookup($plain, \App\Core\Hasher::KIND_NATIONAL_ID);
                    } catch (Throwable) {
                        $hash = '';
                    }
                    $wrongKey = hash_equals((string) $row['national_id_hash'], $hash) ? null : 'HASH_PEPPER';
                }
                unset($plain);
            }
        }
        if ($wrongKey !== null) {
            throw new RuntimeException("The keys in config\\env.php cannot read the data in the database \"{$db['name']}\" ({$wrongKey} differs).\n"
                . "This happens when config\\env.php was created anew, e.g. after copying POTVMS without it. Either:\n"
                . "  - copy your previous config\\env.php (it holds the keys) over config\\env.php and run start.bat again, or\n"
                . "  - start over with fresh demo data, which DELETES every record in \"{$db['name']}\": start.bat --fresh-db");
        }
        launcher_say("{$accounts} accounts in the database \"{$db['name']}\": kept (the demo data is loaded only into an empty database)");
    }
    $writeState();

    // ---------------------------------------------------------------- 6 smoke test
    $step('Smoke test');
    [$code, $tail] = launcher_run([PHP_BINARY, $base . '/bin/smoke-test.php'], $base, $paths['log'], null);
    if ($code !== 0) {
        $output = array_filter($tail, static fn (string $l): bool => trim($l) !== '');
        throw new RuntimeException("The smoke test failed:\n  " . implode("\n  ", $output));
    }
    launcher_say('passed: the application responds, the database is migrated, the keys work');
    $state['setup_complete_at'] ??= date('c');
    $writeState();

    // ---------------------------------------------------------------- 7 blockchain
    if ($wantChain) {
        $step('Blockchain layer');
        try {
            $nodeOut = [];
            exec('where node 2>NUL', $nodeOut);
            $node = $nodeOut[0] ?? null;
            $version = [];
            if ($node !== null) {
                exec('node --version 2>NUL', $version);
            }
            $major = preg_match('/^v(\d+)\./', $version[0] ?? '', $m) === 1 ? (int) $m[1] : 0;
            if ($node === null || $major === 0) {
                throw new RuntimeException('Node.js is not installed, and the blockchain layer runs on it.'
                    . "\nInstall Node.js " . LAUNCHER_NODE_MAJOR . ' or later (LTS, https://nodejs.org) and run start.bat again;'
                    . ' start.bat offers to install it.');
            }
            if ($major < LAUNCHER_NODE_MAJOR) {
                throw new RuntimeException("Node.js {$version[0]} is too old for the blockchain layer."
                    . "\nInstall Node.js " . LAUNCHER_NODE_MAJOR . ' or later (LTS, https://nodejs.org) and run start.bat again.');
            }
            launcher_say("Node.js {$version[0]}");
            // npm through node.exe and npm-cli.js, not npm.cmd: run by `cmd /c` from another folder, the npm.cmd shim can
            // take that folder for its own (%~dp0) and look for npm under it.
            $npmCli = dirname($node) . '/node_modules/npm/bin/npm-cli.js';
            $npm = is_file($npmCli) ? [$node, $npmCli] : ['cmd', '/d', '/c', 'npm'];

            foreach (LAUNCHER_NODE_PACKAGES as $package => $entries) {
                $packageDir = $base . '/' . $package;
                $hash = (string) @sha1_file($packageDir . '/package-lock.json');
                if ($hash === '') {
                    throw new RuntimeException("{$package}\\package-lock.json is missing."
                        . "\nThe copy of POTVMS is incomplete: copy the whole project folder again.");
                }
                $complete = static fn (): bool => array_filter($entries, static fn (string $f): bool => !is_file($packageDir . '/' . $f)) === [];
                if ($complete() && in_array($state['npm'][$package] ?? null, [null, $hash], true)) {
                    launcher_say("{$package}\\node_modules is installed and up to date");
                } else {
                    launcher_say(($complete() ? "{$package}\\package-lock.json changed: updating" : "Installing")
                        . " the {$package} packages (npm ci; needs the internet, can take a few minutes)...");
                    $code = 1;
                    for ($attempt = 1; $attempt <= 2 && !($code === 0 && $complete()); $attempt++) {
                        if ($attempt === 2) {
                            launcher_say('Retrying after removing the half-installed node_modules...');
                            $modules = launcher_win($packageDir . '/node_modules');
                            launcher_run(['cmd', '/d', '/c', 'rmdir', '/s', '/q', $modules], $base, $paths['log'], null);
                        }
                        [$code] = launcher_run([...$npm, 'ci', '--no-audit', '--no-fund', '--loglevel=error'], $packageDir, $paths['log']);
                    }
                    if (!($code === 0 && $complete())) {
                        throw new RuntimeException("npm ci failed in {$package}\\ (exit {$code}): see the lines above."
                            . "\nCheck the internet connection (an antivirus can also block files in node_modules), then run start.bat again.");
                    }
                }
                $state['npm'][$package] = $hash;
                $writeState();
            }

            $artifact = $base . '/contracts/artifacts/contracts/POTVMSRegistry.sol/POTVMSRegistry.json';
            $newest = 0;
            $sources = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/contracts/contracts', FilesystemIterator::SKIP_DOTS));
            foreach ($sources as $source) {
                if (str_ends_with((string) $source, '.sol')) {
                    $newest = max($newest, (int) $source->getMTime());
                }
            }
            if (!is_file($artifact) || filemtime($artifact) < $newest) {
                launcher_say('Compiling the smart contracts (the first time downloads the Solidity compiler)...');
                [$code] = launcher_run([$node, 'node_modules/hardhat/internal/cli/bootstrap.js', 'compile'], $base . '/contracts', $paths['log']);
                if ($code !== 0 || !is_file($artifact)) {
                    throw new RuntimeException("The smart contracts did not compile (exit {$code}): see the lines above."
                        . "\nThe first compile downloads the Solidity compiler, so it needs the internet.");
                }
                @touch($artifact);
            } else {
                launcher_say('smart contracts compiled');
            }

            // The chain tools run with their own overlay (chain on). The one the web server, worker and scheduler read is
            // switched on only once the chain is ready: a worker that saw the chain on while demo-reset builds it would
            // queue anchors on the new chain before its demo register is planned, and the seeding would refuse.
            $chainEnv = ['POTVMS_ENV_FILE' => $paths['overlay_chain']];
            $writeOverlay(true, $paths['overlay_chain']);
            $chainState = $chainDir($settings);
            $rpc = (string) ($settings['CHAIN_RPC_URL'] ?? 'http://127.0.0.1:8545');
            $reset = json_decode((string) @file_get_contents($chainState . '/demo-reset.json'), true);
            $deployment = json_decode((string) @file_get_contents($chainState . '/deployment.json'), true);
            $ready = false;
            if (
                !$forceChainReset && is_array($reset) && ($reset['finished'] ?? false) === true && is_array($deployment)
                && is_string($deployment['genesisHash'] ?? null) && is_dir($chainState . '/ganache-db')
            ) {
                launcher_say('Resuming the saved demo chain with its bridge and indexer...');
                $resume = [PHP_BINARY, $base . '/bin/chain-demo.php', 'up', '--persist', 'bridge-up', 'indexer-up'];
                [$code] = launcher_run($resume, $base, $paths['log'], '        ', $chainEnv);
                $genesis = launcher_genesis($rpc);
                $ready = $code === 0 && $genesis !== null && strcasecmp($genesis, $deployment['genesisHash']) === 0;
                launcher_say($ready ? 'the saved chain is back' : 'The saved chain could not be resumed: building a new one instead.');
            } elseif (!$forceChainReset && is_array($reset) && ($reset['finished'] ?? false) !== true) {
                launcher_say('An earlier chain build did not finish: continuing it (bin/demo-reset.php --resume)...');
                $writeOverlay(false);
                [$code] = launcher_run([PHP_BINARY, $base . '/bin/demo-reset.php', '--resume'], $base, $paths['log'], '        ', $chainEnv);
                $ready = $code === 0;
                if (!$ready) {
                    launcher_say('It could not be continued: building a new chain instead.');
                }
            }
            if (!$ready) {
                launcher_say('Building the demo chain: contracts, the demo register on chain, bridge and indexer (about 2 minutes)...');
                $writeOverlay(false);
                [$code] = launcher_run([PHP_BINARY, $base . '/bin/demo-reset.php'], $base, $paths['log'], '        ', $chainEnv);
                if ($code !== 0) {
                    throw new RuntimeException("The demo chain could not be built (bin/demo-reset.php exit {$code}): see the lines above."
                        . "\nIts full output is in " . $shown($chainState . '/demo-reset.log')
                        . '. Fix the cause and run start.bat again: it continues where it stopped.');
                }
                launcher_say('(The web server, worker and scheduler start, or switch the chain on, in the next step.)');
            }
            $writeOverlay(true);
            $chainOn = true;
            unset($state['chain_off_reason']);
        } catch (RuntimeException $e) {
            if ($opts['chain']) {
                throw $e;
            }
            $chainProblem = $e;
            $state['chain_off_reason'] = preg_replace('/: see the lines above\.$/', '', (string) strtok($e->getMessage(), "\n"));
            $writeOverlay(false);
            echo "\n      The blockchain layer is OFF for this run; POTVMS itself starts normally.\n";
            foreach (explode("\n", $e->getMessage()) as $line) {
                echo "        {$line}\n";
            }
        }
        $writeState();
    } else {
        $state['chain_off_reason'] = 'started with --no-chain';
        $writeState();
    }

    if ($opts['setup-only']) {
        echo "\nSetup is complete" . ($wantChain ? ' (blockchain layer ' . ($chainOn ? 'ready' : 'OFF') . ')' : '')
            . ". Start POTVMS with start.bat.\n";
        exit(0);
    }

    // ---------------------------------------------------------------- 8 start
    $step('Starting POTVMS');
    [$url, $host, $port] = $appUrl($settings);
    $running = $runningServices();
    $comspec = (string) (getenv('ComSpec') ?: 'cmd.exe');
    $startService = static function (string $name) use (&$state, $writeState, $comspec, $base): void {
        $arguments = '/d /s /c "chcp 65001>nul& title ' . LAUNCHER_SERVICES[$name] . '& "' . launcher_win(PHP_BINARY) . '" "'
            . launcher_win(__FILE__) . '" supervise ' . $name . '"';
        $state['services'][$name] = ['pid' => launcher_spawn($comspec, $arguments, $base, 'Minimized'), 'started_at' => date('c')];
        $writeState();
    };
    if (isset($running['web'])) {
        launcher_say('Web server: already running');
    } elseif (launcher_health($url) === 'potvms') {
        launcher_say("Web server: POTVMS already answers at {$url} (a server not started by the launcher): using it");
    } elseif (launcher_port_open($host, $port)) {
        throw new RuntimeException("Port {$port} is in use by " . (launcher_port_owner($port) ?? 'another program')
            . ', so the web server cannot start.'
            . "\nClose that program, or set APP_URL in config\\env.php to another port (e.g. http://localhost:8080), then run start.bat again.");
    } else {
        $startService('web');
        launcher_say('Web server: started');
    }
    $labels = [
        'worker' => 'Worker (registrations, password resets, mail' . ($chainOn ? ', chain anchors' : '') . ')',
        'scheduler' => 'Scheduler (jobs every 15 minutes)',
    ];
    foreach ($labels as $name => $label) {
        if (isset($running[$name])) {
            launcher_say("{$label}: already running");
        } else {
            $startService($name);
            launcher_say("{$label}: started");
        }
    }
    for ($i = 0; $i < 60 && launcher_health($url) !== 'potvms'; $i++) {
        usleep(500_000);
    }
    if (launcher_health($url) !== 'potvms') {
        throw new RuntimeException("The web server does not answer at {$url} after 30 seconds."
            . "\nOpen the \"" . LAUNCHER_SERVICES['web'] . '" window on the taskbar to see why (its output is also in storage\\launcher\\web.log).');
    }
    if (!$opts['no-browser']) {
        launcher_powershell("Start-Process '" . str_replace("'", "''", $url . '/') . "'"); // the default browser
    }

    $statement = $connect($db['name'])->prepare('SELECT COUNT(*) FROM users WHERE identifier = ?');
    $statement->execute(['admin@potvms.test']);
    $line = str_repeat('=', 80);
    echo "\n{$line}\n  POTVMS is running:  {$url}\n{$line}\n";
    if ((int) $statement->fetchColumn() > 0) {
        echo "  Sign in       password Demo-Pass-2026 for every demo account (choose the matching role):\n"
            . "                  admin@potvms.test       Platform administrator (sets up two-step sign-in first)\n"
            . "                  landlord@kopje.test     Landlord / managing agent\n"
            . "                  tendai@potvms.test      Tenant\n"
            . "                  verifier@cbz.test       Institution (bank verifier)\n"
            . "                  officer@zrp.test        Institution (ZRP officer)\n"
            . "                The full list is in test-acc.md.\n";
    }
    if ($chainOn) {
        echo '  Blockchain    ON: development chain 1337 at ' . (string) ($settings['CHAIN_RPC_URL'] ?? 'http://127.0.0.1:8545')
            . "; MetaMask set-up: docs\\METAMASK-SETUP.md\n";
    } elseif ($wantChain) {
        $why = preg_replace('/: see the lines above\.$/', '', (string) strtok((string) $chainProblem?->getMessage(), "\n"));
        echo "  Blockchain    OFF: {$why}\n                (the reason is in the blockchain step above; fix it and run start.bat again)\n";
    } else {
        echo "  Blockchain    off (--no-chain)\n";
    }
    echo "  Windows       \"POTVMS Web server\", \"POTVMS Worker\", \"POTVMS Scheduler\" (minimised on the taskbar;\n"
        . "                closing one stops that part)\n";
    echo "  Logs          storage\\launcher\\ (launcher.log, web.log, worker.log, scheduler.log)\n";
    echo "  Stop          start.bat stop          Status  start.bat status\n";
    echo "{$line}\n";
    echo "You can close this window: POTVMS keeps running in its own windows.\n";
    exit(0);
} catch (Throwable $e) {
    exit($report('POTVMS did not start', $e));
}
