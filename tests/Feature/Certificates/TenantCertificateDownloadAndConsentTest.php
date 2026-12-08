<?php

declare(strict_types=1);

namespace Tests\Feature\Certificates;

use App\Core\Hasher;

/**
 * FR11 / O3 (§5.6 "download at any time while it is valid"; §4.3, §5.7 consent tokens):
 * the holder views and downloads a valid certificate, and issues/revokes one-time consent codes
 * for Level 2 institutions. TC15 record level: other tenants get 403.
 */
final class TenantCertificateDownloadAndConsentTest extends CertificateTestCase
{
    public function testHolderSeesCertificateDetailsAndVerifyLink(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);

        $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates/' . $certificate['id'])
            ->assertOk()
            ->assertSee($certificate['reference'])
            ->assertSee('14 King George Road, Avondale')
            ->assertSee('/verify/' . $certificate['token'])
            ->assertSee('Download PDF')
            ->assertSee('Create consent code');
        $this->assertAudited('certificate.view', 'success', $certificate['id']);
    }

    public function testDownloadStreamsThePdfAndIsAudited(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $this->actingAs($s['tenant']['user_id']);

        // No file yet (factory certificate): generated on first download, then served from storage.
        $response = $this->get('/tenant/certificates/' . $certificate['id'] . '/download')->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString($certificate['reference'] . '.pdf', (string) $response->response->header('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->body());
        $this->assertAudited('certificate.download', 'success', $certificate['id']);
        $this->assertAudited('certificate.pdf_regenerated', 'success', $certificate['id']);

        $row = $this->db->fetchOne('SELECT pdf_path, pdf_sha256 FROM certificates WHERE id = ?', [$certificate['id']]);
        $this->assertSame(hash('sha256', $response->body()), $row['pdf_sha256']);

        $this->get('/tenant/certificates/' . $certificate['id'] . '/download')->assertOk();
        $this->assertSame(1, $this->auditCount('certificate.pdf_regenerated'));
        $this->assertSame(2, $this->auditCount('certificate.download'));
    }

    public function testTamperedPdfIsRegeneratedFromTheRegister(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/certificates/' . $certificate['id'] . '/download')->assertOk();
        $path = self::BASE_PATH . '/storage/' . $this->db->fetchValue('SELECT pdf_path FROM certificates WHERE id = ?', [$certificate['id']]);
        file_put_contents($path, '%PDF-forged');

        $body = $this->get('/tenant/certificates/' . $certificate['id'] . '/download')->assertOk()->body();

        $this->assertNotSame('%PDF-forged', $body);
        $this->assertSame(2, $this->auditCount('certificate.pdf_regenerated'));
        $this->assertStringContainsString('checksum_mismatch', (string) $this->auditEntries('certificate.pdf_regenerated')[1]['context']);
    }

    public function testExpiredOrRevokedCertificatesCannotBeDownloaded(): void
    {
        $s = $this->certs->scenario();
        $revoked = $this->certs->certificate($s, ['status' => 'revoked']);
        $pastExpiry = $this->certs->certificate($s, [
            'issued_at' => date('Y-m-d H:i:s', strtotime('-100 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
        ]);
        $this->actingAs($s['tenant']['user_id']);

        foreach ([$revoked, $pastExpiry] as $certificate) {
            $this->get('/tenant/certificates/' . $certificate['id'] . '/download')
                ->assertRedirect('/tenant/certificates/' . $certificate['id'])
                ->follow()->assertSee('Only a valid certificate can be downloaded')->assertDontSee('Download PDF');
            $this->assertAudited('certificate.download', 'failed', $certificate['id']);
        }
        $this->assertSame(0, $this->auditCount('certificate.pdf_regenerated'));
    }

    public function testAnotherTenantCannotViewOrDownloadOrIssueConsent(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $other = $this->certs->scenario();
        $this->actingAs($other['tenant']['user_id']);

        $this->get('/tenant/certificates/' . $certificate['id'])->assertForbidden();
        $this->get('/tenant/certificates/' . $certificate['id'] . '/download')->assertForbidden();
        $this->post('/tenant/certificates/' . $certificate['id'] . '/consents')->assertForbidden();
        $this->assertSame(3, $this->auditCount('security.access_denied'));
        $this->assertSame(0, $this->auditCount('certificate.download'));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM consent_tokens WHERE certificate_id = ?', [$certificate['id']]));
    }

    public function testConsentCodeIsShownOnceAndOnlyItsHashIsStored(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $this->actingAs($s['tenant']['user_id']);

        $page = $this->post('/tenant/certificates/' . $certificate['id'] . '/consents')
            ->assertRedirect('/tenant/certificates/' . $certificate['id'])
            ->follow()
            ->assertSee('Your consent code')
            ->body();
        $this->assertSame(1, preg_match('/class="token-box">([A-Z2-9]{4}-[A-Z2-9]{4})</', $page, $match));
        $code = $match[1];

        $row = $this->db->fetchOne('SELECT * FROM consent_tokens WHERE certificate_id = ?', [$certificate['id']]);
        $this->assertSame($this->factory->hasher()->lookup($code, Hasher::KIND_TOKEN), $row['token_hash']);
        $this->assertSame($this->factory->hasher()->lookup(str_replace('-', '', $code), Hasher::KIND_TOKEN), $row['token_hash']);
        $this->assertSame(1, (int) $row['max_uses']);
        $this->assertSame(0, (int) $row['used_count']);
        $this->assertNull($row['institution_id']);
        $this->assertEqualsWithDelta(time() + 72 * 3600, strtotime((string) $row['expires_at']), 5);
        $this->assertAudited('consent.issue', 'success', $row['id']);
        $this->assertStringNotContainsString($code, (string) $this->auditEntries('consent.issue')[0]['context']);

        // Shown once: the next page view no longer contains it.
        $this->get('/tenant/certificates/' . $certificate['id'])->assertOk()->assertDontSee($code)->assertSee('Active');
    }

    public function testConsentCanBeBoundToOneConfirmationLevelInstitution(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $bank = $this->factory->institution('bank', 'confirmation', ['name' => 'Test Bank Confirm']);
        $school = $this->factory->institution('school', 'validity');
        $this->actingAs($s['tenant']['user_id']);

        $this->get('/tenant/certificates/' . $certificate['id'])->assertSee('Test Bank Confirm');
        $this->post('/tenant/certificates/' . $certificate['id'] . '/consents', ['institution_id' => $bank])
            ->follow()->assertSee('Test Bank Confirm');
        $this->assertSame($bank, $this->db->fetchValue('SELECT institution_id FROM consent_tokens WHERE certificate_id = ?', [$certificate['id']]));

        $this->post('/tenant/certificates/' . $certificate['id'] . '/consents', ['institution_id' => $school])
            ->assertRedirect('/tenant/certificates/' . $certificate['id'])
            ->follow()->assertSee('Choose an institution from the list');
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM consent_tokens WHERE certificate_id = ?', [$certificate['id']]));
        $this->assertAudited('consent.issue', 'failed', $certificate['id']);
    }

    public function testConsentIsRefusedForACertificateThatIsNotValid(): void
    {
        $s = $this->certs->scenario();
        $revoked = $this->certs->certificate($s, ['status' => 'revoked']);
        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/certificates/' . $revoked['id'])->assertOk()->assertDontSee('Create consent code');
        $this->post('/tenant/certificates/' . $revoked['id'] . '/consents')
            ->assertRedirect('/tenant/certificates/' . $revoked['id'])
            ->follow()->assertSee('A consent code can only be created for a valid certificate.');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM consent_tokens WHERE certificate_id = ?', [$revoked['id']]));
    }

    public function testHolderRevokesAnUnusedConsentCode(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $consent = $this->certs->consent($certificate['id'], $s['tenant']['profile_id']);
        $this->actingAs($s['tenant']['user_id']);

        $this->post('/tenant/certificates/consents/' . $consent['id'] . '/revoke')
            ->assertRedirect('/tenant/certificates/' . $certificate['id'])
            ->follow()->assertSee('Revoked');
        $this->assertNotNull($this->db->fetchValue('SELECT revoked_at FROM consent_tokens WHERE id = ?', [$consent['id']]));
        $this->assertAudited('consent.revoke', 'success', $consent['id']);

        $this->post('/tenant/certificates/consents/' . $consent['id'] . '/revoke')
            ->assertRedirect('/tenant/certificates/' . $certificate['id'])
            ->follow()->assertSee('can no longer be revoked');
        $this->assertAudited('consent.revoke', 'failed', $consent['id']);
    }

    public function testUsedOrExpiredConsentCannotBeRevoked(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $used = $this->certs->consent($certificate['id'], $s['tenant']['profile_id'], ['used_count' => 1]);
        $expired = $this->certs->consent($certificate['id'], $s['tenant']['profile_id'], ['expires_at' => date('Y-m-d H:i:s', strtotime('-1 hour'))]);
        $this->actingAs($s['tenant']['user_id']);
        foreach ([$used, $expired] as $consent) {
            $this->post('/tenant/certificates/consents/' . $consent['id'] . '/revoke')->assertRedirect('/tenant/certificates/' . $certificate['id']);
            $this->assertNull($this->db->fetchValue('SELECT revoked_at FROM consent_tokens WHERE id = ?', [$consent['id']]));
        }
    }

    public function testAnotherTenantCannotRevokeMyConsent(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $consent = $this->certs->consent($certificate['id'], $s['tenant']['profile_id']);
        $other = $this->certs->scenario();

        $this->actingAs($other['tenant']['user_id'])->post('/tenant/certificates/consents/' . $consent['id'] . '/revoke')->assertForbidden();
        $this->assertNull($this->db->fetchValue('SELECT revoked_at FROM consent_tokens WHERE id = ?', [$consent['id']]));
        $this->assertAudited('security.access_denied', 'denied');
    }
}
