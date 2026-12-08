<?php

declare(strict_types=1);

namespace Tests\Feature\Certificates;

/**
 * Review finding [GAP] "the administrator has no list of all certificates" (FR8, FR11; TC15):
 * GET /admin/certificates lists every certificate, newest first, with its live status, dates,
 * tenancy reference and holder TVMS reference — never a name or address — filtered by status
 * and searchable by reference, each row linking to the request screen where it can be revoked.
 * Audited as certificate.list. Only the platform administrator may open it
 * (role boundary also covered by CertificateRoleBoundaryTest).
 */
final class AdminCertificateListTest extends CertificateTestCase
{
    public function testListsEveryCertificateWithLiveStatusAndLinksToTheRevokeFlow(): void
    {
        $a = $this->certs->scenario();
        $b = $this->certs->scenario();
        $valid = $this->certs->certificate($a, ['reference' => 'POR-2026-LSTVA1']);
        $pastExpiry = $this->certs->certificate($a, [
            'reference' => 'POR-2026-LSTEX1',
            'issued_at' => date('Y-m-d H:i:s', strtotime('-91 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
        ]);
        $revoked = $this->certs->certificate($b, ['reference' => 'POR-2026-LSTRV1', 'status' => 'revoked']);
        $tenancyReference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$a['tenancy_id']]);
        $name = $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$a['tenant']['profile_id']],
        ));

        // Narrowed to this test's references: other suites may have committed certificates.
        $response = $this->actingAs($a['admin_id'])->get('/admin/certificates', ['q' => 'POR-2026-LST'])
            ->assertOk()
            ->assertSee('POR-2026-LSTVA1')
            ->assertSee('POR-2026-LSTEX1')
            ->assertSee('POR-2026-LSTRV1')
            ->assertSee($tenancyReference)
            ->assertSee($a['tenant']['tvms_reference'])
            ->assertSee($b['tenant']['tvms_reference'])
            ->assertSeeRaw('/admin/verification-requests/' . $valid['request_id'])
            ->assertSeeRaw('/admin/verification-requests/' . $revoked['request_id'])
            ->assertSee('Open / revoke')
            ->assertDontSee($name)
            ->assertDontSee('King George')
            ->assertDontSee($valid['id']);
        $this->assertStringContainsString('Expired', $this->rowOf($response->body(), 'POR-2026-LSTEX1'));
        $this->assertStringContainsString('Revoked', $this->rowOf($response->body(), 'POR-2026-LSTRV1'));
        $this->assertStringContainsString('Valid', $this->rowOf($response->body(), 'POR-2026-LSTVA1'));

        $this->assertAudited('certificate.list', 'success');
        $context = json_decode((string) $this->auditEntries('certificate.list')[0]['context'], true);
        $this->assertSame('admin', $context['view']);
        $this->assertSame('all', $context['status']);
        $this->assertTrue($context['search']);
        $this->assertSame(3, $context['count']);
        unset($pastExpiry);
    }

    public function testFiltersByLiveStatusAndSearchesByReference(): void
    {
        $s = $this->certs->scenario();
        $this->certs->certificate($s, ['reference' => 'POR-2026-FLTVA1']);
        $this->certs->certificate($s, ['reference' => 'POR-2026-FLTEX1', 'expires_at' => date('Y-m-d H:i:s', strtotime('-1 minute'))]);
        $this->certs->certificate($s, ['reference' => 'POR-2026-FLTRV1', 'status' => 'revoked']);
        $other = $this->certs->scenario();
        $this->certs->certificate($other, ['reference' => 'POR-2026-FLTOT1']);
        $this->actingAs($s['admin_id']);

        $this->get('/admin/certificates', ['status' => 'valid', 'q' => 'FLT'])
            ->assertOk()->assertSee('POR-2026-FLTVA1')->assertSee('POR-2026-FLTOT1')
            ->assertDontSee('POR-2026-FLTEX1')->assertDontSee('POR-2026-FLTRV1');
        // Stored as valid but past its expiry: listed as expired, not valid.
        $this->get('/admin/certificates', ['status' => 'expired', 'q' => 'FLT'])
            ->assertOk()->assertSee('POR-2026-FLTEX1')->assertDontSee('POR-2026-FLTVA1');
        $this->get('/admin/certificates', ['status' => 'revoked', 'q' => 'FLT'])
            ->assertOk()->assertSee('POR-2026-FLTRV1')->assertDontSee('POR-2026-FLTVA1');

        // Search by certificate reference (any case), tenancy reference or holder TVMS reference.
        $this->get('/admin/certificates', ['q' => 'por-2026-fltrv'])->assertOk()->assertSee('POR-2026-FLTRV1')->assertDontSee('POR-2026-FLTVA1');
        $this->get('/admin/certificates', ['q' => $other['tenant']['tvms_reference']])
            ->assertOk()->assertSee('POR-2026-FLTOT1')->assertDontSee('POR-2026-FLTVA1');
        $tenancyReference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$other['tenancy_id']]);
        $this->get('/admin/certificates', ['q' => $tenancyReference])->assertOk()->assertSee('POR-2026-FLTOT1')->assertDontSee('POR-2026-FLTRV1');
        $this->get('/admin/certificates', ['q' => 'NO-SUCH-REF'])->assertOk()->assertSee('No certificates match these filters.');
        $this->get('/admin/certificates', ['q' => '%'])->assertOk()->assertSee('No certificates match these filters.');

        // The search term is audited as a digest, never in clear.
        $entries = $this->auditEntries('certificate.list');
        $this->assertCount(8, $entries);
        $this->assertNotNull($entries[3]['query_digest']);
        $this->assertStringNotContainsString('fltrv', strtolower((string) $entries[3]['context']));
    }

    public function testInvalidFiltersAreRejected(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin);
        $this->get('/admin/certificates', ['status' => 'bogus'])->assertRedirect('/admin/certificates');
        $this->get('/admin/certificates', ['page' => '0'])->assertRedirect('/admin/certificates');
        $this->get('/admin/certificates', ['q' => str_repeat('X', 41)])->assertRedirect('/admin/certificates');
        $this->assertSame(0, $this->auditCount('certificate.list'));
    }

    public function testOnlyThePlatformAdministratorMayListCertificates(): void
    {
        foreach (['tenant', 'landlord', 'institution.verifier', 'institution.officer', 'institution.supervisor', 'institution.auditor'] as $role) {
            $this->actingAs($this->factory->user($role))->get('/admin/certificates')->assertForbidden();
        }
        $this->assertSame(6, $this->auditCount('security.access_denied'));
        $this->assertSame(0, $this->auditCount('certificate.list'));
        $this->asGuest()->get('/admin/certificates')->assertRedirect('/login');
    }

    /**
     * The table row that holds a reference.
     */
    private function rowOf(string $body, string $reference): string
    {
        $start = strrpos(substr($body, 0, (int) strpos($body, $reference)), '<tr>');
        $this->assertNotFalse($start, "No row for {$reference}");

        return substr($body, (int) $start, (int) strpos($body, '</tr>', (int) $start) - (int) $start);
    }
}
