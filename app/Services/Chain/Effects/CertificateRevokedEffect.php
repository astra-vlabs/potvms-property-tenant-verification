<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Repositories\CertificateRepository;
use App\Repositories\UserRepository;
use App\Services\CertificateService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ReasonCodes;

/**
 * CertificateRevoked confirmed (revoke_certificate). POTVMS revokes a certificate before it queues the chain
 * revocation (the administrator's, an address change), so the row normally shows it already: nothing changes.
 * A certificate the chain revoked while the register still holds it valid is revoked now through
 * CertificateService::revokeConfirmedOnChain (audited certificate.revoke, reason chain_revocation), so the
 * public check never says "valid" for something the chain has withdrawn. Idempotent.
 *
 * Revocations the chain derives by itself (a tenancy's end, §2 C11) have no transaction and so no effect.
 */
final class CertificateRevokedEffect extends AbstractChainEffect
{
    protected const ACTIONS = [ChainActions::REVOKE_CERTIFICATE];

    public function __construct(
        UserRepository $users,
        private readonly CertificateRepository $certificates,
        private readonly CertificateService $service,
    ) {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        $id = (string) $anchor['record_id'];
        if ($this->certificates->find($id) === null) {
            throw new ChainEffectException('record_missing');
        }
        if ($event !== [] && self::arg($event, 'key') !== strtolower((string) $anchor['record_key'])) {
            throw new ChainEffectException('key_mismatch');
        }
        $code = (int) self::arg($event, 'reasonCode');
        $this->service->revokeConfirmedOnChain($id, ReasonCodes::isCertificateRevokeReason($code) ? $code : ReasonCodes::CERTIFICATE_OTHER);
    }
}
