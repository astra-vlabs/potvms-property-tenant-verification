<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * Read-only queries behind the reports, audit-log views, daily statistics and backup
 * verification (FR10 views, FR11, FR12; POTVMS.md §5.12, §5.13, §5.15, §8.5).
 *
 * Aggregate methods return counts only, never personal record content. Date ranges are
 * half-open: `$start` inclusive, `$end` exclusive, both 'Y-m-d H:i:s'. Every value is a
 * bound parameter; the only identifiers ever concatenated into SQL come from the constant
 * whitelists below or are validated by assertIdentifier().
 */
final class ReportRepository
{
    /**
     * Audit subject types that map to a human reference column: type => [table, column].
     * Several aliases are accepted because each module picks its own subject_type code.
     */
    public const SUBJECTS = [
        'user' => ['users', 'identifier'],
        'institution' => ['institutions', 'code'],
        'property' => ['properties', 'stand_number'],
        'unit' => ['units', 'label'],
        'tenant_profile' => ['tenant_profiles', 'tvms_reference'],
        'tenant' => ['tenant_profiles', 'tvms_reference'],
        'tenancy' => ['tenancies', 'reference'],
        'verification_request' => ['verification_requests', 'reference'],
        'certificate' => ['certificates', 'reference'],
        'verification_record' => ['verification_records', 'reference'],
        'verification' => ['verification_records', 'reference'],
        'investigative_access_request' => ['investigative_access_requests', 'reference'],
        'investigative_request' => ['investigative_access_requests', 'reference'],
        'access_request' => ['investigative_access_requests', 'reference'],
        'zrp_request' => ['investigative_access_requests', 'reference'],
    ];

    /** Every controlled verification outcome (§5.7; the chk_vrec_outcome constraint). */
    private const OUTCOMES = [
        'verified_current', 'verified_historical', 'not_verified', 'no_match', 'certificate_expired', 'certificate_revoked',
    ];

    /** Group-by expressions for verification_records aggregates. */
    private const VERIFICATION_GROUPS = [
        'outcome' => 'v.outcome',
        'purpose' => 'v.purpose_code',
        'lookup_type' => 'v.lookup_type',
        'institution_type' => 'i.type',
        'day' => 'DATE(v.created_at)',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    // ------------------------------------------------------------------ audit log

    /**
     * Audit entries matching the filters, newest first, joined with the actor and institution.
     *
     * @param array<string, string|null> $filters see auditWhere()
     * @return list<array<string, mixed>>
     */
    public function auditSearch(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = $this->auditWhere($filters);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            'SELECT a.id, a.created_at, a.actor_user_id, a.actor_role, a.action, a.subject_type, a.subject_id, a.outcome,
                    a.purpose, a.query_digest, a.ip_address, a.user_agent, a.context,
                    u.identifier AS actor_identifier, u.display_name AS actor_name,
                    i.name AS institution_name, i.code AS institution_code
               FROM audit_logs a
               LEFT JOIN users u ON u.id = a.actor_user_id
               LEFT JOIN institutions i ON i.id = a.actor_institution_id
              ' . $where . '
              ORDER BY a.created_at DESC, a.id DESC
              LIMIT ? OFFSET ?',
            $params,
        );
    }

    /**
     * Number of audit entries matching the filters.
     *
     * @param array<string, string|null> $filters see auditWhere()
     */
    public function auditCount(array $filters): int
    {
        [$where, $params] = $this->auditWhere($filters);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM audit_logs a ' . $where, $params);
    }

    /**
     * Audit entries matching the filters, counted by outcome (the summary strip above a search;
     * exactly the same WHERE clause as auditSearch() and auditCount()).
     *
     * @param array<string, string|null> $filters see auditWhere()
     * @return array<string, int> outcome => count
     */
    public function auditOutcomeTotals(array $filters): array
    {
        [$where, $params] = $this->auditWhere($filters);

        return $this->pairs('SELECT a.outcome AS k, COUNT(*) AS total FROM audit_logs a ' . $where . ' GROUP BY a.outcome', $params);
    }

    /**
     * Audit entries matching the filters, counted per day between $start and $end (the days one page of
     * results covers, so its day headings can say how many entries each day holds in all). The same
     * WHERE clause as auditSearch(), narrowed to the intersection of the filters' dates and the days.
     *
     * @param array<string, string|null> $filters see auditWhere()
     * @return array<string, int> Y-m-d => count
     */
    public function auditDayTotals(array $filters, string $start, string $end): array
    {
        $filters['start'] = max((string) ($filters['start'] ?? ''), $start);
        $filters['end'] = ($filters['end'] ?? null) !== null ? min((string) $filters['end'], $end) : $end;
        [$where, $params] = $this->auditWhere($filters);

        return $this->pairs(
            'SELECT DATE(a.created_at) AS k, COUNT(*) AS total FROM audit_logs a ' . $where . ' GROUP BY DATE(a.created_at)',
            $params,
        );
    }

    /**
     * Audit entry counts for the given actions, grouped by day and action.
     *
     * @param list<string> $actions
     * @return list<array{day: string, action: string, total: int}>
     */
    public function auditDailyActionCounts(array $actions, string $start, string $end): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DATE(created_at) AS day, action, COUNT(*) AS total
               FROM audit_logs
              WHERE created_at >= ? AND created_at < ? AND action IN (' . Database::placeholders($actions) . ')
              GROUP BY DATE(created_at), action
              ORDER BY day',
            array_merge([$start, $end], $actions),
        );

        return array_map(static fn (array $r): array => [
            'day' => (string) $r['day'],
            'action' => (string) $r['action'],
            'total' => (int) $r['total'],
        ], $rows);
    }

    /**
     * Audit entry counts for one action, grouped by outcome.
     *
     * @return array<string, int> outcome => count
     */
    public function auditOutcomeCounts(string $action, string $start, string $end): array
    {
        return $this->pairs(
            'SELECT outcome AS k, COUNT(*) AS total FROM audit_logs
              WHERE action = ? AND created_at >= ? AND created_at < ?
              GROUP BY outcome ORDER BY total DESC',
            [$action, $start, $end],
        );
    }

    /**
     * Audit entry counts by area (the part of the action code before the first dot) and outcome.
     *
     * @return list<array{area: string, outcome: string, total: int}>
     */
    public function auditAreaCounts(string $start, string $end): array
    {
        $rows = $this->db->fetchAll(
            'SELECT SUBSTRING_INDEX(action, \'.\', 1) AS area, outcome, COUNT(*) AS total
               FROM audit_logs
              WHERE created_at >= ? AND created_at < ?
              GROUP BY SUBSTRING_INDEX(action, \'.\', 1), outcome
              ORDER BY area, outcome',
            [$start, $end],
        );

        return array_map(static fn (array $r): array => [
            'area' => (string) $r['area'],
            'outcome' => (string) $r['outcome'],
            'total' => (int) $r['total'],
        ], $rows);
    }

    /**
     * Human references for audit subjects, resolved in one query per subject table.
     *
     * @param list<array{type: string, id: string}> $subjects
     * @return array<string, string> "type|id" => reference
     */
    public function subjectReferences(array $subjects): array
    {
        $byType = [];
        foreach ($subjects as $subject) {
            if (isset(self::SUBJECTS[$subject['type']])) {
                $byType[$subject['type']][$subject['id']] = true;
            }
        }
        $references = [];
        foreach ($byType as $type => $ids) {
            [$table, $column] = self::SUBJECTS[$type];
            $idList = array_keys($ids);
            // $table and $column come from the SUBJECTS constant, never from input.
            $rows = $this->db->fetchAll(
                'SELECT id, `' . $column . '` AS ref FROM `' . $table . '` WHERE id IN (' . Database::placeholders($idList) . ')',
                $idList,
            );
            foreach ($rows as $row) {
                $references[$type . '|' . (string) $row['id']] = (string) $row['ref'];
            }
        }

        return $references;
    }

    /**
     * Internal id of a subject given its human reference (e.g. a tenancy reference), or null.
     */
    public function subjectIdByReference(string $type, string $reference): ?string
    {
        if (!isset(self::SUBJECTS[$type])) {
            return null;
        }
        [$table, $column] = self::SUBJECTS[$type];
        $id = $this->db->fetchValue('SELECT id FROM `' . $table . '` WHERE `' . $column . '` = ? LIMIT 1', [$reference]);

        return $id === null ? null : (string) $id;
    }

    // ------------------------------------------------------------------ institutions & reference data

    /**
     * @return array<string, mixed>|null
     */
    public function institution(string $id): ?array
    {
        return $this->db->fetchOne('SELECT id, code, name, type, access_level, status FROM institutions WHERE id = ?', [$id]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function institutionByCode(string $code): ?array
    {
        return $this->db->fetchOne('SELECT id, code, name, type, access_level, status FROM institutions WHERE code = ?', [$code]);
    }

    /**
     * Institutions for filter drop-downs (code and name only).
     *
     * @return list<array{code: string, name: string}>
     */
    public function institutionOptions(): array
    {
        return array_map(
            static fn (array $r): array => ['code' => (string) $r['code'], 'name' => (string) $r['name']],
            $this->db->fetchAll('SELECT code, name FROM institutions ORDER BY name'),
        );
    }

    /**
     * Verification purposes (controlled list, §5.7).
     *
     * @return array<string, string> code => label
     */
    public function purposes(): array
    {
        return $this->pairs('SELECT code AS k, label AS total FROM verification_purposes ORDER BY sort_order, code', [], false);
    }

    // ------------------------------------------------------------------ verification activity

    /**
     * Verification record counts grouped by one dimension (outcome, purpose, lookup_type,
     * institution_type or day), optionally limited to one institution, outcome and purpose.
     *
     * @return array<string, int> group value => count
     */
    public function verificationCounts(
        string $groupBy,
        string $start,
        string $end,
        ?string $institutionId = null,
        ?string $outcome = null,
        ?string $purpose = null,
    ): array {
        $expression = self::VERIFICATION_GROUPS[$groupBy] ?? throw new \InvalidArgumentException('Unknown grouping.');
        $clauses = ['v.created_at >= ?', 'v.created_at < ?'];
        $params = [$start, $end];
        foreach (['v.institution_id' => $institutionId, 'v.outcome' => $outcome, 'v.purpose_code' => $purpose] as $column => $value) {
            if ($value !== null) {
                $clauses[] = $column . ' = ?';
                $params[] = $value;
            }
        }
        if ($institutionId === null && $outcome === null) {
            // Platform-wide: listing every controlled outcome (chk_vrec_outcome covers every row, so the
            // result is unchanged) lets the optimiser range-scan idx_vrec_outcome (outcome, created_at)
            // instead of reading the whole table.
            $clauses[] = 'v.outcome IN (' . Database::placeholders(self::OUTCOMES) . ')';
            array_push($params, ...self::OUTCOMES);
        }

        // The institutions join is needed only for the institution type (fk_vrec_institution guarantees the
        // row exists, so leaving it out elsewhere changes no count and keeps the outcome index covering).
        return $this->pairs(
            'SELECT ' . $expression . ' AS k, COUNT(*) AS total
               FROM verification_records v
               ' . ($groupBy === 'institution_type' ? 'JOIN institutions i ON i.id = v.institution_id' : '') . '
              WHERE ' . implode(' AND ', $clauses) . '
              GROUP BY ' . $expression . '
              ORDER BY ' . ($groupBy === 'day' ? 'k' : 'total DESC, k'),
            $params,
        );
    }

    // ------------------------------------------------------------------ platform volumes (management summary)

    /**
     * Accounts created in the range, by role.
     *
     * @return array<string, int>
     */
    public function registrationsByRole(string $start, string $end): array
    {
        return $this->pairs(
            'SELECT role AS k, COUNT(*) AS total FROM users WHERE created_at >= ? AND created_at < ? GROUP BY role ORDER BY role',
            [$start, $end],
        );
    }

    /**
     * Properties registered in the range, by council endorsement status.
     *
     * @return array<string, int>
     */
    public function propertiesByEndorsement(string $start, string $end): array
    {
        return $this->pairs(
            'SELECT endorsement_status AS k, COUNT(*) AS total FROM properties
              WHERE created_at >= ? AND created_at < ? GROUP BY endorsement_status ORDER BY endorsement_status',
            [$start, $end],
        );
    }

    /**
     * Tenancies by status: created in the range, or all tenancies when no range is given.
     *
     * @return array<string, int>
     */
    public function tenanciesByStatus(?string $start = null, ?string $end = null): array
    {
        if ($start === null || $end === null) {
            return $this->pairs('SELECT status AS k, COUNT(*) AS total FROM tenancies GROUP BY status ORDER BY status', []);
        }

        return $this->pairs(
            'SELECT status AS k, COUNT(*) AS total FROM tenancies
              WHERE created_at >= ? AND created_at < ? GROUP BY status ORDER BY status',
            [$start, $end],
        );
    }

    /**
     * Certificate requests created in the range, by current status.
     *
     * @return array<string, int>
     */
    public function verificationRequestsByStatus(string $start, string $end): array
    {
        return $this->pairs(
            'SELECT status AS k, COUNT(*) AS total FROM verification_requests
              WHERE created_at >= ? AND created_at < ? GROUP BY status ORDER BY status',
            [$start, $end],
        );
    }

    /**
     * Certificates issued, revoked and expired within the range.
     *
     * @return array{issued: int, revoked: int, expired: int}
     */
    public function certificateCounts(string $start, string $end): array
    {
        $row = $this->db->fetchOne(
            'SELECT
                (SELECT COUNT(*) FROM certificates WHERE issued_at >= ? AND issued_at < ?) AS issued,
                (SELECT COUNT(*) FROM certificates WHERE status = \'revoked\' AND revoked_at >= ? AND revoked_at < ?) AS revoked,
                (SELECT COUNT(*) FROM certificates WHERE status = \'expired\' AND expires_at >= ? AND expires_at < ?) AS expired',
            [$start, $end, $start, $end, $start, $end],
        ) ?? [];

        return [
            'issued' => (int) ($row['issued'] ?? 0),
            'revoked' => (int) ($row['revoked'] ?? 0),
            'expired' => (int) ($row['expired'] ?? 0),
        ];
    }

    /**
     * Seconds from submission to final decision (approved / rejected) of certificate requests
     * decided within the range.
     *
     * @return list<int>
     */
    public function requestTurnaroundSeconds(string $start, string $end): array
    {
        $rows = $this->db->fetchAll(
            'SELECT TIMESTAMPDIFF(SECOND, created_at, decided_at) AS seconds FROM verification_requests
              WHERE decided_at IS NOT NULL AND decided_at >= ? AND decided_at < ? AND status IN (\'approved\', \'rejected\')
              ORDER BY seconds',
            [$start, $end],
        );

        return array_map(static fn (array $r): int => max(0, (int) $r['seconds']), $rows);
    }

    /**
     * Most frequent rejection reasons for certificate requests rejected within the range.
     *
     * @return array<string, int> reason ('' when none recorded) => count
     */
    public function rejectionReasons(string $start, string $end, int $limit = 10): array
    {
        return $this->pairs(
            'SELECT COALESCE(TRIM(decision_reason), \'\') AS k, COUNT(*) AS total FROM verification_requests
              WHERE status = \'rejected\' AND decided_at >= ? AND decided_at < ?
              GROUP BY COALESCE(TRIM(decision_reason), \'\')
              ORDER BY total DESC, k
              LIMIT ?',
            [$start, $end, $limit],
        );
    }

    /**
     * ZRP investigative access requests submitted within the range, by status.
     *
     * @return array<string, int>
     */
    public function investigativeRequestsByStatus(string $start, string $end): array
    {
        return $this->pairs(
            'SELECT status AS k, COUNT(*) AS total FROM investigative_access_requests
              WHERE created_at >= ? AND created_at < ? GROUP BY status ORDER BY status',
            [$start, $end],
        );
    }

    // ------------------------------------------------------------------ landlord reports

    /**
     * Properties currently managed by an institution (address still encrypted).
     *
     * @return list<array<string, mixed>>
     */
    public function propertiesForInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT id, stand_number, address_encrypted, city, locality, property_type, occupancy_type, endorsement_status,
                    managed_by_institution_id
               FROM properties WHERE managed_by_institution_id = ? ORDER BY stand_number',
            [$institutionId],
        );
    }

    /**
     * Active units of the institution's properties.
     *
     * @return list<array<string, mixed>>
     */
    public function unitsForInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT u.id, u.property_id, u.label, u.occupancy_type
               FROM units u JOIN properties p ON p.id = u.property_id
              WHERE p.managed_by_institution_id = ? AND u.status = \'active\'
              ORDER BY u.label',
            [$institutionId],
        );
    }

    /**
     * Tenancies that currently occupy (active or disputed) or are waiting to occupy
     * (awaiting tenant confirmation) the institution's properties.
     *
     * @return list<array<string, mixed>>
     */
    public function currentTenanciesForInstitution(string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT t.property_id, t.unit_id, t.reference, t.status, t.start_date, t.end_date, t.landlord_institution_id,
                    (t.start_date > CURDATE()) AS upcoming
               FROM tenancies t JOIN properties p ON p.id = t.property_id
              WHERE p.managed_by_institution_id = ?
                AND t.status IN (\'active\', \'disputed\', \'awaiting_tenant_confirmation\')
              ORDER BY t.start_date',
            [$institutionId],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function propertyByStandNumber(string $standNumber): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, stand_number, address_encrypted, city, locality, property_type, occupancy_type, endorsement_status,
                    managed_by_institution_id
               FROM properties WHERE stand_number = ?',
            [$standNumber],
        );
    }

    /**
     * A tenancy by its human reference with its property, unit, tenant and landlord institution.
     *
     * @return array<string, mixed>|null
     */
    public function tenancyByReference(string $reference): ?array
    {
        return $this->db->fetchOne(
            'SELECT ' . $this->tenancyColumns() . '
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units u ON u.id = t.unit_id
               LEFT JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id
               JOIN institutions i ON i.id = t.landlord_institution_id
              WHERE t.reference = ?',
            [$reference],
        );
    }

    /**
     * Tenancies of one property created under one landlord institution, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function tenanciesForProperty(string $propertyId, string $institutionId): array
    {
        return $this->db->fetchAll(
            'SELECT ' . $this->tenancyColumns() . '
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units u ON u.id = t.unit_id
               LEFT JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id
               JOIN institutions i ON i.id = t.landlord_institution_id
              WHERE t.property_id = ? AND t.landlord_institution_id = ?
              ORDER BY t.start_date, t.created_at',
            [$propertyId, $institutionId],
        );
    }

    /**
     * Status history of a tenancy, oldest first, with who made each change.
     *
     * @return list<array<string, mixed>>
     */
    public function tenancyStatusHistory(string $tenancyId): array
    {
        return $this->db->fetchAll(
            'SELECT h.from_status, h.to_status, h.reason, h.created_at, u.display_name AS changed_by_name, u.role AS changed_by_role
               FROM tenancy_status_history h
               LEFT JOIN users u ON u.id = h.changed_by
              WHERE h.tenancy_id = ?
              ORDER BY h.created_at, h.id',
            [$tenancyId],
        );
    }

    // ------------------------------------------------------------------ tenant reports

    /**
     * @return array<string, mixed>|null
     */
    public function tenantProfileForUser(string $userId): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, user_id, tvms_reference, full_name_encrypted, trust_tier FROM tenant_profiles WHERE user_id = ?',
            [$userId],
        );
    }

    /**
     * A tenant's confirmed tenancies (active, disputed, ended, terminated), newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function tenancyHistoryForTenant(string $tenantProfileId): array
    {
        return $this->db->fetchAll(
            'SELECT ' . $this->tenancyColumns() . '
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units u ON u.id = t.unit_id
               LEFT JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id
               JOIN institutions i ON i.id = t.landlord_institution_id
              WHERE t.tenant_profile_id = ? AND t.status IN (\'active\', \'disputed\', \'ended\', \'terminated\')
              ORDER BY t.start_date DESC, t.created_at DESC',
            [$tenantProfileId],
        );
    }

    // ------------------------------------------------------------------ backup manifest & restore verification

    /**
     * Database server version string.
     */
    public function serverVersion(): string
    {
        return (string) $this->db->fetchValue('SELECT VERSION()');
    }

    /**
     * Applied migration filenames, in order.
     *
     * @return list<string>
     */
    public function appliedMigrations(): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['filename'],
            $this->db->fetchAll('SELECT filename FROM migrations ORDER BY filename'),
        );
    }

    /**
     * Base tables of the connected database.
     *
     * @return list<string>
     */
    public function tableNames(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT TABLE_NAME AS name FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\' ORDER BY TABLE_NAME',
        );

        return array_map(static fn (array $r): string => (string) $r['name'], $rows);
    }

    /**
     * Exact row count of a table.
     */
    public function rowCount(string $table): int
    {
        self::assertIdentifier($table);

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `' . $table . '`');
    }

    /**
     * Name of the first column of a table (the primary key in every POTVMS table).
     */
    public function firstColumn(string $table): ?string
    {
        $column = $this->db->fetchValue(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION LIMIT 1',
            [$table],
        );

        return $column === null ? null : (string) $column;
    }

    /**
     * How many of the given key values exist in a table column (restore spot-check).
     *
     * @param list<string> $values
     */
    public function countKeys(string $table, string $column, array $values): int
    {
        self::assertIdentifier($table);
        self::assertIdentifier($column);
        if ($values === []) {
            return 0;
        }

        return (int) $this->db->fetchValue(
            'SELECT COUNT(DISTINCT `' . $column . '`) FROM `' . $table . '` WHERE `' . $column . '` IN (' . Database::placeholders($values) . ')',
            $values,
        );
    }

    /**
     * Names of the triggers in the connected database.
     *
     * @return list<string>
     */
    public function triggerNames(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT TRIGGER_NAME AS name FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME',
        );

        return array_map(static fn (array $r): string => (string) $r['name'], $rows);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * WHERE clause for audit searches. Supported filters: action (exact), action_prefix,
     * outcome, actor_user_id, institution_id (actor's institution), subject_type, subject_id,
     * start (inclusive) and end (exclusive) timestamps.
     *
     * @param array<string, string|null> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function auditWhere(array $filters): array
    {
        $clauses = [];
        $params = [];
        $exact = [
            'action' => 'a.action',
            'outcome' => 'a.outcome',
            'actor_user_id' => 'a.actor_user_id',
            'institution_id' => 'a.actor_institution_id',
            'subject_type' => 'a.subject_type',
            'subject_id' => 'a.subject_id',
        ];
        foreach ($exact as $key => $column) {
            if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                $clauses[] = $column . ' = ?';
                $params[] = $filters[$key];
            }
        }
        if (($filters['action_prefix'] ?? null) !== null && $filters['action_prefix'] !== '') {
            $clauses[] = 'a.action LIKE ?';
            $params[] = addcslashes((string) $filters['action_prefix'], '%_\\') . '%';
        }
        if (($filters['start'] ?? null) !== null) {
            $clauses[] = 'a.created_at >= ?';
            $params[] = $filters['start'];
        }
        if (($filters['end'] ?? null) !== null) {
            $clauses[] = 'a.created_at < ?';
            $params[] = $filters['end'];
        }

        return [$clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses), $params];
    }

    /**
     * Columns shared by the tenancy-history queries (PII stays encrypted until the service decrypts it).
     */
    private function tenancyColumns(): string
    {
        return 't.id, t.reference, t.property_id, t.unit_id, t.tenant_profile_id, t.landlord_institution_id, t.start_date,
                t.end_date, t.status, t.confirmed_at, t.rejected_at, t.ended_at, t.end_reason, t.moved_out_on, t.created_at,
                p.stand_number, p.address_encrypted, p.city, p.locality, p.managed_by_institution_id,
                u.label AS unit_label, tp.tvms_reference, tp.full_name_encrypted, i.name AS landlord_name';
    }

    /**
     * Run a two-column query (k, total) into a key => value map.
     *
     * @param list<mixed> $params
     * @return array<string, mixed>
     */
    private function pairs(string $sql, array $params, bool $asInt = true): array
    {
        $map = [];
        foreach ($this->db->fetchAll($sql, $params) as $row) {
            $map[(string) $row['k']] = $asInt ? (int) $row['total'] : (string) $row['total'];
        }

        return $map;
    }

    private static function assertIdentifier(string $name): void
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
            throw new \InvalidArgumentException('Invalid SQL identifier.');
        }
    }
}
