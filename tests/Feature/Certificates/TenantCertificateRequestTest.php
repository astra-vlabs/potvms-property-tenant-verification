<?php

declare(strict_types=1);

namespace Tests\Feature\Certificates;

use App\Services\VerificationRequestService;

/**
 * FR8 / O3 (§5.6, §6.1 step 4): a tenant requests a Proof of Residence Certificate against an
 * active tenancy. Business rules: tenancy active, property endorsed, identity checked, no open
 * request; every refusal is audited. TC15 record level: another tenant's tenancy is refused.
 */
final class TenantCertificateRequestTest extends CertificateTestCase
{
    public function testIndexListsOwnCertificatesAndRequestsAndIsAudited(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $this->certs->request($s, ['reference' => 'VR-OPEN-TEST', 'status' => 'under_review']);
        $other = $this->certs->scenario();
        $otherCertificate = $this->certs->certificate($other);

        $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates')
            ->assertOk()
            ->assertSee($certificate['reference'])
            ->assertSee('VR-OPEN-TEST')
            ->assertSee('Under review')
            ->assertDontSee($otherCertificate['reference']);
        $this->assertAudited('certificate.list', 'success', $s['tenant']['profile_id']);
    }

    public function testFormListsOnlyActiveTenancies(): void
    {
        $s = $this->certs->scenario();
        $ended = $this->factory->tenancy($s['property_id'], $s['tenant']['profile_id'], ['status' => 'ended', 'reference' => 'TN-ENDD-0001']);
        unset($ended);
        $active = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$s['tenancy_id']]);

        $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates/new')
            ->assertOk()
            ->assertSee($active)
            ->assertDontSee('TN-ENDD-0001')
            ->assertSeeRaw('name="_token"');
        $this->assertAudited('verification_request.eligible_tenancies');
    }

    public function testTenantSubmitsARequest(): void
    {
        $s = $this->certs->scenario();
        $this->actingAs($s['tenant']['user_id']);

        $response = $this->post('/tenant/certificates/requests', [
            'tenancy_id' => $s['tenancy_id'],
            'disclose_address' => '1',
            'note' => 'Needed for my bank account.',
        ]);

        $request = $this->db->fetchOne('SELECT * FROM verification_requests WHERE tenancy_id = ?', [$s['tenancy_id']]);
        $this->assertNotNull($request);
        $this->assertSame('requested', $request['status']);
        $this->assertSame(1, (int) $request['disclose_address']);
        $this->assertSame($s['tenant']['user_id'], $request['requested_by']);
        $this->assertMatchesRegularExpression('/^VR-[A-Z2-9]{4}-[A-Z2-9]{4}$/', (string) $request['reference']);
        $response->assertRedirect('/tenant/certificates/requests/' . $request['id'])
            ->follow()
            ->assertSee($request['reference'])
            ->assertSee('Needed for my bank account.')
            ->assertDontSee($request['id']);
        $this->assertAudited('verification_request.create', 'success', $request['id']);
    }

    public function testTenantCanChooseToWithholdTheAddress(): void
    {
        $s = $this->certs->scenario();
        $this->actingAs($s['tenant']['user_id'])->post('/tenant/certificates/requests', ['tenancy_id' => $s['tenancy_id']]);

        $this->assertSame(0, (int) $this->db->fetchValue(
            'SELECT disclose_address FROM verification_requests WHERE tenancy_id = ?',
            [$s['tenancy_id']],
        ));
    }

    public function testRefusedWhenTenancyIsNotActive(): void
    {
        foreach (['awaiting_tenant_confirmation', 'ended', 'terminated'] as $status) {
            $s = $this->certs->scenario('tenancy_confirmed', [], ['status' => $status]);
            $this->assertRefused($s, VerificationRequestService::TENANT_MESSAGES['tenancy_not_active']);
        }
        $this->assertSame(3, $this->countFailed('tenancy_not_active'));
    }

    public function testRefusedWhenTenancyEndDateHasPassed(): void
    {
        $s = $this->certs->scenario('tenancy_confirmed', [], [
            'start_date' => date('Y-m-d', strtotime('-200 days')),
            'end_date' => date('Y-m-d', strtotime('-1 day')),
        ]);
        $this->assertRefused($s, VerificationRequestService::TENANT_MESSAGES['tenancy_end_passed']);
    }

    /**
     * Review finding [HIGH] "tenancy not started": an active tenancy whose start date is still in
     * the future is not current residence, so no certificate may be requested on it (rule
     * tenancy_not_started, refusal audited). The form says the tenancy has not started yet.
     */
    public function testRefusedWhenTenancyHasNotStartedYet(): void
    {
        $start = date('Y-m-d', strtotime('+10 days'));
        $s = $this->certs->scenario('tenancy_confirmed', [], ['start_date' => $start]);

        $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates/new')
            ->assertOk()
            ->assertSee('starts ' . format_date($start))
            ->assertSee('not started yet');
        $this->assertRefused($s, VerificationRequestService::TENANT_MESSAGES['tenancy_not_started']);
        $this->assertSame(1, $this->countFailed('tenancy_not_started'));

        // From its start date the same tenancy qualifies.
        $this->db->run('UPDATE tenancies SET start_date = CURDATE() WHERE id = ?', [$s['tenancy_id']]);
        $this->post('/tenant/certificates/requests', ['tenancy_id' => $s['tenancy_id']])->assertRedirect();
        $this->assertAudited('verification_request.create', 'success');
    }

    public function testRefusedWhenPropertyIsNotEndorsed(): void
    {
        foreach (['pending', 'rejected'] as $endorsement) {
            $s = $this->certs->scenario('tenancy_confirmed', ['endorsement_status' => $endorsement]);
            $this->assertRefused($s, VerificationRequestService::TENANT_MESSAGES['property_not_endorsed']);
        }
        $this->assertSame(2, $this->countFailed('property_not_endorsed'));
    }

    public function testRefusedWhileIdentityIsPending(): void
    {
        $s = $this->certs->scenario('pending');
        $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates/new')->assertSee('Your identity has not been checked yet.');
        $this->assertRefused($s, VerificationRequestService::TENANT_MESSAGES['identity_pending']);
    }

    public function testRefusedWhenAnOpenRequestExists(): void
    {
        foreach (['requested', 'under_review', 'more_info_requested'] as $status) {
            $s = $this->certs->scenario();
            $this->certs->request($s, ['status' => $status]);
            $this->assertRefused($s, VerificationRequestService::TENANT_MESSAGES['open_request_exists']);
        }
    }

    public function testANewRequestIsAllowedAfterARejection(): void
    {
        $s = $this->certs->scenario();
        $this->certs->request($s, ['status' => 'rejected', 'decision_reason' => 'Unreadable ID']);
        $this->actingAs($s['tenant']['user_id'])->post('/tenant/certificates/requests', ['tenancy_id' => $s['tenancy_id']])->assertRedirect();
        $this->assertSame(1, (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM verification_requests WHERE tenancy_id = ? AND status = 'requested'",
            [$s['tenancy_id']],
        ));
    }

    public function testValidationRejectsMissingOrMalformedTenancy(): void
    {
        $s = $this->certs->scenario();
        $this->actingAs($s['tenant']['user_id']);
        $this->post('/tenant/certificates/requests', [])->assertRedirect('/tenant/certificates/new')->follow()->assertSee('Tenancy is required.');
        $this->post('/tenant/certificates/requests', ['tenancy_id' => 'not-a-uuid'])->assertRedirect('/tenant/certificates/new');
        $this->post('/tenant/certificates/requests', ['tenancy_id' => $s['tenancy_id'], 'note' => str_repeat('x', 501)])
            ->assertRedirect('/tenant/certificates/new');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM verification_requests WHERE tenancy_id = ?', [$s['tenancy_id']]));
    }

    public function testAnotherTenantsTenancyIsForbiddenAndAudited(): void
    {
        $mine = $this->certs->scenario();
        $theirs = $this->certs->scenario();
        $this->actingAs($mine['tenant']['user_id'])
            ->post('/tenant/certificates/requests', ['tenancy_id' => $theirs['tenancy_id']])
            ->assertForbidden();
        $this->assertAudited('security.access_denied', 'denied');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM verification_requests WHERE tenancy_id = ?', [$theirs['tenancy_id']]));
    }

    public function testUnknownTenancyIsNotFound(): void
    {
        $s = $this->certs->scenario();
        $this->actingAs($s['tenant']['user_id'])
            ->post('/tenant/certificates/requests', ['tenancy_id' => '00000000-0000-4000-8000-000000000000'])
            ->assertNotFound();
    }

    public function testRequestDetailIsOwnerOnly(): void
    {
        $s = $this->certs->scenario();
        $requestId = $this->certs->request($s, ['reference' => 'VR-MINE-0001']);
        $other = $this->certs->scenario();

        $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates/requests/' . $requestId)
            ->assertOk()->assertSee('VR-MINE-0001')->assertSee('waiting for the platform administrator');
        $this->assertAudited('verification_request.view', 'success', $requestId);

        $this->actingAs($other['tenant']['user_id'])->get('/tenant/certificates/requests/' . $requestId)->assertForbidden();
        $this->assertAudited('security.access_denied', 'denied');
    }

    public function testTenantAnswersARequestForMoreInformation(): void
    {
        $s = $this->certs->scenario();
        $requestId = $this->certs->request($s, [
            'status' => 'more_info_requested',
            'tenant_note' => 'First note.',
            'decision_reason' => 'Please upload your lease agreement.',
        ]);
        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/certificates/requests/' . $requestId)->assertOk()->assertSee('Please upload your lease agreement.');

        $this->post('/tenant/certificates/requests/' . $requestId . '/respond', ['response' => 'Uploaded the lease under Documents.'])
            ->assertRedirect('/tenant/certificates/requests/' . $requestId);

        $row = $this->db->fetchOne('SELECT status, tenant_note FROM verification_requests WHERE id = ?', [$requestId]);
        $this->assertSame('requested', $row['status']);
        $this->assertStringContainsString('First note.', (string) $row['tenant_note']);
        $this->assertStringContainsString('Response: Uploaded the lease under Documents.', (string) $row['tenant_note']);
        $this->assertAudited('verification_request.respond', 'success', $requestId);
    }

    public function testRespondIsRefusedUnlessMoreInformationWasRequested(): void
    {
        $s = $this->certs->scenario();
        $requestId = $this->certs->request($s, ['status' => 'under_review']);
        $this->actingAs($s['tenant']['user_id'])
            ->post('/tenant/certificates/requests/' . $requestId . '/respond', ['response' => 'Anything'])
            ->assertRedirect('/tenant/certificates/requests/' . $requestId)
            ->follow()->assertSee('cannot be answered now');
        $this->assertSame('under_review', $this->db->fetchValue('SELECT status FROM verification_requests WHERE id = ?', [$requestId]));
        $this->assertAudited('verification_request.respond', 'failed', $requestId);
    }

    public function testAnotherTenantCannotRespond(): void
    {
        $s = $this->certs->scenario();
        $requestId = $this->certs->request($s, ['status' => 'more_info_requested']);
        $other = $this->certs->scenario();
        $this->actingAs($other['tenant']['user_id'])
            ->post('/tenant/certificates/requests/' . $requestId . '/respond', ['response' => 'Not mine'])
            ->assertForbidden();
        $this->assertSame('more_info_requested', $this->db->fetchValue('SELECT status FROM verification_requests WHERE id = ?', [$requestId]));
    }

    /**
     * @param array{tenancy_id: string, tenant: array{user_id: string}} $s
     */
    private function assertRefused(array $s, string $message): void
    {
        $count = fn (): int => (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM verification_requests WHERE tenancy_id = ?',
            [$s['tenancy_id']],
        );
        $before = $count();
        $this->actingAs($s['tenant']['user_id'])
            ->post('/tenant/certificates/requests', ['tenancy_id' => $s['tenancy_id'], 'disclose_address' => '1'])
            ->assertRedirect('/tenant/certificates/new')
            ->follow()
            ->assertSee($message);
        $this->assertSame($before, $count(), 'No request may be created when a rule refuses it.');
        $this->assertAudited('verification_request.create', 'failed', $s['tenancy_id']);
    }

    private function countFailed(string $reason): int
    {
        return count(array_filter(
            $this->auditEntries('verification_request.create'),
            static fn (array $entry): bool => $entry['outcome'] === 'failed' && str_contains((string) $entry['context'], $reason),
        ));
    }
}
