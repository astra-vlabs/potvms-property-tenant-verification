<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use PHPUnit\Framework\TestCase;

/**
 * Second review (low, "Stage 6 dev tooling"): bin/chain-session.php signs in without a password or a second factor,
 * so it must refuse every environment but a development one. It refused only APP_ENV=production; it now runs only
 * with APP_ENV local or testing AND the chain layer on against chain 1337 (CHAIN-ARCHITECTURE.md §18), and audits
 * each session it makes as auth.login via dev_tool (exercised by the end-to-end run, which commits).
 *
 * Only refusals are driven here: they write nothing (no session, no audit entry), so nothing is committed.
 */
final class ChainSessionToolTest extends TestCase
{
    private const BASE_PATH = __DIR__ . '/../../..';

    private string $overlay = '';

    protected function tearDown(): void
    {
        if ($this->overlay !== '' && is_file($this->overlay)) {
            unlink($this->overlay);
        }
        parent::tearDown();
    }

    /**
     * Runs the tool with an env overlay (the real config/env.php, never edited, with $changes) and APP_ENV as given.
     *
     * @param array<string, mixed> $changes
     * @return array{0: int, 1: string} exit code and output
     */
    private function runTool(string $appEnv, array $changes): array
    {
        $this->overlay = (string) tempnam(sys_get_temp_dir(), 'potvms-env-');
        $real = str_replace('\\', '/', (string) realpath(self::BASE_PATH . '/config/env.php'));
        file_put_contents($this->overlay, '<?php return array_merge(require ' . var_export($real, true) . ', ' . var_export($changes, true) . ');');
        $env = getenv();
        $env['APP_ENV'] = $appEnv;
        $env['POTVMS_ENV_FILE'] = $this->overlay;
        $process = proc_open(
            [PHP_BINARY, self::BASE_PATH . '/bin/chain-session.php', '--as=admin@potvms.test'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            self::BASE_PATH,
            $env,
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    public function testItRefusesEveryEnvironmentButLocalAndTesting(): void
    {
        foreach (['staging', 'production', 'demo'] as $appEnv) {
            [$code, $output] = $this->runTool($appEnv, ['CHAIN_ENABLED' => true, 'CHAIN_ID' => 1337]);
            $this->assertSame(1, $code, $appEnv);
            $this->assertStringContainsString('APP_ENV local or testing only', $output, $appEnv);
            $this->assertStringNotContainsString('"session"', $output);
        }
    }

    public function testItRefusesWhileTheChainLayerIsOff(): void
    {
        [$code, $output] = $this->runTool('testing', ['CHAIN_ENABLED' => false]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('serves the development chain only', $output);
        $this->assertStringNotContainsString('"session"', $output);
    }
}
