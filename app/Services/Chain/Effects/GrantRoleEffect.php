<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\ChainAccountRepository;
use App\Repositories\UserRepository;
use App\Services\Audit;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainRoles;

/**
 * RoleGranted confirmed (grant_role): the binding the grant was made for (chain_anchors.record_id) now holds
 * that role on chain (chain_accounts.chain_role), if it still names the granted wallet. A binding since
 * unlinked or moved to another wallet is left alone (its own revoke or grant settles it).
 */
final class GrantRoleEffect extends AbstractChainEffect
{
    protected const ACTIONS = [ChainActions::GRANT_ROLE];

    public function __construct(
        UserRepository $users,
        private readonly ChainAccountRepository $accounts,
        private readonly Audit $audit,
    ) {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        $account = self::arg($event, 'account');
        $role = (int) self::arg($event, 'role');
        $binding = $this->accounts->find((string) $anchor['record_id']);
        if ($binding === null || strtolower((string) $binding['address']) !== $account || $role === 0) {
            return;
        }
        if ($binding['chain_role'] !== null && (int) $binding['chain_role'] === $role) {
            return;
        }
        $this->accounts->updateChainRole((string) $binding['id'], $role);
        $this->audit->record('chain.wallet.role', 'chain_account', (string) $binding['id'], context: [
            'event' => 'granted',
            'account' => $account,
            'role' => ChainRoles::name($role),
            'anchor_id' => (string) $anchor['id'],
        ], actorUserId: (string) $binding['user_id']);
    }
}
