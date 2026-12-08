<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Who may see and act on a chain_anchors row (docs/CHAIN-ARCHITECTURE.md §16):
 *
 *   view      the anchor's acting user, or the platform admin (the status JSON of the lifecycle indicator)
 *   post_tx   the acting user only, and only for a user-signed (Path A) anchor: the browser reports the
 *             transaction that user's wallet sent
 *
 * Nobody sees another user's anchors.
 */
final class ChainAnchorGuard extends Guard
{
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        $own = isset($record['actor_user_id']) && $record['actor_user_id'] === $user->id;

        return match ($ability) {
            'view' => $own || $user->isPlatformAdmin(),
            'post_tx' => $own && ($record['signing_path'] ?? null) === 'A',
            default => false,
        };
    }
}
