<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\UserRepository;
use App\Services\Chain\ChainActions;
use App\Services\TenancyChainService;

/**
 * TenancyConfirmed confirmed (confirm_tenancy; chain-tenancy): the tenant's OWN wallet confirmed the proposal on
 * chain, and the indexer saw the event in a mined block from the wallet the tenant linked (§15 F6). Only now does
 * MySQL make the tenancy active (TC29), through TenancyService::applyChainConfirmation: confirmed_at, history,
 * the trust tier and the audit entry, as a confirmation does with the layer off. A tenancy already active is
 * left as it is; one that can no longer take it (declined meanwhile, an overlap in MySQL) is a state_conflict.
 */
final class TenancyConfirmedEffect extends AbstractChainEffect
{
    protected const ACTIONS = [ChainActions::CONFIRM_TENANCY];

    public function __construct(UserRepository $users, private readonly TenancyChainService $tenancies)
    {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        $this->tenancies->applyConfirmation($anchor, $event, $this->actor($anchor));
    }
}
