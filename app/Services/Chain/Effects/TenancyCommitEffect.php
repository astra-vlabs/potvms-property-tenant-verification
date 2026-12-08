<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\UserRepository;
use App\Services\Chain\CertificateAnchoring;
use App\Services\Chain\ChainActions;
use App\Services\TenancyChainService;

/**
 * TenancyProposed / TenancyRecommitted confirmed (propose_tenancy, renew_tenancy; chain-tenancy): the landlord's
 * proposal, or a renewal's new commitment, is on chain. Neither changes MySQL: the invitation and the renewal
 * saved there first, and a proposal is not a residence record until the tenant confirms it (TC29).
 *
 * A renewal on chain also lets the tenancy's certificates that could not be anchored because they ran past the
 * term the chain held go out again (CertificateAnchoring::requeueAfterRenewal, CHAIN-ARCHITECTURE.md §18).
 */
final class TenancyCommitEffect extends AbstractChainEffect
{
    protected const ACTIONS = [ChainActions::PROPOSE_TENANCY, ChainActions::RENEW_TENANCY];

    public function __construct(
        UserRepository $users,
        private readonly TenancyChainService $tenancies,
        private readonly CertificateAnchoring $certificates,
    ) {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        $this->tenancies->applyCommit($anchor);
        if ($anchor['action'] === ChainActions::RENEW_TENANCY && is_string($anchor['genesis_hash'] ?? null)) {
            $this->certificates->requeueAfterRenewal((string) $anchor['record_id'], (string) $anchor['genesis_hash'], null);
        }
    }
}
