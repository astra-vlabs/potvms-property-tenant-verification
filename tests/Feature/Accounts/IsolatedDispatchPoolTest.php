<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Config;
use App\Core\Logger;
use App\Services\Mail\DeliveryLauncher;
use App\Services\Mail\OutboxDispatcher;
use Tests\Support\FeatureTestCase;

/**
 * OutboxDispatcher::dispatchIsolated() — the pool that delivers every queued message in a child
 * process of its own (account-existence oracle, FR1 recovery / FR2 resend; see DeferredActions).
 * Here the children are scripted stand-ins, so the scheduling is checked exactly:
 * - never more than $maxProcesses children at once, and the next row starts as soon as a slot
 *   frees up (no batch waits for its slowest member);
 * - rows start in a random order within each batch, so no requester's message is
 *   deterministically started after another's (a spawn costs the parent tens of ms);
 * - outcomes are read from the children's exit codes (OutboxDispatcher::CHILD_EXIT); a child
 *   that fails is logged with the outbox id and exit code only and counted as started only;
 * - $more feeds rows into the running pool (ids already handed over are ignored), behind the
 *   rows already waiting.
 * Real processes and a slow transport: tests/Integration/IsolatedMailDeliveryTest.
 */
final class IsolatedDispatchPoolTest extends FeatureTestCase
{
    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logDir = sys_get_temp_dir() . '/potvms-pool-' . bin2hex(random_bytes(6));
        mkdir($this->logDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->logDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->logDir);
        parent::tearDown();
    }

    /**
     * A launcher whose child for id X runs for $script[X][0] polls and then exits with $script[X][1].
     *
     * @param array<string, array{0: int, 1: int}> $script
     */
    private function scriptedLauncher(array $script): DeliveryLauncher
    {
        return new class ($script) implements DeliveryLauncher {
            public int $running = 0;
            public int $mostAtOnce = 0;

            /** @var list<array{0: string, 1: string, 2: int}> [event, id, children running] */
            public array $events = [];

            /**
             * @param array<string, array{0: int, 1: int}> $script
             */
            public function __construct(private readonly array $script)
            {
            }

            public function launch(string $outboxId): \Closure
            {
                [$polls, $code] = $this->script[$outboxId];
                $this->running++;
                $this->mostAtOnce = max($this->mostAtOnce, $this->running);
                $this->events[] = ['start', $outboxId, $this->running];
                $done = false;

                return function () use (&$polls, &$done, $code, $outboxId): ?int {
                    if (!$done && $polls-- > 0) {
                        return null;
                    }
                    if (!$done) {
                        $done = true;
                        $this->running--;
                        $this->events[] = ['end', $outboxId, $this->running];
                    }

                    return $code;
                };
            }
        };
    }

    private function dispatcher(DeliveryLauncher $launcher): OutboxDispatcher
    {
        $container = $this->container();
        $container->instance(DeliveryLauncher::class, $launcher);
        $container->instance(Logger::class, new Logger($this->logDir));

        return $container->get(OutboxDispatcher::class);
    }

    public function testAtMostMaxProcessesRunAndTheNextStartsAsSoonAsASlotFrees(): void
    {
        $exit = OutboxDispatcher::CHILD_EXIT;
        $launcher = $this->scriptedLauncher([
            'slow-target' => [25, $exit['sent']],
            'attacker' => [1, $exit['sent']],
            'suppressed' => [1, $exit['suppressed']],
            'retrying' => [2, $exit['retrying']],
            'gave-up' => [1, $exit['failed']],
            'taken' => [0, $exit['skipped']],
            'crashed' => [0, 255],
        ]);

        // The slow row goes first (a batch of its own: within a batch the start order is
        // random), the others join the pool on its first look for more.
        $others = ['attacker', 'suppressed', 'retrying', 'gave-up', 'taken', 'crashed'];
        $looks = 0;
        $more = static function () use (&$looks, $others): array {
            return ++$looks === 1 ? $others : [];
        };

        $counts = $this->dispatcher($launcher)->dispatchIsolated(['slow-target'], 2, $more);

        $this->assertSame(['sent' => 2, 'suppressed' => 1, 'retrying' => 1, 'failed' => 1, 'started' => 7], $counts);
        $this->assertSame(2, $launcher->mostAtOnce);
        $this->assertSame(0, $launcher->running, 'every child was waited for');
        // The slow row holds one slot; all the others pass through the other slot meanwhile,
        // each starting as soon as the one before it ended.
        $order = array_map(static fn (array $e): string => $e[0] . ' ' . $e[1], $launcher->events);
        $this->assertSame('start slow-target', $order[0]);
        $this->assertSame('end slow-target', $order[count($order) - 1]);
        $meanwhile = array_slice($order, 1, -1);
        $this->assertCount(2 * count($others), $meanwhile);
        for ($i = 0; $i < count($meanwhile); $i += 2) {
            $this->assertStringStartsWith('start ', $meanwhile[$i]);
            $this->assertSame('end ' . substr($meanwhile[$i], 6), $meanwhile[$i + 1], 'one at a time through the free slot');
        }
        $startedMeanwhile = array_values(array_filter($meanwhile, static fn (string $e): bool => str_starts_with($e, 'start ')));
        $this->assertEqualsCanonicalizing($others, array_map(static fn (string $e): string => substr($e, 6), $startedMeanwhile));

        $log = implode('', array_map('file_get_contents', glob($this->logDir . '/*') ?: []));
        $this->assertStringContainsString('Mail delivery process failed; the message stays queued', $log);
        $this->assertStringContainsString('"outbox_id":"crashed"', $log);
        $this->assertStringContainsString('"exit_code":255', $log);
    }

    public function testMoreRowsJoinTheRunningPoolWithoutWaitingForItToDrain(): void
    {
        $exit = OutboxDispatcher::CHILD_EXIT;
        $launcher = $this->scriptedLauncher([
            'slow' => [30, $exit['sent']],
            'later-1' => [1, $exit['sent']],
            'later-2' => [1, $exit['suppressed']],
        ]);
        $calls = 0;
        $more = static function () use (&$calls): array {
            $calls++;

            // On the third look, two new rows are due — and 'slow' again, still being delivered.
            return $calls === 3 ? ['later-1', 'slow', 'later-2'] : [];
        };

        $counts = $this->dispatcher($launcher)->dispatchIsolated(['slow'], 8, $more);

        $this->assertSame(['sent' => 2, 'suppressed' => 1, 'retrying' => 0, 'failed' => 0, 'started' => 3], $counts);
        $order = array_map(static fn (array $e): string => $e[0] . ' ' . $e[1], $launcher->events);
        $this->assertSame('start slow', $order[0]);
        $this->assertEqualsCanonicalizing(['start later-1', 'start later-2'], array_slice($order, 1, 2), 'both joined at once, in either order');
        $this->assertLessThan(array_search('end slow', $order, true), array_search('end later-1', $order, true));
        $this->assertLessThan(array_search('end slow', $order, true), array_search('end later-2', $order, true));
    }

    /**
     * The start order is random: a message to an existing account costs the parent one more
     * spawn, and with a fixed order that would delay every message behind it by that much.
     */
    public function testChildrenStartInARandomOrder(): void
    {
        $ids = array_map(static fn (int $n): string => "row-{$n}", range(1, 8));
        $orders = [];
        for ($run = 0; $run < 5; $run++) {
            $launcher = $this->scriptedLauncher(array_fill_keys($ids, [0, OutboxDispatcher::CHILD_EXIT['sent']]));
            $this->assertSame(8, $this->dispatcher($launcher)->dispatchIsolated($ids, 32)['sent']);
            $started = array_values(array_map(
                static fn (array $e): string => $e[1],
                array_filter($launcher->events, static fn (array $e): bool => $e[0] === 'start'),
            ));
            $this->assertEqualsCanonicalizing($ids, $started, 'every row started once');
            $orders[] = implode(',', $started);
        }

        $this->assertGreaterThan(1, count(array_unique($orders)), 'five runs of eight rows all started in the same order');
    }

    public function testConcurrencyComesFromConfigWithADefault(): void
    {
        $dispatcher = $this->dispatcher($this->scriptedLauncher([]));
        $configured = $this->container()->get(Config::class)->get('mail.concurrency');

        $this->assertSame(max(1, (int) ($configured ?? OutboxDispatcher::DEFAULT_CONCURRENCY)), $dispatcher->concurrency());
        $this->assertSame(32, OutboxDispatcher::DEFAULT_CONCURRENCY);
        $this->assertSame(['sent' => 0, 'suppressed' => 0, 'retrying' => 0, 'failed' => 0, 'started' => 0], $dispatcher->dispatchIsolated([], 3));
    }
}
