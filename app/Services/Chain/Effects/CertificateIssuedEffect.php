<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\CertificateRepository;
use App\Repositories\UserRepository;
use App\Services\Chain\ChainActions;

/**
 * CertificateIssued / CertificateImported confirmed (issue_certificate, import_certificate). A certificate is a
 * Path B write: POTVMS issued it in MySQL first (TC35) and only then queued its anchor, so the confirmation
 * changes no domain row. It checks that the chain and the register still describe the same certificate:
 *  - the certificate row still exists ('record_missing' otherwise);
 *  - the event names the key the anchor was prepared under (the verify token's key, §2 C2; 'key_mismatch').
 * Idempotent: a second run finds the same answer. The anchor's applied_at (and chain.anchor.apply) is the record
 * that the certificate is on chain; the integrity checker compares its commitment from then on.
 */
final class CertificateIssuedEffect extends AbstractChainEffect
{
    protected const ACTIONS = [ChainActions::ISSUE_CERTIFICATE, ChainActions::IMPORT_CERTIFICATE];

    public function __construct(UserRepository $users, private readonly CertificateRepository $certificates)
    {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        if ($this->certificates->find((string) $anchor['record_id']) === null) {
            throw new ChainEffectException('record_missing');
        }
        if ($event !== [] && self::arg($event, 'key') !== strtolower((string) $anchor['record_key'])) {
            throw new ChainEffectException('key_mismatch');
        }
    }
}
