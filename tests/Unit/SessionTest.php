<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\ArraySessionStore;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Session;
use PHPUnit\Framework\TestCase;

/**
 * Session hardening: idle and absolute timeouts enforced server-side (TC11), ID regeneration
 * on login (TC28 unit level), flash lifecycle, CSRF token comparison.
 */
final class SessionTest extends TestCase
{
    private int $now = 1_800_000_000;

    private function session(?string $id = null): Session
    {
        $session = new Session(
            new ArraySessionStore($id),
            new Config(['session' => ['idle_timeout' => 1800, 'absolute_timeout' => 28800]]),
        );
        $session->setClock(fn (): int => $this->now);

        return $session;
    }

    public function testLoginRegeneratesIdAndOldIdIsGone(): void
    {
        $session = $this->session();
        $session->start();
        $before = $session->id();
        $session->login('user-1', 1);
        $this->assertNotSame($before, $session->id());
        $this->assertFalse(ArraySessionStore::exists($before), 'Old session ID must be destroyed.');
        $this->assertTrue(ArraySessionStore::exists($session->id()));
        $this->assertSame('user-1', $session->userId());
    }

    public function testUnknownSessionIdIsNotAdopted(): void
    {
        $session = $this->session('attacker-chosen-id');
        $session->start();
        $this->assertNotSame('attacker-chosen-id', $session->id());
    }

    public function testIdleTimeoutLogsOut(): void
    {
        $session = $this->session();
        $session->start();
        $session->login('user-1', 1);
        $id = $session->id();

        $this->now += 1801;
        $next = $this->session($id);
        $this->assertFalse($next->start());
        $this->assertNull($next->userId());
    }

    public function testActivityExtendsIdleWindowButNotAbsoluteLimit(): void
    {
        $session = $this->session();
        $session->start();
        $session->login('user-1', 1);
        $id = $session->id();
        for ($i = 0; $i < 20; $i++) {
            $this->now += 1700;
            $next = $this->session($id);
            if (!$next->start()) {
                $this->assertGreaterThan(28800, 1700 * ($i + 1), 'Expired before the absolute limit.');
                $this->assertNull($next->userId());

                return;
            }
            $this->assertSame('user-1', $next->userId());
            $id = $next->id();
        }
        $this->fail('Absolute timeout was never enforced.');
    }

    public function testFlashSurvivesExactlyOneRequest(): void
    {
        $session = $this->session();
        $session->start();
        $session->flash('success', 'Saved');
        $id = $session->id();

        $second = $this->session($id);
        $second->start();
        $this->assertSame('Saved', $second->getFlash('success'));

        $third = $this->session($id);
        $third->start();
        $this->assertNull($third->getFlash('success'));
    }

    public function testCsrfTokenComparison(): void
    {
        $session = $this->session();
        $session->start();
        $csrf = new Csrf($session);
        $token = $csrf->token();
        $this->assertSame(64, strlen($token));
        $this->assertTrue($csrf->isValid($token));
        $this->assertFalse($csrf->isValid(null));
        $this->assertFalse($csrf->isValid(''));
        $this->assertFalse($csrf->isValid(str_repeat('0', 64)));
        $csrf->rotate();
        $this->assertFalse($csrf->isValid($token));
    }
}
