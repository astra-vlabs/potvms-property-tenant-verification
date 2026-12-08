<?php

declare(strict_types=1);

namespace App\Services\Lookups;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\Hasher;
use App\Repositories\LookupRecordRepository;
use App\Services\Audit;
use App\Services\Guards\LookupGuard;

/**
 * The auditor's "Lookup activity" (/audit/lookups; new-upgrade/LOOKUPS-PLAN.md): every stakeholder lookup, who ran
 * it, in which role and institution, through which gate, for which purpose and with what outcome. Never the query
 * and never the result (lookup_records holds neither), and never the free-text purpose: only whether one was given.
 * Read-only; each page view is itself audited as lookup.activity.view with a digest of the filters.
 */
final class LookupActivityService
{
    public const PER_PAGE = 25;
    public const KINDS = ['landlord', 'zrp', 'verifier', 'zimra', 'council', 'admin'];
    public const OUTCOMES = ['success', 'submitted', 'no_match', 'denied'];
    public const SUMMARY_DAYS = 30;

    public const KIND_LABELS = [
        'landlord' => 'Landlord tenant lookup',
        'zrp' => 'ZRP person lookup',
        'verifier' => 'Customer lookup',
        'zimra' => 'ZIMRA property lookup',
        'council' => 'Council property lookup',
        'admin' => 'Administrator person history',
    ];

    public const GATE_LABELS = [
        'business_need' => 'Landlord business need',
        'supervised_request' => 'Supervised investigative request',
        'consent_history' => "Customer's history consent",
        'tax_purpose' => 'Tax purpose, property level only',
        'jurisdiction' => "Council's jurisdiction",
        'registry_duty' => 'Registry duty',
    ];

    public function __construct(
        private readonly LookupRecorder $recorder,
        private readonly LookupRecordRepository $records,
        private readonly Hasher $hasher,
        private readonly Audit $audit,
        private readonly Database $db,
    ) {
    }

    /**
     * @param array{kind: string|null, outcome: string|null} $filters
     * @return array<string, mixed>
     */
    public function page(AuthUser $user, array $filters, int $page): array
    {
        $this->recorder->authorize($user, LookupGuard::ACTIVITY);
        $filters = [
            'kind' => in_array($filters['kind'], self::KINDS, true) ? $filters['kind'] : null,
            'outcome' => in_array($filters['outcome'], self::OUTCOMES, true) ? $filters['outcome'] : null,
        ];
        $page = max(1, $page);

        return $this->db->transaction(function () use ($filters, $page): array {
            $since = date('Y-m-d H:i:s', strtotime('-' . self::SUMMARY_DAYS . ' days'));
            $rows = $this->records->activity($filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $total = $this->records->count($filters);
            $byKind = array_fill_keys(self::KINDS, 0);
            $byOutcome = array_fill_keys(self::OUTCOMES, 0);
            foreach ($this->records->totals($since) as $row) {
                $byKind[$row['lookup_kind']] = ($byKind[$row['lookup_kind']] ?? 0) + $row['n'];
                $byOutcome[$row['outcome']] = ($byOutcome[$row['outcome']] ?? 0) + $row['n'];
            }
            $this->audit->record(
                'lookup.activity.view',
                outcome: $rows === [] ? Audit::OUTCOME_NO_MATCH : Audit::OUTCOME_SUCCESS,
                queryDigest: $this->hasher->digest($filters + ['page' => $page]),
                context: ['page' => $page, 'results' => count($rows), 'total' => $total],
            );

            return [
                'rows' => $rows,
                'total' => $total,
                'page' => $page,
                'per_page' => self::PER_PAGE,
                'filters' => $filters,
                'by_kind' => $byKind,
                'by_outcome' => $byOutcome,
                'summary_days' => self::SUMMARY_DAYS,
                'kind_labels' => self::KIND_LABELS,
                'gate_labels' => self::GATE_LABELS,
                'purpose_labels' => $this->purposeLabels(),
            ];
        });
    }

    /**
     * kind => code => label, for every kind (the verifier's come from the verification purposes in settings).
     *
     * @return array<string, array<string, string>>
     */
    private function purposeLabels(): array
    {
        $out = [];
        foreach (self::KINDS as $kind) {
            foreach ($this->recorder->purposes($kind) as $purpose) {
                $out[$kind][$purpose['code']] = $purpose['label'];
            }
        }

        return $out;
    }
}
