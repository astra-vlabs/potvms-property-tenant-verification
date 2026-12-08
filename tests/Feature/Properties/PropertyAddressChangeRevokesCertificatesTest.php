<?php

declare(strict_types=1);

namespace Tests\Feature\Properties;

use Tests\Support\CertificateFactory;

/**
 * Review finding [HIGH] "a property address change leaves certificates certifying the old
 * address" (§5.3, §5.6; FR4, FR8): when a landlord's edit changes the address or city of a
 * property, every valid, unexpired certificate on any tenancy of that property is revoked in
 * the same transaction (CertificateService::revokeForProperty; certificate.revoke audited with
 * reason address_changed). Certificates already past their expiry are marked expired instead,
 * revoked and expired ones are untouched, and edits that keep the address revoke nothing.
 */
final class PropertyAddressChangeRevokesCertificatesTest extends PropertyTestCase
{
    private CertificateFactory $certs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->certs = new CertificateFactory($this->factory);
    }

    public function testAddressChangeRevokesEveryValidCertificateOnTheProperty(): void
    {
        $landlord = $this->props->landlord();
        $multi = $this->props->multiProperty($landlord['institution_id'], $landlord['user_id'], ['Flat 1', 'Flat 2']);
        $propertyId = $multi['property_id'];
        $flat1 = $this->scenario($propertyId, $multi['units']['Flat 1']);
        $flat2 = $this->scenario($propertyId, $multi['units']['Flat 2']);
        $valid1 = $this->certs->certificate($flat1);
        $valid2 = $this->certs->certificate($flat2);
        $pastExpiry = $this->certs->certificate($flat1, [
            'issued_at' => date('Y-m-d H:i:s', strtotime('-91 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
        ]);
        $alreadyRevoked = $this->certs->certificate($flat2, ['status' => 'revoked']);
        $expired = $this->certs->certificate($flat2, ['status' => 'expired']);
        $elsewhere = $this->certs->certificate($this->certs->scenario());

        $this->actingAs($landlord['user_id'])
            ->put('/landlord/properties/' . $propertyId, $this->input([
                'stand_number' => null,
                'address' => '77 Moved Road, Avondale',
                'occupancy_type' => 'multi',
            ]))
            ->assertRedirect('/landlord/properties/' . $propertyId);

        foreach ([$valid1, $valid2] as $certificate) {
            $row = $this->certificate($certificate['id']);
            $this->assertSame('revoked', $row['status']);
            $this->assertSame($landlord['user_id'], $row['revoked_by']);
            $this->assertSame('Property address changed', $row['revoked_reason']);
            $this->assertNotNull($row['revoked_at']);
            $this->assertAudited('certificate.revoke', 'success', $certificate['id']);
        }
        $this->assertSame('expired', $this->certificate($pastExpiry['id'])['status']);
        $this->assertAudited('certificate.expire', 'success', $pastExpiry['id']);
        $this->assertSame('revoked', $this->certificate($alreadyRevoked['id'])['status']);
        $this->assertSame('Tenancy ended', $this->certificate($alreadyRevoked['id'])['revoked_reason']);
        $this->assertSame('expired', $this->certificate($expired['id'])['status']);
        $this->assertSame('valid', $this->certificate($elsewhere['id'])['status']);

        $revocations = $this->auditEntries('certificate.revoke');
        $this->assertCount(2, $revocations);
        $context = json_decode((string) $revocations[0]['context'], true);
        $this->assertSame('address_changed', $context['reason']);
        $this->assertSame($propertyId, $context['property_id']);
        $this->assertSame(2, $this->lastAuditContext('property.update')['certificates_revoked']);
        $this->assertTrue($this->lastAuditContext('property.update')['endorsement_reset']);

        // The public verification page shows the revocation on the next scan.
        $this->asGuest()->get('/verify/' . $valid1['token'])->assertOk()->assertSee('Revoked');
    }

    public function testCityChangeAlsoRevokes(): void
    {
        $landlord = $this->props->landlord();
        $propertyId = $this->props->property($landlord['institution_id'], $landlord['user_id']);
        $certificate = $this->certs->certificate($this->scenario($propertyId));

        $this->actingAs($landlord['user_id'])
            ->put('/landlord/properties/' . $propertyId, $this->input([
                'stand_number' => null,
                'address' => '12 Test Avenue, Avondale',
                'city' => 'Chitungwiza',
            ]))
            ->assertRedirect('/landlord/properties/' . $propertyId);

        $this->assertSame('revoked', $this->certificate($certificate['id'])['status']);
        $changed = $this->lastAuditContext('property.update')['changed'];
        $this->assertContains('city', $changed);
        $this->assertNotContains('address', $changed);
        $this->assertSame(1, $this->lastAuditContext('property.update')['certificates_revoked']);
    }

    public function testEditsThatKeepTheAddressRevokeNothing(): void
    {
        $landlord = $this->props->landlord();
        $propertyId = $this->props->property($landlord['institution_id'], $landlord['user_id']);
        $certificate = $this->certs->certificate($this->scenario($propertyId));

        $this->actingAs($landlord['user_id'])
            ->put('/landlord/properties/' . $propertyId, $this->input([
                'stand_number' => null,
                'address' => '12 Test Avenue, Avondale',
                'locality' => 'Avondale West',
                'property_type' => 'commercial',
            ]))
            ->assertRedirect('/landlord/properties/' . $propertyId);

        $this->assertSame('valid', $this->certificate($certificate['id'])['status']);
        $this->assertSame(0, $this->auditCount('certificate.revoke'));
        $this->assertSame(0, $this->lastAuditContext('property.update')['certificates_revoked']);
    }

    public function testRefusedEditRevokesNothing(): void
    {
        $landlord = $this->props->landlord();
        $propertyId = $this->props->property($landlord['institution_id'], $landlord['user_id'], ['stand_number' => 'STAND 88 KEEP']);
        $certificate = $this->certs->certificate($this->scenario($propertyId));

        // The stand number of an endorsed property is locked: the whole edit is refused.
        $this->actingAs($landlord['user_id'])
            ->put('/landlord/properties/' . $propertyId, $this->input([
                'stand_number' => 'STAND 88 OTHER',
                'address' => '1 Refused Road, Avondale',
            ]))
            ->assertRedirect('/landlord/properties/' . $propertyId . '/edit');

        $this->assertSame('valid', $this->certificate($certificate['id'])['status']);
        $this->assertSame(0, $this->auditCount('certificate.revoke'));
        $this->assertAudited('property.update', 'failed', $propertyId);
    }

    /**
     * A tenant with an active tenancy on the property (optionally on a unit), in the shape the
     * certificate factory expects.
     *
     * @return array{tenancy_id: string, admin_id: string,
     *     tenant: array{user_id: string, profile_id: string, national_id: string, tvms_reference: string}}
     */
    private function scenario(string $propertyId, ?string $unitId = null): array
    {
        $tenant = $this->factory->tenant('tenancy_confirmed');

        return [
            'tenancy_id' => $this->factory->tenancy($propertyId, $tenant['profile_id'], $unitId === null ? [] : ['unit_id' => $unitId]),
            'admin_id' => $this->factory->user('platform_admin'),
            'tenant' => $tenant,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function certificate(string $id): array
    {
        return (array) $this->db->fetchOne('SELECT * FROM certificates WHERE id = ?', [$id]);
    }
}
