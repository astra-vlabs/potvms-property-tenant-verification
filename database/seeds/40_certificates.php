<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Storage;
use App\Core\Uuid;
use App\Services\CertificatePdfBuilder;

/*
 * Certificates demo data (Module D), on top of 00_base and 30_tenancies:
 *   VR-DEMO-0001  Tendai's older request on TN-DEMO-0001, rejected (unreadable ID copy)
 *   VR-DEMO-0002  Tendai's request on TN-DEMO-0001, approved
 *   POR-2026-DEMO01  valid certificate issued for VR-DEMO-0002 (PDF generated; verify URL printed)
 * Idempotent: existing rows are kept and the verify URL is printed again.
 */

return static function (Container $c): void {
    $db = $c->get(Database::class);
    $crypto = $c->get(Crypto::class);
    $hasher = $c->get(Hasher::class);

    $tenancyId = DemoSeed::idBy($db, 'tenancies', 'reference', 'TN-DEMO-0001');
    $adminId = DemoSeed::idBy($db, 'users', 'identifier', 'admin@potvms.test');
    $tenantUserId = DemoSeed::idBy($db, 'users', 'identifier', 'tendai@potvms.test');
    if ($tenancyId === null || $adminId === null || $tenantUserId === null) {
        echo "  skipped  40_certificates.php: TN-DEMO-0001 (30_tenancies) is not seeded yet\n";

        return;
    }
    $tenancy = $db->fetchOne(
        'SELECT t.id, t.tenant_profile_id, t.end_date, p.stand_number, p.city, p.address_encrypted, u.label AS unit_label,
                tp.full_name_encrypted
           FROM tenancies t
           JOIN properties p ON p.id = t.property_id
           LEFT JOIN units u ON u.id = t.unit_id
           JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id
          WHERE t.id = ?',
        [$tenancyId],
    );
    if ($tenancy === null) {
        echo "  skipped  40_certificates.php: TN-DEMO-0001 has no tenant yet\n";

        return;
    }
    $profileId = (string) $tenancy['tenant_profile_id'];

    $request = static function (
        string $reference,
        string $status,
        string $createdAt,
        ?string $decisionReason,
        bool $disclose
    ) use (
        $db,
        $tenancyId,
        $profileId,
        $tenantUserId,
        $adminId,
    ): string {
        $existing = $db->fetchValue('SELECT id FROM verification_requests WHERE reference = ?', [$reference]);
        if ($existing !== null) {
            return (string) $existing;
        }
        $id = Uuid::v4();
        $db->insert('verification_requests', [
            'id' => $id,
            'reference' => $reference,
            'tenancy_id' => $tenancyId,
            'tenant_profile_id' => $profileId,
            'requested_by' => $tenantUserId,
            'disclose_address' => $disclose ? 1 : 0,
            'tenant_note' => $status === 'rejected' ? 'Needed for my CBZ account opening.' : 'For bank KYC and my ZIMRA records.',
            'status' => $status,
            'decided_by' => $adminId,
            'decided_at' => date('Y-m-d H:i:s', (int) strtotime($createdAt . ' +1 day')),
            'decision_reason' => $decisionReason,
            'created_at' => date('Y-m-d H:i:s', (int) strtotime($createdAt)),
        ]);

        return $id;
    };

    $request('VR-DEMO-0001', 'rejected', '-40 days', 'The uploaded ID copy was unreadable. Please upload a clearer scan and request again.', true);
    $approvedId = $request('VR-DEMO-0002', 'approved', '-6 days', null, true);

    $certificate = $db->fetchOne('SELECT id, token_encrypted FROM certificates WHERE reference = ?', ['POR-2026-DEMO01']);
    if ($certificate === null) {
        $token = Hasher::randomToken(32);
        $issuedAt = new DateTimeImmutable('-5 days');
        $expiresAt = $issuedAt->modify('+90 days');
        if ($tenancy['end_date'] !== null) {
            $tenancyEnd = new DateTimeImmutable($tenancy['end_date'] . ' 23:59:59');
            $expiresAt = $tenancyEnd < $expiresAt ? $tenancyEnd : $expiresAt;
        }
        $certificateId = Uuid::v4();
        $db->insert('certificates', [
            'id' => $certificateId,
            'reference' => 'POR-2026-DEMO01',
            'verification_request_id' => $approvedId,
            'tenancy_id' => $tenancyId,
            'tenant_profile_id' => $profileId,
            'token_encrypted' => $crypto->encrypt($token),
            'token_hash' => $hasher->lookup($token, Hasher::KIND_TOKEN),
            'disclose_address' => 1,
            'certified_address_encrypted' => (string) $tenancy['address_encrypted'],
            'certified_city' => (string) $tenancy['city'],
            'certified_unit_label' => $tenancy['unit_label'],
            'holder_name_encrypted' => (string) $tenancy['full_name_encrypted'],
            'issued_by' => $adminId,
            'issued_at' => $issuedAt->format('Y-m-d H:i:s'),
            'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
            'status' => 'valid',
        ]);

        $address = ($tenancy['unit_label'] !== null ? $tenancy['unit_label'] . ', ' : '') . $crypto->decrypt((string) $tenancy['address_encrypted']);
        $pdf = $c->get(CertificatePdfBuilder::class)->render([
            'reference' => 'POR-2026-DEMO01',
            'holder_name' => $crypto->decrypt((string) $tenancy['full_name_encrypted']),
            'disclose_address' => true,
            'address' => $address,
            'city' => (string) $tenancy['city'],
            'issued_at' => $issuedAt->format('Y-m-d H:i:s'),
            'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
            'verify_url' => url('/verify/' . $token),
        ]);
        $path = 'certificates/' . $issuedAt->format('Y') . '/POR-2026-DEMO01.pdf';
        $c->get(Storage::class)->put($path, $pdf);
        $db->run('UPDATE certificates SET pdf_path = ?, pdf_sha256 = ? WHERE id = ?', [$path, hash('sha256', $pdf), $certificateId]);
    } else {
        $token = $crypto->decrypt((string) $certificate['token_encrypted']);
    }

    echo '  POR-2026-DEMO01 public verify URL: ' . url('/verify/' . $token) . "\n";
};
