<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\UserRepository;
use App\Services\Chain\ChainActions;
use App\Services\TenancyChainService;

/**
 * TenancyRejected confirmed (reject_tenancy; chain-tenancy): the tenant declined the proposal, or the landlord
 * withdrew it, with their own wallet. MySQL records it as reject() / withdraw() do, with the reason the person
 * wrote (kept encrypted in chain_tenancy_intents meanwhile; the chain never saw it).
 */
final class TenancyRejectedEffect extends AbstractChainEffect
{
    protected const ACTIONS = [ChainActions::REJECT_TENANCY];

    public function __construct(UserRepository $users, private readonly TenancyChainService $tenancies)
    {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        $this->tenancies->applyRejection($anchor, $this->actor($anchor));
    }
}
