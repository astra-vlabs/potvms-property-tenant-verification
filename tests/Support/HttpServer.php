<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Runs the application under PHP's built-in web server (document root = public/, exactly
 * as in deployment) for black-box HTTP tests, and a tiny cookie-aware curl client.
 */
final class HttpServer
{
    /** @var resource|null */
    private $process = null;

    public readonly int $port;

    /**
     * @param bool $fpmShim route through tests/Support/fpm-router.php, which defines
     *                      fastcgi_finish_request() first, so public/index.php takes its PHP-FPM branch
     * @param array<string, string> $env extra environment for the server process (over this process's), e.g.
     *                      another test database or POTVMS_ENV_FILE (tests/Support/ChainE2E/Sandbox)
     */
    public function __construct(private readonly bool $fpmShim = false, private readonly array $env = [])
    {
        $this->port = random_int(18000, 18999);
    }

    public function start(): void
    {
        $root = realpath(__DIR__ . '/../..');
        $router = $this->fpmShim ? __DIR__ . '/fpm-router.php' : $root . '/public/index.php';
        $command = [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', $root . '/public', $router];
        $env = array_merge(getenv(), $this->env, ['APP_ENV' => 'testing']);
        $log = $root . '/storage/logs/test-server.log';
        $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
        $this->process = proc_open($command, $descriptors, $pipes, $root, $env);
        if (!is_resource($this->process)) {
            throw new \RuntimeException('Could not start the PHP built-in server.');
        }
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(100_000);
        }
        $this->stop();
        throw new \RuntimeException('PHP built-in server did not start.');
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                if (PHP_OS_FAMILY === 'Windows') {
                    exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' 2>NUL');
                } else {
                    proc_terminate($this->process);
                }
            }
            proc_close($this->process);
        }
        $this->process = null;
    }

    /**
     * @param array<string, string> $form
     * @param array<string, string> $cookies
     * @return array{status: int, headers: array<string, list<string>>, body: string, cookies: array<string, string>}
     */
    public function request(string $method, string $path, array $form = [], array $cookies = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . $this->port . $path);
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))][] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($form !== []) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        if ($cookies !== []) {
            $pairs = [];
            foreach ($cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            curl_setopt($ch, CURLOPT_COOKIE, implode('; ', $pairs));
        }
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $setCookies = [];
        foreach ($headers['set-cookie'] ?? [] as $cookie) {
            [$pair] = explode(';', $cookie, 2);
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $setCookies[trim($name)] = trim($value);
        }

        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'cookies' => $setCookies];
    }
}
