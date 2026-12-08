<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\UserRepository;
use App\Services\Chain\ChainActions;
use App\Services\InvestigativeAccessService;

/**
 * AccessRevoked confirmed (revoke_access; docs/CHAIN-ZRP.md). POTVMS revokes a grant at once and offers the
 * same revocation for signing on chain, so this normally finds it revoked and changes nothing. A grant still
 * active in POTVMS is revoked as the signer (InvestigativeAccessService::applyChainRevocation: its guard, its
 * audit entry, the §5.9 tenant notices); a request that was never approved is a conflict.
 */
final class RevokeAccessEffect extends AbstractChainEffect
{
    use ZrpEffectSupport;

    protected const ACTIONS = [ChainActions::REVOKE_ACCESS];

    public function __construct(UserRepository $users, private readonly InvestigativeAccessService $access)
    {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        self::settle($this->access->applyChainRevocation($this->actor($anchor), (string) $anchor['record_id'], self::chainMeta($anchor)));
    }
}
