<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Router;
use App\Services\Mail\OutboxDispatcher;
use App\Services\RegistrationService;
use PHPUnit\Framework\TestCase;

/**
 * Account-existence side channel via email arrival time (OutboxDispatcher::dispatchIsolated):
 * every queued message is delivered in its own process, so one SMTP session never delays
 * another — as long as the pool is not saturated.
 *
 * Message COUNTS no longer depend on what exists (symmetric outcomes, DeferredActions): every
 * recovery or resend request queues exactly one message due at once (the email or a decoy),
 * every registration exactly one due at once (the registrant's own) plus one due 5–30 minutes
 * later (a holder alert or a decoy) — so how full the pool is says nothing about which accounts
 * or identity numbers exist. What still differs is how long a message holds its slot (a real
 * SMTP session against a decoy suppressed at once), so the pool is sized for throughput and so
 * that no single client can fill it with its own immediate messages:
 *
 * Invariant: mail.concurrency > recovery_ip + register_ip. A recovery request is throttled by
 * 'recovery' (so by 'recovery_ip'), a registration and a link resend by 'register' (so by the
 * SAME 'register_ip' budget); each queues one immediate message, so those two per-IP limits
 * bound what one client can have in flight at once. A registration's second message is spread
 * over the following 25 minutes. The per-outcome counts themselves are behaviour, covered by
 * the feature tests (DeferredActionsTest, RegistrationOracleTest).
 */
final class MailPoolSizingTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return require __DIR__ . '/../../config/config.php';
    }

    public function testOneClientCannotSaturateTheDeliveryPool(): void
    {
        $config = $this->config();
        $perClient = (int) $config['throttle']['recovery_ip']['max'] + (int) $config['throttle']['register_ip']['max'];

        $this->assertGreaterThan(
            $perClient,
            (int) $config['mail']['concurrency'],
            'mail.concurrency must exceed what one IP can queue (recovery_ip + register_ip)',
        );
        // The fallback when the key is missing from the configuration keeps the invariant too.
        $this->assertGreaterThan($perClient, OutboxDispatcher::DEFAULT_CONCURRENCY);
    }

    /**
     * The sum above is only a bound if every public form that queues mail spends one of those
     * two per-IP budgets.
     */
    public function testEveryPublicFormThatQueuesMailSpendsOneOfTheSummedBudgets(): void
    {
        $router = new Router();
        (require __DIR__ . '/../../config/routes.php')($router);

        $forms = ['/recover' => 'throttle:recovery', '/register' => 'throttle:register', '/register/resend' => 'throttle:register'];
        foreach ($forms as $path => $throttle) {
            $this->assertContains($throttle, $router->match('POST', $path)['middleware'], "POST {$path}");
        }
        $this->assertArrayHasKey('recovery_ip', $this->config()['throttle']);
        $this->assertArrayHasKey('register_ip', $this->config()['throttle']);
    }

    /**
     * A registration's second message (holder alert or decoy) is due 5–30 minutes later, well
     * clear of the registrant's own message and spread over time, whatever the outcome.
     */
    public function testTheSecondRegistrationMessageIsSpreadOverFiveToThirtyMinutes(): void
    {
        $this->assertSame(5 * 60, RegistrationService::SECOND_MESSAGE_MIN_SECONDS);
        $this->assertSame(30 * 60, RegistrationService::SECOND_MESSAGE_MAX_SECONDS);
        $delays = array_map(static fn (): int => RegistrationService::secondMessageDelay(), range(1, 200));
        $this->assertGreaterThanOrEqual(RegistrationService::SECOND_MESSAGE_MIN_SECONDS, min($delays));
        $this->assertLessThanOrEqual(RegistrationService::SECOND_MESSAGE_MAX_SECONDS, max($delays));
        $this->assertGreaterThan(100, count(array_unique($delays)), 'random, not fixed');
    }
}
