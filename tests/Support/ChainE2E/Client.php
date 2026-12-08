<?php

declare(strict_types=1);

namespace Tests\Support\ChainE2E;

use RuntimeException;

/**
 * How an end-to-end chain run acts on the Target: as a browser (HTTP with a real signed-in session per account,
 * the CSRF token on every POST, redirects not followed), as the account's wallet (contracts/scripts/wallet-sim.js,
 * the MetaMask stand-in), and as the operator's background processes (one worker pass: bin/worker.php --once).
 *
 * Sessions come from bin/chain-session.php, run in the Target's environment: a real session in the app's own
 * store, created without the password or the second factor (as bin/snapshot.php and FeatureTestCase::actingAs
 * do), so the MFA roles (platform_admin, institution.supervisor) can be driven too. Every request then passes
 * the whole kernel: throttle, CSRF, auth, active account, role and the record guards.
 */
final class Client
{
    /** @var array<string, array{cookie: string, session: string, csrf: string, user_id: string, role: string}> */
    private array $sessions = [];

    private string $scratch;

    public function __construct(private readonly Target $target)
    {
        $this->scratch = sys_get_temp_dir() . '/potvms-e2e-' . bin2hex(random_bytes(4));
        if (!is_dir($this->scratch)) {
            mkdir($this->scratch, 0700, true);
        }
    }

    public function __destruct()
    {
        foreach (glob($this->scratch . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->scratch);
    }

    /**
     * A signed-in session for $identifier (created once per run).
     *
     * @return array{cookie: string, session: string, csrf: string, user_id: string, role: string}
     */
    public function session(string $identifier): array
    {
        if (!isset($this->sessions[$identifier])) {
            $run = $this->php(['bin/chain-session.php', '--as=' . $identifier]);
            $session = json_decode(trim($run['out']), true);
            if ($run['code'] !== 0 || !is_array($session) || !isset($session['session'], $session['csrf'])) {
                throw new RuntimeException("Could not sign in as {$identifier}: " . trim($run['err'] . ' ' . $run['out']));
            }
            $this->sessions[$identifier] = $session;
        }

        return $this->sessions[$identifier];
    }

    /**
     * One HTTP request as $identifier (null: no session, like a bank officer opening a verification link).
     *
     * @param array<string, string> $fields form fields (the CSRF token is added to a signed-in POST)
     * @return array{status: int, location: string|null, body: string, json: mixed}
     */
    public function request(?string $identifier, string $method, string $path, array $fields = [], string $accept = 'text/html'): array
    {
        $url = rtrim($this->target->appUrl, '/') . '/' . ltrim($path, '/');
        $headers = ['Accept: ' . $accept];
        $cookie = null;
        if ($identifier !== null) {
            $session = $this->session($identifier);
            $cookie = $session['cookie'] . '=' . $session['session'];
            if ($method !== 'GET') {
                $fields['_token'] = $session['csrf'];
            }
        }
        $ch = curl_init($url);
        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))][] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($cookie !== null) {
            curl_setopt($ch, CURLOPT_COOKIE, $cookie);
        }
        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
        }
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new RuntimeException("{$method} {$path}: {$error}");
        }
        if ($identifier !== null) {
            foreach ($responseHeaders['set-cookie'] ?? [] as $set) {
                $name = $this->sessions[$identifier]['cookie'];
                if (preg_match('/^' . preg_quote($name, '/') . '=([^;]+)/', $set, $m) === 1 && $m[1] !== 'deleted') {
                    $this->sessions[$identifier]['session'] = $m[1];
                }
            }
        }
        $location = $responseHeaders['location'][0] ?? null;

        return [
            'status' => $status,
            'location' => $location === null ? null : (string) parse_url($location, PHP_URL_PATH),
            'body' => (string) $body,
            'json' => str_contains($accept, 'json') ? json_decode((string) $body, true) : null,
        ];
    }

    /**
     * @return array{status: int, location: string|null, body: string, json: mixed}
     */
    public function get(?string $identifier, string $path, string $accept = 'text/html'): array
    {
        return $this->request($identifier, 'GET', $path, [], $accept);
    }

    /**
     * @param array<string, string> $fields
     * @return array{status: int, location: string|null, body: string, json: mixed}
     */
    public function post(string $identifier, string $path, array $fields = [], string $accept = 'text/html'): array
    {
        return $this->request($identifier, 'POST', $path, $fields, $accept);
    }

    /**
     * The wallet simulator as $identifier's wallet (contracts/scripts/wallet-sim.js), with this run's session.
     *
     * @param list<string> $args e.g. ['sign', '--page=/tenant/tenancies/…']
     * @return array{code: int, result: array<string, mixed>, log: string}
     */
    public function wallet(string $identifier, array $args): array
    {
        $sessionFile = $this->scratch . '/session-' . md5($identifier) . '.json';
        file_put_contents($sessionFile, json_encode($this->session($identifier)));
        $run = $this->run(array_merge(
            ['node', $this->target->basePath . '/contracts/scripts/wallet-sim.js'],
            $args,
            [
                '--app=' . $this->target->appUrl,
                '--rpc=' . $this->target->rpcUrl,
                '--deployment=' . $this->target->deploymentPath,
                '--session=' . $sessionFile,
                '--as=' . $identifier, // names the account's demo wallet for `bind` (the session is used as is)
            ],
        ), 180);
        $lines = array_values(array_filter(explode("\n", trim($run['out'])), static fn (string $l): bool => str_starts_with(trim($l), '{')));
        $result = $lines === [] ? null : json_decode((string) end($lines), true);

        return ['code' => $run['code'], 'result' => is_array($result) ? $result : [], 'log' => trim($run['err'])];
    }

    /**
     * One worker pass (deferred actions, mail, and with the chain layer on: chain-sync then anchor-chain).
     */
    public function worker(): string
    {
        $run = $this->php(['bin/worker.php', '--once']);
        if ($run['code'] !== 0) {
            throw new RuntimeException('A worker pass failed: ' . trim($run['err'] . ' ' . $run['out']));
        }

        return trim($run['out']);
    }

    /**
     * @param list<string> $args a script under the base path and its arguments
     * @return array{code: int, out: string, err: string}
     */
    public function php(array $args, int $timeout = 300): array
    {
        $args[0] = $this->target->basePath . '/' . $args[0];

        return $this->run(array_merge([PHP_BINARY], $args), $timeout);
    }

    /**
     * Runs a command in the Target's environment and waits for it (output through files: no pipe can fill).
     *
     * @param list<string> $command
     * @return array{code: int, out: string, err: string}
     */
    public function run(array $command, int $timeout = 300, ?string $cwd = null): array
    {
        $out = $this->scratch . '/out-' . bin2hex(random_bytes(4));
        $err = $out . '.err';
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open(
            $command,
            [0 => ['file', $null, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']],
            $pipes,
            $cwd ?? $this->target->basePath,
            $this->target->env,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not run ' . implode(' ', $command));
        }
        $deadline = microtime(true) + $timeout;
        $code = -1;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $code = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                PHP_OS_FAMILY === 'Windows' ? exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>NUL') : proc_terminate($process);
                break;
            }
            usleep(50_000);
        }
        proc_close($process);
        $result = ['code' => $code, 'out' => (string) @file_get_contents($out), 'err' => (string) @file_get_contents($err)];
        @unlink($out);
        @unlink($err);

        return $result;
    }
}
