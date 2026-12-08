<?php

declare(strict_types=1);

namespace Tests\Feature\Certificates;

/**
 * TC15 (§8.3 layer 1): every Certificates-module route with every role class. The intended role
 * gets through; each other role class is refused with 403 (audited as security.access_denied);
 * a guest is sent to /login. The public verify pages are open to everyone.
 */
final class CertificateRoleBoundaryTest extends CertificateTestCase
{
    private const ROLES = [
        'tenant',
        'landlord',
        'platform_admin',
        'institution.verifier',
        'institution.officer',
        'institution.supervisor',
        'institution.auditor',
    ];

    /**
     * @return array<string, array{0: string, 1: string, 2: string}> route => [method, path pattern, allowed role]
     */
    private function routes(): array
    {
        return [
            'tenant index' => ['GET', '/tenant/certificates', 'tenant'],
            'tenant new' => ['GET', '/tenant/certificates/new', 'tenant'],
            'tenant store' => ['POST', '/tenant/certificates/requests', 'tenant'],
            'tenant request' => ['GET', '/tenant/certificates/requests/{request}', 'tenant'],
            'tenant respond' => ['POST', '/tenant/certificates/requests/{request}/respond', 'tenant'],
            'tenant certificate' => ['GET', '/tenant/certificates/{certificate}', 'tenant'],
            'tenant download' => ['GET', '/tenant/certificates/{certificate}/download', 'tenant'],
            'tenant consent' => ['POST', '/tenant/certificates/{certificate}/consents', 'tenant'],
            'tenant consent revoke' => ['POST', '/tenant/certificates/consents/{consent}/revoke', 'tenant'],
            'admin queue' => ['GET', '/admin/verification-requests', 'platform_admin'],
            'admin detail' => ['GET', '/admin/verification-requests/{request}', 'platform_admin'],
            'admin review' => ['POST', '/admin/verification-requests/{request}/review', 'platform_admin'],
            'admin approve' => ['POST', '/admin/verification-requests/{request}/approve', 'platform_admin'],
            'admin reject' => ['POST', '/admin/verification-requests/{request}/reject', 'platform_admin'],
            'admin more info' => ['POST', '/admin/verification-requests/{request}/more-info', 'platform_admin'],
            'admin certificate list' => ['GET', '/admin/certificates', 'platform_admin'],
            'admin revoke' => ['POST', '/admin/certificates/{certificate}/revoke', 'platform_admin'],
            'institution dashboard' => ['GET', '/institution', 'institution.verifier'],
            'institution verify form' => ['GET', '/institution/verify', 'institution.verifier'],
            'institution verify' => ['POST', '/institution/verify', 'institution.verifier'],
            'institution history' => ['GET', '/institution/verifications', 'institution.verifier'],
        ];
    }

    public function testOtherRoleClassesAreForbiddenOnEveryRoute(): void
    {
        [$ids] = $this->fixtures();
        $users = [];
        foreach (self::ROLES as $role) {
            $users[$role] = $this->factory->user($role);
        }
        $expected = 0;
        foreach ($this->routes() as $name => [$method, $pattern, $allowed]) {
            $path = strtr($pattern, $ids);
            foreach (self::ROLES as $role) {
                if ($role === $allowed) {
                    continue;
                }
                $this->actingAs($users[$role]);
                $response = $method === 'GET' ? $this->get($path) : $this->post($path);
                $this->assertSame(403, $response->status(), "{$role} reached {$name} ({$method} {$path}).");
                $expected++;
            }
        }
        $this->assertSame($expected, $this->auditCount('security.access_denied'));
        $this->assertSame(0, $this->auditCount('verification.lookup'));
        $this->assertSame(0, $this->auditCount('certificate.download'));
    }

    public function testGuestsAreSentToLogin(): void
    {
        [$ids] = $this->fixtures();
        foreach ($this->routes() as $name => [$method, $pattern]) {
            $this->asGuest();
            $path = strtr($pattern, $ids);
            $response = $method === 'GET' ? $this->get($path) : $this->post($path);
            $response->assertRedirect('/login');
            unset($name);
        }
    }

    public function testIntendedRolesReachTheirPages(): void
    {
        [$ids, $s, $verifier] = $this->fixtures();
        $this->actingAs($s['tenant']['user_id']);
        $tenantPages = [
            '/tenant/certificates',
            '/tenant/certificates/new',
            '/tenant/certificates/requests/{request}',
            '/tenant/certificates/{certificate}',
        ];
        foreach ($tenantPages as $pattern) {
            $this->get(strtr($pattern, $ids))->assertOk();
        }
        $this->actingAs($s['admin_id']);
        foreach (['/admin/verification-requests', '/admin/verification-requests/{request}', '/admin/certificates'] as $pattern) {
            $this->get(strtr($pattern, $ids))->assertOk();
        }
        $this->actingAs($verifier['user_id']);
        foreach (['/institution', '/institution/verify', '/institution/verifications'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->assertSame(0, $this->auditCount('security.access_denied'));
    }

    public function testPublicVerifyIsOpenToEveryRoleAndGuests(): void
    {
        [$ids, $s] = $this->fixtures();
        unset($ids);
        $token = $this->certs->certificate($s)['token'];
        $this->asGuest()->get('/verify')->assertOk();
        $this->get('/verify/' . $token)->assertOk()->assertSee('Valid');
        foreach (self::ROLES as $role) {
            $this->actingAs($this->factory->user($role))->get('/verify/' . $token)->assertOk()->assertSee('Valid');
        }
    }

    /**
     * Real records for the {placeholders}, owned by one tenant and one admin.
     *
     * @return array{0: array<string, string>, 1: array<string, mixed>, 2: array{user_id: string, institution_id: string}}
     */
    private function fixtures(): array
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $requestId = $this->certs->request($s, ['status' => 'under_review']);
        $consent = $this->certs->consent($certificate['id'], $s['tenant']['profile_id']);
        $verifier = $this->certs->verifier('confirmation');

        return [
            ['{request}' => $requestId, '{certificate}' => $certificate['id'], '{consent}' => $consent['id']],
            $s,
            $verifier,
        ];
    }
}
