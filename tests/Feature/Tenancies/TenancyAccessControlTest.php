<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancies;

use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * TC15 / §8.3 / §4.2 — route-level role boundaries for every Tenancy-module route (intended
 * role allowed; every other role class 403 and audited; guests redirected to /login), and
 * record-level isolation: a landlord of institution B gets 403 on institution A's tenancy
 * for every read and write even with a valid UUID in the URL (audited as
 * security.access_denied). The platform administrator can never create or change a tenancy.
 */
final class TenancyAccessControlTest extends FeatureTestCase
{
    private const ALL_ROLES = [
        'tenant', 'landlord', 'platform_admin',
        'institution.verifier', 'institution.officer', 'institution.supervisor', 'institution.auditor',
    ];

    private const ID = '{id}';

    private TenancyFactory $tenancies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenancies = new TenancyFactory($this->factory);
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}> [method, path, intended role]
     */
    private function routes(): array
    {
        $landlord = [
            ['GET', '/landlord/tenancies'],
            ['GET', '/landlord/tenancies/new'],
            ['POST', '/landlord/tenancies'],
            ['GET', '/landlord/tenancies/' . self::ID],
            ['GET', '/landlord/tenancies/' . self::ID . '/edit'],
            ['PUT', '/landlord/tenancies/' . self::ID],
            ['POST', '/landlord/tenancies/' . self::ID . '/send'],
            ['POST', '/landlord/tenancies/' . self::ID . '/withdraw'],
            ['POST', '/landlord/tenancies/' . self::ID . '/renew'],
            ['POST', '/landlord/tenancies/' . self::ID . '/end'],
            ['POST', '/landlord/tenancies/' . self::ID . '/terminate'],
            ['POST', '/landlord/tenancies/' . self::ID . '/dispute'],
            ['POST', '/landlord/tenancies/' . self::ID . '/resolve'],
            ['GET', '/landlord/tenant-lookup'],
            ['POST', '/landlord/tenant-lookup'],
            ['GET', '/landlord/tenants'],
        ];
        $tenant = [
            ['GET', '/tenant'],
            ['GET', '/tenant/tenancies'],
            ['GET', '/tenant/tenancies/' . self::ID],
            ['POST', '/tenant/tenancies/' . self::ID . '/confirm'],
            ['POST', '/tenant/tenancies/' . self::ID . '/reject'],
            ['POST', '/tenant/tenancies/' . self::ID . '/move-out'],
        ];

        return array_merge(
            array_map(static fn (array $r): array => [$r[0], $r[1], 'landlord'], $landlord),
            array_map(static fn (array $r): array => [$r[0], $r[1], 'tenant'], $tenant),
        );
    }

    private function call(string $method, string $path): \Tests\Support\TestResponse
    {
        return match ($method) {
            'GET' => $this->get($path),
            'PUT' => $this->put($path, []),
            default => $this->post($path, []),
        };
    }

    public function testEveryOtherRoleIsForbiddenAndAudited(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $users = [];
        foreach (self::ALL_ROLES as $role) {
            $users[$role] = $this->factory->user($role);
        }
        $denied = 0;
        foreach ($this->routes() as [$method, $path, $intended]) {
            $path = str_replace(self::ID, $s['tenancy_id'], $path);
            foreach (self::ALL_ROLES as $role) {
                if ($role === $intended) {
                    continue;
                }
                $this->actingAs($users[$role]);
                $this->assertSame(403, $this->call($method, $path)->status(), "{$role} reached {$method} {$path}");
                $denied++;
            }
        }
        $this->assertSame($denied, $this->auditCount('security.access_denied'));
        $this->assertSame('active', $this->tenancies->row($s['tenancy_id'])['status']);
    }

    public function testGuestsAreRedirectedToLogin(): void
    {
        $s = $this->factory->activeTenancyScenario();
        foreach ($this->routes() as [$method, $path]) {
            $this->asGuest();
            $path = str_replace(self::ID, $s['tenancy_id'], $path);
            $this->call($method, $path)->assertRedirect('/login');
        }
        $this->assertSame(0, $this->auditCount('security.access_denied'));
    }

    public function testIntendedRolesReachEveryReadRoute(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $draft = $this->factory->tenancy($s['property_id'], $s['tenant']['profile_id'], ['status' => 'draft', 'start_date' => '2031-01-01']);

        $this->actingAs($s['landlord_id']);
        $landlordPages = [
            '/landlord/tenancies',
            '/landlord/tenancies/new',
            '/landlord/tenancies/' . $s['tenancy_id'],
            '/landlord/tenancies/' . $draft . '/edit',
            '/landlord/tenant-lookup',
            '/landlord/tenants',
        ];
        foreach ($landlordPages as $path) {
            $this->get($path)->assertOk();
        }
        $this->actingAs($s['tenant']['user_id']);
        foreach (['/tenant', '/tenant/tenancies', '/tenant/tenancies/' . $s['tenancy_id']] as $path) {
            $this->get($path)->assertOk();
        }
    }

    public function testLandlordOfAnotherInstitutionIsForbiddenOnEveryTenancyRoute(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $intruder = $this->tenancies->landlord();
        $bodies = [
            'withdraw' => ['withdraw_reason' => 'Trying to withdraw it'],
            'renew' => ['renew_end_date' => '2040-01-01'],
            'end' => ['moved_out_on' => date('Y-m-d')],
            'terminate' => ['terminate_reason' => 'Trying to terminate it'],
            'dispute' => ['dispute_reason' => 'Trying to dispute it'],
            'resolve' => ['resolve_outcome' => 'ended', 'resolve_reason' => 'Trying to end it', 'resolve_moved_out_on' => date('Y-m-d')],
        ];
        $this->actingAs($intruder['landlord_id']);
        $base = '/landlord/tenancies/' . $s['tenancy_id'];

        $this->get($base)->assertForbidden();
        $this->put($base, ['start_date' => '2026-01-01'])->assertForbidden();
        $this->post($base . '/send')->assertForbidden();
        foreach ($bodies as $action => $body) {
            $this->post($base . '/' . $action, $body)->assertForbidden();
        }
        $draft = $this->factory->tenancy($s['property_id'], $s['tenant']['profile_id'], ['status' => 'draft', 'start_date' => '2031-01-01']);
        $this->get('/landlord/tenancies/' . $draft . '/edit')->assertForbidden();
        $this->post('/landlord/tenancies/' . $draft . '/send')->assertForbidden();

        $this->assertSame(11, $this->auditCount('security.access_denied'));
        $this->assertSame('active', $this->tenancies->row($s['tenancy_id'])['status']);
        $this->assertSame('draft', $this->tenancies->row($draft)['status']);
    }

    public function testLandlordListsAndTenantListNeverShowAnotherInstitutionsRecords(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $intruder = $this->tenancies->landlord();
        $reference = (string) $this->tenancies->row($s['tenancy_id'])['reference'];

        $this->actingAs($intruder['landlord_id']);
        $this->get('/landlord/tenancies')->assertOk()->assertDontSee($reference);
        $this->get('/landlord/tenancies', ['property' => $s['property_id']])->assertOk()->assertDontSee($reference);
        $this->get('/landlord/tenants')->assertOk()->assertDontSee($s['tenant']['tvms_reference']);

        $this->actingAs($s['landlord_id']);
        $this->get('/landlord/tenancies')->assertOk()->assertSee($reference);
    }

    public function testUuidsAreNeverPrintedAsText(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $this->actingAs($s['landlord_id']);
        $body = $this->get('/landlord/tenancies/' . $s['tenancy_id'])->body();
        $text = strip_tags((string) preg_replace('/<(form|a)\b[^>]*>/i', '', $body));
        $this->assertStringNotContainsString($s['tenancy_id'], $text);
        $this->assertStringNotContainsString($s['tenant']['profile_id'], $body);
        $this->assertStringNotContainsString($s['property_id'], $text);
    }
}
