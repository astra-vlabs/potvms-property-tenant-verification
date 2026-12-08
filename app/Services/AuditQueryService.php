<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Chart;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Reference;
use App\Core\Uuid;
use App\Core\Validator;
use App\Repositories\Analytics\ReportAnalyticsRepository;
use App\Repositories\ReportRepository;
use App\Repositories\UserRepository;
use App\Services\Chain\AuditProofIndex;
use App\Services\Dashboards\AuditActionLabel;
use App\Services\Guards\ReportGuard;

/**
 * Read-only views of the append-only audit log (FR10, POTVMS.md §5.13, §4.2).
 *
 * There is no write path here: auditors and administrators can search and export, never
 * change, an entry. Decisions where the blueprint is silent:
 *
 * - Viewing the log is itself audited. Every rendered page of results (including the first,
 *   unfiltered view and each pagination page) writes one `audit.search` entry with a keyed
 *   digest of the filters, the result count and the page; a search with no results is
 *   recorded with outcome `no_match`. Exports write `audit.export` with the same digest
 *   ("audit exports are themselves audited", §5.13). The searched values themselves (e.g.
 *   an actor's email) never appear in the entry — only the digest.
 * - Internal UUIDs are never shown: subjects are displayed (and filtered) by their human
 *   reference (tenancy reference, certificate reference, stand number, login identifier …),
 *   and UUIDs inside an entry's context are masked as "[id]", in the screen and the CSV.
 * - Exports are capped at EXPORT_LIMIT rows (newest first); the cap is noted in the audit
 *   context and on screen.
 * - A landlord's activity view (§7 "audit activity") shows only entries whose actor belongs
 *   to the landlord's own institution, without IP address or user agent.
 * - Anonymous entries (public certificate verification, §5.8 "no requester identity") store
 *   no IP address or user agent; the screen and the CSV show NOT_RECORDED ("—") for them.
 */
final class AuditQueryService
{
    /** Entries per page: a phone reads a page as one scroll (grouped by day, about 5,000px at 390px). */
    public const PER_PAGE = 25;
    public const EXPORT_LIMIT = 10000;
    public const OUTCOMES = ['success', 'denied', 'failed', 'no_match'];

    /** Shown in place of an IP address or user agent that was deliberately not recorded. */
    public const NOT_RECORDED = '—';

    /** Days covered by the overview above the audit log (today, still running, included). */
    public const OVERVIEW_DAYS = 30;

    /** Words of a code that are acronyms, set in capitals when the code is shown in words. */
    private const ACRONYMS = ['zrp', 'kyc', 'qr', 'id', 'ip', 'mfa', 'csv', 'pdf', 'smtp', 'totp'];

    /** Context keys that read better as a fixed phrase than as their code in words. */
    private const CONTEXT_KEYS = [
        'reason_length' => 'Reason length',
        'reason_digest' => 'Reason digest',
        'reference' => 'Reference',
        'results' => 'Results',
        'ip' => 'IP address',
        'mfa' => 'Two-step sign-in',
        'url' => 'Address',
    ];

    public function __construct(
        private readonly ReportRepository $reports,
        private readonly UserRepository $users,
        private readonly ReportGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Hasher $hasher,
        private readonly ReportAnalyticsRepository $analytics,
        private readonly AuditProofIndex $proofs,
    ) {
    }

    /**
     * Search the platform-wide audit log (auditor with oversight level, or platform admin).
     *
     * @param array<string, string|null> $filters action, match (exact|prefix), outcome, actor, institution (code),
     *                                            subject_type, subject_reference, from, to (Y-m-d)
     * @return array<string, mixed>
     */
    public function search(AuthUser $user, array $filters, int $page): array
    {
        $this->guard->authorize($user, ReportGuard::AUDIT_SEARCH, ['scope' => 'platform']);

        return $this->db->transaction(function () use ($filters, $page): array {
            $criteria = $this->criteria($filters);
            $result = $this->page($criteria, $page, true);
            // With the chain layer on, each entry says where it stands in the anchored audit batches (the "Proof"
            // link to its Merkle proof, docs/CHAIN-INTEGRITY.md §7); with it off, 'proof' is null and nothing shows.
            $result['entries'] = $this->proofs->annotate($result['entries']);
            // Every figure on the page is read before this search's own audit.search entry is written, so the
            // day totals and the outcome strip count exactly what the search matched.
            $figures = [
                'days' => $criteria === null ? [] : $this->days($criteria, $result['entries']),
                'outcomes' => $this->outcomeTotals($criteria, $result['total']),
                'overview' => $this->overview(),
            ];
            $meta = $this->meta();
            $this->audit->record(
                'audit.search',
                outcome: $result['total'] > 0 ? Audit::OUTCOME_SUCCESS : Audit::OUTCOME_NO_MATCH,
                queryDigest: $this->digest($filters),
                context: ['scope' => 'platform', 'results' => $result['total'], 'page' => $result['page'], 'reference' => $meta['reference']],
            );

            return $result + $figures + [
                'meta' => $meta,
                'institutions' => $this->reports->institutionOptions(),
                'subjectTypes' => self::subjectTypes(),
            ];
        });
    }

    /**
     * Export the current search as CSV (newest first, at most EXPORT_LIMIT rows), audited as
     * audit.export with the filter digest.
     *
     * @param array<string, string|null> $filters as for search()
     * @return array{filename: string, content: string, rows: int, truncated: bool}
     */
    public function export(AuthUser $user, array $filters): array
    {
        $this->guard->authorize($user, ReportGuard::AUDIT_EXPORT, ['scope' => 'platform']);

        return $this->db->transaction(function () use ($filters): array {
            $criteria = $this->criteria($filters);
            $total = $criteria === null ? 0 : $this->reports->auditCount($criteria);
            $rows = $criteria === null || $total === 0 ? [] : $this->present($this->reports->auditSearch($criteria, self::EXPORT_LIMIT, 0), true);
            $meta = $this->meta();
            $this->audit->record(
                'audit.export',
                outcome: $total > 0 ? Audit::OUTCOME_SUCCESS : Audit::OUTCOME_NO_MATCH,
                queryDigest: $this->digest($filters),
                context: [
                    'format' => 'csv',
                    'rows' => count($rows),
                    'matched' => $total,
                    'truncated' => $total > count($rows),
                    'reference' => $meta['reference'],
                ],
            );
            $csvRows = array_map(static fn (array $e): array => [
                $e['when'], $e['actor'], $e['actor_identifier'], $e['actor_role'], $e['institution'], $e['action'],
                $e['subject_type'], $e['subject'], $e['outcome'], $e['purpose'], $e['digest'], $e['ip'], $e['user_agent'],
                $e['context'],
            ], $rows);

            return [
                'filename' => 'potvms-audit-log-' . date('Ymd-His') . '-' . $meta['reference'] . '.csv',
                'content' => ReportService::csv([
                    'Timestamp', 'Actor', 'Actor identifier', 'Actor role', 'Institution', 'Action', 'Subject type',
                    'Subject reference', 'Outcome', 'Purpose', 'Query digest', 'IP address', 'User agent', 'Context',
                ], $csvRows),
                'rows' => count($rows),
                'truncated' => $total > count($rows),
            ];
        });
    }

    /**
     * Activity of the landlord's own institution: audit entries whose actor belongs to it.
     *
     * @param array<string, string|null> $filters action (prefix), from, to (Y-m-d)
     * @return array<string, mixed>
     */
    public function institutionActivity(AuthUser $user, array $filters, int $page): array
    {
        $institution = $user->institutionId !== null ? ($this->reports->institution($user->institutionId) ?? []) : [];
        $this->guard->authorize($user, ReportGuard::LANDLORD, $institution);

        return $this->db->transaction(function () use ($institution, $filters, $page): array {
            $criteria = $this->criteria([
                'action' => $filters['action'] ?? null,
                'match' => 'prefix',
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
            ]);
            $criteria = $criteria === null ? null : ['institution_id' => (string) $institution['id']] + $criteria;
            $result = $this->page($criteria, $page, false);
            $meta = $this->meta();
            $this->audit->record(
                'audit.search',
                'institution',
                (string) $institution['id'],
                $result['total'] > 0 ? Audit::OUTCOME_SUCCESS : Audit::OUTCOME_NO_MATCH,
                queryDigest: $this->digest($filters),
                context: ['scope' => 'own_institution', 'results' => $result['total'], 'page' => $result['page'], 'reference' => $meta['reference']],
            );

            return $result + ['meta' => $meta, 'institution' => ['name' => (string) $institution['name']]];
        });
    }

    /**
     * Subject types offered in the search form (types with a human reference, plus scheduled jobs).
     *
     * @return list<string>
     */
    public static function subjectTypes(): array
    {
        return array_merge(
            ['user', 'institution', 'property', 'tenant_profile', 'tenancy', 'verification_request', 'certificate'],
            ['verification_record', 'investigative_access_request', 'job'],
        );
    }

    /**
     * One page of presented entries for the given repository criteria (null = nothing can match).
     *
     * @param array<string, string|null>|null $criteria
     * @return array{entries: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    private function page(?array $criteria, int $page, bool $withNetwork): array
    {
        $total = $criteria === null ? 0 : $this->reports->auditCount($criteria);
        $page = max(1, min($page, (int) ceil(max(1, $total) / self::PER_PAGE)));
        $rows = $criteria === null || $total === 0
            ? []
            : $this->reports->auditSearch($criteria, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        return ['entries' => $this->present($rows, $withNetwork), 'total' => $total, 'page' => $page, 'perPage' => self::PER_PAGE];
    }

    /**
     * The audit trail at a glance for the auditor's home: entries over the last 30 days (today so far
     * included: this is a log, and its newest day is always running), by outcome. Counts only,
     * platform-wide, from the same append-only table the search reads.
     *
     * The trend is drawn only over time the trail can speak for: when the trail began inside the 30
     * days, the line starts on the day it began (earlier days would read as quiet days), and a trail
     * that began today or yesterday is drawn per hour from the hour of its first entry, so a new
     * installation shows its first day as a rhythm, not as one spike at the end of a flat month.
     *
     * @return array{from: string, to: string, total: int, today: int, problems: int, outcomes: array<string, int>,
     *     began: array{at: string, day: string, words: string, since: string}|null, chart: array<string, mixed>}
     */
    private function overview(): array
    {
        $now = new \DateTimeImmutable();
        $today = new \DateTimeImmutable('today');
        $from = $today->modify('-' . (self::OVERVIEW_DAYS - 1) . ' days');
        $daily = [];
        $outcomes = array_fill_keys(self::OUTCOMES, 0);
        $rows = $this->analytics->auditDailyOutcomes($from->format('Y-m-d H:i:s'), $today->modify('+1 day')->format('Y-m-d H:i:s'));
        foreach ($rows as $row) {
            $daily[$row['day']] = ($daily[$row['day']] ?? 0) + $row['total'];
            $outcomes[$row['outcome']] = ($outcomes[$row['outcome']] ?? 0) + $row['total'];
        }

        $first = $this->analytics->auditFirstEntry();
        $began = $first !== null && substr($first, 0, 10) > $from->format('Y-m-d') ? $first : null;
        $hourly = $began !== null && substr($began, 0, 10) >= $today->modify('-1 day')->format('Y-m-d');
        $counts = $hourly
            ? $this->analytics->auditHourly(substr($began, 0, 13) . ':00:00', $now->modify('+1 hour')->format('Y-m-d H:00:00'))
            : $daily;

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $today->format('Y-m-d'),
            'total' => array_sum($daily),
            'today' => $daily[$today->format('Y-m-d')] ?? 0,
            'problems' => $outcomes['denied'] + $outcomes['failed'],
            'outcomes' => $outcomes,
            'began' => $began === null ? null : [
                'at' => $began,
                'day' => substr($began, 0, 10),
                'words' => self::dayWords(substr($began, 0, 10), $today),
                'since' => preg_replace('/^on /', '', self::dayWords(substr($began, 0, 10), $today)),
            ],
            'chart' => self::overviewChart($hourly ? 'hour' : 'day', $counts, $began ?? $from->format('Y-m-d 00:00:00'), $now, $began !== null),
        ];
    }

    /**
     * The overview's trend as chart input (pure): one point per hour or per day from $start (its hour, or
     * its day) up to now, the running hour or day last and marked partial, with the takeaway title and a
     * subtitle that says where the line starts.
     *
     * @param 'hour'|'day' $unit
     * @param array<string, int> $counts 'Y-m-d H:00:00' (hour) or 'Y-m-d' (day) => entries
     * @param string $start 'Y-m-d H:i:s': the trail's first entry when $fromFirst, else the window's first day
     * @return array{unit: string, labels: list<string>, tips: list<string>, values: list<int>, title: string, subtitle: string,
     *     xLabel: string, empty: string}
     */
    public static function overviewChart(string $unit, array $counts, string $start, \DateTimeImmutable $now, bool $fromFirst): array
    {
        $hour = $unit === 'hour';
        $today = $now->setTime(0, 0);
        $cursor = new \DateTimeImmutable($hour ? substr($start, 0, 13) . ':00:00' : substr($start, 0, 10));
        $last = $hour ? new \DateTimeImmutable($now->format('Y-m-d H:00:00')) : $today;
        $labels = [];
        $tips = [];
        $values = [];
        $peak = null;
        for (; $cursor <= $last; $cursor = $cursor->modify($hour ? '+1 hour' : '+1 day')) {
            $key = $cursor->format($hour ? 'Y-m-d H:00:00' : 'Y-m-d');
            $n = (int) ($counts[$key] ?? 0);
            $labels[] = $cursor->format($hour ? 'H:00' : 'j M');
            $tips[] = $hour
                ? $cursor->format('D j M, H:00') . "\u{2013}" . $cursor->modify('+1 hour')->format('H:00')
                : $cursor->format('D j M');
            $values[] = $n;
            if ($n > 0 && ($peak === null || $n > $peak[1])) {
                $peak = [$cursor, $n];
            }
        }

        $startWords = self::dayWords(substr($start, 0, 10), $today);
        if ($hour) {
            $title = $peak === null ? 'Audit events per hour' : 'Events peaked at ' . Chart::number($peak[1]) . ' in the hour from '
                . $peak[0]->format('H:00') . ($peak[0] < $today ? ' yesterday' : '');
            $subtitle = 'Audit events per hour since the audit trail began at ' . substr($start, 11, 5) . ' ' . $startWords
                . ' (this hour so far)';
        } else {
            $title = $peak === null ? 'Audit events per day' : 'Events peaked at ' . Chart::number($peak[1]) . ' on ' . $peak[0]->format('j M');
            $subtitle = $fromFirst
                ? 'Audit events per day since the audit trail began ' . $startWords . ' (today so far)'
                : 'Audit events per day, last ' . self::OVERVIEW_DAYS . ' days (today so far)';
        }

        return [
            'unit' => $unit,
            'labels' => $labels,
            'tips' => $tips,
            'values' => $values,
            'title' => $title,
            'subtitle' => $subtitle,
            'xLabel' => $hour ? 'Hour' : 'Day',
            'empty' => 'No audit events in the last ' . self::OVERVIEW_DAYS . ' days.',
        ];
    }

    /**
     * A day in words after "began": "today", "yesterday", "on 20 Sep" (the year when it is not this one).
     */
    private static function dayWords(string $day, \DateTimeImmutable $today): string
    {
        $date = new \DateTimeImmutable($day);

        return match ($day) {
            $today->format('Y-m-d') => 'today',
            $today->modify('-1 day')->format('Y-m-d') => 'yesterday',
            default => 'on ' . $date->format($date->format('Y') === $today->format('Y') ? 'j M' : 'j M Y'),
        };
    }

    /**
     * One page of entries grouped by the day they were recorded (newest first, as the page is), each day
     * with its heading words and how many entries matching the search it holds in all, so a day that runs
     * on over the next page says so. Day headings are plain rows of the table, never sticky.
     *
     * @param array<string, string|null> $criteria
     * @param list<array<string, mixed>> $entries presented entries, newest first
     * @return list<array{day: string, label: string, date: string, total: int, shown: int, entries: list<array<string, mixed>>}>
     */
    private function days(array $criteria, array $entries): array
    {
        if ($entries === []) {
            return [];
        }
        $groups = [];
        foreach ($entries as $entry) {
            $groups[substr((string) $entry['when'], 0, 10)][] = $entry;
        }
        $newest = (string) array_key_first($groups);
        $oldest = (string) array_key_last($groups);
        $totals = $this->reports->auditDayTotals(
            $criteria,
            $oldest . ' 00:00:00',
            (new \DateTimeImmutable($newest))->modify('+1 day')->format('Y-m-d 00:00:00'),
        );
        $today = new \DateTimeImmutable('today');
        $days = [];
        foreach ($groups as $day => $dayEntries) {
            $date = new \DateTimeImmutable((string) $day);
            $ago = (int) $date->diff($today)->format('%r%a');
            $days[] = [
                'day' => (string) $day,
                'label' => match (true) {
                    $ago === 0 => 'Today',
                    $ago === 1 => 'Yesterday',
                    $ago > 1 && $ago < 7 => $date->format('l'),
                    default => '',
                },
                'date' => $date->format($ago > 1 && $ago < 7 ? 'j F Y' : 'l j F Y'),
                'total' => max(count($dayEntries), (int) ($totals[(string) $day] ?? 0)),
                'shown' => count($dayEntries),
                'entries' => $dayEntries,
            ];
        }

        return $days;
    }

    /**
     * Entries matching the search, by outcome (every outcome listed, zeros included), for the summary
     * strip. Same criteria as the page, so the strip can never count what the search would not show.
     *
     * @param array<string, string|null>|null $criteria
     * @return array<string, int>
     */
    private function outcomeTotals(?array $criteria, int $total): array
    {
        $counts = array_fill_keys(self::OUTCOMES, 0);
        if ($criteria === null || $total === 0) {
            return $counts;
        }
        foreach ($this->reports->auditOutcomeTotals($criteria) as $outcome => $count) {
            $counts[$outcome] = $count;
        }

        return $counts;
    }

    /**
     * Translate form filters into repository criteria. Returns null when a filter names
     * something that does not exist (unknown actor, institution or subject), so the search
     * matches nothing rather than silently ignoring the filter.
     *
     * @param array<string, string|null> $filters
     * @return array<string, string|null>|null
     */
    private function criteria(array $filters): ?array
    {
        $criteria = [];
        $action = isset($filters['action']) ? strtolower(trim((string) $filters['action'])) : '';
        if ($action !== '') {
            $criteria[($filters['match'] ?? 'exact') === 'prefix' ? 'action_prefix' : 'action'] = $action;
        }
        if (($filters['outcome'] ?? null) !== null) {
            $criteria['outcome'] = $filters['outcome'];
        }
        if (($filters['actor'] ?? null) !== null) {
            $actor = $this->users->findByLogin(Hasher::normalise((string) $filters['actor'], Hasher::KIND_IDENTIFIER));
            if ($actor === null) {
                return null;
            }
            $criteria['actor_user_id'] = (string) $actor['id'];
        }
        if (($filters['institution'] ?? null) !== null) {
            $institution = $this->reports->institutionByCode(strtoupper((string) $filters['institution']));
            if ($institution === null) {
                return null;
            }
            $criteria['institution_id'] = (string) $institution['id'];
        }
        $type = $filters['subject_type'] ?? null;
        if ($type !== null) {
            $criteria['subject_type'] = $type;
            $reference = $filters['subject_reference'] ?? null;
            if ($reference !== null) {
                $id = isset(ReportRepository::SUBJECTS[$type])
                    ? $this->reports->subjectIdByReference($type, self::normaliseReference($type, (string) $reference))
                    : (string) $reference;
                if ($id === null) {
                    return null;
                }
                $criteria['subject_id'] = $id;
            }
        }
        $from = ($filters['from'] ?? null) !== null ? Validator::parseDate((string) $filters['from']) : null;
        $to = ($filters['to'] ?? null) !== null ? Validator::parseDate((string) $filters['to']) : null;
        if ($from !== null) {
            $criteria['start'] = $from->format('Y-m-d 00:00:00');
        }
        if ($to !== null) {
            $criteria['end'] = $to->modify('+1 day')->format('Y-m-d 00:00:00');
        }

        return $criteria;
    }

    /**
     * Shape rows for display: resolve subject references, mask UUIDs, name the actor.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function present(array $rows, bool $withNetwork): array
    {
        $subjects = [];
        foreach ($rows as $row) {
            if ($row['subject_type'] !== null && $row['subject_id'] !== null) {
                $subjects[] = ['type' => (string) $row['subject_type'], 'id' => (string) $row['subject_id']];
            }
        }
        $references = $subjects === [] ? [] : $this->reports->subjectReferences($subjects);

        return array_map(function (array $row) use ($references, $withNetwork): array {
            $subjectId = $row['subject_id'] !== null ? (string) $row['subject_id'] : null;
            $subject = null;
            if ($subjectId !== null) {
                $subject = $references[$row['subject_type'] . '|' . $subjectId]
                    ?? (Uuid::isValid(strtolower($subjectId)) ? '(internal record)' : self::mask($subjectId));
            }

            return [
                // For links only (the Merkle proof page); an id is never printed.
                'id' => (string) ($row['id'] ?? ''),
                'when' => (string) $row['created_at'],
                'actor' => $row['actor_name'] !== null
                    ? (string) $row['actor_name']
                    : ucfirst(str_replace(['_', '.'], ' ', (string) ($row['actor_role'] ?? 'anonymous'))),
                'actor_identifier' => $row['actor_identifier'] !== null ? (string) $row['actor_identifier'] : null,
                'actor_role' => $row['actor_role'] !== null ? (string) $row['actor_role'] : null,
                'institution' => $row['institution_name'] !== null ? (string) $row['institution_name'] : null,
                'action' => (string) $row['action'],
                'action_label' => AuditActionLabel::label((string) $row['action']),
                'subject_type' => $row['subject_type'] !== null ? (string) $row['subject_type'] : null,
                'subject' => $subject,
                'outcome' => (string) $row['outcome'],
                'purpose' => $row['purpose'] !== null ? self::mask((string) $row['purpose']) : null,
                // The same purpose for reading: "zrp_investigation" reads "ZRP investigation".
                'purpose_text' => $row['purpose'] !== null ? self::contextText((string) $row['purpose']) : null,
                'digest' => $row['query_digest'] !== null ? (string) $row['query_digest'] : null,
                'ip' => $withNetwork ? self::network($row['ip_address']) : null,
                'user_agent' => $withNetwork ? self::network($row['user_agent']) : null,
                'context' => self::presentContext($row['context'] !== null ? (string) $row['context'] : null),
                'context_pairs' => self::contextPairs($row['context'] !== null ? (string) $row['context'] : null),
            ];
        }, $rows);
    }

    /**
     * An IP address or user agent for display; NULL (an anonymous entry) becomes NOT_RECORDED.
     */
    private static function network(mixed $value): string
    {
        return $value === null || $value === '' ? self::NOT_RECORDED : (string) $value;
    }

    /**
     * Render the JSON context compactly with every UUID masked.
     */
    private static function presentContext(?string $json): ?string
    {
        if ($json === null || $json === '') {
            return null;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return self::mask($json);
        }
        $parts = [];
        foreach ($decoded as $key => $value) {
            $text = match (true) {
                $value === null => 'null',
                is_bool($value) => $value ? 'true' : 'false',
                is_scalar($value) => (string) $value,
                default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            };
            $parts[] = $key . '=' . self::mask($text);
        }

        return implode('; ', $parts);
    }

    /**
     * The JSON context for the screen as readable key/value pairs: keys in words ("pending_migrations"
     * reads "Pending migrations", "tenant_profile_id" reads "Tenant profile"), nested objects flattened
     * ("Queues · certificate requests"), yes/no for booleans, codes in words and every UUID masked.
     * The CSV export keeps the exact recorded context (presentContext()).
     *
     * @return list<array{key: string, value: string}>
     */
    private static function contextPairs(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [['key' => 'Details', 'value' => self::mask($json)]];
        }
        $pairs = [];
        foreach ($decoded as $key => $value) {
            $name = self::contextKey((string) $key);
            if (is_array($value) && $value !== [] && !array_is_list($value)) {
                foreach ($value as $subKey => $subValue) {
                    $pairs[] = ['key' => $name . ' · ' . lcfirst(self::contextKey((string) $subKey)), 'value' => self::contextValue($subValue)];
                }
                continue;
            }
            $pairs[] = ['key' => $name, 'value' => self::contextValue($value)];
        }

        return $pairs;
    }

    /**
     * A context key in words.
     */
    private static function contextKey(string $key): string
    {
        if (isset(self::CONTEXT_KEYS[$key])) {
            return self::CONTEXT_KEYS[$key];
        }
        $words = str_ends_with($key, '_id') && strlen($key) > 3 ? substr($key, 0, -3) : $key;

        return self::codeWords(trim(str_replace('.', '_', $words), '_'));
    }

    /**
     * A context value for reading (UUIDs masked).
     */
    private static function contextValue(mixed $value): string
    {
        return match (true) {
            $value === null => self::NOT_RECORDED,
            is_bool($value) => $value ? 'Yes' : 'No',
            is_int($value), is_float($value) => (string) $value,
            is_array($value) && array_is_list($value) => implode(', ', array_map(
                static fn (mixed $v): string => is_scalar($v) ? self::contextText((string) $v) : self::mask((string) json_encode($v)),
                $value,
            )),
            is_array($value) => self::mask((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            default => self::contextText((string) $value),
        };
    }

    /**
     * A recorded string for reading: a code ("institution_verification", "identity_summary,current_residence")
     * in words, a date as "27 Aug 2026", anything else as recorded (UUIDs masked).
     */
    private static function contextText(string $text): string
    {
        $text = self::mask($text);
        if (preg_match('/^[a-z]+(_[a-z0-9]+)*(,[a-z]+(_[a-z0-9]+)*)+$/', $text) === 1) {
            return implode(', ', array_map(static fn (string $code): string => self::codeWords($code), explode(',', $text)));
        }
        if (preg_match('/^[a-z]+(_[a-z0-9]+)+$/', $text) === 1) {
            return self::codeWords($text);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);

            return $date !== false ? $date->format('j M Y') : $text;
        }

        return $text;
    }

    /**
     * "institution_verification" reads "Institution verification"; acronyms keep their capitals
     * ("zrp_investigation" reads "ZRP investigation", "qr_token" reads "QR token").
     */
    private static function codeWords(string $code): string
    {
        $words = array_map(
            static fn (string $word): string => in_array($word, self::ACRONYMS, true) ? strtoupper($word) : $word,
            explode('_', $code),
        );

        return ucfirst(implode(' ', $words));
    }

    /**
     * Replace anything shaped like a UUID with "[id]".
     */
    private static function mask(string $text): string
    {
        return (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '[id]', $text);
    }

    /**
     * References are stored uppercase (stand numbers with single spaces); identifiers lowercase.
     */
    private static function normaliseReference(string $type, string $reference): string
    {
        return match ($type) {
            'user' => Hasher::normalise($reference, Hasher::KIND_IDENTIFIER),
            'property' => ReportService::normaliseStandNumber($reference),
            'unit' => trim($reference),
            default => strtoupper(trim($reference)),
        };
    }

    /**
     * Keyed digest of the filters (page excluded, so every page of one search shares a digest).
     *
     * @param array<string, string|null> $filters
     */
    private function digest(array $filters): string
    {
        unset($filters['page']);

        return $this->hasher->digest(array_filter($filters, static fn (mixed $v): bool => $v !== null && $v !== ''));
    }

    /**
     * @return array{reference: string, generated_at: string}
     */
    private function meta(): array
    {
        return ['reference' => Reference::make('RP'), 'generated_at' => $this->db->now()];
    }
}
