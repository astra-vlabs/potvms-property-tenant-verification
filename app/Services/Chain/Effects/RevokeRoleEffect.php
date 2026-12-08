<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\ChainAccountRepository;
use App\Repositories\UserRepository;
use App\Services\Audit;
use App\Services\Chain\ChainActions;

/**
 * RoleRevoked confirmed (revoke_role): the binding the revocation was made for no longer holds a role on chain,
 * if it still names the revoked wallet (a rebound binding already names its new wallet, which the revocation
 * does not concern; an unlinked binding is gone).
 */
final class RevokeRoleEffect extends AbstractChainEffect
{
    protected const ACTIONS = [ChainActions::REVOKE_ROLE];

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
        $binding = $this->accounts->find((string) $anchor['record_id']);
        if ($binding === null || strtolower((string) $binding['address']) !== $account || $binding['chain_role'] === null) {
            return;
        }
        $this->accounts->updateChainRole((string) $binding['id'], null);
        $this->audit->record('chain.wallet.role', 'chain_account', (string) $binding['id'], context: [
            'event' => 'revoked',
            'account' => $account,
            'anchor_id' => (string) $anchor['id'],
        ], actorUserId: (string) $binding['user_id']);
    }
}
