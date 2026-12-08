<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\UserRepository;
use App\Services\Chain\ChainActions;
use App\Services\TenancyChainService;

/**
 * TenancyEnded confirmed (end_tenancy; chain-tenancy): the tenant or the landlord ended the tenancy on chain with
 * a reason code. MySQL ends it as recordMoveOut(), terminate() or resolveDispute(…, 'ended') do, with the
 * move-out date and note the person entered, and revokes its certificates exactly as with the layer off (§6.3).
 */
final class TenancyEndedEffect extends AbstractChainEffect
{
    protected const ACTIONS = [ChainActions::END_TENANCY];

    public function __construct(UserRepository $users, private readonly TenancyChainService $tenancies)
    {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        $this->tenancies->applyEnd($anchor, $event, $this->actor($anchor));
    }
}
