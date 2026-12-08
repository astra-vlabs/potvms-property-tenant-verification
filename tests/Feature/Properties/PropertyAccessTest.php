<?php

declare(strict_types=1);

namespace Tests\Feature\Properties;

/**
 * Authorisation for every Property Registry route (POTVMS.md §4.2, §8.3; TC15).
 *
 * Layer 1 (RoleMiddleware): the intended role succeeds, every other role class gets 403 and guests
 * are sent to /login. Layer 2 (PropertyGuard): a landlord of another institution gets 403 on this
 * institution's records even with valid UUIDs, the refusal is audited as security.access_denied and
 * nothing changes; any landlord of the managing institution may act (§5.3 "only the managing
 * institution's landlords can edit a property").
 */
final class PropertyAccessTest extends PropertyTestCase
{
    private const OTHER_ROLES_FOR_LANDLORD_ROUTES = [
        'tenant', 'platform_admin', 'institution.verifier', 'institution.officer', 'institution.supervisor', 'institution.auditor',
    ];

    private const OTHER_ROLES_FOR_ADMIN_ROUTES = [
        'tenant', 'landlord', 'institution.verifier', 'institution.officer', 'institution.supervisor', 'institution.auditor',
    ];

    /** @var array{user_id: string, institution_id: string} */
    private array $owner;

    private string $propertyId;

    private string $unitId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->props->landlord();
        $multi = $this->props->multiProperty($this->owner['institution_id'], $this->owner['user_id'], ['Flat 1'], [
            'stand_number' => 'STAND ACCESS 1',
            'endorsement_status' => 'pending',
        ]);
        $this->propertyId = $multi['property_id'];
        $this->unitId = $multi['units']['Flat 1'];
    }

    /**
     * @return list<array{0: string, 1: string, 2: array<string, string>}> method, path, valid body
     */
    private function landlordRoutes(): array
    {
        $p = '/landlord/properties/' . $this->propertyId;

        return [
            ['GET', '/landlord', []],
            ['GET', '/landlord/properties', []],
            ['GET', '/landlord/properties/new', []],
            ['POST', '/landlord/properties', $this->input()],
            ['GET', $p, []],
            ['GET', $p . '/edit', []],
            ['PUT', $p, $this->input(['stand_number' => 'STAND ACCESS 1 CHANGED', 'occupancy_type' => null])],
            ['GET', $p . '/units', []],
            ['POST', $p . '/units', ['label' => 'Flat 99', 'occupancy_type' => 'single']],
            ['POST', $p . '/units/' . $this->unitId . '/deactivate', []],
            ['POST', $p . '/units/' . $this->unitId . '/reactivate', []],
        ];
    }

    /**
     * @return list<array{0: string, 1: string, 2: array<string, string>}>
     */
    private function adminRoutes(): array
    {
        $p = '/admin/properties/' . $this->propertyId;
        $target = $this->props->landlord();
        $code = (string) $this->db->fetchValue('SELECT code FROM institutions WHERE id = ?', [$target['institution_id']]);

        return [
            ['GET', '/admin/properties', []],
            ['GET', $p, []],
            ['POST', $p . '/endorse', ['note' => 'Checked']],
            ['POST', $p . '/reject', ['note' => 'Stand not on the roll']],
            ['POST', $p . '/transfer', ['institution_code' => $code, 'reason' => 'Owner appointed a new manager']],
        ];
    }

    /**
     * @param array<string, string|null> $body
     */
    private function call(string $method, string $path, array $body): \Tests\Support\TestResponse
    {
        return match ($method) {
            'GET' => $this->get($path),
            'PUT' => $this->put($path, $body),
            default => $this->post($path, $body),
        };
    }

    public function testGuestsAreSentToLoginOnEveryRoute(): void
    {
        foreach (array_merge($this->landlordRoutes(), $this->adminRoutes()) as [$method, $path, $body]) {
            $this->asGuest();
            $this->call($method, $path, $body)->assertRedirect('/login');
        }
        $this->assertSame('pending', $this->props->row($this->propertyId)['endorsement_status']);
        $this->assertSame(0, $this->auditCount('security.access_denied'));
    }

    public function testLandlordRoutesForbidEveryOtherRole(): void
    {
        $routes = $this->landlordRoutes();
        foreach (self::OTHER_ROLES_FOR_LANDLORD_ROUTES as $roleKey) {
            $this->actingAs($this->factory->user($roleKey));
            foreach ($routes as [$method, $path, $body]) {
                $this->assertSame(403, $this->call($method, $path, $body)->status(), "{$roleKey} reached {$method} {$path}");
            }
        }
        $this->assertSame(count($routes) * count(self::OTHER_ROLES_FOR_LANDLORD_ROUTES), $this->auditCount('security.access_denied'));
        $this->assertSame(0, $this->auditCount('property.create'));
        $this->assertSame(0, $this->auditCount('property.update'));
    }

    public function testAdminRoutesForbidEveryOtherRole(): void
    {
        $routes = $this->adminRoutes();
        foreach (self::OTHER_ROLES_FOR_ADMIN_ROUTES as $roleKey) {
            $this->actingAs($roleKey === 'landlord' ? $this->owner['user_id'] : $this->factory->user($roleKey));
            foreach ($routes as [$method, $path, $body]) {
                $this->assertSame(403, $this->call($method, $path, $body)->status(), "{$roleKey} reached {$method} {$path}");
            }
        }
        $this->assertSame(count($routes) * count(self::OTHER_ROLES_FOR_ADMIN_ROUTES), $this->auditCount('security.access_denied'));
        $row = $this->props->row($this->propertyId);
        $this->assertSame('pending', $row['endorsement_status']);
        $this->assertSame($this->owner['institution_id'], $row['managed_by_institution_id']);
    }

    public function testIntendedRolesSucceedOnEveryRoute(): void
    {
        $colleague = $this->props->landlord($this->owner['institution_id']);
        $this->actingAs($colleague['user_id']);
        foreach ($this->landlordRoutes() as [$method, $path, $body]) {
            $status = $this->call($method, $path, $body)->status();
            $this->assertContains($status, $method === 'GET' ? [200] : [303], "{$method} {$path} returned {$status}");
        }
        $this->assertSame('STAND ACCESS 1 CHANGED', $this->props->row($this->propertyId)['stand_number']);

        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin);
        foreach ($this->adminRoutes() as [$method, $path, $body]) {
            $status = $this->call($method, $path, $body)->status();
            $this->assertContains($status, $method === 'GET' ? [200] : [303], "{$method} {$path} returned {$status}");
        }
        $this->assertSame(0, $this->auditCount('security.access_denied'));
    }

    public function testLandlordOfAnotherInstitutionIsForbiddenOnEveryRecordRoute(): void
    {
        $intruder = $this->props->landlord(null, 'individual_landlord');
        $recordRoutes = array_values(array_filter(
            $this->landlordRoutes(),
            fn (array $route): bool => str_contains($route[1], $this->propertyId),
        ));
        $this->assertCount(7, $recordRoutes);

        $this->actingAs($intruder['user_id']);
        foreach ($recordRoutes as [$method, $path, $body]) {
            $response = $this->call($method, $path, $body);
            $this->assertSame(403, $response->status(), "{$method} {$path} was not refused");
            $this->assertStringNotContainsString('12 Test Avenue', $response->body());
        }

        $this->assertSame(count($recordRoutes), $this->auditCount('security.access_denied'));
        $this->assertAudited('security.access_denied', 'denied');
        $row = $this->props->row($this->propertyId);
        $this->assertSame('STAND ACCESS 1', $row['stand_number']);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM units WHERE property_id = ?', [$this->propertyId]));
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM units WHERE id = ?', [$this->unitId]));
        foreach (['property.view', 'property.update', 'property.unit_list', 'property.unit_create', 'property.unit_status'] as $action) {
            $this->assertSame(0, $this->auditCount($action), $action);
        }

        // The intruder's own lists never include the other institution's property.
        $this->get('/landlord/properties')->assertOk()->assertDontSee('STAND ACCESS 1')->assertDontSee('Stand Access 1');
        $this->get('/landlord')->assertOk();
    }
}
