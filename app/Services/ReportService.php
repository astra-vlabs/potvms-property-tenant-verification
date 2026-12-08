<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Reference;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Repositories\ReportRepository;
use App\Services\Dashboards\ReportAnalytics;
use App\Services\Dashboards\ReportPeriods;
use App\Services\Guards\ReportGuard;

/**
 * Reports (FR11, POTVMS.md §5.12): oversight activity, management summary, institution
 * verification activity, landlord occupancy and tenancy history, tenant tenancy history,
 * and the daily verification statistics written by the scheduler (§8.5).
 *
 * Every public method that returns data takes the AuthUser, authorises with ReportGuard
 * first, and writes its audit entry (`report.view` or `report.export`) inside the same
 * transaction as the reads. Aggregate reports return counts only (§4.3 Oversight level):
 * no names, addresses or identity numbers.
 *
 * Decisions where the blueprint is silent:
 * - Date ranges default to the last 30 days and may span at most 366 days.
 * - Every report screen and export gets a report reference (RP-XXXX-XXXX) and a generation
 *   timestamp; the reference is stored in the audit context so a printed report can be
 *   traced back to the audit entry that produced it.
 * - Turnaround time is measured from request submission to final decision (approved or
 *   rejected); "more information requested" does not stop the clock.
 * - Occupancy counts `active` and `disputed` tenancies as occupying a property/unit; tenancies
 *   awaiting tenant confirmation are shown as pending, not occupied.
 * - The tenant tenancy-history report lists only confirmed tenancies (active, disputed, ended,
 *   terminated); invitations and rejected invitations are not part of a residence history.
 */
final class ReportService
{
    public const MAX_RANGE_DAYS = 366;
    public const DEFAULT_RANGE_DAYS = 30;

    /** Controlled verification outcomes (§5.7). */
    public const OUTCOMES = [
        'verified_current', 'verified_historical', 'not_verified', 'no_match', 'certificate_expired', 'certificate_revoked',
    ];

    private const AUTH_ACTIONS = ['auth.login', 'auth.login_failed', 'auth.lockout'];

    public function __construct(
        private readonly ReportRepository $reports,
        private readonly ReportGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly ReportAnalytics $analytics,
    ) {
    }

    /**
     * Resolve a report date range: defaults to the last 30 whole days, ending yesterday (the window
     * every dashboard uses, so a report and a dashboard agree; today is still running and is only
     * included when the reader asks for it). The start may not be after the end and the span may
     * not exceed 366 days (business rule).
     *
     * @return array{from: string, to: string, start: string, end: string, days: int}
     * @throws ValidationException
     */
    public function dateRange(?string $from, ?string $to, string $redirectTo): array
    {
        $yesterday = new \DateTimeImmutable('yesterday');
        $toDate = $to !== null ? Validator::parseDate($to) : null;
        if ($to !== null && $toDate === null) {
            throw ValidationException::withMessage('to', 'The end date must be a valid date (YYYY-MM-DD).', $redirectTo);
        }
        $fromDate = $from !== null ? Validator::parseDate($from) : null;
        if ($from !== null && $fromDate === null) {
            throw ValidationException::withMessage('from', 'The start date must be a valid date (YYYY-MM-DD).', $redirectTo);
        }
        // Only a start date given: up to yesterday, or up to that day when it is later than yesterday.
        $toDate ??= $fromDate !== null && $fromDate > $yesterday ? $fromDate : $yesterday;
        $fromDate ??= $toDate->modify('-' . (self::DEFAULT_RANGE_DAYS - 1) . ' days');
        if ($fromDate > $toDate) {
            throw ValidationException::withMessage('from', 'The start date must not be after the end date.', $redirectTo);
        }
        $days = (int) $fromDate->diff($toDate)->days + 1;
        if ($days > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessage('to', 'Choose a date range of at most ' . self::MAX_RANGE_DAYS . ' days.', $redirectTo);
        }

        return [
            'from' => $fromDate->format('Y-m-d'),
            'to' => $toDate->format('Y-m-d'),
            'start' => $fromDate->format('Y-m-d 00:00:00'),
            'end' => $toDate->modify('+1 day')->format('Y-m-d 00:00:00'),
            'days' => $days,
        ];
    }

    // ------------------------------------------------------------------ oversight (auditor / admin)

    /**
     * Aggregate platform activity for auditors and administrators (§5.12, §4.3 Oversight):
     * verification outcomes, public verify lookups, sign-in activity per day, ZRP requests by
     * status, certificate issuance/revocation and audit events by area. Counts only.
     *
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array<string, mixed>
     */
    public function oversight(AuthUser $user, array $range): array
    {
        $this->guard->authorize($user, ReportGuard::OVERSIGHT, ['scope' => 'platform']);

        return $this->db->transaction(function () use ($range): array {
            $data = $this->oversightData($range);
            $charts = $this->analytics->oversight($range, $data);
            $meta = $this->meta();
            $this->recordReport('report.view', 'oversight', $meta, $range);

            return $data + [
                'range' => $range,
                'meta' => $meta,
                'charts' => $charts,
                'presets' => self::presets($range),
                'todaySwitch' => self::todaySwitch($range),
            ];
        });
    }

    /**
     * CSV export of the oversight report (audited as report.export).
     *
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array{filename: string, content: string, rows: int}
     */
    public function oversightExport(AuthUser $user, array $range): array
    {
        $this->guard->authorize($user, ReportGuard::OVERSIGHT, ['scope' => 'platform']);

        return $this->db->transaction(function () use ($range): array {
            $d = $this->oversightData($range);
            $rows = array_merge(
                $this->section('Verification outcome', $d['verificationByOutcome']),
                $this->section('Verification by institution type', $d['verificationByInstitutionType']),
                $this->section('Verifications per day', $d['verificationByDay']),
                $this->section('Public verify lookups', $d['publicVerify']),
                $this->section('Sign-in activity', $d['authTotals']),
                $this->section('ZRP requests by status', $d['zrpByStatus']),
                $this->section('Certificates', $d['certificates']),
                $this->section('Audit events by area', array_map(static fn (array $a): int => $a['total'], $d['auditAreas'])),
            );

            return $this->export('oversight', $range, ['Section', 'Item', 'Count'], $rows);
        });
    }

    // ------------------------------------------------------------------ management summary (admin)

    /**
     * Management summary for platform administrators (§5.12): volumes, certificate-request
     * turnaround (average and median hours), rejection reasons and verification outcomes.
     *
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array<string, mixed>
     */
    public function management(AuthUser $user, array $range): array
    {
        $this->guard->authorize($user, ReportGuard::MANAGEMENT, ['scope' => 'platform']);

        return $this->db->transaction(function () use ($range): array {
            $data = $this->managementData($range);
            $charts = $this->analytics->management($range, $data);
            $meta = $this->meta();
            $this->recordReport('report.view', 'management', $meta, $range);

            return $data + [
                'range' => $range,
                'meta' => $meta,
                'charts' => $charts,
                'presets' => self::presets($range),
                'todaySwitch' => self::todaySwitch($range),
            ];
        });
    }

    /**
     * CSV export of the management summary (audited as report.export).
     *
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array{filename: string, content: string, rows: int}
     */
    public function managementExport(AuthUser $user, array $range): array
    {
        $this->guard->authorize($user, ReportGuard::MANAGEMENT, ['scope' => 'platform']);

        return $this->db->transaction(function () use ($range): array {
            $d = $this->managementData($range);
            $reasons = [];
            foreach ($d['rejectionReasons'] as $reason => $count) {
                $reasons[$reason === '' ? '(no reason recorded)' : $reason] = $count;
            }
            $rows = array_merge(
                $this->section('Registrations by role', $d['registrations']),
                $this->section('Properties registered by endorsement', $d['properties']),
                $this->section('Tenancies created by status', $d['tenanciesCreated']),
                $this->section('All tenancies by current status', $d['tenanciesCurrent']),
                $this->section('Certificate requests by status', $d['requests']),
                $this->section('Certificates', $d['certificates']),
                $this->section('Turnaround (hours)', [
                    'decided_requests' => $d['turnaround']['count'],
                    'average_hours' => $d['turnaround']['average_hours'],
                    'median_hours' => $d['turnaround']['median_hours'],
                    'longest_hours' => $d['turnaround']['max_hours'],
                ]),
                $this->section('Rejection reasons', $reasons),
                $this->section('Verification outcomes', $d['verificationByOutcome']),
            );

            return $this->export('management', $range, ['Section', 'Item', 'Value'], $rows);
        });
    }

    // ------------------------------------------------------------------ institution verification activity (verifier)

    /**
     * The verifier's own institution's verification activity (§5.12) by outcome, purpose,
     * lookup type and day. Never another institution's data: the institution is taken from the
     * signed-in user, and the guard re-checks it against the institutions row.
     *
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array<string, mixed>
     */
    public function institutionVerification(AuthUser $user, array $range, ?string $outcome, ?string $purpose): array
    {
        $institution = $this->ownInstitution($user);
        $this->guard->authorize($user, ReportGuard::INSTITUTION, $institution);

        return $this->db->transaction(function () use ($institution, $range, $outcome, $purpose): array {
            $data = $this->institutionData((string) $institution['id'], $range, $outcome, $purpose);
            $charts = $this->analytics->institution((string) $institution['id'], $range, $outcome, $purpose, $data);
            $meta = $this->meta();
            $this->recordReport(
                'report.view',
                'institution_verification',
                $meta,
                $range,
                ['outcome' => $outcome, 'purpose' => $purpose],
                subjectType: 'institution',
                subjectId: (string) $institution['id'],
            );

            return $data + [
                'institution' => ['name' => (string) $institution['name'], 'code' => (string) $institution['code']],
                'range' => $range,
                'meta' => $meta,
                'filters' => ['outcome' => $outcome, 'purpose' => $purpose],
                'charts' => $charts,
                'presets' => self::presets($range),
                'todaySwitch' => self::todaySwitch($range),
            ];
        });
    }

    /**
     * CSV export of the institution's verification activity (audited as report.export).
     *
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array{filename: string, content: string, rows: int}
     */
    public function institutionVerificationExport(AuthUser $user, array $range, ?string $outcome, ?string $purpose): array
    {
        $institution = $this->ownInstitution($user);
        $this->guard->authorize($user, ReportGuard::INSTITUTION, $institution);

        return $this->db->transaction(function () use ($institution, $range, $outcome, $purpose): array {
            $d = $this->institutionData((string) $institution['id'], $range, $outcome, $purpose);
            $byPurpose = [];
            foreach ($d['byPurpose'] as $code => $count) {
                $byPurpose[$d['purposes'][$code] ?? $code] = $count;
            }
            $rows = array_merge(
                $this->section('Total verifications', ['total' => $d['total']]),
                $this->section('By outcome', $d['byOutcome']),
                $this->section('By purpose', $byPurpose),
                $this->section('By lookup type', $d['byLookupType']),
                $this->section('Per day', $d['byDay']),
            );

            return $this->export('institution_verification', $range, ['Section', 'Item', 'Count'], $rows, [
                'outcome' => $outcome,
                'purpose' => $purpose,
            ], 'institution', (string) $institution['id']);
        });
    }

    // ------------------------------------------------------------------ landlord reports

    /**
     * Property occupancy report for the landlord's own institution (§5.12): each property or
     * unit with occupied/vacant, the current tenancy reference and since when.
     *
     * @return array<string, mixed>
     */
    public function occupancy(AuthUser $user): array
    {
        $institution = $this->ownInstitution($user);
        $this->guard->authorize($user, ReportGuard::LANDLORD, $institution);

        return $this->db->transaction(function () use ($user, $institution): array {
            $institutionId = (string) $institution['id'];
            $rows = $this->occupancyRows(
                $institutionId,
                $this->reports->propertiesForInstitution($institutionId),
                $this->reports->unitsForInstitution($institutionId),
                $this->reports->currentTenanciesForInstitution($institutionId),
            );
            $occupied = count(array_filter($rows, static fn (array $r): bool => $r['occupied']));
            $properties = count(array_unique(array_column($rows, 'stand_number')));
            $meta = $this->meta();
            $this->recordReport(
                'report.view',
                'occupancy',
                $meta,
                null,
                details: ['rows' => count($rows)],
                subjectType: 'institution',
                subjectId: $institutionId,
            );

            return [
                'institution' => ['name' => (string) $institution['name']],
                'rows' => $rows,
                'summary' => [
                    'properties' => $properties,
                    'spaces' => count($rows),
                    'occupied' => $occupied,
                    'vacant' => count($rows) - $occupied,
                    'rate' => $rows === [] ? 0 : (int) round($occupied * 100 / count($rows)),
                ],
                'meta' => $meta,
                'viewer' => $user->displayName,
                'charts' => ReportAnalytics::occupancy($rows),
            ];
        });
    }

    /**
     * Tenancy history report for a landlord (§5.12): one tenancy by reference (with its
     * status timeline) or every tenancy the institution created on one property (by stand
     * number). With neither, returns the institution's properties to choose from.
     *
     * An unknown reference or stand number returns mode "not_found" (audited as no_match);
     * another institution's tenancy or property is a 403 (audited by the kernel).
     *
     * @return array<string, mixed> mode: picker | tenancy | property | not_found
     */
    public function landlordTenancyHistory(AuthUser $user, ?string $tenancyReference, ?string $standNumber): array
    {
        $institution = $this->ownInstitution($user);
        $this->guard->authorize($user, ReportGuard::LANDLORD, $institution);
        $institutionId = (string) $institution['id'];

        return $this->db->transaction(function () use ($user, $institutionId, $tenancyReference, $standNumber): array {
            $meta = $this->meta();

            if ($tenancyReference !== null) {
                $reference = strtoupper(trim($tenancyReference));
                $tenancy = $this->reports->tenancyByReference($reference);
                if ($tenancy === null) {
                    return $this->notFound($meta, 'tenancy', $reference);
                }
                $this->guard->authorize($user, ReportGuard::LANDLORD_TENANCY, $tenancy);
                $history = $this->reports->tenancyStatusHistory((string) $tenancy['id']);
                $this->recordReport(
                    'report.view',
                    'tenancy_history',
                    $meta,
                    null,
                    details: ['mode' => 'tenancy'],
                    subjectType: 'tenancy',
                    subjectId: (string) $tenancy['id'],
                    searched: ['tenancy' => $reference],
                );

                $presented = $this->presentTenancy($tenancy);

                return [
                    'mode' => 'tenancy',
                    'tenancy' => $presented,
                    'history' => $history,
                    'rail' => ReportAnalytics::tenancyRail($presented, $history, self::today()),
                    'meta' => $meta,
                ];
            }

            if ($standNumber !== null) {
                $stand = self::normaliseStandNumber($standNumber);
                $property = $this->reports->propertyByStandNumber($stand);
                if ($property === null) {
                    return $this->notFound($meta, 'property', $stand);
                }
                $this->guard->authorize($user, ReportGuard::LANDLORD_PROPERTY, $property);
                $tenancies = array_map(
                    fn (array $t): array => $this->presentTenancy($t),
                    $this->reports->tenanciesForProperty((string) $property['id'], $institutionId),
                );
                $this->recordReport(
                    'report.view',
                    'tenancy_history',
                    $meta,
                    null,
                    details: ['mode' => 'property', 'rows' => count($tenancies)],
                    subjectType: 'property',
                    subjectId: (string) $property['id'],
                    searched: ['property' => $stand],
                );

                return [
                    'mode' => 'property',
                    'property' => [
                        'stand_number' => (string) $property['stand_number'],
                        'address' => $this->crypto->decrypt((string) $property['address_encrypted']),
                        'city' => (string) $property['city'],
                    ],
                    'tenancies' => $tenancies,
                    'rails' => array_map(static fn (array $t): array => ReportAnalytics::tenancySpanRail($t, self::today()), $tenancies),
                    'meta' => $meta,
                ];
            }

            $options = array_map(
                static fn (array $p): string => (string) $p['stand_number'],
                $this->reports->propertiesForInstitution($institutionId),
            );
            $this->recordReport('report.view', 'tenancy_history', $meta, null, details: ['mode' => 'picker', 'rows' => count($options)]);

            return ['mode' => 'picker', 'properties' => $options, 'meta' => $meta];
        });
    }

    // ------------------------------------------------------------------ tenant report

    /**
     * Printable tenancy history for the signed-in tenant (§5.12): their own confirmed
     * tenancies with property address, dates and status.
     *
     * @return array<string, mixed>
     */
    public function tenantTenancyHistory(AuthUser $user): array
    {
        $profile = $this->reports->tenantProfileForUser($user->id);
        $this->guard->authorize($user, ReportGuard::TENANT, $profile ?? ['user_id' => $user->id]);

        return $this->db->transaction(function () use ($profile): array {
            $tenancies = $profile === null ? [] : array_map(
                fn (array $t): array => $this->presentTenancy($t),
                $this->reports->tenancyHistoryForTenant((string) $profile['id']),
            );
            $meta = $this->meta();
            $this->recordReport(
                'report.view',
                'tenant_tenancy_history',
                $meta,
                null,
                details: ['rows' => count($tenancies)],
                subjectType: $profile === null ? null : 'tenant_profile',
                subjectId: $profile === null ? null : (string) $profile['id'],
            );

            return [
                'profile' => $profile === null ? null : [
                    'name' => $this->crypto->decrypt((string) $profile['full_name_encrypted']),
                    'tvms_reference' => (string) $profile['tvms_reference'],
                ],
                'tenancies' => $tenancies,
                'rail' => ReportAnalytics::residenceRail($tenancies, self::today()),
                'meta' => $meta,
            ];
        });
    }

    // ------------------------------------------------------------------ scheduler

    /**
     * Daily verification statistics for one calendar day (§8.5), for the
     * verification-statistics job. Counts only; no personal data. System use (no AuthUser):
     * the job runs under the CLI system actor and its run is audited as cron.run.
     *
     * @return array<string, mixed>
     */
    public function dailyStatistics(string $date): array
    {
        $day = Validator::parseDate($date) ?? throw new \InvalidArgumentException('Invalid date.');
        $start = $day->format('Y-m-d 00:00:00');
        $end = $day->modify('+1 day')->format('Y-m-d 00:00:00');
        $byOutcome = $this->reports->verificationCounts('outcome', $start, $end);

        return [
            'date' => $day->format('Y-m-d'),
            'generated_at' => date('c'),
            'verifications' => [
                'total' => array_sum($byOutcome),
                'by_outcome' => $byOutcome,
                'by_institution_type' => $this->reports->verificationCounts('institution_type', $start, $end),
                'by_purpose' => $this->reports->verificationCounts('purpose', $start, $end),
                'by_lookup_type' => $this->reports->verificationCounts('lookup_type', $start, $end),
            ],
            'public_verify_lookups' => $this->reports->auditOutcomeCounts('public_verify.lookup', $start, $end),
            'certificates' => $this->reports->certificateCounts($start, $end),
        ];
    }

    /**
     * Build a CSV document (RFC 4180, UTF-8 with BOM for spreadsheet tools). Cells that a
     * spreadsheet would treat as a formula (=, +, -, @, tab, CR) are prefixed with an apostrophe
     * to prevent CSV formula injection.
     *
     * @param list<string> $header
     * @param list<list<scalar|null>> $rows
     */
    public static function csv(array $header, array $rows): string
    {
        $handle = fopen('php://temp', 'w+');
        if ($handle === false) {
            throw new \RuntimeException('Could not open a temporary stream for the CSV export.');
        }
        foreach (array_merge([$header], $rows) as $row) {
            $cells = array_map(static function (mixed $cell): string {
                $text = $cell === null ? '' : (string) $cell;

                return $text !== '' && !is_numeric($text) && str_contains("=+-@\t\r", $text[0]) ? "'" . $text : $text;
            }, $row);
            fputcsv($handle, $cells, ',', '"', '', "\r\n");
        }
        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return "\xEF\xBB\xBF" . $content;
    }

    /**
     * Normalise a stand number the way the property registry stores it (uppercase, single spaces).
     */
    public static function normaliseStandNumber(string $value): string
    {
        return strtoupper((string) preg_replace('/\s+/u', ' ', trim($value)));
    }

    // ------------------------------------------------------------------ internals

    /**
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array<string, mixed>
     */
    private function oversightData(array $range): array
    {
        [$start, $end] = [$range['start'], $range['end']];
        $byOutcome = $this->reports->verificationCounts('outcome', $start, $end);

        $authByDay = [];
        $authTotals = array_fill_keys(self::AUTH_ACTIONS, 0);
        foreach ($this->reports->auditDailyActionCounts(self::AUTH_ACTIONS, $start, $end) as $row) {
            $authByDay[$row['day']] ??= array_fill_keys(self::AUTH_ACTIONS, 0);
            $authByDay[$row['day']][$row['action']] = $row['total'];
            $authTotals[$row['action']] += $row['total'];
        }

        $areas = [];
        foreach ($this->reports->auditAreaCounts($start, $end) as $row) {
            $areas[$row['area']] ??= ['success' => 0, 'denied' => 0, 'failed' => 0, 'no_match' => 0, 'total' => 0];
            $areas[$row['area']][$row['outcome']] = $row['total'];
            $areas[$row['area']]['total'] += $row['total'];
        }

        return [
            'verificationTotal' => array_sum($byOutcome),
            'verificationByOutcome' => $byOutcome,
            'verificationByInstitutionType' => $this->reports->verificationCounts('institution_type', $start, $end),
            'verificationByDay' => $this->reports->verificationCounts('day', $start, $end),
            'publicVerify' => $this->reports->auditOutcomeCounts('public_verify.lookup', $start, $end),
            'authByDay' => $authByDay,
            'authTotals' => [
                'logins' => $authTotals['auth.login'],
                'failed_logins' => $authTotals['auth.login_failed'],
                'lockouts' => $authTotals['auth.lockout'],
            ],
            'zrpByStatus' => $this->reports->investigativeRequestsByStatus($start, $end),
            'certificates' => $this->reports->certificateCounts($start, $end),
            'auditAreas' => $areas,
        ];
    }

    /**
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array<string, mixed>
     */
    private function managementData(array $range): array
    {
        [$start, $end] = [$range['start'], $range['end']];
        $durations = $this->reports->requestTurnaroundSeconds($start, $end);
        $requests = $this->reports->verificationRequestsByStatus($start, $end);
        $registrations = $this->reports->registrationsByRole($start, $end);
        $tenanciesCreated = $this->reports->tenanciesByStatus($start, $end);

        return [
            'registrations' => $registrations,
            'registrationsTotal' => array_sum($registrations),
            'properties' => $this->reports->propertiesByEndorsement($start, $end),
            'tenanciesCreated' => $tenanciesCreated,
            'tenanciesCreatedTotal' => array_sum($tenanciesCreated),
            'tenanciesCurrent' => $this->reports->tenanciesByStatus(),
            'requests' => $requests,
            'requestsTotal' => array_sum($requests),
            'certificates' => $this->reports->certificateCounts($start, $end),
            'turnaround' => self::turnaround($durations),
            'rejectionReasons' => $this->reports->rejectionReasons($start, $end),
            'verificationByOutcome' => $this->reports->verificationCounts('outcome', $start, $end),
        ];
    }

    /**
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array<string, mixed>
     */
    private function institutionData(string $institutionId, array $range, ?string $outcome, ?string $purpose): array
    {
        [$start, $end] = [$range['start'], $range['end']];
        $purposes = $this->reports->purposes();
        if ($purpose !== null && !isset($purposes[$purpose])) {
            throw ValidationException::withMessage('purpose', 'Purpose has an invalid value.', '/institution/reports');
        }
        $byOutcome = $this->reports->verificationCounts('outcome', $start, $end, $institutionId, $outcome, $purpose);

        return [
            'total' => array_sum($byOutcome),
            'byOutcome' => $byOutcome,
            'byPurpose' => $this->reports->verificationCounts('purpose', $start, $end, $institutionId, $outcome, $purpose),
            'byLookupType' => $this->reports->verificationCounts('lookup_type', $start, $end, $institutionId, $outcome, $purpose),
            'byDay' => $this->reports->verificationCounts('day', $start, $end, $institutionId, $outcome, $purpose),
            'purposes' => $purposes,
            'outcomes' => self::OUTCOMES,
        ];
    }

    /**
     * Turnaround statistics in hours (one decimal) from durations in seconds.
     *
     * @param list<int> $seconds sorted ascending
     * @return array{count: int, average_hours: float|null, median_hours: float|null, max_hours: float|null}
     */
    private static function turnaround(array $seconds): array
    {
        $count = count($seconds);
        if ($count === 0) {
            return ['count' => 0, 'average_hours' => null, 'median_hours' => null, 'max_hours' => null];
        }
        sort($seconds);
        $middle = intdiv($count, 2);
        $median = $count % 2 === 1 ? $seconds[$middle] : ($seconds[$middle - 1] + $seconds[$middle]) / 2;

        return [
            'count' => $count,
            'average_hours' => round(array_sum($seconds) / $count / 3600, 1),
            'median_hours' => round($median / 3600, 1),
            'max_hours' => round(max($seconds) / 3600, 1),
        ];
    }

    /**
     * One occupancy row per lettable space (unit, or the whole property when it has no units).
     *
     * @param list<array<string, mixed>> $properties
     * @param list<array<string, mixed>> $units
     * @param list<array<string, mixed>> $tenancies
     * @return list<array<string, mixed>>
     */
    private function occupancyRows(string $institutionId, array $properties, array $units, array $tenancies): array
    {
        $unitsByProperty = [];
        foreach ($units as $unit) {
            $unitsByProperty[(string) $unit['property_id']][(string) $unit['id']] = (string) $unit['label'];
        }
        $bySpace = [];
        foreach ($tenancies as $tenancy) {
            $bySpace[(string) $tenancy['property_id'] . '|' . (string) ($tenancy['unit_id'] ?? '')][] = $tenancy;
        }

        $rows = [];
        foreach ($properties as $property) {
            $propertyId = (string) $property['id'];
            $spaces = $unitsByProperty[$propertyId] ?? [];
            if ($spaces === [] || isset($bySpace[$propertyId . '|'])) {
                $spaces = ['' => $spaces === [] ? null : 'Whole property'] + $spaces;
            }
            $address = $this->crypto->decrypt((string) $property['address_encrypted']);
            foreach ($spaces as $unitId => $label) {
                $current = $bySpace[$propertyId . '|' . $unitId] ?? [];
                // A confirmed tenancy that has not started yet is upcoming, not current occupancy.
                $confirmed = static fn (array $t): bool => in_array($t['status'], ['active', 'disputed'], true);
                $occupying = array_values(array_filter($current, static fn (array $t): bool => $confirmed($t) && (int) $t['upcoming'] === 0));
                $upcoming = array_values(array_filter($current, static fn (array $t): bool => $confirmed($t) && (int) $t['upcoming'] === 1));
                $pending = count($current) - count($occupying) - count($upcoming);
                $rows[] = [
                    'stand_number' => (string) $property['stand_number'],
                    'address' => $address,
                    'city' => (string) $property['city'],
                    'endorsement_status' => (string) $property['endorsement_status'],
                    'unit' => $label,
                    'occupied' => $occupying !== [],
                    'tenancies' => array_map(static fn (array $t): array => [
                        // Tenancies created by a previous managing institution are not identified.
                        'reference' => $t['landlord_institution_id'] === $institutionId ? (string) $t['reference'] : null,
                        'status' => (string) $t['status'],
                        'since' => (string) $t['start_date'],
                        'until' => $t['end_date'] !== null ? (string) $t['end_date'] : null,
                    ], $occupying),
                    'pending' => $pending,
                    'upcoming' => array_map(static fn (array $t): string => (string) $t['start_date'], $upcoming),
                ];
            }
        }

        return $rows;
    }

    /**
     * Decrypt and shape a tenancy-history row for display.
     *
     * @param array<string, mixed> $t
     * @return array<string, mixed>
     */
    private function presentTenancy(array $t): array
    {
        return [
            'reference' => (string) $t['reference'],
            'status' => (string) $t['status'],
            'start_date' => (string) $t['start_date'],
            'end_date' => $t['end_date'] !== null ? (string) $t['end_date'] : null,
            'confirmed_at' => $t['confirmed_at'] !== null ? (string) $t['confirmed_at'] : null,
            'ended_at' => $t['ended_at'] !== null ? (string) $t['ended_at'] : null,
            'moved_out_on' => $t['moved_out_on'] !== null ? (string) $t['moved_out_on'] : null,
            'end_reason' => $t['end_reason'] !== null ? (string) $t['end_reason'] : null,
            'stand_number' => (string) $t['stand_number'],
            'address' => $this->crypto->decrypt((string) $t['address_encrypted']),
            'city' => (string) $t['city'],
            'locality' => $t['locality'] !== null ? (string) $t['locality'] : null,
            'created_at' => $t['created_at'] !== null ? (string) $t['created_at'] : null,
            'rejected_at' => $t['rejected_at'] !== null ? (string) $t['rejected_at'] : null,
            'unit' => $t['unit_label'] !== null ? (string) $t['unit_label'] : null,
            'landlord' => (string) $t['landlord_name'],
            'tenant_name' => $t['full_name_encrypted'] !== null ? $this->crypto->decrypt((string) $t['full_name_encrypted']) : null,
            'tvms_reference' => $t['tvms_reference'] !== null ? (string) $t['tvms_reference'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function notFound(array $meta, string $kind, string $searched): array
    {
        $this->audit->record(
            'report.view',
            outcome: Audit::OUTCOME_NO_MATCH,
            queryDigest: $this->hasher->digest(['report' => 'tenancy_history', $kind => $searched]),
            context: ['report' => 'tenancy_history', 'mode' => $kind, 'reference' => $meta['reference']],
        );

        return ['mode' => 'not_found', 'kind' => $kind, 'meta' => $meta];
    }

    /**
     * Preset date ranges (the last 7, 30, 90 and 365 whole days, ending yesterday) for the range
     * chips above a dated report, and the "Include today so far" switch.
     *
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return list<array{label: string, from: string, to: string, active: bool}>
     */
    private static function presets(array $range): array
    {
        return ReportPeriods::presets($range, self::today());
    }

    /**
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @return array{label: string, from: string, to: string, active: bool}|null
     */
    private static function todaySwitch(array $range): ?array
    {
        return ReportPeriods::todaySwitch($range, self::today());
    }

    private static function today(): string
    {
        return (new \DateTimeImmutable('today'))->format('Y-m-d');
    }

    /**
     * The user's institution row (empty array when the user has none, so the guard denies).
     *
     * @return array<string, mixed>
     */
    private function ownInstitution(AuthUser $user): array
    {
        return $user->institutionId !== null ? ($this->reports->institution($user->institutionId) ?? []) : [];
    }

    /**
     * Report reference and generation time shown on every report screen.
     *
     * @return array{reference: string, generated_at: string}
     */
    private function meta(): array
    {
        return ['reference' => Reference::make('RP'), 'generated_at' => $this->db->now()];
    }

    /**
     * Build a CSV export and audit it as report.export (inside the caller's transaction).
     *
     * @param array{from: string, to: string, start: string, end: string, days: int} $range
     * @param list<string> $header
     * @param list<list<scalar|null>> $rows
     * @param array<string, scalar|null> $filters
     * @return array{filename: string, content: string, rows: int}
     */
    private function export(
        string $report,
        array $range,
        array $header,
        array $rows,
        array $filters = [],
        ?string $subjectType = null,
        ?string $subjectId = null,
    ): array {
        $meta = $this->meta();
        $this->recordReport(
            'report.export',
            $report,
            $meta,
            $range,
            $filters,
            ['rows' => count($rows), 'format' => 'csv'],
            $subjectType,
            $subjectId,
        );

        return [
            'filename' => 'potvms-' . str_replace('_', '-', $report) . '-' . $range['from'] . '-to-' . $range['to']
                . '-' . $meta['reference'] . '.csv',
            'content' => self::csv($header, $rows),
            'rows' => count($rows),
        ];
    }

    /**
     * Audit a report view/export (inside the caller's transaction). The query digest covers
     * what was asked for — report, range, filters and any searched reference — so a view and
     * an export of the same report share a digest; the context adds non-PII details of the
     * result (row count, format, mode) and the report reference. Searched references go into
     * the digest only.
     *
     * @param array{reference: string, generated_at: string} $meta
     * @param array{from: string, to: string, start: string, end: string, days: int}|null $range
     * @param array<string, scalar|null> $filters query parameters (digest and context)
     * @param array<string, scalar|null> $details result details (context only)
     * @param array<string, scalar|null> $searched searched values (digest only)
     */
    private function recordReport(
        string $action,
        string $report,
        array $meta,
        ?array $range,
        array $filters = [],
        array $details = [],
        ?string $subjectType = null,
        ?string $subjectId = null,
        array $searched = [],
    ): void {
        $notNull = static fn (mixed $v): bool => $v !== null;
        $parameters = array_filter(
            ['report' => $report, 'from' => $range['from'] ?? null, 'to' => $range['to'] ?? null] + $filters,
            $notNull,
        );
        $this->audit->record(
            $action,
            $subjectType,
            $subjectId,
            queryDigest: $this->hasher->digest($parameters + array_filter($searched, $notNull)),
            context: $parameters + array_filter($details, $notNull) + ['reference' => $meta['reference']],
        );
    }

    /**
     * Flatten a key => count map into CSV rows under a section heading. Items keep their
     * machine codes (e.g. verified_current) so exports stay easy to analyse.
     *
     * @param array<string|int, scalar|null> $values
     * @return list<list<scalar|null>>
     */
    private function section(string $name, array $values): array
    {
        $rows = [];
        foreach ($values as $item => $value) {
            $rows[] = [$name, (string) $item, $value];
        }

        return $rows;
    }
}
