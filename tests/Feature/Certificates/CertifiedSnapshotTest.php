<?php

declare(strict_types=1);

namespace Tests\Feature\Certificates;

use App\Database\MigrationRunner;
use App\Repositories\CertificateRepository;

/**
 * Review finding [HIGH] "freeze what a certificate certifies at issue time" (§5.6; FR8, FR9, O3):
 * the address, city, unit label and holder name are copied onto the certificate when it is
 * issued (migration 132), and the PDF, the tenant's and the administrator's certificate views
 * and the Level 2 residence confirmation read only those frozen values. A later edit of the
 * property, the unit or the holder's profile never changes what an issued certificate says.
 */
final class CertifiedSnapshotTest extends CertificateTestCase
{
    private const ORIGINAL_ADDRESS = 'Flat 3, 14 King George Road, Avondale';

    public function testIssuedCertificateKeepsTheCertifiedValuesAfterTheLiveRecordsChange(): void
    {
        [$s, $certificate, $originalName] = $this->issued();
        $crypto = $this->factory->crypto();

        // Frozen at issue, ciphertext copied as stored.
        $row = (array) $this->db->fetchOne('SELECT * FROM certificates WHERE id = ?', [$certificate['id']]);
        $this->assertSame(
            (string) $this->db->fetchValue('SELECT address_encrypted FROM properties WHERE id = ?', [$s['property_id']]),
            $row['certified_address_encrypted'],
        );
        $this->assertSame('Harare', $row['certified_city']);
        $this->assertSame('Flat 3', $row['certified_unit_label']);
        $this->assertSame($originalName, $crypto->decrypt((string) $row['holder_name_encrypted']));

        // Change the live records directly in the database.
        $this->changeLiveRecords($s);

        // Tenant: certificate page and list.
        $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates/' . $certificate['id'])
            ->assertOk()
            ->assertSee($originalName)
            ->assertSee(self::ORIGINAL_ADDRESS . ', Harare')
            ->assertDontSee('Changed Holder Name')
            ->assertDontSee('99 Changed Street')
            ->assertDontSee('Bulawayo')
            ->assertDontSee('Flat 9');
        $list = $this->get('/tenant/certificates')->assertOk()->body();
        // The certificates table (the requests table below it describes the property as it is now).
        $certificates = (string) strstr((string) strstr($list, 'My certificates'), 'My certificate requests', true);
        $this->assertStringContainsString('Flat 3, Harare', $certificates);
        $this->assertStringNotContainsString('Bulawayo', $certificates);
        $this->assertStringNotContainsString('Flat 9', $certificates);

        // Administrator: the issued-certificate card shows what was certified (the property card
        // above it rightly shows the property's current address).
        $body = $this->actingAs($s['admin_id'])->get('/admin/verification-requests/' . $certificate['verification_request_id'])
            ->assertOk()
            ->assertSee('Certified holder')
            ->body();
        $card = (string) strstr($body, 'Issued certificate');
        $this->assertStringContainsString(e($originalName), $card);
        $this->assertStringContainsString(e(self::ORIGINAL_ADDRESS) . ', Harare', $card);
        $this->assertStringNotContainsString('Changed Holder Name', $card);
        $this->assertStringNotContainsString('Bulawayo', $card);

        // Level 2 residence confirmation.
        $consent = $this->certs->consent($certificate['id'], $s['tenant']['profile_id']);
        $bank = $this->certs->verifier('confirmation');
        $this->actingAs($bank['user_id'])->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'kyc',
            'national_id' => $s['tenant']['national_id'],
            'consent_code' => $consent['code'],
        ])->assertOk()
            ->assertSee('Residence confirmed')
            ->assertSee(self::ORIGINAL_ADDRESS . ', Harare')
            ->assertDontSee('99 Changed Street')
            ->assertDontSee('Bulawayo');
    }

    public function testRegeneratedPdfPrintsTheCertifiedValues(): void
    {
        [$s, $certificate, $originalName] = $this->issued();
        $this->changeLiveRecords($s);
        // Remove the stored file: the download regenerates the PDF from the register.
        unlink(self::BASE_PATH . '/storage/' . $certificate['pdf_path']);

        $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates/' . $certificate['id'] . '/download')->assertOk();

        $this->assertAudited('certificate.pdf_regenerated', 'success', $certificate['id']);
        $text = $this->pdfText(self::BASE_PATH . '/storage/' . $certificate['pdf_path']);
        $this->assertStringContainsString($this->utf16($originalName), $text);
        $this->assertStringContainsString($this->utf16(self::ORIGINAL_ADDRESS . ', Harare'), $text);
        $this->assertStringNotContainsString($this->utf16('Changed Holder Name'), $text);
        $this->assertStringNotContainsString($this->utf16('99 Changed Street'), $text);
        $this->assertStringNotContainsString($this->utf16('Bulawayo'), $text);
    }

    public function testMigrationBackfillsCertificatesIssuedBeforeTheSnapshotColumns(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s, [
            'certified_address_encrypted' => null,
            'certified_city' => null,
            'certified_unit_label' => null,
            'holder_name_encrypted' => null,
        ]);
        $sql = (string) file_get_contents(self::BASE_PATH . '/database/migrations/132_certificate_certified_snapshot.sql');
        $updates = array_values(array_filter(
            MigrationRunner::split($sql),
            static fn (string $statement): bool => stripos(ltrim($statement), 'UPDATE') === 0,
        ));
        $this->assertCount(1, $updates);

        $this->db->run($updates[0]); // DML only: the ALTER statements are already applied

        $row = (array) $this->db->fetchOne('SELECT * FROM certificates WHERE id = ?', [$certificate['id']]);
        $profileName = (string) $this->db->fetchValue('SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?', [$s['tenant']['profile_id']]);
        $this->assertSame($profileName, $row['holder_name_encrypted']);
        $this->assertSame('Harare', $row['certified_city']);
        $this->assertNull($row['certified_unit_label']);
        $this->assertSame('14 King George Road, Avondale', $this->factory->crypto()->decrypt((string) $row['certified_address_encrypted']));
        $this->assertSame('valid', $row['status']);
    }

    public function testDetailedReadsDoNotExposeTheLivePropertyOrProfileColumns(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $row = (array) $this->container()->get(CertificateRepository::class)->findDetailed($certificate['id']);

        foreach (['address_encrypted', 'city', 'unit_label', 'full_name_encrypted'] as $live) {
            $this->assertArrayNotHasKey($live, $row);
        }
        $this->assertArrayHasKey('certified_address_encrypted', $row);
        $this->assertArrayHasKey('holder_name_encrypted', $row);
    }

    /**
     * A certificate issued through the real approval path on a unit tenancy ("Flat 3").
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}
     */
    private function issued(): array
    {
        $s = $this->certs->scenario('tenancy_confirmed', ['occupancy_type' => 'multi']);
        $unitId = \App\Core\Uuid::v4();
        $this->db->insert('units', [
            'id' => $unitId,
            'property_id' => $s['property_id'],
            'label' => 'Flat 3',
            'created_by' => $s['landlord_id'],
        ]);
        $this->db->updateById('tenancies', $s['tenancy_id'], ['unit_id' => $unitId]);
        $s['unit_id'] = $unitId;
        $requestId = $this->certs->request($s, ['status' => 'under_review', 'disclose_address' => 1]);
        $this->actingAs($s['admin_id'])->post('/admin/verification-requests/' . $requestId . '/approve')->assertRedirect();
        $certificate = (array) $this->db->fetchOne('SELECT * FROM certificates WHERE verification_request_id = ?', [$requestId]);
        $this->assertSame('valid', $certificate['status']);
        $name = $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$s['tenant']['profile_id']],
        ));

        return [$s, $certificate, $name];
    }

    /**
     * @param array<string, mixed> $s
     */
    private function changeLiveRecords(array $s): void
    {
        $crypto = $this->factory->crypto();
        $this->db->updateById('properties', (string) $s['property_id'], [
            'address_encrypted' => $crypto->encrypt('99 Changed Street, Suburbia'),
            'city' => 'Bulawayo',
        ]);
        $this->db->updateById('units', (string) $s['unit_id'], ['label' => 'Flat 9']);
        $this->db->updateById('tenant_profiles', (string) $s['tenant']['profile_id'], [
            'full_name_encrypted' => $crypto->encrypt('Changed Holder Name'),
        ]);
    }

    /**
     * The inflated content streams of a dompdf PDF (text is written as UTF-16BE strings).
     */
    private function pdfText(string $file): string
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', (string) file_get_contents($file), $streams);
        $text = '';
        foreach ($streams[1] as $stream) {
            $inflated = @gzuncompress($stream);
            $text .= $inflated === false ? '' : $inflated;
        }
        $this->assertNotSame('', $text, 'No readable content stream in the PDF.');

        return $text;
    }

    private function utf16(string $text): string
    {
        return (string) mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    }
}
