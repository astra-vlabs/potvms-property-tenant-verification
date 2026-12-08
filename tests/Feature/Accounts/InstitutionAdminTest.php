<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\AuthUser;
use App\Core\HttpException;
use App\Core\RequestContext;
use App\Repositories\UserRepository;
use App\Services\InstitutionService;
use Tests\Support\FeatureTestCase;

/**
 * Institution onboarding — FR2 (§5.2: institutions are never self-registered; landlord
 * onboarding = institution + landlord accounts), §4.3 access levels, TC12 (suspension takes
 * effect immediately and ends sessions), TC13 (validation), TC15 (record-level: a member of
 * institution A is refused institution B).
 */
final class InstitutionAdminTest extends FeatureTestCase
{
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->factory->user('platform_admin');
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Steward Bank',
            'code' => 'stwd-hq',
            'type' => 'bank',
            'access_level' => 'confirmation',
            'contact_email' => 'kyc@steward.test',
            'contact_phone' => '+263 242 700 000',
        ];
    }

    public function testListAndFiltersRender(): void
    {
        $this->factory->institution('bank', 'confirmation', ['name' => 'Filter Bank One', 'code' => 'FLT-BANK1']);
        $this->factory->institution('zrp', 'investigative', ['name' => 'Filter Police', 'code' => 'FLT-ZRP1']);
        $this->actingAs($this->admin);
        $this->get('/admin/institutions', ['q' => 'Filter'])->assertOk()->assertSee('Filter Bank One')->assertSee('Filter Police');
        $this->get('/admin/institutions', ['q' => 'Filter', 'type' => 'zrp'])->assertOk()
            ->assertSee('Filter Police')->assertDontSee('Filter Bank One');
        $this->assertAudited('institution.list', 'success');
        $this->get('/admin/institutions/new')->assertOk()->assertSee('New institution');
    }

    public function testAdminOnboardsAnInstitution(): void
    {
        $this->actingAs($this->admin);
        $response = $this->post('/admin/institutions', $this->form());
        $row = $this->db->fetchOne("SELECT * FROM institutions WHERE code = 'STWD-HQ'");
        $this->assertNotNull($row);
        $response->assertRedirect('/admin/institutions/' . $row['id']);
        $this->assertSame('confirmation', $row['access_level']);
        $this->assertSame('active', $row['status']);
        $this->assertSame($this->admin, $row['created_by']);
        $this->assertAudited('institution.create', 'success', (string) $row['id']);
        $page = $response->follow()->assertSee('Steward Bank')->assertSee('STWD-HQ');
        $this->assertStringNotContainsString((string) $row['id'], strip_tags($page->body()), 'UUIDs are never shown as text.');
    }

    public function testCodesAreUnique(): void
    {
        $this->factory->institution('bank', 'confirmation', ['code' => 'STWD-HQ']);
        $this->actingAs($this->admin);
        $this->post('/admin/institutions', $this->form())->assertRedirect('/admin/institutions/new')
            ->follow()->assertSee('Another institution already uses this code.');
    }

    public function testAccessLevelMustFitTheInstitutionType(): void
    {
        $this->actingAs($this->admin);
        $this->post('/admin/institutions', $this->form(['type' => 'zrp', 'access_level' => 'confirmation']))
            ->assertRedirect('/admin/institutions/new')->follow()->assertSee('may only have access level');
        $this->post('/admin/institutions', $this->form(['type' => 'individual_landlord', 'access_level' => 'validity']))
            ->assertRedirect('/admin/institutions/new');
        $this->assertNull($this->db->fetchValue("SELECT id FROM institutions WHERE code = 'STWD-HQ'"));
    }

    public function testMissingFieldsAreReported(): void
    {
        $this->actingAs($this->admin);
        $this->post('/admin/institutions', [])->assertRedirect('/admin/institutions/new')->follow()
            ->assertSee('Name is required.')->assertSee('Institution code is required.');
    }

    public function testAdminEditsAnInstitution(): void
    {
        $id = $this->factory->institution('school', 'validity', ['name' => 'Old School Name', 'code' => 'OLD-SCH']);
        $this->actingAs($this->admin);
        $this->get('/admin/institutions/' . $id . '/edit')->assertOk()->assertSee('Old School Name');
        $edit = ['name' => 'New School Name', 'code' => 'new-sch', 'type' => 'school', 'access_level' => 'confirmation'];
        $this->put('/admin/institutions/' . $id, $this->form($edit))
            ->assertRedirect('/admin/institutions/' . $id);
        $row = $this->db->fetchOne('SELECT * FROM institutions WHERE id = ?', [$id]);
        $this->assertSame('New School Name', $row['name']);
        $this->assertSame('NEW-SCH', $row['code']);
        $this->assertSame('confirmation', $row['access_level']);
        $this->assertAudited('institution.update', 'success', $id);
        $context = (string) $this->auditEntries('institution.update')[0]['context'];
        $this->assertStringContainsString('"access_level":["validity","confirmation"]', $context);
    }

    public function testTypeChangeIsRefusedWhileItNoLongerFitsMembers(): void
    {
        $bank = $this->factory->institution('bank', 'confirmation', ['code' => 'FIT-BANK']);
        $this->factory->user('institution.verifier', ['institution_id' => $bank]);
        $this->actingAs($this->admin);
        $this->put('/admin/institutions/' . $bank, $this->form(['code' => 'FIT-BANK', 'type' => 'zrp', 'access_level' => 'investigative']))
            ->assertRedirect('/admin/institutions/' . $bank . '/edit')->follow()->assertSee('no longer fits');
        $this->assertSame('bank', $this->db->fetchValue('SELECT type FROM institutions WHERE id = ?', [$bank]));
    }

    public function testShowListsMembersWithoutInternalIds(): void
    {
        $agency = $this->factory->institution('managing_agency', 'none', ['name' => 'Show Agency', 'code' => 'SHOW-AG']);
        $landlord = $this->factory->user('landlord', ['institution_id' => $agency, 'display_name' => 'Agency Member One']);
        $this->actingAs($this->admin);
        $page = $this->get('/admin/institutions/' . $agency)->assertOk()->assertSee('Show Agency')->assertSee('Agency Member One')
            ->assertSeeRaw('/admin/users/' . $landlord);
        $this->assertStringNotContainsString($landlord, strip_tags($page->body()));
        $this->assertStringNotContainsString($agency, strip_tags($page->body()));
        $this->assertAudited('institution.view', 'success', $agency);
    }

    public function testSuspensionBlocksMembersImmediatelyAndReactivationRestoresAccess(): void
    {
        $bank = $this->factory->institution('bank', 'confirmation');
        $verifier = $this->factory->user('institution.verifier', ['institution_id' => $bank]);
        $this->actingAs($verifier);
        $this->get('/dashboard')->assertRedirect('/institution');
        $verifierSession = $this->sessionId;

        $this->asGuest()->actingAs($this->admin);
        $this->post('/admin/institutions/' . $bank . '/suspend', ['reason' => 'Data-sharing agreement lapsed'])
            ->assertRedirect('/admin/institutions/' . $bank);
        $this->assertSame('suspended', $this->db->fetchValue('SELECT status FROM institutions WHERE id = ?', [$bank]));
        $this->assertAudited('institution.suspend', 'success', $bank);
        // The reason stays in institutions.status_reason, never in the audit context.
        $this->assertSame('Data-sharing agreement lapsed', $this->db->fetchValue('SELECT status_reason FROM institutions WHERE id = ?', [$bank]));
        $this->assertStringNotContainsString('agreement lapsed', (string) $this->auditEntries('institution.suspend')[0]['context']);

        $this->sessionId = $verifierSession;
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertAudited('auth.session_terminated', 'denied', $verifier);

        $this->asGuest()->actingAs($this->admin);
        $this->post('/admin/institutions/' . $bank . '/suspend', ['reason' => 'Again please'])
            ->assertRedirect('/admin/institutions/' . $bank)->follow()->assertSee('already suspended');
        $this->post('/admin/institutions/' . $bank . '/reactivate', ['reason' => 'Agreement renewed'])
            ->assertRedirect('/admin/institutions/' . $bank);
        $this->assertAudited('institution.reactivate', 'success', $bank);
        $this->actingAs($verifier)->get('/dashboard')->assertRedirect('/institution');
    }

    public function testSuspensionNeedsAReason(): void
    {
        $bank = $this->factory->institution('bank', 'confirmation');
        $this->actingAs($this->admin);
        $this->post('/admin/institutions/' . $bank . '/suspend', ['reason' => ''])->assertRedirect('/admin/institutions/' . $bank);
        $this->assertSame('active', $this->db->fetchValue('SELECT status FROM institutions WHERE id = ?', [$bank]));
        $this->assertSame(0, $this->auditCount('institution.suspend'));
    }

    public function testUnknownInstitutionIs404(): void
    {
        $this->actingAs($this->admin)->get('/admin/institutions/00000000-0000-4000-8000-000000000000')->assertNotFound();
    }

    public function testAMemberMayViewOnlyTheirOwnInstitution(): void
    {
        $a = $this->factory->institution('managing_agency');
        $b = $this->factory->institution('managing_agency');
        $landlordA = $this->factory->user('landlord', ['institution_id' => $a]);
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('guard-test');
        $service = $container->get(InstitutionService::class);
        $user = AuthUser::fromRow((array) $container->get(UserRepository::class)->findAuthRow($landlordA));

        $this->assertSame($a, $service->show($user, $a)['institution']['id']);
        try {
            $service->show($user, $b);
            $this->fail('A landlord of institution A must not read institution B.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->status);
        }
        // And over HTTP the route itself is administrators only.
        $this->actingAs($landlordA)->get('/admin/institutions/' . $b)->assertForbidden();
        $this->assertAudited('security.access_denied', 'denied');
    }
}
