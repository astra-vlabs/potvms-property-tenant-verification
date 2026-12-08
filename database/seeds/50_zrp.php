<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Uuid;
use App\Repositories\InvestigativeSubjectDataRepository;
use App\Services\Audit;

/*
 * ZRP investigative access demo (§5.9, §6.4). Idempotent: each request is keyed by its
 * reference and skipped if it exists. Needs 00_base (ZRP-HRE, its officers and supervisor,
 * Tendai's profile); current-residence data appears once 20_properties and 30_tenancies ran.
 *
 *   IA-2026-DEMO01  officer@zrp.test   pending    docket CR 123/09/2026, subject 63-123456 A 42,
 *                                                  scope current_residence
 *   IA-2026-DEMO02  officer2@zrp.test  approved   by supervisor@zrp.test, scope identity_summary,
 *                                                  current_residence, expires in 14 days; subjects
 *                                                  Tendai Moyo and one person with no POTVMS record
 *   IA-2026-DEMO03  officer@zrp.test   closed     submitted 52 days ago, approved 50 days ago, closed 40
 *                                                  days ago (before its expiry 36 days ago) after the officer
 *                                                  viewed Tendai's current residence; the §5.9 tenant notice
 *                                                  was sent 10 days ago (tendai@potvms.test → Notices;
 *                                                  supervisor → Tenant notices)
 *
 * Every subject row carries its normalised identifier encrypted (subject_identifier_encrypted,
 * migration 010) so key rotation can recompute the hash; rows seeded before that column existed
 * are backfilled here.
 */

return static function (Container $c): void {
    $db = $c->get(Database::class);
    $zrp = DemoSeed::idBy($db, 'institutions', 'code', 'ZRP-HRE');
    $officer = DemoSeed::idBy($db, 'users', 'identifier', 'officer@zrp.test');
    $officer2 = DemoSeed::idBy($db, 'users', 'identifier', 'officer2@zrp.test');
    $supervisor = DemoSeed::idBy($db, 'users', 'identifier', 'supervisor@zrp.test');
    if ($zrp === null || $officer === null || $officer2 === null || $supervisor === null) {
        echo "  skipped  50_zrp.php (run 00_base first)\n";

        return;
    }
    $crypto = $c->get(Crypto::class);
    $hasher = $c->get(Hasher::class);
    $audit = $c->get(Audit::class);
    // Subjects resolve as the ZRP services resolve them: identity-checked profiles on active accounts only.
    $subjects = $c->get(InvestigativeSubjectDataRepository::class);
    $now = new DateTimeImmutable();

    $subject = static function (
        string $requestId,
        string $nationalId,
        ?string $label,
        string $status,
        string $addedBy,
        ?string $decidedBy,
        ?string $decidedAt = null,
    ) use (
        $db,
        $crypto,
        $hasher,
        $subjects,
    ): string {
        $hash = $hasher->lookup($nationalId, Hasher::KIND_NATIONAL_ID);
        $id = Uuid::v4();
        $db->insert('investigative_access_subjects', [
            'id' => $id,
            'request_id' => $requestId,
            'tenant_profile_id' => $subjects->profileIdByNationalIdHash($hash),
            'subject_national_id_hash' => $hash,
            'subject_identifier_encrypted' => $crypto->encrypt(Hasher::normalise($nationalId, Hasher::KIND_NATIONAL_ID)),
            'subject_label_encrypted' => $label === null ? null : $crypto->encrypt($label),
            'status' => $status,
            'added_by' => $addedBy,
            'decided_by' => $decidedBy,
            'decided_at' => $decidedBy === null ? null : ($decidedAt ?? date('Y-m-d H:i:s')),
        ]);

        return $id;
    };

    // Backfill the encrypted identifier of subjects seeded before migration 010 (idempotent).
    foreach (['63-123456 A 42', '59-246810 F 07'] as $nationalId) {
        $db->run(
            'UPDATE investigative_access_subjects SET subject_identifier_encrypted = ?
              WHERE subject_national_id_hash = ? AND subject_identifier_encrypted IS NULL',
            [
                $crypto->encrypt(Hasher::normalise($nationalId, Hasher::KIND_NATIONAL_ID)),
                $hasher->lookup($nationalId, Hasher::KIND_NATIONAL_ID),
            ],
        );
    }

    $exists = static fn (string $reference): bool => $db->fetchValue(
        'SELECT 1 FROM investigative_access_requests WHERE reference = ?',
        [$reference],
    ) !== null;

    if (!$exists('IA-2026-DEMO01')) {
        $id = Uuid::v4();
        $docket = 'CR 123/09/2026';
        $db->insert('investigative_access_requests', [
            'id' => $id,
            'reference' => 'IA-2026-DEMO01',
            'officer_user_id' => $officer,
            'institution_id' => $zrp,
            'docket_reference_encrypted' => $crypto->encrypt($docket),
            'docket_reference_hash' => $hasher->lookup($docket, Hasher::KIND_DOCKET),
            'lawful_purpose_encrypted' => $crypto->encrypt(
                'Locate a suspect in the armed robbery at Avondale shopping centre on 12 September 2026 to execute an arrest warrant.'
            ),
            'authorisation_basis_encrypted' => $crypto->encrypt(
                'Criminal Procedure and Evidence Act [Chapter 9:07], s.50; warrant of arrest W-2026-114'
            ),
            'requested_scope' => 'current_residence',
            'requested_expires_at' => $now->modify('+14 days')->format('Y-m-d H:i:00'),
            'status' => 'pending',
        ]);
        $subject($id, '63-123456 A 42', 'Suspect (armed robbery)', 'pending', $officer, null);
        $audit->record(
            'zrp.request.submit',
            'investigative_access_request',
            $id,
            purpose: 'zrp_investigation',
            queryDigest: $hasher->digest(['docket' => Hasher::normalise($docket, Hasher::KIND_DOCKET)]),
            context: [
                'reference' => 'IA-2026-DEMO01',
                'requested_scope' => 'current_residence',
                'subject_count' => 1,
                'seeded' => true,
            ],
            actorUserId: $officer,
        );
    }

    if (!$exists('IA-2026-DEMO02')) {
        $id = Uuid::v4();
        $docket = 'CR 456/09/2026';
        $expires = $now->modify('+14 days')->format('Y-m-d H:i:00');
        $db->insert('investigative_access_requests', [
            'id' => $id,
            'reference' => 'IA-2026-DEMO02',
            'officer_user_id' => $officer2,
            'institution_id' => $zrp,
            'docket_reference_encrypted' => $crypto->encrypt($docket),
            'docket_reference_hash' => $hasher->lookup($docket, Hasher::KIND_DOCKET),
            'lawful_purpose_encrypted' => $crypto->encrypt(
                'Trace a key witness to a hit-and-run on Samora Machel Avenue on 3 September 2026 so a statement can be recorded.'
            ),
            'authorisation_basis_encrypted' => $crypto->encrypt('Police Act [Chapter 11:10], s.13; docket opened at ZRP Harare Central'),
            'requested_scope' => 'identity_summary,current_residence,tenancy_history',
            'approved_scope' => 'identity_summary,current_residence',
            'requested_expires_at' => $expires,
            'expires_at' => $expires,
            'status' => 'approved',
            'decided_by' => $supervisor,
            'decided_at' => $now->format('Y-m-d H:i:s'),
            'decision_reason_encrypted' => $crypto->encrypt('Approved without tenancy history: current address is enough to take the statement.'),
        ]);
        $subject($id, '63-123456 A 42', 'Witness (driver)', 'approved', $officer2, $supervisor);
        $subject($id, '59-246810 F 07', 'Passenger (unregistered)', 'approved', $officer2, $supervisor);
        $db->insert('investigative_case_notes', [
            'id' => Uuid::v4(),
            'request_id' => $id,
            'author_user_id' => $officer2,
            'note_encrypted' => $crypto->encrypt('Called at the address; witness at work. Will return in the evening.'),
        ]);
        $audit->record(
            'zrp.request.submit',
            'investigative_access_request',
            $id,
            purpose: 'zrp_investigation',
            queryDigest: $hasher->digest(['docket' => Hasher::normalise($docket, Hasher::KIND_DOCKET)]),
            context: ['reference' => 'IA-2026-DEMO02', 'subject_count' => 2, 'seeded' => true],
            actorUserId: $officer2,
        );
        $audit->record(
            'zrp.request.decide',
            'investigative_access_request',
            $id,
            context: ['decision' => 'approve', 'narrowed' => true, 'approved_scope' => 'identity_summary,current_residence', 'seeded' => true],
            actorUserId: $supervisor,
        );
    }

    $tendai = $subjects->profileIdByNationalIdHash($hasher->lookup('63-123456 A 42', Hasher::KIND_NATIONAL_ID));
    if (!$exists('IA-2026-DEMO03') && $tendai !== null) {
        $id = Uuid::v4();
        $docket = 'CR 789/08/2026';
        $at = static fn (string $modify): string => $now->modify($modify)->format('Y-m-d H:i:00');
        $closedAt = $at('-40 days');
        $decidedAt = $at('-50 days');
        $db->insert('investigative_access_requests', [
            'id' => $id,
            'reference' => 'IA-2026-DEMO03',
            'officer_user_id' => $officer,
            'institution_id' => $zrp,
            'docket_reference_encrypted' => $crypto->encrypt($docket),
            'docket_reference_hash' => $hasher->lookup($docket, Hasher::KIND_DOCKET),
            'lawful_purpose_encrypted' => $crypto->encrypt(
                'Serve a witness summons for the trial of a stock-theft case at Harare Magistrates Court in August 2026.'
            ),
            'authorisation_basis_encrypted' => $crypto->encrypt('Criminal Procedure and Evidence Act [Chapter 9:07], s.229 (witness summons)'),
            'requested_scope' => 'identity_summary,current_residence',
            'approved_scope' => 'identity_summary,current_residence',
            'requested_expires_at' => $at('-36 days'),
            'expires_at' => $at('-36 days'),
            'status' => 'expired',
            'decided_by' => $supervisor,
            'decided_at' => $decidedAt,
            'closed_at' => $closedAt,
            // Submitted two days before the decision: a closed case never looks newer than its own end.
            'created_at' => $at('-52 days'),
            'updated_at' => $closedAt,
        ]);
        $subjectId = $subject($id, '63-123456 A 42', 'Witness (summons)', 'approved', $officer, $supervisor, $decidedAt);
        $noticeId = Uuid::v4();
        $db->insert('investigative_access_notices', [
            'id' => $noticeId,
            'request_id' => $id,
            'subject_id' => $subjectId,
            'tenant_profile_id' => (string) $tendai,
            'status' => 'sent',
            'due_at' => $at('-10 days'),
            'sent_at' => $at('-10 days'),
            'email_status' => 'suppressed',
        ]);
        $trail = [
            ['zrp.request.submit', $officer, ['reference' => 'IA-2026-DEMO03', 'subject_count' => 1]],
            ['zrp.request.decide', $supervisor, [
                'decision' => 'approve',
                'narrowed' => false,
                'approved_scope' => 'identity_summary,current_residence',
            ]],
            ['zrp.access.view', $officer, [
                'subject_id' => $subjectId,
                'tenant_profile_id' => (string) $tendai,
                'scope' => 'identity_summary,current_residence',
                'record_found' => true,
            ]],
            ['zrp.case.close', $officer, ['reference' => 'IA-2026-DEMO03']],
            ['zrp.notice.schedule', $officer, [
                'notice_id' => $noticeId,
                'subject_id' => $subjectId,
                'trigger' => 'close',
                'due_at' => $at('-10 days'),
            ]],
            ['zrp.notice.sent', null, ['notice_id' => $noticeId, 'subject_id' => $subjectId, 'email_status' => 'suppressed']],
        ];
        foreach ($trail as [$action, $actor, $context]) {
            $audit->record(
                $action,
                'investigative_access_request',
                $id,
                purpose: 'zrp_investigation',
                context: $context + ['seeded' => true],
                actorUserId: $actor,
            );
        }
    }

    // Databases seeded before DEMO03 carried its own dates stamped it as submitted at seed time, after it
    // had been decided, expired and closed: move the submission (and its subject's decision) back in
    // line with the decision (idempotent: only rows still out of order change).
    $db->run(
        'UPDATE investigative_access_requests
            SET created_at = DATE_SUB(decided_at, INTERVAL 2 DAY), updated_at = COALESCE(closed_at, decided_at)
          WHERE reference = ? AND decided_at IS NOT NULL AND created_at > decided_at',
        ['IA-2026-DEMO03'],
    );
    $db->run(
        'UPDATE investigative_access_subjects s
           JOIN investigative_access_requests r ON r.id = s.request_id
            SET s.decided_at = r.decided_at
          WHERE r.reference = ? AND s.decided_at IS NOT NULL AND s.decided_at > r.decided_at',
        ['IA-2026-DEMO03'],
    );

    echo "  ZRP demo: IA-2026-DEMO01 pending (officer@zrp.test -> supervisor@zrp.test reviews);"
        . " IA-2026-DEMO02 active case for officer2@zrp.test; IA-2026-DEMO03 closed, tenant notice sent to Tendai\n";
};
