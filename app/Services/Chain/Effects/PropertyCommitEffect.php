<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\UserRepository;
use App\Services\Chain\ChainActions;
use App\Services\PropertyChainService;

/**
 * PropertyAnchored / PropertyRecommitted confirmed (anchor_property, recommit_property; chain-tenancy): the
 * landlord's commitment is on chain. The property saved in MySQL before it was committed (§7), so nothing
 * changes there; the property must still exist (record_missing otherwise).
 */
final class PropertyCommitEffect extends AbstractChainEffect
{
    protected const ACTIONS = [ChainActions::ANCHOR_PROPERTY, ChainActions::RECOMMIT_PROPERTY];

    public function __construct(UserRepository $users, private readonly PropertyChainService $properties)
    {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        $this->properties->applyCommit($anchor);
    }
}
