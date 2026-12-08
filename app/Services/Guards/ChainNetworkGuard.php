<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Who may see the attestation network (prompt feature 6; /admin/chain/network and /audit/network):
 *
 *   network.view    the graph of on-chain attestations            the platform admin, or an auditor of an oversight
 *                                                                   institution (the body that judges whether the
 *                                                                   register's two-party claims hold, §15 F1)
 *   network.names   the register's names and links on the nodes   the platform admin only (it is their register);
 *                                                                   an auditor sees role labels ("Tenant 12")
 *
 * The record is empty: this is a platform-wide view.
 */
final class ChainNetworkGuard extends Guard
{
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return match ($ability) {
            'network.view' => $user->isPlatformAdmin()
                || ($user->isInstitution(AuthUser::INSTITUTION_AUDITOR) && $user->accessLevel === 'oversight'),
            'network.names' => $user->isPlatformAdmin(),
            default => false,
        };
    }
}
