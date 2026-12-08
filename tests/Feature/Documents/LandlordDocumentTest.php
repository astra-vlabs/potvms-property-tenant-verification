<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Services\Dashboards\LandlordPropertyName;
use Tests\Support\FeatureTestCase;
use Tests\Support\RatingFactory;
use Tests\Support\TestResponse;

/**
 * §5.11 Documents — landlord side (landlord document management, previously "disabled in
 * navigation"): council endorsements on the institution's properties, lease agreements on its
 * tenancies; cross-institution upload/download → 403, audited (TC15, §4.2 "a landlord can
 * manage only properties their own institution manages").
 */
final class LandlordDocumentTest extends FeatureTestCase
{
    use UsesTemporaryStorage;

    private RatingFactory $builders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builders = new RatingFactory($this->factory);
    }

    /**
     * @param array<string, mixed> $file
     */
    private function upload(string $owner, string $type, array $file): TestResponse
    {
        return $this->send('POST', '/landlord/documents', [], ['owner' => $owner, 'document_type' => $type], true, ['file' => $file]);
    }

    private function documentsOn(string $ownerId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM documents WHERE owner_id = ?', [$ownerId]);
    }

    public function testWorkspaceOffersOwnPropertiesAndTenancies(): void
    {
        $s = $this->builders->scenario('active');
        $other = $this->builders->scenario('active');
        $stand = (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$s['property_id']]);
        $otherStand = (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$other['property_id']]);

        $response = $this->actingAs($s['landlord_id'])->get('/landlord/documents')->assertOk()
            ->assertSee('Upload a document')->assertSee(LandlordPropertyName::display($stand))
            ->assertDontSee(LandlordPropertyName::display($otherStand))->assertDontSee($otherStand);
        $this->assertStringContainsString('property:' . $s['property_id'], $response->body());
        $this->assertStringContainsString('tenancy:' . $s['tenancy_id'], $response->body());
        $this->assertStringNotContainsString('tenancy:' . $other['tenancy_id'], $response->body());
        $this->assertAudited('document.list', 'success', $s['institution_id']);
    }

    public function testLandlordAttachesEndorsementAndLeaseToOwnRecords(): void
    {
        $s = $this->builders->scenario('active');
        $this->actingAs($s['landlord_id']);

        $this->upload('property:' . $s['property_id'], 'council_endorsement', $this->fakeFile('endorsement.png', RatingFactory::png(), 'image/png'))
            ->assertRedirect('/landlord/documents');
        $this->upload('tenancy:' . $s['tenancy_id'], 'lease_agreement', $this->fakeFile('Signed lease.pdf'))
            ->assertRedirect('/landlord/documents')
            ->follow()->assertSee('Uploaded Signed lease.pdf')->assertSee('endorsement.png')->assertSee('Lease agreement');

        $this->assertSame(1, $this->documentsOn($s['property_id']));
        $this->assertSame(1, $this->documentsOn($s['tenancy_id']));
        $this->assertSame(2, $this->auditCount('document.upload'));
        $this->assertSame(2, $this->storedFileCount());
    }

    public function testDocumentTypeMustSuitTheRecord(): void
    {
        $s = $this->builders->scenario('active');
        $this->actingAs($s['landlord_id']);
        $this->get('/landlord/documents');

        $this->upload('property:' . $s['property_id'], 'lease_agreement', $this->fakeFile('a.pdf'))
            ->assertRedirect('/landlord/documents')->follow()->assertSee('cannot be attached to a property');
        $this->upload('tenancy:' . $s['tenancy_id'], 'council_endorsement', $this->fakeFile('b.pdf'))
            ->assertRedirect('/landlord/documents');
        $this->upload('tenancy:' . $s['tenancy_id'], 'national_id', $this->fakeFile('c.pdf'))
            ->assertRedirect('/landlord/documents');
        // Landlords cannot attach anything to a tenant's identity profile.
        $this->upload('tenant_profile:' . $s['tenant']['profile_id'], 'other', $this->fakeFile('d.pdf'))
            ->assertRedirect('/landlord/documents');

        $this->assertSame(0, $this->documentsOn($s['property_id']) + $this->documentsOn($s['tenancy_id']));
        $this->assertSame(0, $this->documentsOn($s['tenant']['profile_id']));
    }

    public function testSpoofedLeaseIsRejected(): void
    {
        $s = $this->builders->scenario('active');
        $this->actingAs($s['landlord_id']);
        $this->upload('tenancy:' . $s['tenancy_id'], 'lease_agreement', $this->fakeFile('lease.pdf', "<?php system('id'); ?>", 'application/pdf'))
            ->assertRedirect();
        $this->assertSame(0, $this->documentsOn($s['tenancy_id']));
        $this->assertAudited('document.upload', 'failed', $s['tenancy_id']);
    }

    public function testUploadToAnotherInstitutionsRecordsIsForbidden(): void
    {
        $victim = $this->builders->scenario('active');
        $this->actingAs($this->factory->user('landlord'));

        $this->upload('property:' . $victim['property_id'], 'council_endorsement', $this->fakeFile('x.pdf'))
            ->assertForbidden();
        $this->upload('tenancy:' . $victim['tenancy_id'], 'lease_agreement', $this->fakeFile('y.pdf'))
            ->assertForbidden();

        $this->assertSame(0, $this->documentsOn($victim['property_id']) + $this->documentsOn($victim['tenancy_id']));
        $this->assertSame(2, $this->auditCount('security.access_denied'));
        $this->assertSame(0, $this->storedFileCount());
    }

    public function testCrossInstitutionDownloadIsForbiddenAndAudited(): void
    {
        $s = $this->builders->scenario('active');
        $lease = $this->builders->document($this->storage(), 'tenancy', $s['tenancy_id'], 'lease_agreement', $s['landlord_id']);
        $endorsement = $this->builders->document($this->storage(), 'property', $s['property_id'], 'council_endorsement', $s['landlord_id']);

        $colleague = $this->factory->user('landlord', ['institution_id' => $s['institution_id']]);
        $this->actingAs($colleague)->get('/landlord/documents/' . $lease)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertAudited('document.download', 'success', $lease);

        $this->actingAs($this->factory->user('landlord'));
        $this->get('/landlord/documents/' . $lease)->assertForbidden();
        $this->get('/landlord/documents/' . $endorsement)->assertForbidden();
        $this->get('/landlord/documents')->assertOk()->assertDontSee('lease_agreement.pdf');
        $this->assertSame(2, $this->auditCount('security.access_denied'));
    }

    public function testLandlordCannotReadTheTenantsIdentityDocuments(): void
    {
        $s = $this->builders->scenario('active');
        $id = $this->builders->document($this->storage(), 'tenant_profile', $s['tenant']['profile_id'], 'national_id', $s['tenant']['user_id']);
        $request = $this->builders->verificationRequest($s['tenancy_id'], $s['tenant']['profile_id'], $s['tenant']['user_id']);
        $evidence = $this->builders->document($this->storage(), 'verification_request', $request, 'other', $s['tenant']['user_id']);

        $this->actingAs($s['landlord_id']);
        $this->get('/landlord/documents/' . $id)->assertForbidden();
        $this->get('/landlord/documents/' . $evidence)->assertForbidden();
        $this->get('/landlord/documents')->assertOk()->assertDontSee('national_id.pdf');
    }
}
