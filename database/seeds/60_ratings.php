<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Database;
use App\Core\Storage;
use App\Core\Uuid;

/*
 * Module F demo data (§5.10 ratings, §5.11 documents), on top of 00_base, 20_properties and
 * 30_tenancies:
 *   - Kopje Property Managers' rating of TN-DEMO-0003 (Tendai Moyo, Flat 1 Belvedere, ended):
 *     rent 4, care 4, lease 5, comment "Paid on time; left the flat clean." approved by the admin.
 *   - A sample lease agreement PDF on TN-DEMO-0001 (uploaded by landlord@kopje.test) and a
 *     sample national ID scan PDF on Tendai's profile (uploaded by Tendai), both marked SAMPLE.
 * TN-DEMO-0001 stays unrated so the landlord can demonstrate rating it.
 * Idempotent: existing rows are skipped. Skips quietly if earlier seeds are missing.
 */

return static function (Container $c): void {
    $db = $c->get(Database::class);

    $kopje = DemoSeed::idBy($db, 'institutions', 'code', 'KOPJE');
    $landlord = DemoSeed::idBy($db, 'users', 'identifier', 'landlord@kopje.test');
    $admin = DemoSeed::idBy($db, 'users', 'identifier', 'admin@potvms.test');
    $tendaiUser = DemoSeed::idBy($db, 'users', 'identifier', 'tendai@potvms.test');
    $tendai = DemoSeed::idBy($db, 'tenant_profiles', 'tvms_reference', 'TV-TEND-AI01');
    $ended = DemoSeed::idBy($db, 'tenancies', 'reference', 'TN-DEMO-0003');
    $active = DemoSeed::idBy($db, 'tenancies', 'reference', 'TN-DEMO-0001');
    if (in_array(null, [$kopje, $landlord, $admin, $tendaiUser, $tendai, $ended, $active], true)) {
        echo "  skipped  60_ratings.php (base users or 30_tenancies not seeded yet)\n";

        return;
    }

    // --- Rating of the ended tenancy TN-DEMO-0003 -------------------------------------------
    $exists = $db->fetchValue('SELECT 1 FROM ratings WHERE tenancy_id = ? AND landlord_institution_id = ?', [$ended, $kopje]);
    if ($exists === null) {
        $db->insert('ratings', [
            'id' => Uuid::v4(),
            'tenancy_id' => $ended,
            'landlord_institution_id' => $kopje,
            'tenant_profile_id' => $tendai,
            'rated_by' => $landlord,
            'rent_payment' => 4,
            'property_care' => 4,
            'lease_compliance' => 5,
            'comment' => 'Paid on time; left the flat clean.',
            'comment_status' => 'approved',
            'moderated_by' => $admin,
            'moderated_at' => '2025-06-06 10:15:00',
            'created_at' => '2025-06-04 16:40:00',
        ]);
        echo "  rating   Kopje Property Managers → TN-DEMO-0003 (4/4/5, comment approved)\n";
    }

    // --- Sample documents -------------------------------------------------------------------
    $pdf = static function (string $title, array $lines): string {
        $escape = static fn (string $s): string => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
        $stream = 'BT /F1 18 Tf 72 740 Td (' . $escape($title) . ") Tj ET\n";
        $y = 708;
        foreach ($lines as $line) {
            $stream .= 'BT /F1 11 Tf 72 ' . $y . ' Td (' . $escape($line) . ") Tj ET\n";
            $y -= 18;
        }
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream',
        ];
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($out);
            $out .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        return $out . 'trailer' . "\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    };

    $storage = $c->get(Storage::class);
    $document = static function (
        string $ownerType,
        string $ownerId,
        string $type,
        string $name,
        string $by,
        string $contents,
    ) use (
        $db,
        $storage,
    ): bool {
        $existing = $db->fetchValue(
            'SELECT 1 FROM documents WHERE owner_type = ? AND owner_id = ? AND document_type = ?',
            [$ownerType, $ownerId, $type],
        );
        if ($existing !== null) {
            return false;
        }
        $id = Uuid::v4();
        $relative = 'documents/' . date('Y') . '/' . date('m') . '/' . $id . '.pdf';
        $storage->put($relative, $contents);
        $db->insert('documents', [
            'id' => $id,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'document_type' => $type,
            'original_name' => $name,
            'storage_path' => $relative,
            'mime_type' => 'application/pdf',
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'uploaded_by' => $by,
        ]);

        return true;
    };

    $lease = $pdf('SAMPLE - Lease agreement TN-DEMO-0001', [
        'Demo data for the POTVMS prototype. Not a real lease.',
        'Landlord: Kopje Property Managers (managing agent)',
        'Tenant: Tendai Moyo (TV-TEND-AI01)',
        'Property: STAND 4521 AVONDALE, 14 King George Road, Avondale, Harare',
        'Term: from 1 June 2025, open-ended, one calendar month notice',
    ]);
    if ($document('tenancy', $active, 'lease_agreement', 'Lease agreement TN-DEMO-0001.pdf', $landlord, $lease)) {
        echo "  document lease agreement on TN-DEMO-0001\n";
    }

    $idScan = $pdf('SAMPLE - National ID copy', [
        'Demo data for the POTVMS prototype. Not a real identity document.',
        'Holder: Tendai Moyo (TV-TEND-AI01)',
    ]);
    if ($document('tenant_profile', $tendai, 'national_id', 'National ID - Tendai Moyo.pdf', $tendaiUser, $idScan)) {
        echo "  document national ID copy on TV-TEND-AI01\n";
    }

    // --- Dates: the samples read as history, not as the day of the seed run -----------------
    // Tendai's ID copy was uploaded the day before the identity check it was reviewed for (never
    // before the profile existed), and the lease was attached when TN-DEMO-0001 was recorded. A row
    // only ever moves backwards to its fixed date, so a re-run changes nothing.
    $moved = $db->run(
        'UPDATE documents d
           JOIN tenant_profiles tp ON tp.id = d.owner_id
            SET d.created_at = GREATEST(tp.created_at, DATE_SUB(tp.identity_checked_at, INTERVAL 1 DAY))
          WHERE d.owner_type = ? AND d.owner_id = ? AND d.document_type = ?
            AND tp.identity_checked_at IS NOT NULL
            AND d.created_at > GREATEST(tp.created_at, DATE_SUB(tp.identity_checked_at, INTERVAL 1 DAY))',
        ['tenant_profile', $tendai, 'national_id'],
    )->rowCount();
    $moved += $db->run(
        'UPDATE documents d
           JOIN tenancies t ON t.id = d.owner_id
            SET d.created_at = DATE_ADD(t.created_at, INTERVAL 6 MINUTE)
          WHERE d.owner_type = ? AND d.owner_id = ? AND d.document_type = ?
            AND d.created_at > DATE_ADD(t.created_at, INTERVAL 6 MINUTE)',
        ['tenancy', $active, 'lease_agreement'],
    )->rowCount();
    if ($moved > 0) {
        echo "  dated    the sample ID copy and lease to their history ({$moved} moved back)\n";
    }
};
