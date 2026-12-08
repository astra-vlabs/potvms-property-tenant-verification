<?php

declare(strict_types=1);

namespace Tests\Feature\Households;

use Tests\Support\FeatureTestCase;
use Tests\Support\HouseholdFactory;

/**
 * TC44 (and TC15 for the new routes): only the head of household or a platform administrator
 * manages a household; other tenants, landlords and institutions get 403 (audited by the kernel);
 * a member with an account sees only the limited view; the administrator verifies, searches and
 * mandates delistings (new-upgrade/IMPLEMENTATION-PLAN.md §1 A6).
 */
final class HouseholdRoleBoundaryTest extends FeatureTestCase
{
    private HouseholdFactory $households;

    protected function setUp(): void
    {
        parent::setUp();
        $this->households = new HouseholdFactory($this->factory);
    }

    public function testTc44OnlyTheHeadManagesTheHousehold(): void
    {
        $a = $this->households->head('active');
        $other = $this->households->head('active');
        $intruder = $other['scenario']['tenant']['user_id'];
        $base = '/tenant/household/' . $a['household_id'];

        $this->actingAs($intruder)->post($base . '/members', HouseholdFactory::memberForm('child'))->assertForbidden();
        $this->actingAs($intruder)
            ->post($base . '/members/' . $a['head_member_id'] . '/delist', ['reason' => 'Not yours', 'outcome' => 'delisted'])->assertForbidden();
        $this->actingAs($intruder)->post($base . '/dissolve')->assertForbidden();
        $this->actingAs($intruder)->post($base . '/proofs')->assertForbidden();
        $this->actingAs($intruder)->post($base . '/relink', ['tenancy_id' => $other['scenario']['tenancy_id']])->assertForbidden();
        $this->assertAudited('security.access_denied', 'denied');
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM household_members WHERE household_id = ?', [$a['household_id']]));

        // The administrator verifies and mandates, but does not act as the head.
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->post($base . '/members', HouseholdFactory::memberForm('child'))->assertForbidden();
    }

    public function testTc44OtherRolesReachNoHouseholdRoute(): void
    {
        $a = $this->households->head('active');
        foreach (['landlord', 'institution.verifier', 'institution.officer', 'institution.auditor'] as $role) {
            $user = $this->factory->user($role);
            $this->actingAs($user)->get('/tenant/household')->assertForbidden();
            $this->actingAs($user)->get('/admin/households')->assertForbidden();
            $this->actingAs($user)->get('/admin/households/' . $a['household_id'])->assertForbidden();
            $this->actingAs($user)->post('/admin/households/' . $a['household_id'] . '/verify')->assertForbidden();
        }
        $tenant = $a['scenario']['tenant']['user_id'];
        $this->actingAs($tenant)->get('/admin/households')->assertForbidden();
        $this->actingAs($tenant)->post('/admin/households/' . $a['household_id'] . '/verify')->assertForbidden();
        $this->actingAs($tenant)->get('/admin/households/search', ['by' => 'identity', 'id_type' => 'national_id', 'query' => '63-123456 A 42'])
            ->assertForbidden();
    }

    public function testTc44AnotherTenantCannotDownloadTheProof(): void
    {
        $a = $this->households->head('active');
        $user = $a['scenario']['tenant']['user_id'];
        $this->actingAs($user)->post('/tenant/household/' . $a['household_id'] . '/members', HouseholdFactory::memberForm('child'));
        $this->actingAs($user)->post('/tenant/household/' . $a['household_id'] . '/proofs');
        $proof = (string) $this->db->fetchValue('SELECT id FROM household_por WHERE household_id = ?', [$a['household_id']]);

        $stranger = $this->factory->tenant()['user_id'];
        $this->actingAs($stranger)->get('/tenant/household/proofs/' . $proof . '/download')->assertForbidden();
        $this->actingAs($this->factory->user('landlord'))->get('/tenant/household/proofs/' . $proof . '/download')->assertForbidden();
        // The administrator may download it (audited as any download).
        $this->actingAs($this->factory->user('platform_admin'))->get('/admin/households/proofs/' . $proof . '/download')->assertOk();
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT download_count FROM household_por WHERE id = ?', [$proof]));
    }

    public function testAMemberWithAnAccountSeesOnlyTheLimitedView(): void
    {
        $a = $this->households->head('active');
        $member = $this->factory->tenant('identity_checked');
        $this->actingAs($a['scenario']['tenant']['user_id'])
            ->post('/tenant/household/' . $a['household_id'] . '/members', HouseholdFactory::memberForm('spouse', [
            'full_name' => 'Spouse As Typed',
            'identity_number' => $member['national_id'],
        ]))->assertRedirect('/tenant/household');
        $this->actingAs($a['scenario']['tenant']['user_id'])
            ->post('/tenant/household/' . $a['household_id'] . '/members', HouseholdFactory::memberForm('child', [
            'full_name' => 'Hidden Child Name',
        ]));

        // The head never learns that the number belongs to an account.
        $this->actingAs($a['scenario']['tenant']['user_id'])->get('/tenant/household')->assertOk()
            ->assertSee('Spouse As Typed')->assertDontSee('Has a POTVMS account');

        $reference = (string) $this->db->fetchValue('SELECT reference FROM households WHERE id = ?', [$a['household_id']]);
        $headName = $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$a['scenario']['tenant']['profile_id']],
        ));
        $this->actingAs($member['user_id'])->get('/tenant/household')->assertOk()
            ->assertSee($reference)->assertSee($headName)->assertSee('Spouse')
            ->assertDontSee('Hidden Child Name')->assertDontSee('Add a member')->assertDontSee('Delist');
        $this->assertAudited('household.membership.view', 'success');

        // A member who holds an account cannot register their own household while active in this one.
        $property = $this->factory->property($a['scenario']['institution_id'], $a['scenario']['landlord_id']);
        $tenancy = $this->factory->tenancy($property, $member['profile_id']);
        $this->actingAs($member['user_id'])->post('/tenant/household', ['tenancy_id' => $tenancy])->follow()->assertSee('DUPLICATE_ACTIVE_TENANCY');
        $this->assertAudited('household.create', 'failed', $member['profile_id']);
    }

    public function testTheAdministratorVerifiesSearchesAndMandatesADelisting(): void
    {
        $a = $this->households->head('pending_verification');
        $user = $a['scenario']['tenant']['user_id'];
        $form = HouseholdFactory::memberForm('dependent', ['full_name' => 'Maid Under Review']);
        $this->actingAs($user)->post('/tenant/household/' . $a['household_id'] . '/members', $form);
        $admin = $this->factory->user('platform_admin');

        $this->actingAs($admin)->get('/admin/households')->assertOk()->assertSee('Waiting for verification')
            ->assertSee((string) $this->db->fetchValue('SELECT reference FROM households WHERE id = ?', [$a['household_id']]));
        $this->actingAs($admin)->get('/admin/households/' . $a['household_id'])->assertOk()->assertSee('Maid Under Review')
            ->assertSee('Verify household');

        $this->actingAs($admin)->post('/admin/households/' . $a['household_id'] . '/verify')
            ->assertRedirect('/admin/households/' . $a['household_id']);
        $household = $this->db->fetchOne('SELECT * FROM households WHERE id = ?', [$a['household_id']]);
        $this->assertSame('active', $household['status']);
        $this->assertSame($admin, $household['verified_by']);
        $this->assertAudited('household.verify', 'success', $a['household_id']);

        // Search by identity number: history found, audited with a digest, number masked.
        $page = $this->actingAs($admin)
            ->get('/admin/households/search', ['by' => 'identity', 'id_type' => 'national_id', 'query' => $form['identity_number']])
            ->assertOk()->assertSee('Maid Under Review')->assertSee('Dependent (Maid)');
        $page->assertDontSee(str_replace([' ', '-'], '', $form['identity_number']));
        $this->assertAudited('household.search', 'success');
        $this->actingAs($admin)
            ->get('/admin/households/search', ['by' => 'identity', 'id_type' => 'national_id', 'query' => HouseholdFactory::nationalId()])
            ->assertOk()->assertSee('No household has ever registered');
        $this->assertAudited('household.search', 'no_match');

        // Mandated delisting: a reason is required; the head is never delisted.
        $maid = (string) $this->db
            ->fetchValue('SELECT id FROM household_members WHERE household_id = ? AND relationship = \'dependent\'', [$a['household_id']]);
        $url = '/admin/households/' . $a['household_id'] . '/members/';
        $this->actingAs($admin)->post($url . $maid . '/delist', ['reason' => 'short'])->follow()->assertSee('at least');
        $this->actingAs($admin)->post($url . $a['head_member_id'] . '/delist', ['reason' => 'The head of household is irregular'])
            ->follow()->assertSee('CANNOT_DELIST_HOH');
        $this->actingAs($admin)->post($url . $maid . '/delist', ['reason' => 'Also registered by her employer next door'])
            ->assertRedirect('/admin/households/' . $a['household_id']);
        $row = $this->db->fetchOne('SELECT * FROM household_members WHERE id = ?', [$maid]);
        $this->assertSame('delisted', $row['status']);
        $this->assertSame('admin', $row['delisted_by_role']);
        $this->assertAudited('household.member.mandate_delist', 'success', $a['household_id']);
        $this->actingAs($user)->get('/tenant/household')->assertOk()->assertSee('by an administrator');

        // A household reference search opens the household.
        $reference = (string) $this->db->fetchValue('SELECT reference FROM households WHERE id = ?', [$a['household_id']]);
        $this->actingAs($admin)->get('/admin/households/search', ['by' => 'reference', 'query' => strtolower($reference)])
            ->assertRedirect('/admin/households/' . $a['household_id']);
    }
}
