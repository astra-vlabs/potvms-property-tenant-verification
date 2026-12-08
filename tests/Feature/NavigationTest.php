<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Router;
use Tests\Support\FeatureTestCase;

/**
 * §7 role workspaces: every menu entry in config/navigation.php is a real GET route, renders
 * for its role with an empty dataset (a brand-new user), shows no PHP error text, and is
 * forbidden to at least one other role (the menu is not the access control, the routes are).
 */
final class NavigationTest extends FeatureTestCase
{
    private const ERROR_MARKERS = ['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Uncaught', 'Stack trace'];

    /**
     * @return array<string, list<array{label: string, path: string, institution_types?: list<string>}>>
     */
    private function menus(): array
    {
        return require self::BASE_PATH . '/config/navigation.php';
    }

    public function testEveryMenuPathIsAGetRoute(): void
    {
        $router = new Router();
        (require self::BASE_PATH . '/config/routes.php')($router);
        $get = [];
        foreach ($router->routes() as $route) {
            if ($route['method'] === 'GET') {
                $get[$route['pattern']] = true;
            }
        }
        foreach ($this->menus() as $role => $items) {
            foreach ($items as $item) {
                $this->assertArrayHasKey($item['path'], $get, "Menu item {$role} → {$item['path']} has no GET route.");
            }
        }
    }

    public function testEveryMenuPageRendersForItsRoleWithNoData(): void
    {
        foreach ($this->menus() as $roleKey => $items) {
            $userId = $roleKey === 'tenant' ? $this->factory->tenant('identity_checked')['user_id'] : $this->factory->user($roleKey);
            foreach ($items as $item) {
                // An item shown only to some institution types renders for a user of the first of them.
                $viewer = isset($item['institution_types'])
                    ? $this->factory->user($roleKey, ['institution_id' => $this->factory->institution($item['institution_types'][0], 'confirmation')])
                    : $userId;
                $this->actingAs($viewer);
                $response = $this->get($item['path']);
                $this->assertSame(200, $response->status(), "{$roleKey} GET {$item['path']} returned {$response->status()}.");
                foreach (self::ERROR_MARKERS as $marker) {
                    $this->assertStringNotContainsString($marker, $response->body(), "{$roleKey} GET {$item['path']} shows '{$marker}'.");
                }
            }
        }
    }

    public function testMenuPagesAreNotOpenToAnUnrelatedRole(): void
    {
        $outsider = [
            'tenant' => 'landlord',
            'landlord' => 'tenant',
            'institution.verifier' => 'tenant',
            'institution.officer' => 'institution.verifier',
            'institution.supervisor' => 'institution.verifier',
            'institution.auditor' => 'landlord',
            'institution.endorser' => 'landlord',
            'platform_admin' => 'institution.verifier',
        ];
        foreach ($this->menus() as $roleKey => $items) {
            $other = $this->factory->user($outsider[$roleKey]);
            foreach ($items as $item) {
                $this->actingAs($other);
                $this->assertSame(403, $this->get($item['path'])->status(), "{$outsider[$roleKey]} could open {$roleKey}'s {$item['path']}.");
            }
        }
    }
}
