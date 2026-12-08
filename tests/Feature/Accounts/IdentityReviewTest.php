<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Hasher;
use App\Services\IdentityReviewService;
use Tests\Support\AccountsFactory;
use Tests\Support\FeatureTestCase;

/**
 * Administrator identity review — FR5 (§5.4 trust tiers: pending → identity_checked by admin
 * review of the uploaded ID; straight to tenancy_confirmed when an active tenancy exists;
 * one national ID hash = one profile; changes only through a reviewed request).
 */
final class IdentityReviewTest extends FeatureTestCase
{
    private AccountsFactory $accounts;
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = new AccountsFactory($this->factory);
        $this->admin = $this->factory->user('platform_admin');
    }

    public function testQueueShowsPendingProfilesMaskedWithDocumentCounts(): void
    {
        // Oldest first in the queue, so it is on page 1 whatever else the database holds.
        $tenant = $this->factory->tenant('pending', ['created_at' => '2001-01-01 08:00:00'], '47-112233 Q 58');
        $this->accounts->identityDocument($tenant['profile_id'], $tenant['user_id']);
        $checked = $this->factory->tenant('identity_checked');

        $page = $this->actingAs($this->admin)->get('/admin/identity')->assertOk()
            ->assertSee($tenant['tvms_reference'])
            ->assertSee('••••••••Q58')
            ->assertDontSee('47112233Q58')
            ->assertDontSee('47-112233 Q 58')
            ->assertDontSee($checked['tvms_reference'])
            ->assertSeeRaw('/admin/identity/' . $tenant['profile_id']);
        $this->assertStringContainsString('Test Tenant', $page->body());
        $this->assertAudited('identity.queue.view', 'success');
    }

    public function testReviewPageShowsTheFullIdentityAndDocumentLinks(): void
    {
        $tenant = $this->factory->tenant('pending', [], '47-112233 Q 58');
        $document = $this->accounts->identityDocument($tenant['profile_id'], $tenant['user_id'], 'my-id-card.pdf');

        $this->actingAs($this->admin)->get('/admin/identity/' . $tenant['profile_id'])->assertOk()
            ->assertSee('47-112233 Q 58')
            ->assertSee('my-id-card.pdf')
            ->assertSeeRaw('/admin/documents/' . $document)
            ->assertSee('Mark identity checked');
        $this->assertAudited('identity.review.view', 'success', $tenant['profile_id']);
    }

    public function testMarkingCheckedRaisesThePendingTier(): void
    {
        $tenant = $this->factory->tenant('pending');
        $this->actingAs($this->admin);
        $this->post('/admin/identity/' . $tenant['profile_id'] . '/check')->assertRedirect('/admin/identity/' . $tenant['profile_id'])
            ->follow()->assertSee('Trust tier is now: identity checked');
        $row = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$tenant['profile_id']]);
        $this->assertSame('identity_checked', $row['trust_tier']);
        $this->assertSame($this->admin, $row['identity_checked_by']);
        $this->assertNotNull($row['identity_checked_at']);
        $this->assertAudited('identity.review.approve', 'success', $tenant['profile_id']);

        // Not twice.
        $this->post('/admin/identity/' . $tenant['profile_id'] . '/check')->assertRedirect()->follow()->assertSee('already been checked');
        $this->assertSame(1, $this->auditCount('identity.review.approve'));
    }

    public function testATenantWithAnActiveTenancyGoesStraightToTenancyConfirmed(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $this->db->run("UPDATE tenant_profiles SET trust_tier = 'pending' WHERE id = ?", [$s['tenant']['profile_id']]);
        $this->actingAs($this->admin)->post('/admin/identity/' . $s['tenant']['profile_id'] . '/check')->assertRedirect();
        $tier = $this->db->fetchValue('SELECT trust_tier FROM tenant_profiles WHERE id = ?', [$s['tenant']['profile_id']]);
        $this->assertSame('tenancy_confirmed', $tier);
        $this->assertStringContainsString('"to":"tenancy_confirmed"', (string) $this->auditEntries('identity.review.approve')[0]['context']);
    }

    public function testSendingBackKeepsThePendingTierAndTellsTheTenant(): void
    {
        $tenant = $this->factory->tenant('pending');
        $note = 'The photo of your ID card is too blurred to read the number.';
        $this->actingAs($this->admin);
        $this->post('/admin/identity/' . $tenant['profile_id'] . '/reject', ['note' => 'short'])
            ->assertRedirect('/admin/identity/' . $tenant['profile_id']);
        $this->post('/admin/identity/' . $tenant['profile_id'] . '/reject', ['note' => $note])->assertRedirect('/admin/identity');

        $row = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$tenant['profile_id']]);
        $this->assertSame('pending', $row['trust_tier']);
        $this->assertSame($note, $row['identity_review_note']);
        $this->assertAudited('identity.review.reject', 'success', $tenant['profile_id']);
        $this->assertStringNotContainsString('blurred', (string) $this->auditEntries('identity.review.reject')[0]['context']);

        $this->asGuest()->actingAs($tenant['user_id'])->get('/tenant/profile')->assertOk()
            ->assertSee('Your identity check needs attention')->assertSee($note);
    }

    public function testApprovingANameChangeReEncryptsTheProfile(): void
    {
        $tenant = $this->factory->tenant('identity_checked');
        $request = $this->accounts->changeRequest($tenant['profile_id'], 'full_name', 'Tendai Rufaro Moyo');
        $this->actingAs($this->admin);
        $this->get('/admin/identity')->assertSee($tenant['tvms_reference'])->assertSeeRaw('/admin/identity/changes/' . $request);
        $this->get('/admin/identity/changes/' . $request)->assertOk()->assertSee('Tendai Rufaro Moyo');
        $this->assertAudited('identity.change.view', 'success', $request);

        $this->post('/admin/identity/changes/' . $request . '/approve')->assertRedirect('/admin/identity/changes/' . $request);
        $profile = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$tenant['profile_id']]);
        $this->assertSame('Tendai Rufaro Moyo', $this->factory->crypto()->decrypt((string) $profile['full_name_encrypted']));
        $this->assertSame('identity_checked', $profile['trust_tier']);
        $change = $this->db->fetchOne('SELECT * FROM identity_change_requests WHERE id = ?', [$request]);
        $this->assertSame('approved', $change['status']);
        $this->assertSame($this->admin, $change['reviewed_by']);
        $this->assertAudited('identity.change.approve', 'success', $request);
        $this->assertStringNotContainsString('Rufaro', (string) $this->auditEntries('identity.change.approve')[0]['context']);

        $this->post('/admin/identity/changes/' . $request . '/approve')->assertRedirect()->follow()->assertSee('already been decided');
    }

    public function testApprovingANationalIdChangeReHashesAndLinksInvitations(): void
    {
        $tenant = $this->factory->tenant('identity_checked', [], '11-111111 A 11');
        $invite = $this->accounts->inviteByNationalId('22-222222 B 22');
        $request = $this->accounts->changeRequest($tenant['profile_id'], 'national_id', '22-222222 B 22');

        $this->actingAs($this->admin)->post('/admin/identity/changes/' . $request . '/approve')->assertRedirect();

        $profile = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$tenant['profile_id']]);
        $this->assertSame($this->factory->hasher()->lookup('22222222B22', Hasher::KIND_NATIONAL_ID), $profile['national_id_hash']);
        $this->assertSame('22-222222 B 22', $this->factory->crypto()->decrypt((string) $profile['national_id_encrypted']));
        $linkedTo = $this->db->fetchValue('SELECT tenant_profile_id FROM tenancies WHERE id = ?', [$invite['tenancy_id']]);
        $this->assertSame($tenant['profile_id'], $linkedTo);
        $this->assertAudited('tenancy.invite_linked', 'success', $invite['tenancy_id']);
    }

    /**
     * Review finding [MEDIUM] "identity change request is an existence oracle": the clash is no
     * longer reported to the tenant at submission, so the administrator must see it clearly at
     * review, approval must still be refused, and the tenant must end up with "Rejected" and a
     * neutral note that says nothing about another profile.
     */
    public function testANationalIdHeldByAnotherProfileCannotBeApproved(): void
    {
        $this->factory->tenant('identity_checked', [], '33-333333 C 33');
        $tenant = $this->factory->tenant('identity_checked');
        $request = $this->accounts->changeRequest($tenant['profile_id'], 'national_id', '33333333c33');

        $this->actingAs($this->admin);
        $this->get('/admin/identity/changes/' . $request)->assertOk()
            ->assertSee('This change cannot be approved: another tenant profile already holds this identity number.')
            ->assertSee(IdentityReviewService::IN_USE_NOTE)
            ->assertDontSee('Approve change');
        $this->assertStringContainsString('"identity_in_use":true', (string) $this->auditEntries('identity.change.view')[0]['context']);

        $this->post('/admin/identity/changes/' . $request . '/approve')
            ->assertRedirect('/admin/identity/changes/' . $request)->follow()->assertSee('another tenant profile already holds this identity number');
        $this->assertSame('pending', $this->db->fetchValue('SELECT status FROM identity_change_requests WHERE id = ?', [$request]));
        $this->assertSame(0, $this->auditCount('identity.change.approve'));

        $this->post('/admin/identity/changes/' . $request . '/reject', ['note' => IdentityReviewService::IN_USE_NOTE])
            ->assertRedirect('/admin/identity/changes/' . $request);
        $this->assertAudited('identity.change.reject', 'success', $request);

        $this->asGuest()->actingAs($tenant['user_id']);
        $this->get('/tenant/profile')->assertOk()->assertSee('Rejected');
        $this->get('/tenant/profile/change-requests/' . $request)->assertOk()
            ->assertSee('Rejected')
            ->assertSee(IdentityReviewService::IN_USE_NOTE)
            ->assertDontSee('another tenant profile')
            ->assertDontSee('already holds')
            ->assertDontSee('registered');
    }

    public function testAFreeNumberShowsNoClashWarning(): void
    {
        $tenant = $this->factory->tenant('identity_checked');
        $request = $this->accounts->changeRequest($tenant['profile_id'], 'passport', 'ZX123456');

        $this->actingAs($this->admin)->get('/admin/identity/changes/' . $request)->assertOk()
            ->assertSee('Approve change')
            ->assertDontSee('This change cannot be approved')
            ->assertDontSee(IdentityReviewService::IN_USE_NOTE);
    }

    public function testRejectingAChangeLeavesTheProfileUnchanged(): void
    {
        $tenant = $this->factory->tenant('identity_checked');
        $before = $this->db->fetchValue('SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?', [$tenant['profile_id']]);
        $request = $this->accounts->changeRequest($tenant['profile_id'], 'full_name', 'Someone Else Entirely');

        $this->actingAs($this->admin);
        $this->post('/admin/identity/changes/' . $request . '/reject', ['note' => ''])->assertRedirect('/admin/identity/changes/' . $request);
        $this->post('/admin/identity/changes/' . $request . '/reject', ['note' => 'The name does not match the uploaded ID.'])
            ->assertRedirect('/admin/identity/changes/' . $request);
        $change = $this->db->fetchOne('SELECT * FROM identity_change_requests WHERE id = ?', [$request]);
        $this->assertSame('rejected', $change['status']);
        $this->assertSame('The name does not match the uploaded ID.', $change['review_note']);
        $this->assertSame($before, $this->db->fetchValue('SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?', [$tenant['profile_id']]));
        $this->assertAudited('identity.change.reject', 'success', $request);
    }

    public function testUnknownProfileOrRequestIs404(): void
    {
        $this->actingAs($this->admin);
        $this->get('/admin/identity/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->get('/admin/identity/changes/00000000-0000-4000-8000-000000000000')->assertNotFound();
    }
}
