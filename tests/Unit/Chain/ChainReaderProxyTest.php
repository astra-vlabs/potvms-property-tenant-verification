<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use PHPUnit\Framework\TestCase;

/**
 * Review F13: the default cURL transport of ChainReader must talk to the configured node directly, never
 * through a proxy named in the environment (http_proxy, HTTP_PROXY, ALL_PROXY), which cron and CLI runs
 * inherit. A child PHP process gets those variables pointing at a port nothing listens on: a proxied
 * request would fail, a direct one reaches the stub node (php -S) and reads chain id 1337.
 */
final class ChainReaderProxyTest extends TestCase
{
    private string $dir = '';

    /** @var resource|null */
    private $server = null;

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        if ($this->dir !== '' && is_dir($this->dir)) {
            @rmdir($this->dir);
        }
    }

    public function testTheDefaultTransportIgnoresProxyEnvironmentVariables(): void
    {
        $this->dir = sys_get_temp_dir() . '/potvms-reader-proxy-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents(
            $this->dir . '/rpc.php',
            '<?php header("Content-Type: application/json"); $r = json_decode((string) file_get_contents("php://input"), true);'
            . ' echo json_encode(["jsonrpc" => "2.0", "id" => $r["id"] ?? 1, "result" => "0x539"]);',
        );
        $port = self::freePort();
        $deadProxy = 'http://127.0.0.1:' . self::freePort();
        $this->server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->dir . '/rpc.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $this->dir . '/server.log', 'a'], 2 => ['file', $this->dir . '/server.log', 'a']],
            $pipes,
            $this->dir,
        );
        $this->assertIsResource($this->server);
        fclose($pipes[0]);
        $deadline = microtime(true) + 10;
        while (@fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2) === false) {
            $this->assertLessThan($deadline, microtime(true), 'the stub node did not start');
            usleep(100_000);
        }

        $url = 'http://127.0.0.1:' . $port;
        // Without the fix, cURL honours the variables: prove the environment really routes a plain request
        // through the dead proxy, so the assertion below is not vacuous.
        $plain = $this->runPhp(
            '$c = curl_init(' . var_export($url, true) . '); curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => "{}",'
            . ' CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT_MS => 2000]); curl_exec($c); echo curl_errno($c);',
            $deadProxy,
        );
        if (trim($plain) === '0') {
            $this->markTestSkipped('This cURL build ignores proxy environment variables, so there is nothing to guard against here.');
        }

        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $output = $this->runPhp(
            'require ' . $autoload . '; echo (new App\Services\Chain\ChainReader(' . var_export($url, true) . ', 3000))->chainId();',
            $deadProxy,
        );
        $this->assertSame('1337', trim($output), 'ChainReader went straight to the node, not through the environment proxy');
    }

    /**
     * Runs a snippet in a child PHP with every proxy variable pointing at $proxy; returns its output.
     */
    private function runPhp(string $code, string $proxy): string
    {
        $env = getenv();
        foreach (['NO_PROXY', 'no_proxy'] as $name) {
            unset($env[$name]);
        }
        foreach (['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'ALL_PROXY', 'all_proxy'] as $name) {
            $env[$name] = $proxy;
        }
        $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        return $output;
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new \RuntimeException('No free local port.');
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
