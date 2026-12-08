<?php

declare(strict_types=1);

namespace Tests\Feature\Certificates;

use App\Core\Hasher;
use App\Services\VerificationRequestService;

/**
 * FR8, FR11, O3 (§5.6, §6.1 step 5): the platform administrator reviews certificate requests
 * and approves (issuing the PDF certificate with QR code atomically), rejects or asks for more
 * information; approval re-checks every eligibility rule; revocation by the administrator.
 * Lifecycle transitions allowed and disallowed; every decision audited.
 */
final class AdminVerificationRequestTest extends CertificateTestCase
{
    public function testQueueShowsOpenRequestsOldestFirstAndIsAudited(): void
    {
        $a = $this->certs->scenario();
        $b = $this->certs->scenario();
        $this->certs->request($a, ['reference' => 'VR-QUEU-0001', 'created_at' => date('Y-m-d H:i:s', strtotime('-2 days'))]);
        $this->certs->request($b, ['reference' => 'VR-QUEU-0002', 'status' => 'more_info_requested']);
        $this->certs->request($b, ['reference' => 'VR-DONE-0003', 'status' => 'rejected']);

        $body = $this->actingAs($a['admin_id'])->get('/admin/verification-requests')
            ->assertOk()
            ->assertSee('VR-QUEU-0001')
            ->assertSee('VR-QUEU-0002')
            ->assertDontSee('VR-DONE-0003')
            ->assertSee($a['tenant']['tvms_reference'])
            ->body();
        $this->assertLessThan(strpos($body, 'VR-QUEU-0002'), strpos($body, 'VR-QUEU-0001'));
        $this->assertAudited('verification_request.list');

        $this->get('/admin/verification-requests', ['status' => 'rejected'])->assertOk()->assertSee('VR-DONE-0003')->assertDontSee('VR-QUEU-0001');
        $this->get('/admin/verification-requests', ['status' => 'bogus'])->assertRedirect('/admin/verification-requests');
    }

    public function testDetailShowsTenantTenancyPropertyEligibilityAndDocuments(): void
    {
        $s = $this->certs->scenario();
        $requestId = $this->certs->request($s, ['reference' => 'VR-DETL-0001', 'tenant_note' => 'Please hurry, bank deadline.']);
        $documentId = $this->document('tenant_profile', $s['tenant']['profile_id'], $s['tenant']['user_id'], 'national_id');
        $name = $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$s['tenant']['profile_id']],
        ));

        $this->actingAs($s['admin_id'])->get('/admin/verification-requests/' . $requestId)
            ->assertOk()
            ->assertSee('VR-DETL-0001')
            ->assertSee($s['tenant']['tvms_reference'])
            ->assertSee($name)
            ->assertSee('14 King George Road, Avondale')
            ->assertSee('Please hurry, bank deadline.')
            ->assertSee('Property is council-endorsed')
            ->assertSeeRaw('/admin/documents/' . $documentId)
            ->assertSee('Start review')
            ->assertDontSee($s['tenant']['national_id']);
        $this->assertAudited('verification_request.view', 'success', $requestId);
    }

    public function testFullApprovalIssuesACertificateWithPdfAndQr(): void
    {
        $s = $this->certs->scenario();
        $requestId = $this->certs->request($s, ['disclose_address' => 1]);
        $this->actingAs($s['admin_id']);

        $this->post('/admin/verification-requests/' . $requestId . '/review')->assertRedirect('/admin/verification-requests/' . $requestId);
        $this->assertSame('under_review', $this->requestStatus($requestId));
        $this->assertAudited('verification_request.review', 'success', $requestId);

        $this->post('/admin/verification-requests/' . $requestId . '/approve')
            ->assertRedirect('/admin/verification-requests/' . $requestId)
            ->follow()
            ->assertSee('has been issued');

        $request = $this->db->fetchOne('SELECT * FROM verification_requests WHERE id = ?', [$requestId]);
        $this->assertSame('approved', $request['status']);
        $this->assertSame($s['admin_id'], $request['decided_by']);
        $this->assertNotNull($request['decided_at']);

        $certificate = $this->db->fetchOne('SELECT * FROM certificates WHERE verification_request_id = ?', [$requestId]);
        $this->assertNotNull($certificate);
        $this->assertSame('valid', $certificate['status']);
        $this->assertMatchesRegularExpression('/^POR-' . date('Y') . '-[A-Z2-9]{6}$/', (string) $certificate['reference']);
        $this->assertSame($s['admin_id'], $certificate['issued_by']);
        $this->assertSame(1, (int) $certificate['disclose_address']);

        // Token: encrypted + HMAC hash, never stored in clear.
        $token = $this->factory->crypto()->decrypt((string) $certificate['token_encrypted']);
        $this->assertGreaterThanOrEqual(43, strlen($token));
        $this->assertSame($this->factory->hasher()->lookup($token, Hasher::KIND_TOKEN), $certificate['token_hash']);
        $this->assertStringNotContainsString($token, (string) $certificate['token_encrypted']);

        // Validity capped at certificate_validity_days (90) for an open-ended tenancy.
        $days = (strtotime((string) $certificate['expires_at']) - strtotime((string) $certificate['issued_at'])) / 86400;
        $this->assertEqualsWithDelta(90, $days, 0.01);

        // The PDF exists in private storage with the recorded checksum.
        $file = self::BASE_PATH . '/storage/' . $certificate['pdf_path'];
        $this->assertSame('certificates/' . date('Y') . '/' . $certificate['reference'] . '.pdf', $certificate['pdf_path']);
        $this->assertFileExists($file);
        $this->assertStringStartsWith('%PDF', (string) file_get_contents($file));
        $this->assertSame(hash_file('sha256', $file), $certificate['pdf_sha256']);

        $this->assertAudited('verification_request.approve', 'success', $requestId);
        $this->assertAudited('certificate.issue', 'success', $certificate['id']);
        $this->get('/admin/verification-requests/' . $requestId)->assertSee($certificate['reference'])->assertSee('Revoke certificate');
    }

    public function testCertificateNeverOutlivesTheTenancy(): void
    {
        $end = date('Y-m-d', strtotime('+20 days'));
        $s = $this->certs->scenario('tenancy_confirmed', [], ['end_date' => $end]);
        $requestId = $this->certs->request($s, ['status' => 'under_review']);

        $this->actingAs($s['admin_id'])->post('/admin/verification-requests/' . $requestId . '/approve')->assertRedirect();

        $certificate = $this->db->fetchOne('SELECT expires_at, id FROM certificates WHERE verification_request_id = ?', [$requestId]);
        $this->assertSame($end . ' 23:59:59', $certificate['expires_at']);
        $entry = $this->auditEntries('certificate.issue')[0];
        $this->assertStringContainsString('"capped_by_tenancy":true', (string) $entry['context']);
    }

    public function testValidityFollowsTheAdminSetting(): void
    {
        $this->db->run("UPDATE settings SET value = '30' WHERE `key` = 'certificate_validity_days'");
        $s = $this->certs->scenario();
        $requestId = $this->certs->request($s, ['status' => 'under_review']);
        $this->actingAs($s['admin_id'])->post('/admin/verification-requests/' . $requestId . '/approve')->assertRedirect();

        $row = $this->db->fetchOne('SELECT issued_at, expires_at FROM certificates WHERE verification_request_id = ?', [$requestId]);
        $this->assertEqualsWithDelta(30, (strtotime((string) $row['expires_at']) - strtotime((string) $row['issued_at'])) / 86400, 0.01);
    }

    public function testCertificateHtmlHonoursTheAddressChoice(): void
    {
        $builder = $this->container()->get(\App\Services\CertificatePdfBuilder::class);
        $data = [
            'reference' => 'POR-2026-HTML01',
            'holder_name' => 'Tendai Moyo',
            'disclose_address' => true,
            'address' => 'Flat 2, 3 Tongogara Avenue, Belvedere',
            'city' => 'Harare',
            'issued_at' => '2026-09-01 10:00:00',
            'expires_at' => '2026-11-30 10:00:00',
            'verify_url' => 'http://localhost:8000/verify/abc',
        ];
        $shown = $builder->html($data);
        $this->assertStringContainsString('3 Tongogara Avenue, Belvedere', $shown);
        $this->assertStringContainsString('Tendai Moyo', $shown);
        $this->assertStringContainsString('POR-2026-HTML01', $shown);
        $this->assertStringContainsString('data:image/png;base64,', $shown);
        $this->assertStringContainsString('http://localhost:8000/verify/abc', $shown);
        $this->assertStringContainsString('What it does not confirm', $shown);

        $withheld = $builder->html(['disclose_address' => false, 'address' => null] + $data);
        $this->assertStringNotContainsString('Tongogara', $withheld);
        $this->assertStringContainsString("Address withheld at holder's request", $withheld);
        $this->assertStringContainsString('Harare', $withheld);
    }

    public function testWithheldAddressIsCarriedToTheCertificate(): void
    {
        $s = $this->certs->scenario();
        $requestId = $this->certs->request($s, ['status' => 'under_review', 'disclose_address' => 0]);
        $this->actingAs($s['admin_id'])->post('/admin/verification-requests/' . $requestId . '/approve')->assertRedirect();
        $this->assertSame(0, (int) $this->db->fetchValue(
            'SELECT disclose_address FROM certificates WHERE verification_request_id = ?',
            [$requestId],
        ));
    }

    public function testApproveIsOnlyPossibleFromUnderReview(): void
    {
        foreach (['requested', 'more_info_requested', 'rejected', 'approved'] as $status) {
            $s = $this->certs->scenario();
            $requestId = $this->certs->request($s, ['status' => $status]);
            $this->actingAs($s['admin_id'])
                ->post('/admin/verification-requests/' . $requestId . '/approve')
                ->assertRedirect('/admin/verification-requests/' . $requestId)
                ->follow()->assertSee('cannot be approved now');
            $this->assertSame($status, $this->requestStatus($requestId));
            $this->assertNull($this->db->fetchValue('SELECT id FROM certificates WHERE verification_request_id = ?', [$requestId]));
        }
        $failed = array_filter($this->auditEntries('verification_request.approve'), static fn (array $e): bool => $e['outcome'] === 'failed');
        $this->assertCount(4, $failed);
    }

    public function testOtherDisallowedTransitions(): void
    {
        $s = $this->certs->scenario();
        $underReview = $this->certs->request($s, ['status' => 'under_review']);
        $this->actingAs($s['admin_id']);
        $this->post('/admin/verification-requests/' . $underReview . '/review')->follow()->assertSee('cannot be taken into review now');

        $requested = $this->certs->request($this->certs->scenario());
        $this->post('/admin/verification-requests/' . $requested . '/reject', ['reason' => 'Not reviewed yet'])->assertRedirect();
        $this->post('/admin/verification-requests/' . $requested . '/more-info', ['note' => 'Not reviewed yet'])->assertRedirect();
        $this->assertSame('requested', $this->requestStatus($requested));

        $rejected = $this->certs->request($this->certs->scenario(), ['status' => 'rejected']);
        $this->post('/admin/verification-requests/' . $rejected . '/review')->assertRedirect();
        $this->assertSame('rejected', $this->requestStatus($rejected));
        $this->assertAudited('verification_request.reject', 'failed', $requested);
        $this->assertAudited('verification_request.more_info', 'failed', $requested);
    }

    public function testApprovalReChecksEligibility(): void
    {
        $cases = [
            'tenancy ended' => [['status' => 'ended'], null, null, VerificationRequestService::ADMIN_MESSAGES['tenancy_not_active']],
            'endorsement withdrawn' => [
                null,
                ['endorsement_status' => 'rejected'],
                null,
                VerificationRequestService::ADMIN_MESSAGES['property_not_endorsed'],
            ],
            'identity pending' => [null, null, 'pending', VerificationRequestService::ADMIN_MESSAGES['identity_pending']],
            'end date passed' => [
                ['start_date' => date('Y-m-d', strtotime('-300 days')), 'end_date' => date('Y-m-d', strtotime('-2 days'))],
                null,
                null,
                VerificationRequestService::ADMIN_MESSAGES['tenancy_end_passed'],
            ],
        ];
        foreach ($cases as $case => [$tenancyChange, $propertyChange, $tier, $message]) {
            $s = $this->certs->scenario();
            $requestId = $this->certs->request($s, ['status' => 'under_review']);
            if ($tenancyChange !== null) {
                $this->db->updateById('tenancies', $s['tenancy_id'], $tenancyChange);
            }
            if ($propertyChange !== null) {
                $this->db->updateById('properties', $s['property_id'], $propertyChange);
            }
            if ($tier !== null) {
                $this->db->updateById('tenant_profiles', $s['tenant']['profile_id'], ['trust_tier' => $tier]);
            }
            $this->actingAs($s['admin_id'])
                ->post('/admin/verification-requests/' . $requestId . '/approve')
                ->assertRedirect('/admin/verification-requests/' . $requestId)
                ->follow()->assertSee($message);
            $this->assertSame('under_review', $this->requestStatus($requestId), $case);
            $this->assertNull($this->db->fetchValue('SELECT id FROM certificates WHERE verification_request_id = ?', [$requestId]), $case);
            $this->assertAudited('verification_request.approve', 'failed', $requestId);
        }
    }

    /**
     * Review finding [HIGH] "tenancy not started": approval re-checks the start date on the locked
     * tenancy. A request made before the landlord moved the start date into the future cannot be
     * approved (audited failure, reason tenancy_not_started), and the checklist shows why.
     */
    public function testApprovalIsRefusedWhileTheTenancyHasNotStarted(): void
    {
        $s = $this->certs->scenario();
        $requestId = $this->certs->request($s, ['status' => 'under_review']);
        $this->db->updateById('tenancies', $s['tenancy_id'], ['start_date' => date('Y-m-d', strtotime('+5 days'))]);
        $this->actingAs($s['admin_id']);

        $this->get('/admin/verification-requests/' . $requestId)
            ->assertOk()
            ->assertSee('Tenancy has started (start date is not in the future)')
            ->assertSee('Approval will be refused until every check passes.');
        $this->post('/admin/verification-requests/' . $requestId . '/approve')
            ->assertRedirect('/admin/verification-requests/' . $requestId)
            ->follow()->assertSee(VerificationRequestService::ADMIN_MESSAGES['tenancy_not_started']);

        $this->assertSame('under_review', $this->requestStatus($requestId));
        $this->assertNull($this->db->fetchValue('SELECT id FROM certificates WHERE verification_request_id = ?', [$requestId]));
        $this->assertAudited('verification_request.approve', 'failed', $requestId);
        $this->assertStringContainsString(
            '"reason":"tenancy_not_started"',
            (string) $this->auditEntries('verification_request.approve')[0]['context'],
        );
    }

    public function testRejectWithReason(): void
    {
        $s = $this->certs->scenario();
        $requestId = $this->certs->request($s, ['status' => 'under_review']);
        $this->actingAs($s['admin_id']);

        $this->post('/admin/verification-requests/' . $requestId . '/reject', ['reason' => ''])
            ->assertRedirect('/admin/verification-requests/' . $requestId)->follow()->assertSee('Reason for rejection is required.');
        $this->assertSame('under_review', $this->requestStatus($requestId));

        $this->post('/admin/verification-requests/' . $requestId . '/reject', ['reason' => 'The ID copy is unreadable.'])
            ->assertRedirect('/admin/verification-requests/' . $requestId);
        $row = $this->db->fetchOne('SELECT * FROM verification_requests WHERE id = ?', [$requestId]);
        $this->assertSame('rejected', $row['status']);
        $this->assertSame('The ID copy is unreadable.', $row['decision_reason']);
        $this->assertSame($s['admin_id'], $row['decided_by']);
        $this->assertAudited('verification_request.reject', 'success', $requestId);
        $entry = $this->auditEntries('verification_request.reject')[0];
        $this->assertStringNotContainsString('unreadable', (string) $entry['context']);

        $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates/requests/' . $requestId)
            ->assertSee('This request was rejected.')->assertSee('The ID copy is unreadable.');
    }

    public function testRequestMoreInformationAndTenantAnswerRoundTrip(): void
    {
        $s = $this->certs->scenario();
        $requestId = $this->certs->request($s, ['status' => 'under_review']);

        $this->actingAs($s['admin_id'])
            ->post('/admin/verification-requests/' . $requestId . '/more-info', ['note' => 'Please upload your lease agreement.'])
            ->assertRedirect('/admin/verification-requests/' . $requestId);
        $this->assertSame('more_info_requested', $this->requestStatus($requestId));
        $this->assertAudited('verification_request.more_info', 'success', $requestId);

        $this->actingAs($s['tenant']['user_id'])
            ->post('/tenant/certificates/requests/' . $requestId . '/respond', ['response' => 'Lease uploaded.'])
            ->assertRedirect();
        $this->assertSame('requested', $this->requestStatus($requestId));

        $this->actingAs($s['admin_id'])->get('/admin/verification-requests/' . $requestId)
            ->assertSee('Response: Lease uploaded.')->assertSee('Start review');
    }

    public function testAdminRevokesACertificateAndItShowsRevokedOnTheNextScan(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $this->asGuest()->get('/verify/' . $certificate['token'])->assertSee('Valid');

        $this->actingAs($s['admin_id']);
        $this->post('/admin/certificates/' . $certificate['id'] . '/revoke', ['reason' => ''])->assertRedirect();
        $this->assertSame('valid', $this->db->fetchValue('SELECT status FROM certificates WHERE id = ?', [$certificate['id']]));

        $this->post('/admin/certificates/' . $certificate['id'] . '/revoke', ['reason' => 'Suspected fraud: forged lease.'])
            ->assertRedirect('/admin/verification-requests/' . $certificate['request_id']);
        $row = $this->db->fetchOne('SELECT * FROM certificates WHERE id = ?', [$certificate['id']]);
        $this->assertSame('revoked', $row['status']);
        $this->assertSame($s['admin_id'], $row['revoked_by']);
        $this->assertSame('Suspected fraud: forged lease.', $row['revoked_reason']);
        $this->assertNotNull($row['revoked_at']);
        $this->assertAudited('certificate.revoke', 'success', $certificate['id']);

        $this->asGuest()->get('/verify/' . $certificate['token'])->assertSee('Revoked')->assertDontSee('Suspected fraud');

        $this->actingAs($s['admin_id'])->post('/admin/certificates/' . $certificate['id'] . '/revoke', ['reason' => 'Again, twice'])
            ->assertRedirect('/admin/verification-requests/' . $certificate['request_id'])
            ->follow()->assertSee('Only a valid certificate can be revoked');
        $this->assertAudited('certificate.revoke', 'failed', $certificate['id']);
    }

    public function testUnknownRequestIsNotFound(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->get('/admin/verification-requests/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->post('/admin/verification-requests/00000000-0000-4000-8000-000000000000/approve')->assertNotFound();
    }

    private function requestStatus(string $requestId): string
    {
        return (string) $this->db->fetchValue('SELECT status FROM verification_requests WHERE id = ?', [$requestId]);
    }

    private function document(string $ownerType, string $ownerId, string $uploadedBy, string $type): string
    {
        $id = \App\Core\Uuid::v4();
        $this->db->insert('documents', [
            'id' => $id,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'document_type' => $type,
            'original_name' => 'id-scan.pdf',
            'storage_path' => 'documents/test/' . $id . '.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1234,
            'sha256' => str_repeat('a', 64),
            'uploaded_by' => $uploadedBy,
        ]);

        return $id;
    }
}
