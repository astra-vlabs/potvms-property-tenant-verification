<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Who may see and use the integrity layer (docs/CHAIN-ARCHITECTURE.md §9, §12):
 *
 *   integrity.view   the admin integrity panel and one record's comparison     platform admin
 *   integrity.diff   the field-level diff WITH the committed and current values  platform admin (it is their register)
 *   integrity.run    run the full check now                                     platform admin
 *   demo.tamper      "Simulate tampering" and its restore (demo mode only)      platform admin
 *   proof.view       an audit entry's Merkle proof (leaf, path, root, anchor)   platform admin, or an auditor of an
 *                                                                              oversight institution (as the audit log)
 *
 * The record is empty for these platform-wide views.
 */
final class ChainIntegrityGuard extends Guard
{
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return match ($ability) {
            'integrity.view', 'integrity.diff', 'integrity.run', 'demo.tamper' => $user->isPlatformAdmin(),
            'proof.view' => $user->isPlatformAdmin()
                || ($user->isInstitution(AuthUser::INSTITUTION_AUDITOR) && $user->accessLevel === 'oversight'),
            default => false,
        };
    }
}
