<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Router;
use Tests\Support\FeatureTestCase;
use Tests\Support\StubController;

/**
 * Route-level authorisation (§8.3 layer 1): wrong role class → 403, audited.
 */
final class RoleMiddlewareTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withRoutes(static function (Router $router): void {
            $router->get('/_test/tenant-only', [StubController::class, 'ok'], ['auth', 'role:tenant']);
            $router->get('/_test/zrp', [StubController::class, 'ok'], ['auth', 'role:institution.officer,institution.supervisor']);
            $router->get('/_test/any-institution', [StubController::class, 'ok'], ['auth', 'role:institution']);
            $router->post('/_test/tenant-write', [StubController::class, 'ok'], ['auth', 'role:tenant']);
        });
    }

    public function testMatchingRolePasses(): void
    {
        $this->actingAs($this->factory->user('tenant'))->get('/_test/tenant-only')->assertOk()->assertSee('stub-ok tenant');
    }

    public function testOtherRolesAreForbiddenAndAudited(): void
    {
        foreach (['landlord', 'platform_admin', 'institution.verifier', 'institution.officer'] as $roleKey) {
            $this->actingAs($this->factory->user($roleKey))->get('/_test/tenant-only')->assertForbidden();
        }
        $this->assertSame(4, $this->auditCount('security.access_denied'));
    }

    public function testInstitutionRoleKeysAreDistinct(): void
    {
        $this->actingAs($this->factory->user('institution.supervisor'))->get('/_test/zrp')->assertOk();
        $this->actingAs($this->factory->user('institution.officer'))->get('/_test/zrp')->assertOk();
        $this->actingAs($this->factory->user('institution.verifier'))->get('/_test/zrp')->assertForbidden();
        $this->actingAs($this->factory->user('institution.auditor'))->get('/_test/zrp')->assertForbidden();
    }

    public function testBareInstitutionMatchesAnyInstitutionRole(): void
    {
        $this->actingAs($this->factory->user('institution.auditor'))->get('/_test/any-institution')->assertOk();
        $this->actingAs($this->factory->user('landlord'))->get('/_test/any-institution')->assertForbidden();
    }

    public function testGuestIsRedirectedBeforeRoleCheck(): void
    {
        $this->get('/_test/tenant-only')->assertRedirect('/login');
        $this->assertSame(0, $this->auditCount('security.access_denied'));
    }

    public function testCsrfIsCheckedBeforeAuthAndRole(): void
    {
        $this->actingAs($this->factory->user('landlord'));
        $this->post('/_test/tenant-write', [], withCsrf: false)->assertStatus(419);
        $this->post('/_test/tenant-write')->assertForbidden();
    }
}
