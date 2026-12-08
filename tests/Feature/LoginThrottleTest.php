<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\Factory;
use Tests\Support\FeatureTestCase;

/**
 * TC26 — Login throttling locks out after the configured number of failed attempts and
 * audits the lockout.
 */
final class LoginThrottleTest extends FeatureTestCase
{
    public function testLocksOutAfterFiveFailuresAndAuditsTheLockout(): void
    {
        $userId = $this->factory->user('tenant', ['identifier' => 'throttle-me@test.local']);

        for ($i = 1; $i <= 5; $i++) {
            $this->post('/login', ['identifier' => 'throttle-me@test.local', 'password' => 'wrong-' . $i, 'role' => 'tenant'])
                ->assertRedirect('/login');
        }
        $this->assertSame(5, $this->auditCount('auth.login_failed'));
        $this->assertAudited('auth.lockout', 'denied', $userId);
        $this->assertSame(1, $this->auditCount('auth.lockout'));

        // Locked: even the correct password is refused while the window lasts.
        $response = $this->post('/login', ['identifier' => 'throttle-me@test.local', 'password' => Factory::PASSWORD, 'role' => 'tenant']);
        $response->assertStatus(429);
        $this->assertNotNull($response->response->header('Retry-After'));
        $this->assertAudited('security.throttled', 'denied');
        $this->assertNull($this->db->fetchValue('SELECT last_login_at FROM users WHERE id = ?', [$userId]));
    }

    public function testIdentifierVariantsShareOneCounter(): void
    {
        $this->factory->user('tenant', ['identifier' => 'variant@test.local']);
        foreach (['variant@test.local', 'VARIANT@test.local', ' Variant@Test.Local ', 'variant@TEST.local', 'variant@test.LOCAL'] as $variant) {
            $this->post('/login', ['identifier' => $variant, 'password' => 'bad', 'role' => 'tenant']);
        }
        $this->post('/login', ['identifier' => 'variant@test.local', 'password' => Factory::PASSWORD, 'role' => 'tenant'])
            ->assertStatus(429);
    }

    public function testAnotherIpIsNotLockedOutByThisIp(): void
    {
        $this->factory->user('tenant', ['identifier' => 'two-ips@test.local']);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['identifier' => 'two-ips@test.local', 'password' => 'bad', 'role' => 'tenant']);
        }
        $this->ip = '198.51.100.7';
        $this->post('/login', ['identifier' => 'two-ips@test.local', 'password' => Factory::PASSWORD, 'role' => 'tenant'])
            ->assertRedirect('/tenant');
    }

    public function testPasswordSprayingFromOneIpIsBlocked(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->post('/login', ['identifier' => "spray{$i}@test.local", 'password' => 'Password1', 'role' => 'tenant']);
        }
        $this->post('/login', ['identifier' => 'fresh-target@test.local', 'password' => 'Password1', 'role' => 'tenant'])
            ->assertStatus(429);
        $this->assertGreaterThanOrEqual(1, $this->auditCount('auth.lockout'));
    }

    public function testSuccessfulLoginClearsTheIdentifierCounter(): void
    {
        $this->factory->user('tenant', ['identifier' => 'recovers@test.local']);
        for ($i = 0; $i < 4; $i++) {
            $this->post('/login', ['identifier' => 'recovers@test.local', 'password' => 'bad', 'role' => 'tenant']);
        }
        $this->post('/login', ['identifier' => 'recovers@test.local', 'password' => Factory::PASSWORD, 'role' => 'tenant'])
            ->assertRedirect('/tenant');
        $this->assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM login_attempts WHERE bucket = 'login'"));
    }
}
