<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Core\Router;
use App\Repositories\AuditLogRepository;
use Tests\Support\FeatureTestCase;

/**
 * POTVMS.md §4.2 "An auditor can read logs but cannot alter any record, including logs" and
 * "Nobody, including administrators, can edit or delete an audit log entry" (FR10, TC15).
 *
 * The test sweeps the live route table, so a state-changing route added later by any module
 * is covered automatically: an auditor sending it WITH a valid CSRF token must be refused by
 * the role layer (403, audited), never succeed. Signed-out-only routes send the auditor away
 * without acting, and the only self-service exceptions are signing out, changing one's own
 * password and linking one's own wallet (own credentials, not operational data).
 */
final class AuditorReadOnlyTest extends FeatureTestCase
{
    /**
     * State-changing routes an auditor may use because they only affect their own session or credentials: signing
     * out, the password, and linking or unlinking their OWN wallet (docs/CHAIN-ARCHITECTURE.md §16; the auditor's
     * wallet holds the read-only AUDITOR role on chain, which can attest nothing).
     */
    private const SELF_SERVICE = [
        'POST /logout',
        'POST /account/password',
        'POST /account/wallet/nonce',
        'POST /account/wallet',
        'POST /account/wallet/unbind',
    ];

    /**
     * Public (no sign-in) state-changing routes, e.g. a public certificate lookup. They are open
     * to everyone and grant nothing auditor-specific; any new one must be reviewed and listed.
     */
    private const PUBLIC_ROUTES = [];

    /**
     * @return list<array{method: string, pattern: string, path: string, middleware: list<string>}>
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
            $routes[] = [
                'method' => $route['method'],
                'pattern' => $route['pattern'],
                'path' => (string) preg_replace('/\{[a-z_]+\}/i', '00000000-0000-4000-8000-000000000000', $route['pattern']),
                'middleware' => $route['middleware'],
            ];
        }

        return $routes;
    }

    /**
     * @param list<string> $middleware
     * @return list<string>
     */
    private static function roles(array $middleware): array
    {
        foreach ($middleware as $declaration) {
            if (str_starts_with($declaration, 'role:')) {
                return explode(',', substr($declaration, 5));
            }
        }

        return [];
    }

    public function testNoStateChangingRouteGrantsTheAuditorRole(): void
    {
        $routes = $this->stateChangingRoutes();
        $this->assertNotEmpty($routes);
        foreach ($routes as $route) {
            $key = $route['method'] . ' ' . $route['pattern'];
            if (in_array('guest', $route['middleware'], true) || in_array($key, self::SELF_SERVICE, true)) {
                continue;
            }
            if (!in_array('auth', $route['middleware'], true)) {
                $this->assertContains($key, self::PUBLIC_ROUTES, "{$key} is a public state-changing route; review it and list it in PUBLIC_ROUTES.");
                continue;
            }
            $roles = self::roles($route['middleware']);
            $this->assertNotSame([], $roles, "{$key} needs a role: middleware so auditors cannot reach it.");
            $this->assertNotContains('institution.auditor', $roles, "{$key} lets an auditor change data.");
            $this->assertNotContains('institution', $roles, "{$key} admits every institution role, auditors included.");
        }
    }

    public function testAuditorWithAValidCsrfTokenIsForbiddenOnEveryStateChangingRoute(): void
    {
        $auditor = $this->factory->user('institution.auditor');
        $forbidden = 0;
        foreach ($this->stateChangingRoutes() as $route) {
            $key = $route['method'] . ' ' . $route['pattern'];
            if (in_array($key, self::SELF_SERVICE, true) || in_array($key, self::PUBLIC_ROUTES, true)) {
                continue;
            }
            $this->actingAs($auditor);
            $body = $route['method'] === 'POST' ? [] : ['_method' => $route['method']];
            $response = $this->send('POST', $route['path'], [], $body, true);

            if (in_array('guest', $route['middleware'], true)) {
                $response->assertRedirect('/dashboard');
                continue;
            }
            $this->assertSame(403, $response->status(), "{$key} did not refuse an auditor (HTTP {$response->status()}).");
            $forbidden++;
        }

        $this->assertGreaterThan(0, $forbidden);
        $this->assertSame($forbidden, $this->auditCount('security.access_denied'), 'every refusal is audited');
        $this->assertSame(0, $this->auditCount('security.csrf_rejected'), 'the token was valid: the refusal came from the role layer');
    }

    public function testNoRouteCanChangeTheAuditLog(): void
    {
        foreach ($this->stateChangingRoutes() as $route) {
            $this->assertStringNotContainsString('audit', $route['pattern'], "{$route['method']} {$route['pattern']} would write to the audit area.");
        }
        foreach ((new \ReflectionClass(AuditLogRepository::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $this->assertDoesNotMatchRegularExpression('/^(update|delete|remove|purge|truncate)/i', $method->getName());
        }
    }

    public function testAuditorCanStillSignOut(): void
    {
        $auditor = $this->factory->user('institution.auditor');
        $this->actingAs($auditor)->post('/logout')->assertRedirect('/login');
        $this->assertAudited('auth.logout', 'success', $auditor);
        $this->get('/audit')->assertRedirect('/login');
    }
}
