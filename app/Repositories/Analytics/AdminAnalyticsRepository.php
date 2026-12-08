<?php

declare(strict_types=1);

namespace App\Repositories\Analytics;

use App\Core\Database;

/**
 * Platform-wide time series for the platform administrator's dashboard (§5.12 "verification activity
 * report" and "management summary", §5.14). Every method returns counts, shares or durations only:
 * no personal record content leaves this class, apart from the audit feed's actor display names and
 * subject references, which the administrator already sees in the audit log.
 *
 * Every range is bounded by the caller ([from, to) as 'Y-m-d H:i:s' from the database clock) and
 * every value is a bound parameter. verification_records is always read through idx_vrec_outcome
 * (outcome, created_at): listing every outcome turns the date filter into an index range scan that
 * never touches the table rows.
 */
final class AdminAnalyticsRepository
{
    /** Every verification outcome (chk_vrec_outcome), in the order the dashboard stacks them. */
    public const OUTCOMES = [
        'verified_current', 'verified_historical', 'not_verified', 'no_match', 'certificate_expired', 'certificate_revoked',
    ];

    /** Outcomes that answered the check with a verified residence (current or historical). */
    public const VERIFIED = ['verified_current', 'verified_historical'];

    /** Every certificate request status (chk_vr_status), so a date range reads idx_vr_status alone. */
    public const REQUEST_STATUSES = ['requested', 'under_review', 'more_info_requested', 'approved', 'rejected'];

    /** Subject types whose human reference the feed may show: type => [table, column]. */
    private const SUBJECT_REFERENCES = [
        'user' => ['users', 'identifier'],
        'institution' => ['institutions', 'code'],
        'property' => ['properties', 'stand_number'],
        'tenant_profile' => ['tenant_profiles', 'tvms_reference'],
        'tenancy' => ['tenancies', 'reference'],
        'verification_request' => ['verification_requests', 'reference'],
        'certificate' => ['certificates', 'reference'],
    ];

    public function __construct(private readonly Database $db)
    {
    }

    // ------------------------------------------------------------------ institutional checks

    /**
     * Checks per calendar day in [from, to): day ('Y-m-d') => [total, verified].
     *
     * @return array<string, array{total: int, verified: int}>
     */
    public function checksPerDay(string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE(created_at) AS day, COUNT(*) AS total,
                    SUM(CASE WHEN outcome IN (' . Database::placeholders(self::VERIFIED) . ') THEN 1 ELSE 0 END) AS verified
               FROM verification_records
              WHERE outcome IN (' . Database::placeholders(self::OUTCOMES) . ') AND created_at >= ? AND created_at < ?
              GROUP BY DATE(created_at)',
            [...self::VERIFIED, ...self::OUTCOMES, $from, $to],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['day']] = ['total' => (int) $row['total'], 'verified' => (int) $row['verified']];
        }

        return $out;
    }

    /**
     * Checks per week (weeks start on Monday) and outcome in [from, to): list of [week 'Y-m-d', outcome, n].
     *
     * @return list<array{week: string, outcome: string, n: int}>
     */
    public function outcomesPerWeek(string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE_SUB(DATE(created_at), INTERVAL WEEKDAY(created_at) DAY) AS week, outcome, COUNT(*) AS n
               FROM verification_records
              WHERE outcome IN (' . Database::placeholders(self::OUTCOMES) . ') AND created_at >= ? AND created_at < ?
              GROUP BY week, outcome',
            [...self::OUTCOMES, $from, $to],
        );

        return array_map(static fn (array $row): array => [
            'week' => (string) $row['week'],
            'outcome' => (string) $row['outcome'],
            'n' => (int) $row['n'],
        ], $rows);
    }

    /**
     * Checks per institution in [from, to) for the given institutions: institution id => n (institutions
     * with no checks are absent). Read through idx_vrec_institution (institution_id, created_at): an
     * IN list on the first column and a range on the second, so the scan never leaves the index.
     *
     * @param list<string> $institutionIds
     * @return array<string, int>
     */
    public function checksByInstitution(array $institutionIds, string $from, string $to): array
    {
        if ($institutionIds === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT institution_id, COUNT(*) AS n
               FROM verification_records
              WHERE institution_id IN (' . Database::placeholders($institutionIds) . ') AND created_at >= ? AND created_at < ?
              GROUP BY institution_id',
            [...$institutionIds, $from, $to],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['institution_id']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * One institution's checks per week (weeks start on Monday) and outcome in [from, to): list of
     * [week 'Y-m-d', outcome, n]. Read through idx_vrec_institution (institution_id, created_at).
     *
     * @return list<array{week: string, outcome: string, n: int}>
     */
    public function institutionOutcomesPerWeek(string $institutionId, string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE_SUB(DATE(created_at), INTERVAL WEEKDAY(created_at) DAY) AS week, outcome, COUNT(*) AS n
               FROM verification_records
              WHERE institution_id = ? AND created_at >= ? AND created_at < ?
              GROUP BY week, outcome',
            [$institutionId, $from, $to],
        );

        return array_map(static fn (array $row): array => [
            'week' => (string) $row['week'],
            'outcome' => (string) $row['outcome'],
            'n' => (int) $row['n'],
        ], $rows);
    }

    /**
     * Institutions whose verifiers check certificates (access level validity or confirmation, §4.3),
     * active ones only, by name.
     *
     * @return list<array{id: string, name: string, code: string}>
     */
    public function checkingInstitutions(): array
    {
        /** @var list<array{id: string, name: string, code: string}> */
        return $this->db->fetchAll(
            'SELECT id, name, code FROM institutions
              WHERE status = \'active\' AND access_level IN (\'validity\', \'confirmation\')
              ORDER BY name'
        );
    }

    // ------------------------------------------------------------------ certificates

    /**
     * Certificates issued per calendar month in [from, to): 'Y-m' => n.
     *
     * @return array<string, int>
     */
    public function certificatesIssuedPerMonth(string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE_FORMAT(issued_at, \'%Y-%m\') AS month, COUNT(*) AS n
               FROM certificates WHERE issued_at >= ? AND issued_at < ?
              GROUP BY DATE_FORMAT(issued_at, \'%Y-%m\')',
            [$from, $to],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['month']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * Certificate requests submitted per calendar month in [from, to): 'Y-m' => n, whatever became of
     * them. Read through idx_vr_status (status, created_at): listing every status (chk_vr_status) turns
     * the date filter into an index range scan that never touches the table rows.
     *
     * @return array<string, int>
     */
    public function requestsSubmittedPerMonth(string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE_FORMAT(created_at, \'%Y-%m\') AS month, COUNT(*) AS n
               FROM verification_requests
              WHERE status IN (' . Database::placeholders(self::REQUEST_STATUSES) . ') AND created_at >= ? AND created_at < ?
              GROUP BY DATE_FORMAT(created_at, \'%Y-%m\')',
            [...self::REQUEST_STATUSES, $from, $to],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['month']] = (int) $row['n'];
        }

        return $out;
    }

    /**
     * How many certificates were in force at each moment: issued by then, not yet expired and not
     * revoked by then (the live status "valid" of CertificateRepository at that moment).
     *
     * @param list<string> $moments 'Y-m-d H:i:s'
     * @return list<int> one count per moment, in the same order
     */
    public function certificatesInForceAt(array $moments): array
    {
        if ($moments === []) {
            return [];
        }
        $columns = [];
        $params = [];
        foreach (array_values($moments) as $i => $moment) {
            $columns[] = 'SUM(CASE WHEN issued_at <= ? AND expires_at > ? AND (revoked_at IS NULL OR revoked_at > ?) THEN 1 ELSE 0 END) AS m' . $i;
            array_push($params, $moment, $moment, $moment);
        }
        $params[] = min($moments);
        $row = $this->db->fetchOne('SELECT ' . implode(', ', $columns) . ' FROM certificates WHERE expires_at > ?', $params) ?? [];

        return array_map(static fn (int $i): int => (int) ($row['m' . $i] ?? 0), array_keys(array_values($moments)));
    }

    /**
     * Certificates in force now and how many of them expire on or before $until.
     *
     * @return array{valid: int, expiring: int}
     */
    public function certificatesExpiring(string $now, string $until): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS valid, SUM(CASE WHEN expires_at <= ? THEN 1 ELSE 0 END) AS expiring
               FROM certificates WHERE status = \'valid\' AND expires_at > ?',
            [$until, $now],
        );

        return ['valid' => (int) ($row['valid'] ?? 0), 'expiring' => (int) ($row['expiring'] ?? 0)];
    }

    // ------------------------------------------------------------------ turnaround

    /**
     * Hours from entering the identity queue (email confirmed, or registered when there was nothing
     * to confirm) to the identity check, for every check made in [from, to).
     *
     * @return list<float>
     */
    public function identityCheckHours(string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT TIMESTAMPDIFF(MINUTE, GREATEST(p.created_at, COALESCE(u.email_verified_at, p.created_at)), p.identity_checked_at) AS minutes
               FROM tenant_profiles p JOIN users u ON u.id = p.user_id
              WHERE p.identity_checked_at >= ? AND p.identity_checked_at < ?',
            [$from, $to],
        );

        return array_map(static fn (array $row): float => max(0, (int) $row['minutes']) / 60, $rows);
    }

    /**
     * Hours from submission to the final decision (approved or rejected) for every certificate request
     * decided in [from, to).
     *
     * @return list<float>
     */
    public function certificateDecisionHours(string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT TIMESTAMPDIFF(MINUTE, created_at, decided_at) AS minutes
               FROM verification_requests
              WHERE status IN (\'approved\', \'rejected\') AND decided_at >= ? AND decided_at < ?',
            [$from, $to],
        );

        return array_map(static fn (array $row): float => max(0, (int) $row['minutes']) / 60, $rows);
    }

    /**
     * Identity checks still waiting that entered the queue before $before (the queue the dashboard
     * counts: pending profiles, apart from registrations whose email is not yet confirmed), and when
     * the oldest of them entered it. Entering the queue is measured as identityCheckHours() does, so a
     * waiting check and a decided one are timed from the same moment.
     *
     * @return array{count: int, oldest: string|null}
     */
    public function identityChecksWaitingSince(string $before): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n, MIN(q.entered) AS oldest
               FROM (SELECT GREATEST(p.created_at, COALESCE(u.email_verified_at, p.created_at)) AS entered
                       FROM tenant_profiles p JOIN users u ON u.id = p.user_id
                      WHERE p.trust_tier = \'pending\' AND NOT (u.status = \'pending\' AND u.email_verified_at IS NULL)) q
              WHERE q.entered < ?',
            [$before],
        );

        return ['count' => (int) ($row['n'] ?? 0), 'oldest' => isset($row['oldest']) ? (string) $row['oldest'] : null];
    }

    /**
     * Certificate requests still waiting for the administrator (requested or under review, as the
     * dashboard queue counts them) that were submitted before $before, and the oldest submission.
     *
     * @return array{count: int, oldest: string|null}
     */
    public function certificateRequestsWaitingSince(string $before): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n, MIN(created_at) AS oldest
               FROM verification_requests
              WHERE status IN (\'requested\', \'under_review\') AND created_at < ?',
            [$before],
        );

        return ['count' => (int) ($row['n'] ?? 0), 'oldest' => isset($row['oldest']) ? (string) $row['oldest'] : null];
    }

    // ------------------------------------------------------------------ tenancies

    /**
     * Current tenancies: active or disputed and already started (the one definition of current
     * residence, docs/architecture-and-domain-rules.md "Domain rules"), and how many of them are disputed.
     *
     * @return array{current: int, disputed: int}
     */
    public function currentTenancies(): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS current, SUM(CASE WHEN status = \'disputed\' THEN 1 ELSE 0 END) AS disputed
               FROM tenancies WHERE status IN (\'active\', \'disputed\') AND start_date <= CURDATE()'
        );

        return ['current' => (int) ($row['current'] ?? 0), 'disputed' => (int) ($row['disputed'] ?? 0)];
    }

    // ------------------------------------------------------------------ platform events

    /**
     * The newest platform events since $since, read from the records themselves (so the feed is
     * complete even for records created before the audit log existed): registrations, identity checks
     * and changes, certificate requests, decisions, issues and revocations, properties registered and
     * decided, institutions onboarded and ratings disputed. Each kind contributes at most $perKind rows
     * (newest first); the union is cut to $limit, newest first.
     *
     * Each row: kind (a dotted code), at ('Y-m-d H:i:s'), ref (the record's human reference), actor (the
     * display name of the staff member who acted, null for a tenant's own action or when unknown).
     *
     * @return list<array{kind: string, at: string, ref: string, actor: string|null}>
     */
    public function recentPlatformEvents(string $since, int $perKind, int $limit): array
    {
        $perKind = max(1, $perKind);
        // Every branch is a constant fragment with the same two parameters: since, per-kind limit.
        $branches = [
            'SELECT \'tenant.register\' AS kind, p.created_at AS at, p.tvms_reference AS ref, NULL AS actor
               FROM tenant_profiles p WHERE p.created_at >= ? ORDER BY p.created_at DESC LIMIT ?',
            'SELECT \'identity.check\', p.identity_checked_at, p.tvms_reference, u.display_name
               FROM tenant_profiles p LEFT JOIN users u ON u.id = p.identity_checked_by
              WHERE p.identity_checked_at >= ? ORDER BY p.identity_checked_at DESC LIMIT ?',
            'SELECT CONCAT(\'identity.change.\', c.status), c.reviewed_at, p.tvms_reference, u.display_name
               FROM identity_change_requests c JOIN tenant_profiles p ON p.id = c.tenant_profile_id
               LEFT JOIN users u ON u.id = c.reviewed_by
              WHERE c.status IN (\'approved\', \'rejected\') AND c.reviewed_at >= ? ORDER BY c.reviewed_at DESC LIMIT ?',
            'SELECT \'verification_request.create\', r.created_at, r.reference, NULL
               FROM verification_requests r WHERE r.created_at >= ? ORDER BY r.created_at DESC LIMIT ?',
            'SELECT \'verification_request.reject\', r.decided_at, r.reference, u.display_name
               FROM verification_requests r LEFT JOIN users u ON u.id = r.decided_by
              WHERE r.status = \'rejected\' AND r.decided_at >= ? ORDER BY r.decided_at DESC LIMIT ?',
            'SELECT \'certificate.issue\', c.issued_at, c.reference, u.display_name
               FROM certificates c LEFT JOIN users u ON u.id = c.issued_by
              WHERE c.issued_at >= ? ORDER BY c.issued_at DESC LIMIT ?',
            'SELECT \'certificate.revoke\', c.revoked_at, c.reference, u.display_name
               FROM certificates c LEFT JOIN users u ON u.id = c.revoked_by
              WHERE c.revoked_at >= ? ORDER BY c.revoked_at DESC LIMIT ?',
            'SELECT \'property.create\', pr.created_at, pr.stand_number, u.display_name
               FROM properties pr LEFT JOIN users u ON u.id = pr.created_by
              WHERE pr.created_at >= ? ORDER BY pr.created_at DESC LIMIT ?',
            'SELECT CONCAT(\'property.\', pr.endorsement_status), pr.endorsed_at, pr.stand_number, u.display_name
               FROM properties pr LEFT JOIN users u ON u.id = pr.endorsed_by
              WHERE pr.endorsement_status IN (\'endorsed\', \'rejected\') AND pr.endorsed_at >= ?
              ORDER BY pr.endorsed_at DESC LIMIT ?',
            'SELECT \'institution.create\', i.created_at, i.name, u.display_name
               FROM institutions i LEFT JOIN users u ON u.id = i.created_by
              WHERE i.created_at >= ? ORDER BY i.created_at DESC LIMIT ?',
            'SELECT \'rating.dispute\', r.disputed_at, t.reference, NULL
               FROM ratings r JOIN tenancies t ON t.id = r.tenancy_id
              WHERE r.disputed_at >= ? ORDER BY r.disputed_at DESC LIMIT ?',
        ];
        $params = array_merge(...array_fill(0, count($branches), [$since, $perKind]));
        $params[] = max(1, $limit);

        $rows = $this->db->fetchAll(
            'SELECT kind, at, ref, actor FROM ((' . implode(') UNION ALL (', $branches) . ')) e
              ORDER BY at DESC, kind
              LIMIT ?',
            $params,
        );

        return array_map(static fn (array $row): array => [
            'kind' => (string) $row['kind'],
            'at' => substr((string) $row['at'], 0, 19),
            'ref' => (string) $row['ref'],
            'actor' => $row['actor'] !== null ? (string) $row['actor'] : null,
        ], $rows);
    }

    // ------------------------------------------------------------------ audit feed

    /**
     * The newest audit entries of the given kinds since $since: actions recorded with outcome success,
     * actions recorded as refused (denied) and actions recorded as failed. Newest first.
     *
     * @param list<string> $succeeded
     * @param list<string> $denied
     * @param list<string> $failed
     * @return list<array<string, mixed>>
     */
    public function recentAuditEvents(array $succeeded, array $denied, array $failed, string $since, int $limit): array
    {
        $clauses = [];
        $params = [$since];
        foreach (['success' => $succeeded, 'denied' => $denied, 'failed' => $failed] as $outcome => $actions) {
            if ($actions !== []) {
                $clauses[] = '(a.action IN (' . Database::placeholders($actions) . ') AND a.outcome = ?)';
                array_push($params, ...$actions);
                $params[] = $outcome;
            }
        }
        if ($clauses === []) {
            return [];
        }
        $params[] = max(1, $limit);

        return $this->db->fetchAll(
            'SELECT a.action, a.outcome, a.actor_role, a.subject_type, a.subject_id, a.created_at,
                    u.display_name AS actor_name, i.name AS institution_name
               FROM audit_logs a
               LEFT JOIN users u ON u.id = a.actor_user_id
               LEFT JOIN institutions i ON i.id = a.actor_institution_id
              WHERE a.created_at >= ? AND (' . implode(' OR ', $clauses) . ')
              ORDER BY a.created_at DESC
              LIMIT ?',
            $params,
        );
    }

    /**
     * Human references of audit subjects, keyed "type|id" (types outside the allow-list are skipped).
     *
     * @param list<array{type: string, id: string}> $subjects
     * @return array<string, string>
     */
    public function subjectReferences(array $subjects): array
    {
        $byType = [];
        foreach ($subjects as $subject) {
            if (isset(self::SUBJECT_REFERENCES[$subject['type']])) {
                $byType[$subject['type']][$subject['id']] = true;
            }
        }
        $out = [];
        foreach ($byType as $type => $ids) {
            [$table, $column] = self::SUBJECT_REFERENCES[$type];
            $idList = array_map('strval', array_keys($ids));
            // $table and $column come from the SUBJECT_REFERENCES constant, never from input.
            $rows = $this->db->fetchAll(
                'SELECT id, `' . $column . '` AS ref FROM `' . $table . '` WHERE id IN (' . Database::placeholders($idList) . ')',
                $idList,
            );
            foreach ($rows as $row) {
                $out[$type . '|' . (string) $row['id']] = (string) $row['ref'];
            }
        }

        return $out;
    }

    /**
     * Tenancy references of ratings, and profile references of identity change requests, keyed
     * "rating|id" / "identity_change_request|id" (the feed names what a rating or change was about).
     *
     * @param list<string> $ratingIds
     * @param list<string> $changeIds
     * @return array<string, string>
     */
    public function linkedReferences(array $ratingIds, array $changeIds): array
    {
        $out = [];
        if ($ratingIds !== []) {
            $rows = $this->db->fetchAll(
                'SELECT r.id, t.reference AS ref FROM ratings r JOIN tenancies t ON t.id = r.tenancy_id
                  WHERE r.id IN (' . Database::placeholders($ratingIds) . ')',
                $ratingIds,
            );
            foreach ($rows as $row) {
                $out['rating|' . (string) $row['id']] = (string) $row['ref'];
            }
        }
        if ($changeIds !== []) {
            $rows = $this->db->fetchAll(
                'SELECT c.id, p.tvms_reference AS ref FROM identity_change_requests c
                   JOIN tenant_profiles p ON p.id = c.tenant_profile_id
                  WHERE c.id IN (' . Database::placeholders($changeIds) . ')',
                $changeIds,
            );
            foreach ($rows as $row) {
                $out['identity_change_request|' . (string) $row['id']] = (string) $row['ref'];
            }
        }

        return $out;
    }
}
