<?php

declare(strict_types=1);

namespace Tests\Feature\Certificates;

use App\Core\Hasher;

/**
 * FR7, FR8, FR9, O4 (§4.3, §5.7, §6.2): institutional verification by certificate reference or
 * QR link, shaped by the institution's access level; Level 2 residence confirmation with the
 * tenant's consent code and national ID.
 * TC07: security checks before the search, and every attempt — even no match — creates a
 * verification record and an audit entry. TC15: output filtered on the server by access level;
 * levels other than validity/confirmation refused; history limited to the own institution.
 */
final class InstitutionVerificationTest extends CertificateTestCase
{
    public function testValidityLevelCheckByReference(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $school = $this->certs->verifier('validity', 'school');

        $response = $this->actingAs($school['user_id'])->post('/institution/verify', [
            'certificate' => strtolower($certificate['reference']),
            'purpose_code' => 'school_enrolment',
        ])->assertOk()
            ->assertSee('Certificate valid')
            ->assertSee($certificate['reference'])
            ->assertSee('School enrolment')
            ->assertDontSee('14 King George Road')
            ->assertDontSee('Certified address');

        $record = $this->lastRecord($school['institution_id']);
        $this->assertSame('verified_current', $record['outcome']);
        $this->assertSame('certificate_reference', $record['lookup_type']);
        $this->assertSame($certificate['id'], $record['certificate_id']);
        $this->assertSame($school['user_id'], $record['requester_user_id']);
        $this->assertSame('school_enrolment', $record['purpose_code']);
        $this->assertMatchesRegularExpression('/^VF-[A-Z2-9]{4}-[A-Z2-9]{4}$/', (string) $record['reference']);
        $response->assertSee($record['reference']);
        $response->assertDontSee($record['id']);

        $entry = $this->auditEntries('verification.lookup')[0];
        $this->assertSame('success', $entry['outcome']);
        $this->assertSame($record['id'], $entry['subject_id']);
        $this->assertSame($record['query_digest'], $entry['query_digest']);
        $this->assertSame('school_enrolment', $entry['purpose']);
        $this->assertSame($school['institution_id'], $entry['actor_institution_id']);
    }

    public function testCheckByQrLinkSearchesTheTokenHash(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $bank = $this->certs->verifier('confirmation');

        $this->actingAs($bank['user_id'])->post('/institution/verify', [
            'certificate' => 'http://localhost:8000/verify/' . $certificate['token'],
            'purpose_code' => 'kyc',
        ])->assertOk()->assertSee('Certificate valid')->assertSee($certificate['reference']);

        $record = $this->lastRecord($bank['institution_id']);
        $this->assertSame('qr_token', $record['lookup_type']);
        $this->assertSame('verified_current', $record['outcome']);
        $this->assertStringNotContainsString($certificate['token'], (string) $this->auditEntries('verification.lookup')[0]['context']);
    }

    public function testReferenceMayBeTypedWithoutHyphensOrWithSpaces(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $school = $this->certs->verifier('validity', 'school');
        $this->actingAs($school['user_id']);
        [, $year, $code] = explode('-', $certificate['reference']);

        foreach (['por' . $year . strtolower($code), 'POR ' . $year . ' ' . $code] as $typed) {
            $this->post('/institution/verify', ['certificate' => $typed, 'purpose_code' => 'school_enrolment'])
                ->assertOk()->assertSee('Certificate valid');
            $this->assertSame('certificate_reference', $this->lastRecord($school['institution_id'])['lookup_type']);
        }
    }

    public function testNoMatchIsStillRecordedAndAudited(): void
    {
        $bank = $this->certs->verifier('confirmation');
        $this->actingAs($bank['user_id'])->post('/institution/verify', [
            'certificate' => 'POR-2026-NOSUCH',
            'purpose_code' => 'kyc',
        ])->assertOk()->assertSee('No matching record');

        $record = $this->lastRecord($bank['institution_id']);
        $this->assertSame('no_match', $record['outcome']);
        $this->assertNull($record['certificate_id']);
        $this->assertSame(64, strlen((string) $record['query_digest']));
        $this->assertAudited('verification.lookup', 'no_match', $record['id']);
    }

    public function testRevokedAndExpiredCertificates(): void
    {
        $s = $this->certs->scenario();
        $revoked = $this->certs->certificate($s, ['status' => 'revoked']);
        $pastExpiry = $this->certs->certificate($s, ['expires_at' => date('Y-m-d H:i:s', strtotime('-1 minute'))]);
        $stored = $this->certs->certificate($s, [
            'status' => 'expired',
            'issued_at' => date('Y-m-d H:i:s', strtotime('-120 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-30 days')),
        ]);
        $school = $this->certs->verifier('validity', 'school');
        $this->actingAs($school['user_id']);

        $this->verify($revoked['reference'])->assertSee('Certificate revoked');
        $this->assertSame('certificate_revoked', $this->lastRecord($school['institution_id'])['outcome']);
        $this->verify($pastExpiry['reference'])->assertSee('Certificate expired');
        $this->assertSame('certificate_expired', $this->lastRecord($school['institution_id'])['outcome']);
        $this->verify($stored['reference'])->assertSee('Certificate expired');
        $this->assertSame(3, $this->auditCount('verification.lookup'));
    }

    public function testPurposeIsRequiredAndOtherNeedsText(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $bank = $this->certs->verifier('confirmation');
        $this->actingAs($bank['user_id']);

        $this->post('/institution/verify', ['certificate' => $certificate['reference']])
            ->assertRedirect('/institution/verify')->follow()->assertSee('Purpose is required.');
        $this->post('/institution/verify', ['certificate' => $certificate['reference'], 'purpose_code' => 'gossip'])
            ->assertRedirect('/institution/verify')->follow()->assertSee('Choose a purpose from the list.');
        $this->post('/institution/verify', ['certificate' => $certificate['reference'], 'purpose_code' => 'other'])
            ->assertRedirect('/institution/verify')->follow()->assertSee('State the purpose of this check.');
        $this->post('/institution/verify', ['purpose_code' => 'kyc'])->assertRedirect('/institution/verify');
        $this->assertSame(0, $this->recordCount($bank['institution_id']));

        $this->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'other',
            'purpose_text' => 'Tenancy application at another agency',
        ])->assertOk()->assertSee('Tenancy application at another agency');
        $record = $this->lastRecord($bank['institution_id']);
        $this->assertSame('other', $record['purpose_code']);
        $this->assertSame('Tenancy application at another agency', $record['purpose_text']);
    }

    public function testLevelTwoConfirmsCurrentResidenceWithConsent(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $consent = $this->certs->consent($certificate['id'], $s['tenant']['profile_id']);
        $bank = $this->certs->verifier('confirmation');
        $this->actingAs($bank['user_id']);

        $this->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'kyc',
            'national_id' => strtolower(str_replace(' ', '', $s['tenant']['national_id'])),
            'consent_code' => substr($consent['code'], 0, 4) . '-' . substr($consent['code'], 4),
        ])->assertOk()
            ->assertSee('Residence confirmed')
            ->assertSee('14 King George Road, Avondale, Harare')
            ->assertDontSee($s['tenant']['national_id']);

        $record = $this->lastRecord($bank['institution_id']);
        $this->assertSame('verified_current', $record['outcome']);
        $this->assertSame('consent', $record['lookup_type']);
        $this->assertSame($s['tenant']['profile_id'], $record['tenant_profile_id']);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT used_count FROM consent_tokens WHERE id = ?', [$consent['id']]));
        $this->assertAudited('consent.use', 'success', $consent['id']);
        $entry = $this->auditEntries('verification.lookup')[0];
        $this->assertStringNotContainsString($s['tenant']['national_id'], (string) $entry['context']);
        $this->assertStringNotContainsString($consent['code'], (string) $entry['context']);

        // Single use: the same code cannot confirm again.
        $this->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'kyc',
            'national_id' => $s['tenant']['national_id'],
            'consent_code' => $consent['code'],
        ])->assertOk()->assertSee('Not verified')->assertDontSee('14 King George Road');
        $this->assertSame('not_verified', $this->lastRecord($bank['institution_id'])['outcome']);
    }

    public function testWithheldAddressIsNotDisclosedEvenOnConfirmation(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s, ['disclose_address' => 0]);
        $consent = $this->certs->consent($certificate['id'], $s['tenant']['profile_id']);
        $bank = $this->certs->verifier('confirmation');

        $this->actingAs($bank['user_id'])->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'kyc',
            'national_id' => $s['tenant']['national_id'],
            'consent_code' => $consent['code'],
        ])->assertOk()->assertSee('Residence confirmed')->assertSeeRaw("Address withheld at holder's request")->assertDontSee('King George');
    }

    public function testMismatchesAreNotVerifiedWithoutDetailAndDoNotConsumeTheCode(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $otherCertificate = $this->certs->certificate($this->certs->scenario());
        $bank = $this->certs->verifier('confirmation');
        $otherBank = $this->factory->institution('bank', 'confirmation');
        $good = $this->certs->consent($certificate['id'], $s['tenant']['profile_id']);
        $expired = $this->certs->consent($certificate['id'], $s['tenant']['profile_id'], [
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 minute')),
        ]);
        $revoked = $this->certs->consent($certificate['id'], $s['tenant']['profile_id'], ['revoked_at' => date('Y-m-d H:i:s')]);
        $boundElsewhere = $this->certs->consent($certificate['id'], $s['tenant']['profile_id'], ['institution_id' => $otherBank]);
        $this->actingAs($bank['user_id']);

        $cases = [
            'wrong national ID' => [$certificate['reference'], '99-999999 Z 99', $good['code']],
            'expired code' => [$certificate['reference'], $s['tenant']['national_id'], $expired['code']],
            'revoked code' => [$certificate['reference'], $s['tenant']['national_id'], $revoked['code']],
            'code bound to another institution' => [$certificate['reference'], $s['tenant']['national_id'], $boundElsewhere['code']],
            'code for another certificate' => [$otherCertificate['reference'], $s['tenant']['national_id'], $good['code']],
            'unknown code' => [$certificate['reference'], $s['tenant']['national_id'], 'ZZZZ-ZZZZ'],
        ];
        foreach ($cases as $case => [$reference, $nationalId, $code]) {
            $response = $this->post('/institution/verify', [
                'certificate' => $reference,
                'purpose_code' => 'kyc',
                'national_id' => $nationalId,
                'consent_code' => $code,
            ])->assertOk()->assertSee('Not verified')->assertDontSee('King George')->assertDontSee('Certificate reference');
            $this->assertSame('not_verified', $this->lastRecord($bank['institution_id'])['outcome'], $case);
            unset($response);
        }
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT used_count FROM consent_tokens WHERE id = ?', [$good['id']]));
        $failed = array_filter($this->auditEntries('verification.lookup'), static fn (array $e): bool => $e['outcome'] === 'failed');
        $this->assertCount(6, $failed);
    }

    public function testCodeBoundToThisInstitutionWorks(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $bank = $this->certs->verifier('confirmation');
        $consent = $this->certs->consent($certificate['id'], $s['tenant']['profile_id'], ['institution_id' => $bank['institution_id']]);

        $this->actingAs($bank['user_id'])->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'kyc',
            'national_id' => $s['tenant']['national_id'],
            'consent_code' => $consent['code'],
        ])->assertOk()->assertSee('Residence confirmed');
    }

    public function testEndedTenancyIsVerifiedHistoricalOnly(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $consent = $this->certs->consent($certificate['id'], $s['tenant']['profile_id']);
        $this->db->updateById('tenancies', $s['tenancy_id'], ['status' => 'ended', 'end_date' => date('Y-m-d')]);
        $this->db->run(
            "UPDATE certificates SET status = 'revoked', revoked_at = NOW(), revoked_reason = 'Tenancy ended' WHERE id = ?",
            [$certificate['id']],
        );
        $bank = $this->certs->verifier('confirmation');

        $this->actingAs($bank['user_id'])->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'kyc',
            'national_id' => $s['tenant']['national_id'],
            'consent_code' => $consent['code'],
        ])->assertOk()->assertSee('Past residence only')->assertDontSee('King George');
        $this->assertSame('verified_historical', $this->lastRecord($bank['institution_id'])['outcome']);
    }

    /**
     * Review finding [HIGH] "tenancy not started": a tenancy whose start date is still in the
     * future is never current residence. Even with a valid certificate, the right national ID
     * and a good consent code, Level 2 records not_verified and reveals no address.
     */
    public function testLevelTwoIsNotVerifiedWhileTheTenancyHasNotStarted(): void
    {
        $s = $this->certs->scenario('tenancy_confirmed', [], ['start_date' => date('Y-m-d', strtotime('+14 days'))]);
        $certificate = $this->certs->certificate($s);
        $consent = $this->certs->consent($certificate['id'], $s['tenant']['profile_id']);
        $bank = $this->certs->verifier('confirmation');

        $this->actingAs($bank['user_id'])->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'kyc',
            'national_id' => $s['tenant']['national_id'],
            'consent_code' => $consent['code'],
        ])->assertOk()->assertSee('Not verified')->assertDontSee('Residence confirmed')->assertDontSee('King George');

        $record = $this->lastRecord($bank['institution_id']);
        $this->assertSame('not_verified', $record['outcome']);
        $this->assertSame('consent', $record['lookup_type']);
        $this->assertAudited('verification.lookup', 'failed', $record['id']);
    }

    public function testNationalIdAndCodeMustBeGivenTogether(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $bank = $this->certs->verifier('confirmation');
        $this->actingAs($bank['user_id'])->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'kyc',
            'national_id' => $s['tenant']['national_id'],
        ])->assertRedirect('/institution/verify')->follow()->assertSee('enter both');
        $this->assertSame(0, $this->recordCount($bank['institution_id']));
    }

    public function testValidityLevelCannotRaiseItsOutputWithConsentFields(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $consent = $this->certs->consent($certificate['id'], $s['tenant']['profile_id']);
        $school = $this->certs->verifier('validity', 'school');

        $this->actingAs($school['user_id'])->get('/institution/verify')->assertOk()->assertDontSee('Consent code');
        $this->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'school_enrolment',
            'national_id' => $s['tenant']['national_id'],
            'consent_code' => $consent['code'],
        ])->assertOk()->assertSee('Certificate valid')->assertDontSee('Residence confirmed')->assertDontSee('King George');

        $this->assertSame('certificate_reference', $this->lastRecord($school['institution_id'])['lookup_type']);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT used_count FROM consent_tokens WHERE id = ?', [$consent['id']]));
    }

    public function testOtherAccessLevelsAreRefusedBeforeAnyLookup(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        foreach (['none' => 'other', 'investigative' => 'zrp', 'oversight' => 'audit_body'] as $level => $type) {
            $verifier = $this->certs->verifier($level, $type);
            $this->actingAs($verifier['user_id']);
            $this->get('/institution')->assertForbidden();
            $this->get('/institution/verify')->assertForbidden();
            $this->get('/institution/verifications')->assertForbidden();
            $this->post('/institution/verify', ['certificate' => $certificate['reference'], 'purpose_code' => 'kyc'])->assertForbidden();
            $this->assertSame(0, $this->recordCount($verifier['institution_id']), $level);
        }
        $this->assertSame(0, $this->auditCount('verification.lookup'));
        $this->assertSame(12, $this->auditCount('security.access_denied'));
    }

    public function testRepeatedConsentFailuresAreThrottled(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $bank = $this->certs->verifier('confirmation');
        $this->actingAs($bank['user_id']);
        $attempt = fn () => $this->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'kyc',
            'national_id' => $s['tenant']['national_id'],
            'consent_code' => 'AAAA-AAAA',
        ]);
        for ($i = 0; $i < 10; $i++) {
            $attempt()->assertOk()->assertSee('Not verified');
        }
        $this->assertAudited('verification.consent_lockout', 'denied');

        $attempt()->assertStatus(429);
        $this->assertAudited('security.throttled', 'denied');
        $this->assertSame(10, $this->recordCount($bank['institution_id']));

        // A plain validity check is not a consent attempt and still works.
        $this->post('/institution/verify', ['certificate' => $certificate['reference'], 'purpose_code' => 'kyc'])
            ->assertOk()->assertSee('Certificate valid');
    }

    public function testDashboardAndHistoryShowOnlyTheOwnInstitution(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $bank = $this->certs->verifier('confirmation');
        $colleague = $this->factory->user('institution.verifier', [
            'institution_id' => $bank['institution_id'],
            'display_name' => 'Colleague Verifier',
        ]);
        $rival = $this->certs->verifier('confirmation');

        $this->actingAs($bank['user_id']);
        $this->verify($certificate['reference']);
        $this->verify('POR-2026-NOSUCH');
        $mine = $this->lastRecord($bank['institution_id']);
        $this->actingAs($colleague);
        $this->verify($certificate['reference']);
        $this->actingAs($rival['user_id']);
        $this->verify($certificate['reference']);
        $theirs = $this->lastRecord($rival['institution_id']);

        $this->actingAs($bank['user_id']);
        $this->get('/institution')->assertOk()
            ->assertSee($mine['reference'])->assertSee('Colleague Verifier')->assertDontSee($theirs['reference']);
        $this->get('/institution/verifications')->assertOk()
            ->assertSee($mine['reference'])->assertSee($certificate['reference'])->assertDontSee($theirs['reference']);
        $this->get('/institution/verifications', ['outcome' => 'no_match'])->assertOk()
            ->assertSee($mine['reference'])->assertDontSee('Colleague Verifier');
        $this->get('/institution/verifications', ['outcome' => 'bogus'])->assertRedirect('/institution/verifications');
        $this->assertSame(3, $this->auditCount('verification_record.list'));

        $this->actingAs($rival['user_id'])->get('/institution/verifications')->assertOk()
            ->assertSee($theirs['reference'])->assertDontSee($mine['reference']);
    }

    public function testFormShowsConsentFieldsOnlyForLevelTwo(): void
    {
        $bank = $this->certs->verifier('confirmation');
        $this->actingAs($bank['user_id'])->get('/institution/verify')->assertOk()
            ->assertSee('Consent code')->assertSee('Know your customer (KYC)')->assertSeeRaw('name="_token"');
    }

    public function testConsentCodesMatchWhateverCaseOrHyphenTheCustomerTypes(): void
    {
        $this->assertSame(
            $this->factory->hasher()->lookup('ABCDEFGH', Hasher::KIND_TOKEN),
            $this->factory->hasher()->lookup('abcd-efgh', Hasher::KIND_TOKEN),
        );
    }

    private function verify(string $certificate): \Tests\Support\TestResponse
    {
        return $this->post('/institution/verify', ['certificate' => $certificate, 'purpose_code' => 'kyc'])->assertOk();
    }

    /**
     * The institution's most recent record in this test (audit entries are ordered to the microsecond).
     *
     * @return array<string, mixed>
     */
    private function lastRecord(string $institutionId): array
    {
        foreach (array_reverse($this->auditEntries('verification.lookup')) as $entry) {
            $row = $this->db->fetchOne(
                'SELECT * FROM verification_records WHERE id = ? AND institution_id = ?',
                [$entry['subject_id'], $institutionId],
            );
            if ($row !== null) {
                return $row;
            }
        }
        $this->fail('Expected a verification record.');
    }

    private function recordCount(string $institutionId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM verification_records WHERE institution_id = ?', [$institutionId]);
    }
}
