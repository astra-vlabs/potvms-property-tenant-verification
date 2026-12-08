<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Wallet bindings (chain_accounts, docs/CHAIN-ARCHITECTURE.md §16): every signed-in user reads, links and
 * unlinks their own binding and nobody else's. The record is the binding row, or ['user_id' => …] for a user
 * who has none yet.
 *
 *   view | bind | unbind   the binding's own user
 */
final class WalletGuard extends Guard
{
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        if (!in_array($ability, ['view', 'bind', 'unbind'], true)) {
            return false;
        }

        return isset($record['user_id']) && $record['user_id'] === $user->id;
    }
}
