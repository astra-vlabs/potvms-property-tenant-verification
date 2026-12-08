<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Database;
use App\Repositories\UserRepository;
use App\Services\Audit;
use App\Services\Settings;

/**
 * Periodic access review (§5.2, §8.5): flag active accounts with no sign-in for
 * Settings::int('inactive_account_days') days. Flagged accounts appear on the administrator's
 * access review page (/admin/users/review) until confirmed or suspended/deactivated; a
 * sign-in clears the flag. Each flag is audited as account.flagged_for_review.
 */
final class FlagInactiveAccountsJob implements Job
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly Settings $settings,
        private readonly Audit $audit,
        private readonly Database $db,
    ) {
    }

    /**
     * CLI name used by bin/cron.php.
     */
    public function name(): string
    {
        return 'flag-inactive-accounts';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Flag active accounts with no sign-in for the configured number of days for access review';
    }

    /**
     * Flag every inactive account (one transaction, one audit entry per account).
     */
    public function run(): string
    {
        $days = $this->settings->int('inactive_account_days');

        $flagged = $this->db->transaction(function () use ($days): int {
            $accounts = $this->users->inactiveUnflagged($days);
            foreach ($accounts as $account) {
                $this->users->flagForReview((string) $account['id']);
                $this->audit->record(
                    'account.flagged_for_review',
                    'user',
                    (string) $account['id'],
                    context: ['inactive_days' => $days, 'role' => $account['role']],
                );
            }

            return count($accounts);
        });

        return "flagged {$flagged} account(s) inactive for {$days}+ days";
    }
}
