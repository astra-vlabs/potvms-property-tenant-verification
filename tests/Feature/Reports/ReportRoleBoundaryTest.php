<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use Tests\Support\FeatureTestCase;

/**
 * TC15 — role boundaries for every Reports / Audit route (FR10 views, FR11; POTVMS.md §5.12,
 * §5.13, §7): the intended roles get the page, every other role class gets 403 (audited as
 * security.access_denied), and guests are sent to the login page.
 */
final class ReportRoleBoundaryTest extends FeatureTestCase
{
    private const ROLES = [
        'tenant', 'landlord', 'platform_admin',
        'institution.verifier', 'institution.officer', 'institution.supervisor', 'institution.auditor',
    ];

    /** path => role keys allowed */
    private const ROUTES = [
        '/audit' => ['institution.auditor', 'platform_admin'],
        '/audit/export' => ['institution.auditor', 'platform_admin'],
        '/audit/reports' => ['institution.auditor', 'platform_admin'],
        '/audit/reports/export' => ['institution.auditor', 'platform_admin'],
        '/admin/reports' => ['platform_admin'],
        '/admin/reports/export' => ['platform_admin'],
        '/institution/reports' => ['institution.verifier'],
        '/institution/reports/export' => ['institution.verifier'],
        '/landlord/activity' => ['landlord'],
        '/landlord/reports' => ['landlord'],
        '/landlord/reports/occupancy' => ['landlord'],
        '/landlord/reports/tenancy-history' => ['landlord'],
        '/tenant/reports/tenancy-history' => ['tenant'],
    ];

    public function testIntendedRolesAreAllowedOnEveryRoute(): void
    {
        $users = [];
        foreach (self::ROLES as $role) {
            $users[$role] = $this->factory->user($role);
        }
        foreach (self::ROUTES as $path => $allowed) {
            foreach ($allowed as $role) {
                $response = $this->actingAs($users[$role])->get($path);
                $this->assertSame(200, $response->status(), "{$role} should reach {$path}; got {$response->status()}");
            }
        }
    }

    public function testEveryOtherRoleIsForbiddenAndAudited(): void
    {
        $users = [];
        foreach (self::ROLES as $role) {
            $users[$role] = $this->factory->user($role);
        }
        $expectedDenials = 0;
        foreach (self::ROUTES as $path => $allowed) {
            foreach (array_diff(self::ROLES, $allowed) as $role) {
                $response = $this->actingAs($users[$role])->get($path);
                $this->assertSame(403, $response->status(), "{$role} must not reach {$path}; got {$response->status()}");
                $expectedDenials++;
            }
        }
        $this->assertSame($expectedDenials, $this->auditCount('security.access_denied'));
        $this->assertSame(0, $this->auditCount('audit.search') + $this->auditCount('report.view') + $this->auditCount('report.export'));
    }

    public function testGuestsAreRedirectedToLogin(): void
    {
        foreach (array_keys(self::ROUTES) as $path) {
            $this->asGuest()->get($path)->assertRedirect('/login');
        }
    }

    public function testExportsAreCsvDownloads(): void
    {
        $admin = $this->factory->user('platform_admin');
        $verifier = $this->factory->user('institution.verifier');
        foreach (['/audit/export', '/audit/reports/export', '/admin/reports/export'] as $path) {
            $response = $this->actingAs($admin)->get($path)->assertOk();
            $this->assertStringStartsWith('text/csv', (string) $response->response->header('Content-Type'));
            $this->assertStringStartsWith('attachment;', (string) $response->response->header('Content-Disposition'));
        }
        $response = $this->actingAs($verifier)->get('/institution/reports/export')->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $response->response->header('Content-Type'));
    }
}
