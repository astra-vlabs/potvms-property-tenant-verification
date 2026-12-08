<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * FR15, FR16 — active investigative access (§5.9, §6.4). The owning officer sees ONLY the
 * approved scope for APPROVED subjects while the grant is approved, unexpired and open;
 * every view is audited per subject (zrp.access.view). Pending, denied, revoked, expired
 * and closed access returns 403 and is audited. §12.3 "officer fishing through records".
 */
final class CaseAccessTest extends FeatureTestCase
{
    private ZrpFactory $zrp;

    /** @var array{institution_id: string, officer_id: string, officer2_id: string, supervisor_id: string, supervisor2_id: string} */
    private array $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zrp = new ZrpFactory($this->factory);
        $this->team = $this->zrp->team();
    }

    public function testOfficerSeesEveryApprovedScopeForAnApprovedSubject(): void
    {
        $resident = $this->zrp->residentTenant();
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], ['reference' => 'IA-2026-CASE01'], [
            ['national_id' => $resident['tenant']['national_id'], 'label' => 'Suspect Alpha'],
        ]);
        $subjectId = (string) $this->db->fetchValue('SELECT id FROM investigative_access_subjects WHERE request_id = ?', [$id]);

        $page = $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()
            ->assertSee('IA-2026-CASE01')
            ->assertSee('Suspect Alpha')
            ->assertSee($resident['name'])
            ->assertSee($resident['tenant']['tvms_reference'])
            ->assertSee('Tenancy confirmed')
            ->assertSee($resident['address'])
            ->assertSee('1 Jun 2025')
            ->assertSee($resident['previous_address'])
            ->assertSee('31 May 2025')
            ->assertSee('Access ends')
            ->assertDontSee($resident['tenant']['national_id']);
        $this->assertStringNotContainsString($id, strip_tags($page->body()));

        $this->assertAudited('zrp.access.view', 'success', $id);
        $entry = $this->auditEntries('zrp.access.view')[0];
        $this->assertSame('zrp_investigation', $entry['purpose']);
        $this->assertStringContainsString($subjectId, (string) $entry['context']);
        $this->assertStringContainsString($resident['tenant']['profile_id'], (string) $entry['context']);
        $this->assertStringContainsString('identity_summary,current_residence,tenancy_history', (string) $entry['context']);
        $this->assertStringNotContainsString($resident['name'], (string) $entry['context']);
        $this->assertStringNotContainsString('King George', (string) $entry['context']);
    }

    public function testNarrowedScopeHidesTheRemovedData(): void
    {
        $resident = $this->zrp->residentTenant();
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [
            'approved_scope' => 'current_residence',
        ], [['national_id' => $resident['tenant']['national_id']]]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()
            ->assertSee($resident['address'])
            ->assertSee('Current residence')
            ->assertDontSee($resident['name'])
            ->assertDontSee($resident['tenant']['tvms_reference'])
            ->assertDontSee('Tenancy history')
            ->assertDontSee($resident['previous_address']);
        $this->assertStringContainsString('"scope":"current_residence"', (string) $this->auditEntries('zrp.access.view')[0]['context']);
    }

    public function testIdentityOnlyScopeHidesEveryAddress(): void
    {
        $resident = $this->zrp->residentTenant();
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [
            'approved_scope' => 'identity_summary',
        ], [['national_id' => $resident['tenant']['national_id']]]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()
            ->assertSee($resident['name'])
            ->assertDontSee($resident['address'])
            ->assertDontSee($resident['previous_address']);
    }

    /**
     * Review finding [HIGH]: current_residence must not report a tenancy that has not started.
     * An active tenancy that starts in the future is not where the subject lives now; it is
     * listed in the tenancy history as upcoming (FR15).
     */
    public function testAFutureTenancyIsNeverShownAsTheCurrentResidence(): void
    {
        $resident = $this->zrp->residentTenant();
        $future = '77 Future Heights, Borrowdale Brooke';
        $this->zrp->tenancyAt($resident['tenant']['profile_id'], $future, [
            'start_date' => date('Y-m-d', strtotime('+30 days')),
        ]);
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => $resident['tenant']['national_id']],
        ]);

        $body = $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()->body();
        [$beforeHistory, $history] = explode('<h3 class="mt-1">Tenancy history</h3>', $body, 2);
        $currentSection = (string) strstr($beforeHistory, '<h3 class="mt-1">Current residence</h3>');
        $this->assertStringContainsString($resident['address'], $currentSection);
        $this->assertStringContainsString('1 Jun 2025', $currentSection);
        $this->assertStringNotContainsString($future, $currentSection);
        $this->assertStringContainsString($future, $history);
        $this->assertStringContainsString('Upcoming', $history);
    }

    /**
     * Review finding [HIGH]: with only a future tenancy (or one past its end date) on record,
     * current_residence is empty rather than showing that address.
     */
    public function testNoCurrentResidenceWhenNoTenancyIsInForceToday(): void
    {
        $tenant = $this->factory->tenant('tenancy_confirmed');
        $future = '12 Not Yet Road, Mt Pleasant';
        $lapsed = '4 Past End Drive, Marlborough';
        $this->zrp->tenancyAt($tenant['profile_id'], $future, ['start_date' => date('Y-m-d', strtotime('+1 day'))]);
        $this->zrp->tenancyAt($tenant['profile_id'], $lapsed, [
            'start_date' => date('Y-m-d', strtotime('-400 days')),
            'end_date' => date('Y-m-d', strtotime('-1 day')),
        ]);
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [
            'approved_scope' => 'current_residence',
        ], [['national_id' => $tenant['national_id']]]);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()
            ->assertSee('No current tenancy on record.')
            ->assertDontSee($future)
            ->assertDontSee($lapsed);

        // A tenancy that starts today is in force today.
        $this->zrp->tenancyAt($tenant['profile_id'], '1 Moving Day Lane, Avondale', ['start_date' => date('Y-m-d')]);
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()
            ->assertSee('1 Moving Day Lane, Avondale')
            ->assertDontSee($future);
    }

    public function testSubjectWithoutAProfileShowsNoPotvmsRecord(): void
    {
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => '45-678901 D 23', 'label' => 'Unknown associate'],
        ]);
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()
            ->assertSee('Unknown associate')->assertSee('No POTVMS record');
        $this->assertStringContainsString('"record_found":false', (string) $this->auditEntries('zrp.access.view')[0]['context']);
    }

    public function testASubjectWhoRegistersLaterIsFoundWhenTheCaseIsViewed(): void
    {
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => '45-678901 D 23', 'profile_id' => null],
        ]);
        $name = $this->factory->crypto()->encrypt('Late Registrant');
        $resident = $this->factory->tenant('identity_checked', ['full_name_encrypted' => $name], '45-678901 D 23');
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()->assertSee('Late Registrant');
        $this->assertStringContainsString($resident['profile_id'], (string) $this->auditEntries('zrp.access.view')[0]['context']);
    }

    public function testPendingSubjectDataStaysHiddenUntilASupervisorApprovesIt(): void
    {
        $first = $this->zrp->residentTenant('First Subject', '1 First Street, Borrowdale', '2 Old Road, Mbare');
        $second = $this->zrp->residentTenant('Second Subject', '9 Second Avenue, Greendale', '8 Former Close, Hatfield');
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => $first['tenant']['national_id']],
        ]);

        $this->actingAs($this->team['officer_id']);
        $this->post('/zrp/cases/' . $id . '/subjects', [
            'subject_type' => 'national_id',
            'subject_identifier' => $second['tenant']['national_id'],
            'subject_label' => 'Accomplice',
        ])->assertRedirect('/zrp/cases/' . $id)->follow()->assertOk()
            ->assertSee('First Subject')
            ->assertSee('Accomplice')
            ->assertSee('Awaiting supervisor approval')
            ->assertDontSee('Second Subject')
            ->assertDontSee('9 Second Avenue, Greendale');
        $this->assertAudited('zrp.subject.request', 'success', $id);
        $subjectId = (string) $this->db->fetchValue(
            'SELECT id FROM investigative_access_subjects WHERE request_id = ? AND status = ?',
            [$id, 'pending'],
        );

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/approvals')->assertOk()->assertSee('Accomplice');
        $this->post('/zrp/approvals/subjects/' . $subjectId, ['decision' => 'approve'])->assertRedirect('/zrp/approvals');
        $this->assertAudited('zrp.subject.decide', 'success', $id);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()
            ->assertSee('Second Subject')->assertSee('9 Second Avenue, Greendale');
    }

    public function testDeniedSubjectStaysHidden(): void
    {
        $second = $this->zrp->residentTenant('Denied Person', '5 Hidden Lane, Waterfalls');
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id']);
        $subjectId = $this->zrp->subject($id, $this->team['officer_id'], ['national_id' => $second['tenant']['national_id']]);
        $this->actingAs($this->team['supervisor_id'])
            ->post('/zrp/approvals/subjects/' . $subjectId, ['decision' => 'deny'])
            ->assertRedirect('/zrp/approvals');
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()
            ->assertSee('did not approve this subject')->assertDontSee('Denied Person')->assertDontSee('5 Hidden Lane');
    }

    public function testAnExpiredGrantBlocksAccessEvenBeforeTheJobRuns(): void
    {
        $resident = $this->zrp->residentTenant();
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 minute')),
        ], [['national_id' => $resident['tenant']['national_id']]]);

        $page = $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertForbidden();
        $this->assertStringNotContainsString($resident['address'], $page->body());
        $this->assertAudited('zrp.access.view', 'denied', $id);
        $this->assertStringContainsString('"reason":"expired"', (string) $this->auditEntries('zrp.access.view')[0]['context']);
        $this->assertAudited('security.access_denied', 'denied');
        $this->assertSame(1, $this->auditCount('zrp.access.view'));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function inactiveStates(): iterable
    {
        yield 'pending' => [['status' => 'pending'], 'pending'];
        yield 'denied' => [['status' => 'denied', 'decision_reason_encrypted' => null], 'denied'];
        yield 'revoked' => [['status' => 'revoked'], 'revoked'];
        yield 'expired' => [['status' => 'expired'], 'expired'];
        yield 'closed' => [['closed_at' => '2026-01-01 10:00:00'], 'closed'];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('inactiveStates')]
    public function testInactiveAccessIsForbiddenAndAudited(array $overrides, string $reason): void
    {
        $resident = $this->zrp->residentTenant();
        $base = $overrides['status'] ?? 'approved';
        if (in_array($base, ['pending', 'denied'], true)) {
            $overrides += $base === 'denied' ? ['decided_by' => $this->team['supervisor_id'], 'decided_at' => date('Y-m-d H:i:s')] : [];
            $id = $this->zrp->request($this->team['officer_id'], $overrides, [['national_id' => $resident['tenant']['national_id']]]);
        } else {
            if ($base === 'revoked') {
                $overrides += ['revoked_by' => $this->team['supervisor_id'], 'revoked_at' => date('Y-m-d H:i:s')];
            }
            $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], $overrides, [
                ['national_id' => $resident['tenant']['national_id']],
            ]);
        }

        $page = $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertForbidden();
        $this->assertStringNotContainsString($resident['address'], $page->body());
        $this->assertStringNotContainsString($resident['name'], $page->body());
        $this->assertAudited('zrp.access.view', 'denied', $id);
        $this->assertStringContainsString('"reason":"' . $reason . '"', (string) $this->auditEntries('zrp.access.view')[0]['context']);
        $this->assertAudited('security.access_denied', 'denied');
    }

    public function testRevocationEndsAccessImmediately(): void
    {
        $resident = $this->zrp->residentTenant();
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => $resident['tenant']['national_id']],
        ]);
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()->assertSee($resident['address']);

        $this->actingAs($this->team['supervisor2_id'])->post('/zrp/grants/' . $id . '/revoke', ['reason' => 'Docket withdrawn by the prosecutor.'])
            ->assertRedirect('/zrp/grants');

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertForbidden();
    }

    public function testAnotherOfficerOfTheSameInstitutionCannotOpenTheCase(): void
    {
        $resident = $this->zrp->residentTenant();
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [], [
            ['national_id' => $resident['tenant']['national_id']],
        ]);
        $page = $this->actingAs($this->team['officer2_id'])->get('/zrp/cases/' . $id)->assertForbidden();
        $this->assertStringNotContainsString($resident['address'], $page->body());
        $this->assertSame(0, $this->auditCount('zrp.access.view'));
        $this->assertAudited('security.access_denied', 'denied');
    }

    public function testOfficerOfAnotherInstitutionCannotOpenTheCase(): void
    {
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id']);
        $other = $this->zrp->team();
        $this->actingAs($other['officer_id'])->get('/zrp/cases/' . $id)->assertForbidden();
    }

    public function testSupervisorCannotUseTheOfficerCaseView(): void
    {
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id']);
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/cases/' . $id)->assertForbidden();
    }

    public function testCaseListShowsOnlyOwnActiveCases(): void
    {
        $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], ['reference' => 'IA-2026-ACTIVE']);
        $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [
            'reference' => 'IA-2026-GONE01', 'expires_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
        ]);
        $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [
            'reference' => 'IA-2026-CLOSED', 'closed_at' => date('Y-m-d H:i:s'),
        ]);
        $this->zrp->request($this->team['officer_id'], ['reference' => 'IA-2026-WAITIN']);
        $this->zrp->approvedRequest($this->team['officer2_id'], $this->team['supervisor_id'], ['reference' => 'IA-2026-COLLEA']);

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases')->assertOk()
            ->assertSee('IA-2026-ACTIVE')->assertDontSee('IA-2026-GONE01')->assertDontSee('IA-2026-CLOSED')
            ->assertDontSee('IA-2026-WAITIN')->assertDontSee('IA-2026-COLLEA');
        $this->assertAudited('zrp.case.list', 'success');
    }

    public function testDashboardsRender(): void
    {
        $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [
            'reference' => 'IA-2026-SOON01', 'expires_at' => date('Y-m-d H:i:s', strtotime('+1 day')),
        ]);
        $this->zrp->request($this->team['officer_id'], ['reference' => 'IA-2026-WAIT02']);
        $this->actingAs($this->team['officer_id'])->get('/zrp')->assertOk()
            ->assertSee('Access ending soon')->assertSee('IA-2026-SOON01')->assertSee('IA-2026-WAIT02');
        $this->actingAs($this->team['supervisor_id'])->get('/zrp')->assertOk()
            ->assertSee('Awaiting your decision')->assertSee('IA-2026-WAIT02')->assertSee('IA-2026-SOON01');
        $this->assertSame(2, $this->auditCount('zrp.dashboard.view'));
    }
}
