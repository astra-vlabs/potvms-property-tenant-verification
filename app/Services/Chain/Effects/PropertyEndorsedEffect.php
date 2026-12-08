<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\UserRepository;
use App\Services\Chain\ChainActions;
use App\Services\PropertyChainService;

/**
 * PropertyEndorsed confirmed (endorse_property; chain-tenancy): a council endorser's own wallet endorsed the
 * property on chain, pinning its stand hash and commitment (§12 F1). MySQL records the endorsement (status,
 * endorsed_by the endorser, endorsed_at) through PropertyService, only while the stored row still hashes to what
 * the council pinned (record_changed otherwise); an already endorsed property stays as it is.
 */
final class PropertyEndorsedEffect extends AbstractChainEffect
{
    protected const ACTIONS = [ChainActions::ENDORSE_PROPERTY];

    public function __construct(UserRepository $users, private readonly PropertyChainService $properties)
    {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        $this->properties->applyEndorsement($anchor, $event, $this->actor($anchor));
    }
}
