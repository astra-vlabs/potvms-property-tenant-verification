<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use Tests\Support\FeatureTestCase;
use Tests\Support\RatingFactory;

/**
 * §5.11 Documents — tenant side: type and size validation on the server (MIME detected from
 * content, never the client's claim), files outside the web root, access by permission only
 * (cross-tenant access → 403, audited; TC15), every upload and download audited (§5.13).
 */
final class TenantDocumentTest extends FeatureTestCase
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
    private function upload(string $owner, string $type, array $file): \Tests\Support\TestResponse
    {
        return $this->send('POST', '/tenant/documents', [], ['owner' => $owner, 'document_type' => $type], true, ['file' => $file]);
    }

    private function documentCount(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM documents WHERE created_at >= ?', [substr($this->testStartedAt, 0, 19)]);
    }

    public function testWorkspaceListsUploadTargetsAndIsAudited(): void
    {
        $s = $this->builders->scenario('active');
        $open = $this->builders->verificationRequest($s['tenancy_id'], $s['tenant']['profile_id'], $s['tenant']['user_id']);
        $decided = $this->builders->verificationRequest($s['tenancy_id'], $s['tenant']['profile_id'], $s['tenant']['user_id'], 'approved');

        $response = $this->actingAs($s['tenant']['user_id'])->get('/tenant/documents')->assertOk()
            ->assertSee('Upload a document')->assertSee($s['tenant']['tvms_reference'])
            ->assertSeeRaw('enctype="multipart/form-data"')->assertSeeRaw('name="_token"');
        $this->assertStringContainsString('verification_request:' . $open, $response->body());
        $this->assertStringNotContainsString('verification_request:' . $decided, $response->body());
        $this->assertAudited('document.list', 'success', $s['tenant']['user_id']);
    }

    public function testTenantUploadsANationalIdCopy(): void
    {
        $tenant = $this->factory->tenant('pending');
        $this->actingAs($tenant['user_id']);
        $this->get('/tenant/documents');
        $file = $this->fakeFile('My ID card.pdf', RatingFactory::PDF, 'application/octet-stream');

        $this->upload('tenant_profile:' . $tenant['profile_id'], 'national_id', $file)
            ->assertRedirect('/tenant/documents')
            ->follow()->assertSee('Uploaded My ID card.pdf')->assertSee($tenant['tvms_reference'])->assertSee('National ID copy');

        $row = $this->db->fetchOne('SELECT * FROM documents WHERE owner_id = ?', [$tenant['profile_id']]);
        $this->assertNotNull($row);
        $this->assertSame('tenant_profile', $row['owner_type']);
        $this->assertSame('national_id', $row['document_type']);
        $this->assertSame('application/pdf', $row['mime_type'], 'type comes from the content, not the client');
        $this->assertSame('My ID card.pdf', $row['original_name']);
        $this->assertSame(hash('sha256', RatingFactory::PDF), $row['sha256']);
        $this->assertSame(strlen(RatingFactory::PDF), (int) $row['size_bytes']);
        $this->assertMatchesRegularExpression('#^documents/\d{4}/\d{2}/' . $row['id'] . '\.pdf$#', (string) $row['storage_path']);
        $this->assertSame(RatingFactory::PDF, $this->storage()->get((string) $row['storage_path']));
        $this->assertFileDoesNotExist($file['tmp_name']);
        $this->assertAudited('document.upload', 'success', (string) $row['id']);
    }

    public function testPngIsAcceptedAndTheNameIsSanitised(): void
    {
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id']);
        $file = $this->fakeFile("..\\..\\bill\u{202E}fdp.exe", RatingFactory::png(), 'application/x-msdownload');

        $this->upload('tenant_profile:' . $tenant['profile_id'], 'utility_bill', $file)->assertRedirect('/tenant/documents');

        $row = $this->db->fetchOne('SELECT * FROM documents WHERE owner_id = ?', [$tenant['profile_id']]);
        $this->assertSame('image/png', $row['mime_type']);
        $this->assertSame('billfdp.png', $row['original_name']);
        $this->assertStringEndsWith('.png', (string) $row['storage_path']);
    }

    public function testMimeSpoofingIsRejected(): void
    {
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id']);
        $this->get('/tenant/documents');
        $spoofs = [
            $this->fakeFile('passport.pdf', "<?php echo shell_exec(\$_GET['c']); ?>\n", 'application/pdf'),
            $this->fakeFile('scan.png', "Just some plain text pretending to be an image.\n", 'image/png'),
            $this->fakeFile('page.jpg', "<html><script>alert(1)</script></html>\n", 'image/jpeg'),
        ];
        foreach ($spoofs as $file) {
            $this->upload('tenant_profile:' . $tenant['profile_id'], 'passport', $file)
                ->assertRedirect('/tenant/documents')
                ->follow()->assertSee('Only PDF, JPEG and PNG files are accepted.');
        }

        $this->assertSame(0, $this->documentCount());
        $this->assertSame(0, $this->storedFileCount());
        $entries = $this->auditEntries('document.upload');
        $this->assertCount(3, $entries);
        foreach ($entries as $entry) {
            $this->assertSame('failed', $entry['outcome']);
            $this->assertStringContainsString('type_not_allowed', (string) $entry['context']);
        }
    }

    public function testOversizeEmptyAndMissingFilesAreRejected(): void
    {
        $tenant = $this->factory->tenant();
        $owner = 'tenant_profile:' . $tenant['profile_id'];
        $this->actingAs($tenant['user_id']);
        $this->get('/tenant/documents');

        $big = $this->fakeFile('big.pdf', RatingFactory::PDF . str_repeat('0', 5 * 1024 * 1024), 'application/pdf');
        $this->upload($owner, 'national_id', $big)->assertRedirect()->follow()->assertSee('larger than the 5 MB limit');

        $refusedByPhp = ['name' => 'huge.pdf', 'type' => 'application/pdf', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0];
        $this->upload($owner, 'national_id', $refusedByPhp)
            ->assertRedirect()->follow()->assertSee('larger than the 5 MB limit');

        $empty = $this->fakeFile('empty.pdf', '', 'application/pdf');
        $this->upload($owner, 'national_id', $empty)->assertRedirect()->follow()->assertSee('The file is empty.');

        $this->send('POST', '/tenant/documents', [], ['owner' => $owner, 'document_type' => 'national_id'])
            ->assertRedirect()->follow()->assertSee('Choose a file to upload.');

        $this->assertSame(0, $this->documentCount());
        $this->assertSame(0, $this->storedFileCount());
        $this->assertStringContainsString('too_large', (string) $this->auditEntries('document.upload')[0]['context']);
    }

    public function testDocumentTypeMustSuitTheOwnerRecord(): void
    {
        $s = $this->builders->scenario('active');
        $request = $this->builders->verificationRequest($s['tenancy_id'], $s['tenant']['profile_id'], $s['tenant']['user_id']);
        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/documents');

        $this->upload('verification_request:' . $request, 'national_id', $this->fakeFile('id.pdf'))
            ->assertRedirect()->follow()->assertSee('cannot be attached to a verification request');
        $this->upload('tenant_profile:' . $s['tenant']['profile_id'], 'lease_agreement', $this->fakeFile('l.pdf'))
            ->assertRedirect();
        $this->upload('tenancy:' . $s['tenancy_id'], 'other', $this->fakeFile('t.pdf'))
            ->assertRedirect();
        $this->assertSame(0, $this->documentCount());

        $this->upload('verification_request:' . $request, 'other', $this->fakeFile('payslip.pdf'))
            ->assertRedirect('/tenant/documents');
        $this->assertSame(1, $this->documentCount());
    }

    public function testDecidedCertificateRequestTakesNoMoreDocuments(): void
    {
        $s = $this->builders->scenario('active');
        $request = $this->builders->verificationRequest($s['tenancy_id'], $s['tenant']['profile_id'], $s['tenant']['user_id'], 'rejected');
        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/documents');
        $this->upload('verification_request:' . $request, 'other', $this->fakeFile('late.pdf'))
            ->assertRedirect()->follow()->assertSee('has been decided');
        $this->assertSame(0, $this->documentCount());
    }

    public function testUploadingToAnotherTenantsRecordsIsForbidden(): void
    {
        $victim = $this->builders->scenario('active');
        $request = $this->builders->verificationRequest($victim['tenancy_id'], $victim['tenant']['profile_id'], $victim['tenant']['user_id']);
        $this->actingAs($this->factory->tenant()['user_id']);

        $this->upload('tenant_profile:' . $victim['tenant']['profile_id'], 'national_id', $this->fakeFile('x.pdf'))
            ->assertForbidden();
        $this->upload('verification_request:' . $request, 'other', $this->fakeFile('y.pdf'))
            ->assertForbidden();

        $this->assertSame(0, $this->documentCount());
        $this->assertSame(2, $this->auditCount('security.access_denied'));
    }

    public function testTenantDownloadsOwnDocumentAsAnAttachment(): void
    {
        $tenant = $this->factory->tenant();
        $documentId = $this->builders->document($this->storage(), 'tenant_profile', $tenant['profile_id'], 'passport', $tenant['user_id']);

        $response = $this->actingAs($tenant['user_id'])->get('/tenant/documents/' . $documentId)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment;', (string) $response->response->header('Content-Disposition'));
        $this->assertSame(RatingFactory::PDF, $response->body());
        $this->assertAudited('document.download', 'success', $documentId);

        $this->get('/tenant/documents')->assertOk()->assertSee('passport.pdf')->assertSee('You');
    }

    public function testCrossTenantDownloadIsForbiddenAndAudited(): void
    {
        $owner = $this->factory->tenant();
        $documentId = $this->builders->document($this->storage(), 'tenant_profile', $owner['profile_id'], 'national_id', $owner['user_id']);

        $this->actingAs($this->factory->tenant()['user_id']);
        $this->get('/tenant/documents/' . $documentId)->assertForbidden();
        $this->get('/tenant/documents')->assertOk()->assertDontSee('national_id.pdf');

        $this->assertAudited('security.access_denied', 'denied');
        $this->assertSame(0, $this->auditCount('document.download'));
    }

    public function testTenantMayDownloadOnlyTheLeaseAgreementOfTheirTenancy(): void
    {
        $s = $this->builders->scenario('active');
        $lease = $this->builders->document($this->storage(), 'tenancy', $s['tenancy_id'], 'lease_agreement', $s['landlord_id']);
        $otherOnTenancy = $this->builders->document($this->storage(), 'tenancy', $s['tenancy_id'], 'other', $s['landlord_id']);
        $endorsement = $this->builders->document($this->storage(), 'property', $s['property_id'], 'council_endorsement', $s['landlord_id']);
        $institutionName = (string) $this->db->fetchValue('SELECT name FROM institutions WHERE id = ?', [$s['institution_id']]);

        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/documents')->assertOk()->assertSee('lease_agreement.pdf')->assertSee($institutionName)
            ->assertDontSee('council_endorsement.pdf');
        $this->get('/tenant/documents/' . $lease)->assertOk();
        $this->get('/tenant/documents/' . $otherOnTenancy)->assertForbidden();
        $this->get('/tenant/documents/' . $endorsement)->assertForbidden();

        // Someone else's tenancy lease is not theirs to read.
        $this->actingAs($this->factory->tenant()['user_id'])->get('/tenant/documents/' . $lease)->assertForbidden();
    }

    public function testUnknownDocumentIsNotFound(): void
    {
        $this->actingAs($this->factory->tenant()['user_id'])->get('/tenant/documents/00000000-0000-4000-8000-000000000000')->assertNotFound();
    }
}
