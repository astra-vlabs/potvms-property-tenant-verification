<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\CertificateFactory;
use Tests\Support\FeatureTestCase;

/**
 * The verifier's result and history pages in the new patterns (FR7–FR9; TC07, TC15): the
 * result is a large verdict plus a record head whose drawing and edge follow the outcome, and
 * it never shows more than the access level and the outcome allow. The history is a filter
 * bar and a table with outcome badges, of the viewer's own institution only.
 */
final class InstitutionVerifyPagesTest extends FeatureTestCase
{
    private CertificateFactory $certs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->certs = new CertificateFactory($this->factory);
    }

    public function testResultHeadFollowsTheOutcome(): void
    {
        $s = $this->certs->scenario();
        $valid = $this->certs->certificate($s);
        $revoked = $this->certs->certificate($s, ['status' => 'revoked']);
        $bank = $this->certs->verifier('confirmation');
        $check = static fn (string $certificate): array => [
            'certificate' => $certificate, 'purpose_code' => 'kyc', 'purpose_text' => '', 'national_id' => '', 'consent_code' => '',
        ];
        $this->actingAs($bank['user_id']);

        $body = $this->post('/institution/verify', $check($valid['reference']))->assertOk()
            ->assertSee('Certificate valid')->assertSee($valid['reference'])->body();
        $this->assertStringContainsString('class="result result-lg result-valid"', $body);
        $this->assertStringContainsString('class="record-hero is-valid"', $body);
        // Level 2 without consent: validity only, never the certified address.
        $this->assertStringNotContainsString('Certified address', $body);

        $body = $this->post('/institution/verify', $check($revoked['reference']))->assertOk()
            ->assertSee('Certificate revoked')->body();
        $this->assertStringContainsString('class="record-hero is-revoked"', $body);

        // No match: a verification record only, nothing about any certificate or holder.
        $body = $this->post('/institution/verify', $check('POR-2026-ZZZZZZ'))->assertOk()
            ->assertSee('No matching record')
            ->assertSee('Nothing about a certificate or its holder is shown for this outcome.')
            ->assertDontSee('Proof of residence certificate')
            ->body();
        $this->assertStringContainsString('<section class="record-hero" aria-labelledby="result-record">', $body);
        $this->assertSame(3, $this->auditCount('verification.lookup'));
    }

    public function testLevelTwoOutcomesThatDoNotConfirmCurrentResidence(): void
    {
        $bank = $this->certs->verifier('confirmation');
        $this->actingAs($bank['user_id']);

        // Past residence only: the certificate as it now stands (revoked with its ended tenancy), an amber
        // edge, and never the certified address.
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $consent = $this->certs->consent($certificate['id'], $s['tenant']['profile_id']);
        $this->db->updateById('tenancies', $s['tenancy_id'], ['status' => 'ended', 'end_date' => date('Y-m-d')]);
        $this->db->run("UPDATE certificates SET status = 'revoked', revoked_at = NOW() WHERE id = ?", [$certificate['id']]);
        $body = $this->post('/institution/verify', [
            'certificate' => $certificate['reference'], 'purpose_code' => 'kyc',
            'national_id' => $s['tenant']['national_id'], 'consent_code' => $consent['code'],
        ])->assertOk()->assertSee('Past residence only')->assertDontSee('Certified address')->body();
        $this->assertStringContainsString('class="result result-lg result-warning"', $body);
        $this->assertStringContainsString('class="record-hero is-expired"', $body);

        // Not verified: a verification record only, with a neutral edge like no match (nothing to certify).
        $other = $this->certs->scenario();
        $otherCertificate = $this->certs->certificate($other);
        $good = $this->certs->consent($otherCertificate['id'], $other['tenant']['profile_id']);
        $body = $this->post('/institution/verify', [
            'certificate' => $otherCertificate['reference'], 'purpose_code' => 'kyc',
            'national_id' => '99-999999 Z 99', 'consent_code' => $good['code'],
        ])->assertOk()->assertSee('Not verified')->assertDontSee($otherCertificate['reference'])
            ->assertSee('Nothing about a certificate or its holder is shown for this outcome.')->body();
        $this->assertStringContainsString('class="result result-lg result-invalid"', $body);
        $this->assertStringContainsString('<section class="record-hero" aria-labelledby="result-record">', $body);
    }

    public function testHistoryListsOnlyTheOwnInstitutionsChecksWithBadges(): void
    {
        $s = $this->certs->scenario();
        $valid = $this->certs->certificate($s);
        $bank = $this->certs->verifier('confirmation');
        $rival = $this->certs->verifier('confirmation');
        $check = ['certificate' => $valid['reference'], 'purpose_code' => 'kyc', 'purpose_text' => '', 'national_id' => '', 'consent_code' => ''];
        $mine = $this->actingAs($bank['user_id'])->post('/institution/verify', $check)->assertOk()->body();
        $theirs = $this->actingAs($rival['user_id'])->post('/institution/verify', $check)->assertOk()->body();
        preg_match('#Reference <span class="ref">(VF-[A-Z0-9-]+)</span>#', $mine, $m1);
        preg_match('#Reference <span class="ref">(VF-[A-Z0-9-]+)</span>#', $theirs, $m2);
        $this->assertNotEmpty($m1[1] ?? null);
        $this->assertNotEmpty($m2[1] ?? null);

        $body = $this->actingAs($bank['user_id'])->get('/institution/verifications')->assertOk()
            ->assertSee($m1[1])
            ->assertDontSee($m2[1])
            ->assertSee('1 check')
            ->body();
        // The outcome filter is a chip toolbar (links keeping ?outcome=), the current chip marked for assistive technology.
        $this->assertStringContainsString('<nav class="chip-group" aria-label="Filter checks by outcome">', $body);
        $this->assertMatchesRegularExpression('#<a class="chip" href="[^"]*/institution/verifications" aria-current="true">All outcomes</a>#', $body);
        $this->assertStringContainsString('<span class="badge badge-success">Certificate valid</span>', $body);

        // A filter with no rows gets the compact empty state with a way back.
        $this->get('/institution/verifications', ['outcome' => 'no_match'])->assertOk()
            ->assertSee('No verification records match.')
            ->assertSee('Show all outcomes')
            ->assertSeeRaw('empty-state-compact');
    }
}
