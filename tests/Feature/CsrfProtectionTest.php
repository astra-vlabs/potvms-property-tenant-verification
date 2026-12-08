<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Router;
use Tests\Support\FeatureTestCase;

/**
 * TC23 — Every state-changing route rejects a request with a missing or wrong CSRF token.
 *
 * The test sweeps the live route table, so routes added by any module are covered
 * automatically, and each rejection must be audited.
 */
final class CsrfProtectionTest extends FeatureTestCase
{
    /**
     * @return list<array{method: string, path: string}>
     */
    private function stateChangingRoutes(): array
    {
        $router = new Router();
        (require self::BASE_PATH . '/config/routes.php')($router);
        $routes = [];
        foreach ($router->routes() as $route) {
            if ($route['method'] === 'GET') {
                continue;
            }
            $path = (string) preg_replace('/\{[a-z_]+\}/i', '00000000-0000-4000-8000-000000000000', $route['pattern']);
            $routes[] = ['method' => $route['method'], 'path' => $path];
        }

        return $routes;
    }

    public function testThereAreStateChangingRoutesToCheck(): void
    {
        $this->assertNotEmpty($this->stateChangingRoutes());
    }

    public function testEveryStateChangingRouteRejectsAMissingToken(): void
    {
        $user = $this->factory->user('platform_admin');
        foreach ($this->stateChangingRoutes() as $route) {
            $this->actingAs($user);
            $body = $route['method'] === 'POST' ? [] : ['_method' => $route['method']];
            $response = $this->send('POST', $route['path'], [], $body, withCsrf: false);
            $this->assertSame(419, $response->status(), "{$route['method']} {$route['path']} accepted a request without a CSRF token.");
        }
        $this->assertSame(count($this->stateChangingRoutes()), $this->auditCount('security.csrf_rejected'));
    }

    public function testEveryStateChangingRouteRejectsAWrongToken(): void
    {
        foreach ($this->stateChangingRoutes() as $route) {
            $this->asGuest();
            $this->csrfToken();
            $body = ['_token' => str_repeat('a', 64)] + ($route['method'] === 'POST' ? [] : ['_method' => $route['method']]);
            $response = $this->send('POST', $route['path'], [], $body, withCsrf: false);
            $this->assertSame(419, $response->status(), "{$route['method']} {$route['path']} accepted a forged CSRF token.");
        }
    }

    public function testAValidTokenPassesTheCsrfLayer(): void
    {
        $response = $this->post('/login', ['identifier' => 'nobody@test.local', 'password' => 'x', 'role' => 'tenant']);
        $response->assertRedirect('/login');
        $this->assertSame(0, $this->auditCount('security.csrf_rejected'));
    }

    public function testCsrfRejectionIsAuditedWithPathButNoPayload(): void
    {
        $this->post('/login', ['identifier' => 'someone@test.local', 'password' => 'secret-value', 'role' => 'tenant'], withCsrf: false)
            ->assertStatus(419);
        $entry = $this->auditEntries('security.csrf_rejected')[0] ?? null;
        $this->assertNotNull($entry);
        $this->assertSame('denied', $entry['outcome']);
        $this->assertStringContainsString('/login', (string) $entry['context']);
        $this->assertStringNotContainsString('secret-value', (string) $entry['context']);
        $this->assertStringNotContainsString('someone@test.local', (string) $entry['context']);
    }
}
