<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancies;

use App\Core\Uuid;
use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * FR5/FR6 / §5.4 / §5.5 / §6.1 step 3 / §6.3 — the tenant's side of the two-sided handshake:
 * dashboard, tenancy list and detail, confirm (trust tier raised via
 * TenantProfileService::markTenancyConfirmed), reject, and recording their own move-out
 * (certificates revoked). A tenant only ever sees their own, non-draft tenancies (TC15,
 * record level) and every read and action is audited (§5.13).
 */
final class TenantTenancyTest extends FeatureTestCase
{
    private TenancyFactory $tenancies;

    /** @var array{landlord_id: string, institution_id: string, property_id: string} */
    private array $l;

    /** @var array{user_id: string, profile_id: string, national_id: string, tvms_reference: string} */
    private array $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenancies = new TenancyFactory($this->factory);
        $this->l = $this->tenancies->landlord();
        $this->tenant = $this->factory->tenant('identity_checked');
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function tenancyIn(string $status, array $overrides = []): string
    {
        return $this->tenancies->tenancy($this->l['property_id'], $this->tenant['profile_id'], $overrides + [
            'status' => $status,
            'start_date' => date('Y-m-d', strtotime('-20 days')),
        ]);
    }

    private function onPage(string $tenancyId): void
    {
        $this->actingAs($this->tenant['user_id'])->get('/tenant/tenancies/' . $tenancyId)->assertOk();
    }

    private function institutionName(): string
    {
        return (string) $this->db->fetchValue('SELECT name FROM institutions WHERE id = ?', [$this->l['institution_id']]);
    }

    public function testDashboardShowsInvitationsCurrentTenanciesAndCertificates(): void
    {
        $invite = $this->tenancyIn('awaiting_tenant_confirmation');
        $multi = $this->tenancies->multiProperty($this->l['institution_id'], $this->l['landlord_id']);
        $flat = $this->tenancies->unit($multi, $this->l['landlord_id'], 'Flat 3');
        $active = $this->tenancies->tenancy($multi, $this->tenant['profile_id'], ['unit_id' => $flat]);
        $this->tenancies->certificate($active, $this->tenant['profile_id'], 'valid');
        $this->tenancies->certificate($active, $this->tenant['profile_id'], 'revoked');
        $draft = $this->tenancyIn('draft', ['start_date' => '2030-01-01']);

        $response = $this->actingAs($this->tenant['user_id'])->get('/tenant')->assertOk();

        $response->assertSee($this->tenancies->row($invite)['reference'])
            ->assertSee($this->tenancies->row($active)['reference'])
            ->assertSee('Flat 3')
            ->assertSee($this->institutionName())
            ->assertSee($this->tenant['tvms_reference'])
            ->assertSee('Confirm a tenancy your landlord created')
            ->assertSeeRaw('<span><strong>1</strong> current</span>')
            ->assertSeeRaw('class="cert-scene is-valid"')
            ->assertDontSee($this->tenancies->row($draft)['reference']);
        $this->assertStringContainsString('/tenant/certificates', $response->body());
        $this->assertAudited('tenancy.dashboard', 'success', $this->tenant['profile_id']);
    }

    public function testDashboardForTenantWithoutProfile(): void
    {
        $userId = $this->factory->user('tenant');

        $this->actingAs($userId)->get('/tenant')->assertOk()->assertSee('Your identity profile is not set up yet');
        $this->get('/tenant/tenancies')->assertOk()->assertSee('Complete your profile');
    }

    public function testListShowsOnlyOwnNonDraftTenancies(): void
    {
        $mine = $this->tenancyIn('ended', ['start_date' => '2020-01-01', 'end_date' => '2020-12-31']);
        $draft = $this->tenancyIn('draft', ['start_date' => '2031-01-01']);
        $someoneElse = $this->factory->tenant();
        $theirs = $this->tenancies->tenancy($this->l['property_id'], $someoneElse['profile_id'], [
            'start_date' => '2021-01-01',
            'end_date' => '2021-12-31',
            'status' => 'ended',
        ]);

        $this->actingAs($this->tenant['user_id'])->get('/tenant/tenancies')
            ->assertOk()
            ->assertSee($this->tenancies->row($mine)['reference'])
            ->assertDontSee($this->tenancies->row($draft)['reference'])
            ->assertDontSee($this->tenancies->row($theirs)['reference']);
        $this->assertAudited('tenancy.list', 'success', $this->tenant['profile_id']);
    }

    public function testShowDisplaysAddressLandlordAndHistoryWithoutStaffNames(): void
    {
        $id = $this->tenancyIn('awaiting_tenant_confirmation');
        $this->db->run(
            'INSERT INTO tenancy_status_history (id, tenancy_id, from_status, to_status, changed_by, reason) VALUES (?, ?, ?, ?, ?, ?)',
            [Uuid::v4(), $id, 'draft', 'awaiting_tenant_confirmation', $this->l['landlord_id'], 'Invitation sent to tenant'],
        );
        $staffName = (string) $this->db->fetchValue('SELECT display_name FROM users WHERE id = ?', [$this->l['landlord_id']]);

        $this->onPage($id);
        $this->get('/tenant/tenancies/' . $id)
            ->assertSee('12 Test Avenue, Avondale')
            ->assertSee($this->institutionName())
            ->assertSee('Invitation sent to tenant')
            ->assertSee('Landlord')
            ->assertDontSee($staffName)
            ->assertSee('Confirm tenancy')
            ->assertSee('Decline tenancy');
        $this->assertAudited('tenancy.view', 'success', $id);
    }

    public function testConfirmActivatesTenancyAndRaisesTrustTier(): void
    {
        $id = $this->tenancyIn('awaiting_tenant_confirmation');
        $this->onPage($id);

        $this->post('/tenant/tenancies/' . $id . '/confirm')
            ->assertRedirect('/tenant/tenancies/' . $id)
            ->follow()
            ->assertSee('It is now active');

        $row = $this->tenancies->row($id);
        $this->assertSame('active', $row['status']);
        $this->assertNotNull($row['confirmed_at']);
        $tier = $this->db->fetchValue('SELECT trust_tier FROM tenant_profiles WHERE id = ?', [$this->tenant['profile_id']]);
        $this->assertSame('tenancy_confirmed', $tier);
        $last = $this->tenancies->history($id);
        $this->assertSame(
            ['awaiting_tenant_confirmation', 'active', $this->tenant['user_id']],
            [end($last)['from_status'], end($last)['to_status'], end($last)['changed_by']],
        );
        $this->assertAudited('tenancy.confirm', 'success', $id);
        $this->assertAudited('tenant.trust_tier_changed', 'success', $this->tenant['profile_id']);
    }

    /**
     * Review finding [LOW] §12.3 "Tenant must confirm with their own verified identity": a
     * tenant whose identity is still pending cannot confirm (refusal audited as
     * tenancy.confirm / failed, reason identity_pending) and sees why instead of a Confirm
     * button, but may still decline the invitation.
     */
    public function testUncheckedIdentityCannotConfirmButMayDecline(): void
    {
        $pending = $this->factory->tenant('pending');
        $id = $this->tenancies->tenancy($this->l['property_id'], $pending['profile_id'], ['status' => 'awaiting_tenant_confirmation']);
        $this->actingAs($this->l['landlord_id'])->get('/landlord/tenancies/' . $id)
            ->assertOk()
            ->assertSee('identity has not been checked yet, so they can confirm only after an administrator checks it');

        $this->actingAs($pending['user_id'])->get('/tenant/tenancies/' . $id)
            ->assertOk()
            ->assertSee('Your identity must be checked by an administrator before you can confirm this tenancy')
            ->assertDontSee('Confirm tenancy')
            ->assertDontSee('/tenant/tenancies/' . $id . '/confirm')
            ->assertSee('Decline tenancy');

        $this->post('/tenant/tenancies/' . $id . '/confirm')
            ->assertRedirect('/tenant/tenancies/' . $id)
            ->follow()
            ->assertSee('Your identity must be checked by an administrator before you can confirm this tenancy.');

        $row = $this->tenancies->row($id);
        $this->assertSame('awaiting_tenant_confirmation', $row['status']);
        $this->assertNull($row['confirmed_at']);
        $this->assertSame('pending', $this->db->fetchValue('SELECT trust_tier FROM tenant_profiles WHERE id = ?', [$pending['profile_id']]));
        $entries = $this->auditEntries('tenancy.confirm');
        $this->assertCount(1, $entries);
        $this->assertSame(['failed', $id], [$entries[0]['outcome'], $entries[0]['subject_id']]);
        $this->assertSame(['reason' => 'identity_pending'], json_decode((string) $entries[0]['context'], true));

        $this->post('/tenant/tenancies/' . $id . '/reject', ['rejection_reason' => 'I do not live at this address'])
            ->assertRedirect('/tenant/tenancies/' . $id);
        $this->assertSame('rejected', $this->tenancies->row($id)['status']);
        $this->assertAudited('tenancy.reject', 'success', $id);
    }

    /**
     * Review finding [LOW] §12.3: once an administrator has checked the identity, the same
     * invitation can be confirmed.
     */
    public function testConfirmWorksOnceTheIdentityIsChecked(): void
    {
        $pending = $this->factory->tenant('pending');
        $id = $this->tenancies->tenancy($this->l['property_id'], $pending['profile_id'], ['status' => 'awaiting_tenant_confirmation']);
        $this->actingAs($pending['user_id'])->get('/tenant/tenancies/' . $id);
        $this->post('/tenant/tenancies/' . $id . '/confirm')->assertRedirect('/tenant/tenancies/' . $id);
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancies->row($id)['status']);

        $this->db->run('UPDATE tenant_profiles SET trust_tier = ? WHERE id = ?', ['identity_checked', $pending['profile_id']]);
        $this->get('/tenant/tenancies/' . $id)->assertOk()->assertSee('Confirm tenancy');
        $this->post('/tenant/tenancies/' . $id . '/confirm')->assertRedirect('/tenant/tenancies/' . $id);

        $this->assertSame('active', $this->tenancies->row($id)['status']);
        $this->assertAudited('tenancy.confirm', 'success', $id);
    }

    /**
     * Review finding [LOW] §12.3: the dashboard explains why a pending tenant's invitations
     * cannot be confirmed yet.
     */
    public function testDashboardExplainsThatAPendingIdentityCannotConfirm(): void
    {
        $pending = $this->factory->tenant('pending');
        $id = $this->tenancies->tenancy($this->l['property_id'], $pending['profile_id'], ['status' => 'awaiting_tenant_confirmation']);

        $this->actingAs($pending['user_id'])->get('/tenant')
            ->assertOk()
            ->assertSee($this->tenancies->row($id)['reference'])
            ->assertSee('Your identity must be checked by an administrator before you can confirm a tenancy')
            ->assertSee('You can still decline an invitation that is not yours');

        $this->actingAs($this->tenant['user_id'])->get('/tenant')
            ->assertOk()
            ->assertDontSee('must be checked by an administrator');
    }

    public function testOnlyInvitationsCanBeConfirmedOrRejected(): void
    {
        foreach (['active', 'disputed', 'ended', 'terminated', 'rejected'] as $status) {
            $id = $this->tenancyIn($status, ['start_date' => '2016-01-01', 'end_date' => '2016-12-31']);
            $this->onPage($id);
            $this->post('/tenant/tenancies/' . $id . '/confirm')->assertRedirect('/tenant/tenancies/' . $id);
            $this->post('/tenant/tenancies/' . $id . '/reject', ['rejection_reason' => 'I do not live here'])
                ->assertRedirect('/tenant/tenancies/' . $id);
            $this->assertSame($status, $this->tenancies->row($id)['status']);
        }
        $this->assertSame(0, $this->auditCount('tenancy.confirm') + $this->auditCount('tenancy.reject'));
    }

    public function testRejectRequiresAReason(): void
    {
        $id = $this->tenancyIn('awaiting_tenant_confirmation');
        $this->onPage($id);

        $this->post('/tenant/tenancies/' . $id . '/reject', ['rejection_reason' => ''])
            ->assertRedirect('/tenant/tenancies/' . $id)->follow()->assertSee('Reason is required.');
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancies->row($id)['status']);

        $this->post('/tenant/tenancies/' . $id . '/reject', ['rejection_reason' => 'I have never lived at this address'])
            ->assertRedirect('/tenant/tenancies/' . $id);
        $row = $this->tenancies->row($id);
        $this->assertSame('rejected', $row['status']);
        $this->assertSame('I have never lived at this address', $row['rejection_reason']);
        $this->assertNotNull($row['rejected_at']);
        $this->assertAudited('tenancy.reject', 'success', $id);
    }

    public function testTenantRecordsOwnMoveOutAndCertificatesAreRevoked(): void
    {
        $id = $this->tenancyIn('active');
        $cert = $this->tenancies->certificate($id, $this->tenant['profile_id']);
        $this->onPage($id);

        $this->post('/tenant/tenancies/' . $id . '/move-out', ['moved_out_on' => date('Y-m-d', strtotime('-1 day'))])
            ->assertRedirect('/tenant/tenancies/' . $id);

        $row = $this->tenancies->row($id);
        $this->assertSame('ended', $row['status']);
        $this->assertSame($this->tenant['user_id'], $row['ended_by']);
        $this->assertSame('revoked', $this->tenancies->certificateStatus($cert));
        $this->assertAudited('tenancy.end', 'success', $id);
        $this->assertAudited('certificate.revoke', 'success', $cert);
    }

    public function testTenantCannotEndADisputedTenancy(): void
    {
        $id = $this->tenancyIn('disputed');
        $this->onPage($id);

        $this->post('/tenant/tenancies/' . $id . '/move-out', ['moved_out_on' => date('Y-m-d')])
            ->assertRedirect()->follow()->assertSee('only record a move-out on an active tenancy');

        $this->assertSame('disputed', $this->tenancies->row($id)['status']);
    }

    public function testAnotherTenantsTenancyIsForbiddenAndAudited(): void
    {
        $other = $this->factory->tenant();
        $theirs = $this->tenancies->tenancy($this->l['property_id'], $other['profile_id'], ['status' => 'awaiting_tenant_confirmation']);
        $this->actingAs($this->tenant['user_id']);

        $this->get('/tenant/tenancies/' . $theirs)->assertForbidden();
        $this->post('/tenant/tenancies/' . $theirs . '/confirm')->assertForbidden();
        $this->post('/tenant/tenancies/' . $theirs . '/reject', ['rejection_reason' => 'Not mine at all'])->assertForbidden();
        $this->post('/tenant/tenancies/' . $theirs . '/move-out', ['moved_out_on' => date('Y-m-d')])->assertForbidden();

        $this->assertSame('awaiting_tenant_confirmation', $this->tenancies->row($theirs)['status']);
        $this->assertSame(4, $this->auditCount('security.access_denied'));
    }

    public function testOwnDraftIsInvisibleToTheTenant(): void
    {
        $draft = $this->tenancyIn('draft');
        $this->actingAs($this->tenant['user_id']);

        $this->get('/tenant/tenancies/' . $draft)->assertForbidden();
        $this->post('/tenant/tenancies/' . $draft . '/confirm')->assertForbidden();
        $this->assertSame('draft', $this->tenancies->row($draft)['status']);
    }

    public function testUnknownTenancyIs404(): void
    {
        $this->actingAs($this->tenant['user_id'])->get('/tenant/tenancies/' . Uuid::v4())->assertNotFound();
    }
}
