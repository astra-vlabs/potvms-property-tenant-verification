<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Who may read the chain layer's operations views (prompt "Chain Health Dashboard", "Embedded Block Explorer",
 * "Integrity Heartbeat"; docs/CHAIN-ARCHITECTURE.md §13, §15 F3):
 *
 *   health.view      the chain health dashboard and the integrity heartbeat: block height, indexer lag, anchors,
 *                    gas and daily integrity runs. Aggregate, technical figures with no record content and no
 *                    person: the platform admin, and read-only an auditor of an oversight institution (the
 *                    heartbeat is the register's standing claim that it has not been quietly edited, and oversight
 *                    is who that claim is for).
 *   explorer.view    the block explorer: every transaction with its sender resolved to the POTVMS account behind
 *                    the wallet (a name) and the record it concerns (a reference). The platform admin only: it is
 *                    their register and their wallet map (chain_accounts).
 *
 * The record is empty for these platform-wide views.
 */
final class ChainOpsGuard extends Guard
{
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return match ($ability) {
            'health.view' => $user->isPlatformAdmin()
                || ($user->isInstitution(AuthUser::INSTITUTION_AUDITOR) && $user->accessLevel === 'oversight'),
            'health.manage', 'explorer.view' => $user->isPlatformAdmin(),
            default => false,
        };
    }
}
