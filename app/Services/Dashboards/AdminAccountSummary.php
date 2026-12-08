<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\AuthUser;
use App\Repositories\AdminStatsRepository;
use App\Services\Guards\PlatformGuard;

/**
 * The stat tiles above the administrator's account list (§5.2): how many accounts of the role in
 * view are active, waiting for their email confirmation, suspended or deactivated, and how many active
 * ones are flagged for the access review. Counts only, like the dashboard's accounts chart, so nothing
 * here is audited separately (the list itself records account.list).
 */
final class AdminAccountSummary
{
    /** Role filter value => the noun the first tile uses ("Active tenants"). */
    private const NOUNS = [
        'tenant' => 'tenants',
        'landlord' => 'landlords',
        'institution' => 'institution staff',
        'platform_admin' => 'administrators',
    ];

    public function __construct(
        private readonly AdminStatsRepository $stats,
        private readonly PlatformGuard $guard,
    ) {
    }

    /**
     * @param string|null $role a users.role value, or null for every role
     * @return array{noun: string, total: int, active: int, pending: int, suspended: int, deactivated: int, flagged: int}
     */
    public function forRole(AuthUser $admin, ?string $role): array
    {
        $this->guard->authorize($admin, 'dashboard.view', []);
        $summary = ['active' => 0, 'pending' => 0, 'suspended' => 0, 'deactivated' => 0];
        $flagged = 0;
        foreach ($this->stats->accountsByStatus($role) as $row) {
            $summary[$row['status']] = ($summary[$row['status']] ?? 0) + $row['n'];
            // The access review covers active accounts only (UserRepository::flaggedForReview).
            if ($row['status'] === 'active') {
                $flagged += $row['flagged'];
            }
        }

        return [
            'noun' => self::NOUNS[$role ?? ''] ?? 'accounts',
            'total' => array_sum($summary),
            'active' => $summary['active'],
            'pending' => $summary['pending'],
            'suspended' => $summary['suspended'],
            'deactivated' => $summary['deactivated'],
            'flagged' => $flagged,
        ];
    }
}
