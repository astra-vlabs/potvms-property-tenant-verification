<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Router;
use Tests\Support\AccountsFactory;
use Tests\Support\FeatureTestCase;
use Tests\Support\TestResponse;

/**
 * TC15 — role boundaries for every route of the Accounts module (config/routes/10_accounts.php):
 * the intended role succeeds, every other role class gets 403 (audited as
 * security.access_denied), guests are sent to /login, and signed-in users are kept off the
 * guest-only registration and recovery pages. §4.2: administrators have no tenancy routes here.
 */
final class AccountsRoleBoundaryTest extends FeatureTestCase
{
    private const OTHER_ROLES = [
        'tenant', 'landlord', 'platform_admin',
        'institution.verifier', 'institution.officer', 'institution.supervisor', 'institution.auditor',
    ];

    /**
     * @return list<array{method: string, pattern: string, middleware: list<string>}>
     */
    private function moduleRoutes(): array
    {
        $router = new Router();
        (require self::BASE_PATH . '/config/routes/10_accounts.php')($router);

        return $router->routes();
    }

    private function path(string $pattern): string
    {
        return (string) preg_replace('/\{[a-z_]+\}/i', '00000000-0000-4000-8000-000000000000', $pattern);
    }

    private function call(string $method, string $path): TestResponse
    {
        return match ($method) {
            'GET' => $this->get($path),
            'PUT' => $this->put($path, []),
            default => $this->post($path, []),
        };
    }

    public function testEveryRouteDeclaresItsAudience(): void
    {
        foreach ($this->moduleRoutes() as $route) {
            $m = $route['middleware'];
            $this->assertTrue(
                in_array('guest', $m, true) || in_array('role:platform_admin', $m, true) || in_array('role:tenant', $m, true),
                "{$route['method']} {$route['pattern']} has no guest/role restriction",
            );
            if (!in_array('guest', $m, true)) {
                $this->assertContains('auth', $m);
            }
            $this->assertStringNotContainsString('tenanc', $route['pattern'], 'Separation of duties: no tenancy routes in accounts.');
        }
    }

    public function testAdminRoutesRefuseEveryOtherRole(): void
    {
        $denials = 0;
        foreach ($this->moduleRoutes() as $route) {
            if (!in_array('role:platform_admin', $route['middleware'], true)) {
                continue;
            }
            foreach (self::OTHER_ROLES as $roleKey) {
                if ($roleKey === 'platform_admin') {
                    continue;
                }
                $this->asGuest()->actingAs($this->factory->user($roleKey));
                $this->call($route['method'], $this->path($route['pattern']))->assertForbidden();
                $denials++;
            }
        }
        $this->assertGreaterThan(100, $denials);
        $this->assertSame($denials, $this->auditCount('security.access_denied'));
    }

    public function testTenantRoutesRefuseEveryOtherRole(): void
    {
        $denials = 0;
        foreach ($this->moduleRoutes() as $route) {
            if (!in_array('role:tenant', $route['middleware'], true)) {
                continue;
            }
            foreach (self::OTHER_ROLES as $roleKey) {
                if ($roleKey === 'tenant') {
                    continue;
                }
                $this->asGuest()->actingAs($this->factory->user($roleKey));
                $this->call($route['method'], $this->path($route['pattern']))->assertForbidden();
                $denials++;
            }
        }
        $this->assertSame(18, $denials);
        $this->assertSame($denials, $this->auditCount('security.access_denied'));
    }

    public function testGuestsAreSentToLoginFromEveryProtectedRoute(): void
    {
        foreach ($this->moduleRoutes() as $route) {
            if (in_array('guest', $route['middleware'], true)) {
                continue;
            }
            $this->asGuest();
            $this->call($route['method'], $this->path($route['pattern']))->assertRedirect('/login');
        }
        $this->assertSame(0, $this->auditCount('security.access_denied'));
    }

    public function testSignedInUsersAreKeptOffGuestPages(): void
    {
        foreach ($this->moduleRoutes() as $route) {
            if (!in_array('guest', $route['middleware'], true)) {
                continue;
            }
            $this->asGuest()->actingAs($this->factory->user('tenant'));
            $this->call($route['method'], $this->path($route['pattern']))->assertRedirect('/dashboard');
        }
    }

    public function testTheAdministratorReachesEveryAdminPage(): void
    {
        $accounts = new AccountsFactory($this->factory);
        $admin = $this->factory->user('platform_admin');
        $institution = $this->factory->institution('bank', 'confirmation');
        $account = $this->factory->user('institution.verifier', ['institution_id' => $institution]);
        $tenant = $this->factory->tenant('pending');
        $change = $accounts->changeRequest($tenant['profile_id'], 'full_name', 'Reached Every Page');
        $ids = [
            '/admin/institutions/{id}' => $institution,
            '/admin/institutions/{id}/edit' => $institution,
            '/admin/users/{id}' => $account,
            '/admin/identity/{id}' => $tenant['profile_id'],
            '/admin/identity/changes/{id}' => $change,
        ];

        $this->actingAs($admin);
        foreach ($this->moduleRoutes() as $route) {
            if ($route['method'] !== 'GET' || !in_array('role:platform_admin', $route['middleware'], true)) {
                continue;
            }
            $path = str_replace('{id}', $ids[$route['pattern']] ?? '', $route['pattern']);
            $page = $this->get($path)->assertOk();
            $this->assertStringNotContainsString('Warning', strip_tags($page->body()), "PHP warning on {$path}");
        }
    }

    public function testTheTenantReachesTheirPages(): void
    {
        $tenant = $this->factory->tenant('identity_checked');
        $change = (new AccountsFactory($this->factory))->changeRequest($tenant['profile_id'], 'full_name', 'Tenant Pages');
        $this->actingAs($tenant['user_id']);
        $this->get('/tenant/profile')->assertOk();
        $this->get('/tenant/profile/change-requests/' . $change)->assertOk();
    }
}
