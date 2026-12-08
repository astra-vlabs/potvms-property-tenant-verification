<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Uuid;

/*
 * Reports demo data (Module G), on top of 00_base and 40_certificates: a fortnight of
 * institutional verification records against POR-2026-DEMO01 so the institution, oversight
 * and management reports have realistic counts (references VF-DEMO-R001 … VF-DEMO-R008).
 *
 * Audit entries are deliberately NOT seeded: the audit log must only ever contain events
 * that really happened, so it fills up as the demo is used.
 * Idempotent: rows are matched by reference and never duplicated.
 */

return static function (Container $c): void {
    $db = $c->get(Database::class);
    $hasher = $c->get(Hasher::class);

    $certificate = $db->fetchOne(
        'SELECT id, tenant_profile_id FROM certificates WHERE reference = ?',
        ['POR-2026-DEMO01'],
    );
    $verifiers = [
        'CBZ' => DemoSeed::idBy($db, 'users', 'identifier', 'verifier@cbz.test'),
        'ZIMRA' => DemoSeed::idBy($db, 'users', 'identifier', 'verifier@zimra.test'),
        'PRINCE-EDWARD' => DemoSeed::idBy($db, 'users', 'identifier', 'verifier@school.test'),
    ];
    if ($certificate === null || in_array(null, $verifiers, true)) {
        echo "  skipped  70_reports.php: POR-2026-DEMO01 (40_certificates) or the base verifiers are not seeded yet\n";

        return;
    }

    // [reference, institution, purpose, lookup type, outcome, matched certificate?, days ago]
    $records = [
        ['VF-DEMO-R001', 'CBZ', 'kyc', 'certificate_reference', 'verified_current', true, 4],
        ['VF-DEMO-R002', 'CBZ', 'kyc', 'consent', 'verified_current', true, 4],
        ['VF-DEMO-R003', 'CBZ', 'kyc', 'certificate_reference', 'no_match', false, 3],
        ['VF-DEMO-R004', 'ZIMRA', 'tax_compliance', 'certificate_reference', 'verified_current', true, 3],
        ['VF-DEMO-R005', 'ZIMRA', 'tax_compliance', 'consent', 'not_verified', true, 2],
        ['VF-DEMO-R006', 'PRINCE-EDWARD', 'school_enrolment', 'qr_token', 'verified_current', true, 2],
        ['VF-DEMO-R007', 'PRINCE-EDWARD', 'school_enrolment', 'certificate_reference', 'no_match', false, 1],
        ['VF-DEMO-R008', 'CBZ', 'kyc', 'qr_token', 'verified_current', true, 0],
    ];

    $added = 0;
    foreach ($records as [$reference, $code, $purpose, $lookup, $outcome, $matched, $daysAgo]) {
        if ($db->fetchValue('SELECT 1 FROM verification_records WHERE reference = ?', [$reference]) !== null) {
            continue;
        }
        $db->insert('verification_records', [
            'id' => Uuid::v4(),
            'reference' => $reference,
            'certificate_id' => $matched ? (string) $certificate['id'] : null,
            'tenant_profile_id' => $matched && $lookup === 'consent' ? (string) $certificate['tenant_profile_id'] : null,
            'requester_user_id' => (string) $verifiers[$code],
            'institution_id' => (string) DemoSeed::idBy($db, 'institutions', 'code', $code),
            'purpose_code' => $purpose,
            'lookup_type' => $lookup,
            'query_digest' => $hasher->digest(['demo' => $reference]),
            'outcome' => $outcome,
            // Never future-dated: before 10:15 the "today" record is stamped five minutes ago.
            'created_at' => date('Y-m-d H:i:s', min((int) strtotime("-{$daysAgo} days 10:15"), time() - 300)),
        ]);
        $added++;
    }

    echo "  verification records for reports: {$added} added (" . count($records) . " in the demo set)\n";
};
