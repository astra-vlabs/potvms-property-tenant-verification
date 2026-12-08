<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\UserRepository;
use App\Services\Chain\ChainActions;
use App\Services\InvestigativeAccessService;

/**
 * AccessExpired confirmed (expire_access, the permissionless housekeeping announcement, §2 C13). Enforcement
 * never waited for it: isAccessActive stopped answering true at the expiry. POTVMS's own expiry job has
 * normally marked the grant expired already; if not, it is expired now exactly as that job does
 * (InvestigativeAccessService::applyChainExpiry: audit entry and §5.9 tenant notices). A grant POTVMS still
 * holds as running is a conflict (the two disagree on when access ends).
 */
final class ExpireAccessEffect extends AbstractChainEffect
{
    use ZrpEffectSupport;

    protected const ACTIONS = [ChainActions::EXPIRE_ACCESS];

    public function __construct(UserRepository $users, private readonly InvestigativeAccessService $access)
    {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        self::settle($this->access->applyChainExpiry((string) $anchor['record_id']));
    }
}
