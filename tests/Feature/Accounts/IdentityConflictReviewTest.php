<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\RequestContext;
use App\Jobs\PurgeUnverifiedRegistrationsJob;
use App\Services\IdentityReviewService;
use Tests\Support\AccountsFactory;
use Tests\Support\FeatureTestCase;
use Tests\Support\RegistrationHelpers;

/**
 * Identity conflicts at the administrator's identity review — FR5 (§5.4: pending →
 * identity_checked by an administrator's review of the uploaded ID; one national ID hash = one
 * profile), FR2 (§5.2), TC15 (role boundaries), closing the registration oracle [Blueprint
 * decision, RegistrationService / IdentityReviewService]: a registration whose number was
 * already held is accepted as an open claim, and ONLY this review may reveal the conflict.
 *
 * - The queue lists open conflicts first and leaves out registrations that never confirmed
 *   their email; the review page shows an "Identity conflict" panel (claimed number masked,
 *   holder's TVMS reference, both registration dates and trust tiers, both profiles' documents).
 * - Marking the identity checked is refused while a conflict is open or rejected.
 * - Reject the claim: status 'rejected', the registrant alone is emailed and sees a note.
 * - Resolve for the registrant: only once no other profile holds the number (a purged
 *   unconfirmed holder, or a number changed by an approved request).
 * - Invitations waiting for a national ID are linked at the identity check, not before.
 */
final class IdentityConflictReviewTest extends FeatureTestCase
{
    use RegistrationHelpers;

    private const NUMBER = '44-818181 K 27';
    private const CLAIMANT = 'claimant@example.test';

    private AccountsFactory $accounts;
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = new AccountsFactory($this->factory);
        $this->admin = $this->factory->user('platform_admin');
    }

    /**
     * A tenant holding NUMBER (identity checked) and a confirmed registration claiming it.
     *
     * @return array{holder: array{user_id: string, profile_id: string, national_id: string, tvms_reference: string},
     *               claimant: array{user_id: string, profile_id: string, tvms_reference: string}}
     */
    private function conflict(): array
    {
        $holder = $this->factory->tenant('identity_checked', [], self::NUMBER);
        $this->db->run('UPDATE users SET identifier = ? WHERE id = ?', ['holder.person@example.test', $holder['user_id']]);
        $claimant = $this->registeredTenant(self::CLAIMANT, self::NUMBER);
        $this->assertSame('open', $this->profileRow($claimant['profile_id'])['identity_conflict_status']);

        return ['holder' => $holder, 'claimant' => $claimant];
    }

    private function asAdmin(): static
    {
        return $this->asGuest()->actingAs($this->admin);
    }

    private function runPurge(): string
    {
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('purge-unverified-registrations');

        return $container->get(PurgeUnverifiedRegistrationsJob::class)->run();
    }

    public function testTheQueueListsOpenConflictsFirstAndLeavesOutUnconfirmedRegistrations(): void
    {
        $oldest = $this->factory->tenant('pending', ['created_at' => '2000-01-01 08:00:00']);
        ['claimant' => $claimant] = $this->conflict();
        $this->registerForToken('never.confirmed@example.test', '45-818181 K 27');
        $unconfirmed = $this->registration('never.confirmed@example.test');

        $page = $this->asAdmin()->get('/admin/identity')->assertOk()
            ->assertSee('Identity conflict')
            ->assertSee('They are listed first')
            ->assertSee($claimant['tvms_reference'])
            ->assertSee($oldest['tvms_reference'])
            ->assertDontSee($unconfirmed['tvms_reference'])
            ->body();
        $this->assertLessThan(
            strpos($page, $oldest['tvms_reference']),
            strpos($page, $claimant['tvms_reference']),
            'an open conflict is listed before the oldest ordinary registration',
        );
        $this->assertGreaterThanOrEqual(1, json_decode((string) $this->auditEntries('identity.queue.view')[0]['context'], true)['open_conflicts']);
    }

    public function testTheReviewPageShowsTheConflictPanelWithBothProfiles(): void
    {
        ['holder' => $holder, 'claimant' => $claimant] = $this->conflict();
        $holderDocument = $this->accounts->identityDocument($holder['profile_id'], $holder['user_id'], 'holder-id.pdf');
        $claimantDocument = $this->accounts->identityDocument($claimant['profile_id'], $claimant['user_id'], 'claimant-id.pdf');
        $holderRow = $this->profileRow($holder['profile_id']);

        $this->asAdmin()->get('/admin/identity/' . $claimant['profile_id'])->assertOk()
            ->assertSee('Identity conflict')
            ->assertSee('National ID number claimed')
            ->assertSee('••••••••K27')
            ->assertSee($holder['tvms_reference'])
            ->assertSeeRaw('/admin/identity/' . $holder['profile_id'])
            ->assertSee(format_date((string) $holderRow['created_at'], true))
            ->assertSee('Identity checked')
            ->assertSee('Pending')
            ->assertSeeRaw('/admin/documents/' . $holderDocument)
            ->assertSeeRaw('/admin/documents/' . $claimantDocument)
            ->assertSee('Reject the claim')
            ->assertSee('Not available: another profile still holds the number')
            ->assertSee('Not available while the identity conflict is open')
            ->assertDontSee('/admin/identity/' . $claimant['profile_id'] . '/check');
        $context = json_decode((string) $this->auditEntries('identity.review.view')[0]['context'], true);
        $this->assertSame('open', $context['identity_conflict']);

        // The holder's own review page has no conflict panel: the holder did nothing.
        $this->get('/admin/identity/' . $holder['profile_id'])->assertOk()->assertDontSee('Identity conflict');
    }

    public function testMarkingCheckedIsRefusedWhileTheConflictIsOpenOrRejected(): void
    {
        ['claimant' => $claimant] = $this->conflict();
        $this->asAdmin();

        $this->post('/admin/identity/' . $claimant['profile_id'] . '/check')
            ->assertRedirect('/admin/identity/' . $claimant['profile_id'])->follow()->assertSee('this registration has an identity conflict');
        $this->post('/admin/identity/' . $claimant['profile_id'] . '/conflict/reject')->assertRedirect();
        $this->post('/admin/identity/' . $claimant['profile_id'] . '/check')
            ->assertRedirect('/admin/identity/' . $claimant['profile_id'])->follow()->assertSee('this registration has an identity conflict');

        $this->assertSame('pending', $this->profileRow($claimant['profile_id'])['trust_tier']);
        $this->assertSame(0, $this->auditCount('identity.review.approve'));
    }

    public function testRejectingTheClaimEmailsOnlyTheRegistrantAndTellsNothingAboutTheHolder(): void
    {
        ['holder' => $holder, 'claimant' => $claimant] = $this->conflict();
        $holderName = $this->factory->crypto()->decrypt((string) $this->profileRow($holder['profile_id'])['full_name_encrypted']);

        $this->asAdmin()->post('/admin/identity/' . $claimant['profile_id'] . '/conflict/reject')
            ->assertRedirect('/admin/identity/' . $claimant['profile_id']);
        $mail = $this->lastRequestMail();
        $this->get('/admin/identity/' . $claimant['profile_id'])->assertOk()->assertSee('Claim rejected');

        $row = $this->profileRow($claimant['profile_id']);
        $this->assertSame('rejected', $row['identity_conflict_status']);
        $this->assertSame('pending', $row['trust_tier']);
        $this->assertSame(IdentityReviewService::CONFLICT_NOTE, $row['identity_review_note']);

        $this->assertCount(1, $mail);
        $this->assertSame(self::CLAIMANT, $mail[0]['to']);
        $this->assertSame('We could not confirm your identity on POTVMS', $mail[0]['subject']);
        $this->assertStringContainsString('already registered to another POTVMS account', $mail[0]['body']);
        $this->assertStringContainsString('contact the platform administrator by replying to this email', $mail[0]['body']);
        foreach ([$holder['tvms_reference'], $holderName, 'holder.person@example.test', '818181', 'K27'] as $holderData) {
            $this->assertStringNotContainsString($holderData, $mail[0]['body'] . $mail[0]['html']);
        }

        $this->assertAudited('identity.conflict_reject', 'success', $claimant['profile_id']);
        $context = json_decode((string) $this->auditEntries('identity.conflict_reject')[0]['context'], true);
        $this->assertSame(['conflict_profile_id', 'kind', 'from', 'to'], array_keys($context));
        $this->assertSame($holder['profile_id'], $context['conflict_profile_id']);

        // Now — and only now — the registrant's profile says so.
        $this->asGuest()->actingAs($claimant['user_id'])->get('/tenant/profile')->assertOk()
            ->assertSee('Your identity check needs attention')->assertSee(IdentityReviewService::CONFLICT_NOTE);

        $this->asAdmin()->post('/admin/identity/' . $claimant['profile_id'] . '/conflict/reject')
            ->assertRedirect()->follow()->assertSee('Only an open identity conflict can be rejected.');
        $this->assertSame(1, $this->auditCount('identity.conflict_reject'));
    }

    public function testResolvingIsRefusedWhileTheHolderStillHoldsTheNumber(): void
    {
        ['holder' => $holder, 'claimant' => $claimant] = $this->conflict();

        $this->asAdmin()->post('/admin/identity/' . $claimant['profile_id'] . '/conflict/resolve')
            ->assertRedirect('/admin/identity/' . $claimant['profile_id'])->follow()
            ->assertSee('Not resolved: profile ' . $holder['tvms_reference'] . ' still holds this identity number');

        $row = $this->profileRow($claimant['profile_id']);
        $this->assertSame('open', $row['identity_conflict_status']);
        $this->assertNull($row['national_id_hash']);
        $this->assertSame(0, $this->auditCount('identity.conflict_resolve'));
    }

    /**
     * An unconfirmed registration got the number first and was purged: the claim keeps pointing
     * at it, the page says it no longer exists, the administrator resolves the claim for the
     * registrant, and the identity check then links the invitation waiting for the number.
     */
    public function testAPurgedUnconfirmedHolderLetsTheClaimBeResolvedAndTheCheckLinksInvitations(): void
    {
        $invite = $this->accounts->inviteByNationalId(self::NUMBER);
        $this->registerForToken('first.squatter@example.test', self::NUMBER);
        $squatter = $this->registration('first.squatter@example.test');
        $claimant = $this->registeredTenant(self::CLAIMANT, self::NUMBER);
        $this->assertSame($squatter['profile_id'], $this->profileRow($claimant['profile_id'])['identity_conflict_profile_id']);

        $this->db->run('UPDATE users SET created_at = NOW() - INTERVAL 3 DAY WHERE id = ?', [$squatter['user_id']]);
        $this->db->run('UPDATE email_verifications SET expires_at = NOW() - INTERVAL 1 HOUR WHERE user_id = ?', [$squatter['user_id']]);
        $this->assertStringContainsString('purged 1', $this->runPurge());
        $this->assertNull($this->db->fetchValue('SELECT id FROM tenant_profiles WHERE id = ?', [$squatter['profile_id']]));
        $this->assertSame($squatter['profile_id'], $this->profileRow($claimant['profile_id'])['identity_conflict_profile_id']);
        $this->assertNull($this->db->fetchValue('SELECT tenant_profile_id FROM tenancies WHERE id = ?', [$invite['tenancy_id']]));

        $this->asAdmin()->get('/admin/identity/' . $claimant['profile_id'])->assertOk()
            ->assertSee('The holder registration no longer exists')
            ->assertSee('No other profile holds the number now')
            ->assertSeeRaw('/admin/identity/' . $claimant['profile_id'] . '/conflict/resolve');

        $this->post('/admin/identity/' . $claimant['profile_id'] . '/conflict/resolve')
            ->assertRedirect('/admin/identity/' . $claimant['profile_id'])->follow()->assertSee('Identity conflict resolved');
        $row = $this->profileRow($claimant['profile_id']);
        $this->assertSame($this->identityHash(self::NUMBER), $row['national_id_hash']);
        $this->assertNull($row['claimed_identity_hash']);
        $this->assertSame('national_id', $row['claimed_identity_kind']);
        $this->assertSame('resolved', $row['identity_conflict_status']);
        $this->assertAudited('identity.conflict_resolve', 'success', $claimant['profile_id']);
        $context = json_decode((string) $this->auditEntries('identity.conflict_resolve')[0]['context'], true);
        $this->assertFalse($context['holder_profile_exists']);
        $this->assertSame('open', $context['from']);

        $this->post('/admin/identity/' . $claimant['profile_id'] . '/check')->assertRedirect()->follow()
            ->assertSee('Trust tier is now: identity checked');
        $linkedTo = $this->db->fetchValue('SELECT tenant_profile_id FROM tenancies WHERE id = ?', [$invite['tenancy_id']]);
        $this->assertSame($claimant['profile_id'], $linkedTo);
        $this->assertAudited('tenancy.invite_linked', 'success', $invite['tenancy_id']);
        $this->assertSame(1, json_decode((string) $this->auditEntries('identity.review.approve')[0]['context'], true)['invites_linked']);
    }

    public function testAHolderWhoseNumberWasChangedLetsTheClaimBeResolved(): void
    {
        ['holder' => $holder, 'claimant' => $claimant] = $this->conflict();
        $request = $this->accounts->changeRequest($holder['profile_id'], 'national_id', '46-818181 K 27');
        $this->asAdmin()->post('/admin/identity/changes/' . $request . '/approve')->assertRedirect();

        $this->get('/admin/identity/' . $claimant['profile_id'])->assertOk()
            ->assertSee('No — its number has changed since')
            ->assertSee('Resolve for this registrant');
        $this->post('/admin/identity/' . $claimant['profile_id'] . '/conflict/resolve')->assertRedirect('/admin/identity/' . $claimant['profile_id']);

        $this->assertSame($this->identityHash(self::NUMBER), $this->profileRow($claimant['profile_id'])['national_id_hash']);
        $context = json_decode((string) $this->auditEntries('identity.conflict_resolve')[0]['context'], true);
        $this->assertTrue($context['holder_profile_exists']);
    }

    public function testARejectedClaimCanStillBeResolvedOnceTheNumberIsFreeAndTheNoteIsCleared(): void
    {
        ['holder' => $holder, 'claimant' => $claimant] = $this->conflict();
        $this->asAdmin()->post('/admin/identity/' . $claimant['profile_id'] . '/conflict/reject')->assertRedirect();
        $request = $this->accounts->changeRequest($holder['profile_id'], 'national_id', '48-818181 K 27');
        $this->post('/admin/identity/changes/' . $request . '/approve')->assertRedirect();

        $this->post('/admin/identity/' . $claimant['profile_id'] . '/conflict/resolve')->assertRedirect('/admin/identity/' . $claimant['profile_id']);
        $row = $this->profileRow($claimant['profile_id']);
        $this->assertSame('resolved', $row['identity_conflict_status']);
        $this->assertNull($row['identity_review_note']);
        $this->assertSame('rejected', json_decode((string) $this->auditEntries('identity.conflict_resolve')[0]['context'], true)['from']);
    }

    public function testApprovingAChangeOfTheClaimedNumberWithdrawsTheClaim(): void
    {
        ['claimant' => $claimant] = $this->conflict();
        $request = $this->accounts->changeRequest($claimant['profile_id'], 'national_id', '47-818181 K 27');

        $this->asAdmin()->post('/admin/identity/changes/' . $request . '/approve')->assertRedirect('/admin/identity/changes/' . $request);

        $row = $this->profileRow($claimant['profile_id']);
        $this->assertSame($this->identityHash('47-818181 K 27'), $row['national_id_hash']);
        $this->assertNull($row['claimed_identity_hash']);
        $this->assertSame('resolved', $row['identity_conflict_status']);
        $context = json_decode((string) $this->auditEntries('identity.change.approve')[0]['context'], true);
        $this->assertSame('claim_withdrawn', $context['identity_conflict']);
        $this->assertSame(0, $context['invites_linked'], 'a pending identity gets its invitations at the check');
    }

    public function testMarkingAFreeNumberCheckedLinksTheInvitationsWaitingForIt(): void
    {
        $invite = $this->accounts->inviteByNationalId(self::NUMBER);
        $owner = $this->registeredTenant('rightful.owner@example.test', self::NUMBER);
        $this->assertNull($this->db->fetchValue('SELECT tenant_profile_id FROM tenancies WHERE id = ?', [$invite['tenancy_id']]));

        $this->asAdmin()->post('/admin/identity/' . $owner['profile_id'] . '/check')->assertRedirect('/admin/identity/' . $owner['profile_id']);

        $linkedTo = $this->db->fetchValue('SELECT tenant_profile_id FROM tenancies WHERE id = ?', [$invite['tenancy_id']]);
        $this->assertSame($owner['profile_id'], $linkedTo);
        $this->assertSame($this->admin, $this->auditEntries('tenancy.invite_linked')[0]['actor_user_id']);
        $this->assertSame(
            ['from' => 'pending', 'to' => 'identity_checked', 'invites_linked' => 1],
            json_decode((string) $this->auditEntries('identity.review.approve')[0]['context'], true),
        );
        $this->asGuest()->actingAs($owner['user_id'])->get('/tenant/tenancies/' . $invite['tenancy_id'])->assertOk()->assertSee('Confirm tenancy');
    }

    public function testAnUnconfirmedRegistrationCannotBeChecked(): void
    {
        $this->registerForToken('never.confirmed@example.test', '45-818181 K 27');
        $unconfirmed = $this->registration('never.confirmed@example.test');

        $this->asAdmin()->get('/admin/identity/' . $unconfirmed['profile_id'])->assertOk()
            ->assertSee('has not confirmed its email address yet');
        $this->post('/admin/identity/' . $unconfirmed['profile_id'] . '/check')->assertRedirect()->follow()
            ->assertSee('this account has not confirmed its email address yet');
        $this->assertSame('pending', $this->profileRow($unconfirmed['profile_id'])['trust_tier']);
    }

    /**
     * TC15: only a platform administrator may decide a conflict.
     */
    public function testOnlyAPlatformAdministratorReachesTheConflictActions(): void
    {
        ['claimant' => $claimant] = $this->conflict();
        foreach (['tenant', 'landlord', 'institution.verifier', 'institution.auditor'] as $role) {
            $this->asGuest()->actingAs($this->factory->user($role));
            foreach (['reject', 'resolve'] as $action) {
                $this->post('/admin/identity/' . $claimant['profile_id'] . '/conflict/' . $action)->assertForbidden();
            }
        }
        $this->asGuest()->actingAs($claimant['user_id']);
        $this->post('/admin/identity/' . $claimant['profile_id'] . '/conflict/resolve')->assertForbidden();
        $this->assertSame('open', $this->profileRow($claimant['profile_id'])['identity_conflict_status']);
        $this->assertSame(0, $this->auditCount('identity.conflict_reject') + $this->auditCount('identity.conflict_resolve'));
    }
}
