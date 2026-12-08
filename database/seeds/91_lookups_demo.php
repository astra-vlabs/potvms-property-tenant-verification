<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Uuid;
use App\Repositories\InvestigativeSubjectDataRepository;
use App\Services\Audit;

require_once __DIR__ . '/DemoSeed.php';

/*
 * Stakeholder lookups demo (new-upgrade/LOOKUPS-PLAN.md; test-acc.md "Lookups"), on top of every earlier seed:
 *
 *  1. Two consent codes for Tendai's valid certificate POR-2026-DEMO01, valid for 30 days from the seed run:
 *       TNDA-HSTY   scope history: opens the customer lookup at /institution/lookup (verifier@cbz.test)
 *       TNDA-CRNT   scope current: the customer lookup refuses it exactly like a wrong code
 *     Each works once; re-running the seed makes both usable again (demo only).
 *  2. IA-2026-DEMO05: an APPROVED investigative request of officer@zrp.test (decided by supervisor@zrp.test) for
 *     Tendai with the full scope, so the officer's case view shows the residence timeline with Tendai's household
 *     at once (the supervisor's own approval needs the two-step code).
 *  3. A few lookup_records (with their audit entries) so the auditor's /audit/lookups has rows on a fresh
 *     database; skipped once any lookup exists.
 *
 * Idempotent. Skips quietly before migration 195.
 */

return static function (Container $c): void {
    $db = $c->get(Database::class);
    if ($db->fetchValue("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'lookup_records'") < 1) {
        echo "  skipped  91_lookups_demo.php (migration 195_stakeholder_lookups not applied)\n";

        return;
    }
    $crypto = $c->get(Crypto::class);
    $hasher = $c->get(Hasher::class);
    $audit = $c->get(Audit::class);
    $now = new DateTimeImmutable();

    // ------------------------------------------------------------------ 1. consent codes
    $certificate = $db->fetchOne('SELECT id, tenant_profile_id FROM certificates WHERE reference = ?', ['POR-2026-DEMO01']);
    if ($certificate !== null) {
        foreach (['TNDA-HSTY' => 'history', 'TNDA-CRNT' => 'current'] as $code => $scope) {
            $hash = $hasher->lookup($code, Hasher::KIND_TOKEN);
            $expires = $now->modify('+30 days')->format('Y-m-d H:i:s');
            $id = $db->fetchValue('SELECT id FROM consent_tokens WHERE token_hash = ?', [$hash]);
            if ($id === null) {
                $db->insert('consent_tokens', [
                    'id' => Uuid::v4(),
                    'tenant_profile_id' => (string) $certificate['tenant_profile_id'],
                    'certificate_id' => (string) $certificate['id'],
                    'token_hash' => $hash,
                    'institution_id' => null,
                    'scope' => $scope,
                    'expires_at' => $expires,
                    'max_uses' => 1,
                ]);
            } else {
                $db->run(
                    'UPDATE consent_tokens SET used_count = 0, revoked_at = NULL, expires_at = ?, scope = ? WHERE id = ?',
                    [$expires, $scope, (string) $id],
                );
            }
        }
    } else {
        echo "  note     91_lookups_demo.php: POR-2026-DEMO01 not found, no consent codes seeded\n";
    }

    // ------------------------------------------------------------------ 2. IA-2026-DEMO05 (approved, full scope)
    $zrp = DemoSeed::idBy($db, 'institutions', 'code', 'ZRP-HRE');
    $officer = DemoSeed::idBy($db, 'users', 'identifier', 'officer@zrp.test');
    $supervisor = DemoSeed::idBy($db, 'users', 'identifier', 'supervisor@zrp.test');
    $exists = $db->fetchValue('SELECT 1 FROM investigative_access_requests WHERE reference = ?', ['IA-2026-DEMO05']) !== null;
    if ($zrp !== null && $officer !== null && $supervisor !== null && !$exists) {
        $id = Uuid::v4();
        $docket = 'CR 789/09/2026';
        $scope = 'identity_summary,current_residence,tenancy_history';
        $expires = $now->modify('+21 days')->format('Y-m-d H:i:00');
        $db->insert('investigative_access_requests', [
            'id' => $id,
            'reference' => 'IA-2026-DEMO05',
            'officer_user_id' => $officer,
            'institution_id' => $zrp,
            'docket_reference_encrypted' => $crypto->encrypt($docket),
            'docket_reference_hash' => $hasher->lookup($docket, Hasher::KIND_DOCKET),
            'lawful_purpose_encrypted' => $crypto->encrypt(
                'Establish where a fraud suspect has lived since 2023 to trace accounts opened at each address (docket CR 789/09/2026).'
            ),
            'authorisation_basis_encrypted' => $crypto->encrypt(
                'Criminal Procedure and Evidence Act [Chapter 9:07], s.49; magistrate warrant W-2026-208'
            ),
            'requested_scope' => $scope,
            'approved_scope' => $scope,
            'requested_expires_at' => $expires,
            'expires_at' => $expires,
            'status' => 'approved',
            'decided_by' => $supervisor,
            'decided_at' => $now->format('Y-m-d H:i:s'),
            'decision_reason_encrypted' => $crypto->encrypt('Approved in full: the residence timeline is needed to trace the accounts.'),
        ]);
        $hash = $hasher->lookup('63-123456 A 42', Hasher::KIND_NATIONAL_ID);
        $db->insert('investigative_access_subjects', [
            'id' => Uuid::v4(),
            'request_id' => $id,
            'tenant_profile_id' => $c->get(InvestigativeSubjectDataRepository::class)->profileIdByNationalIdHash($hash),
            'subject_national_id_hash' => $hash,
            'subject_identifier_encrypted' => $crypto->encrypt(Hasher::normalise('63-123456 A 42', Hasher::KIND_NATIONAL_ID)),
            'subject_label_encrypted' => $crypto->encrypt('Person of interest (person lookup)'),
            'status' => 'approved',
            'added_by' => $officer,
            'decided_by' => $supervisor,
            'decided_at' => $now->format('Y-m-d H:i:s'),
        ]);
        $audit->record(
            'zrp.request.submit',
            'investigative_access_request',
            $id,
            purpose: 'zrp_investigation',
            queryDigest: $hasher->digest(['docket' => Hasher::normalise($docket, Hasher::KIND_DOCKET)]),
            context: ['reference' => 'IA-2026-DEMO05', 'requested_scope' => $scope, 'subject_count' => 1, 'seeded' => true],
            actorUserId: $officer
        );
        $audit->record(
            'zrp.request.decide',
            'investigative_access_request',
            $id,
            purpose: 'zrp_investigation',
            context: ['decision' => 'approved', 'approved_scope' => $scope, 'expires_at' => $expires, 'seeded' => true],
            actorUserId: $supervisor
        );
        $db->insert('lookup_records', [
            'id' => Uuid::v4(),
            'reference' => DemoSeed::stableReference('LK', 'zrp-demo05'),
            'lookup_kind' => 'zrp',
            'actor_user_id' => $officer,
            'actor_institution_id' => $zrp,
            'actor_role' => 'institution.officer',
            'gate' => 'supervised_request',
            'search_by' => 'national_id',
            'purpose_code' => 'criminal_investigation',
            'outcome' => 'submitted',
            'query_digest' => $hasher->digest(['by' => 'national_id', 'query' => Hasher::normalise('63-123456 A 42', Hasher::KIND_NATIONAL_ID)]),
            'request_id' => $id,
            'created_at' => $now->modify('-2 hours')->format('Y-m-d H:i:s'),
        ]);
    }

    // ------------------------------------------------------------------ 3. example lookups for the auditor
    if ((int) $db->fetchValue('SELECT COUNT(*) FROM lookup_records WHERE lookup_kind <> ?', ['zrp']) > 0) {
        return;
    }
    $examples = [
        // [actor, role, kind, gate, by, purpose, outcome, subject digest key, days ago]
        ['landlord@kopje.test', 'landlord', 'landlord', 'business_need', 'reference', 'tenant_vetting', 'success', 'TV-TEND-AI01', 6],
        ['verifier@cbz.test', 'institution.verifier', 'verifier', 'consent_history', 'certificate', 'kyc', 'success', 'POR-2026-DEMO01', 5],
        ['verifier@cbz.test', 'institution.verifier', 'verifier', 'consent_history', 'national_id', 'kyc', 'denied', '08765432B17', 4],
        ['verifier@zimra.test', 'institution.verifier', 'zimra', 'tax_purpose', 'landlord_entity', 'presumptive_rental_tax', 'success', 'KOPJE', 3],
        [
            'council@hararecity.test',
            'institution.endorser',
            'council',
            'jurisdiction',
            'stand_number',
            'endorsement_review',
            'success',
            'STAND 4521 AVONDALE',
            2,
        ],
        ['admin@potvms.test', 'platform_admin', 'admin', 'registry_duty', 'national_id', 'household_review', 'no_match', '11111111A11', 1],
    ];
    foreach ($examples as [$identifier, $role, $kind, $gate, $by, $purpose, $outcome, $key, $days]) {
        $user = $db->fetchOne('SELECT id, institution_id FROM users WHERE identifier = ?', [$identifier]);
        if ($user === null) {
            continue;
        }
        $digest = $hasher->digest(['by' => $by, 'query' => $key]);
        $reference = DemoSeed::stableReference('LK', 'demo-' . $kind . '-' . $outcome);
        $db->insert('lookup_records', [
            'id' => Uuid::v4(),
            'reference' => $reference,
            'lookup_kind' => $kind,
            'actor_user_id' => (string) $user['id'],
            'actor_institution_id' => $user['institution_id'],
            'actor_role' => $role,
            'gate' => $gate,
            'search_by' => $by,
            'purpose_code' => $purpose,
            'outcome' => $outcome,
            'query_digest' => $digest,
            'created_at' => $now->modify('-' . $days . ' days')->format('Y-m-d H:i:s'),
        ]);
        $audit->record(
            'lookup.' . $kind . '.search',
            outcome: ['success' => Audit::OUTCOME_SUCCESS, 'denied' => Audit::OUTCOME_DENIED, 'no_match' => Audit::OUTCOME_NO_MATCH][$outcome],
            purpose: $purpose,
            queryDigest: $digest,
            context: ['lookup_reference' => $reference, 'by' => $by, 'gate' => $gate, 'result' => $outcome, 'seeded' => true],
            actorUserId: (string) $user['id'],
        );
    }
};
