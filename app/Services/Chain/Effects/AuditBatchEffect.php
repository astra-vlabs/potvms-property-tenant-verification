<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\UserRepository;
use App\Services\Chain\AuditBatchService;
use App\Services\Chain\ChainActions;

/**
 * BatchAnchored confirmed (anchor_audit_batch): the audit Merkle batch is anchored (audit_merkle_batches.status
 * 'anchored', AuditBatchService::markAnchored). Its entries' proofs now verify against a root on chain (TC33).
 */
final class AuditBatchEffect extends AbstractChainEffect
{
    protected const ACTIONS = [ChainActions::ANCHOR_AUDIT_BATCH];

    public function __construct(UserRepository $users, private readonly AuditBatchService $batches)
    {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        $this->batches->markAnchored((string) $anchor['record_id'], (string) $anchor['id']);
    }
}
