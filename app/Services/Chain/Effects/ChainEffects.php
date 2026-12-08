<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

/**
 * THE registry of chain effects (docs/CHAIN-ARCHITECTURE.md §16): every class that turns a confirmed anchor
 * into a POTVMS change is listed here, once. ChainSyncService resolves them from the container (constructor
 * autowiring) and asks each supports($action); exactly one effect may support an action (ChainEffectsTest).
 *
 * To add effects: write App\Services\Chain\Effects\<Name>Effect implements ChainEffect (extend
 * AbstractChainEffect for the actor() helper), then add its class to YOUR module's list below. Each module owns
 * one list so parallel work does not collide. An action no effect supports is simply marked applied.
 */
final class ChainEffects
{
    /** chain-core: wallet roles and audit batches. */
    private const CORE = [
        GrantRoleEffect::class,
        RevokeRoleEffect::class,
        AuditBatchEffect::class,
    ];

    /** chain-tenancy (§2 of chain.css): property anchoring, council endorsement, tenancy attestation. */
    private const TENANCY = [
        PropertyCommitEffect::class,
        PropertyEndorsedEffect::class,
        TenancyCommitEffect::class,
        TenancyConfirmedEffect::class,
        TenancyRejectedEffect::class,
        TenancyEndedEffect::class,
    ];

    /** chain-integrity (§3): certificates (issue, revoke, import) and integrity. */
    private const INTEGRITY = [
        CertificateIssuedEffect::class,
        CertificateRevokedEffect::class,
    ];

    /** chain-zrp (§4): investigative access requests, decisions, extensions, revocations. */
    private const ZRP = [
        DecideAccessEffect::class,
        ExtendAccessEffect::class,
        RevokeAccessEffect::class,
        ExpireAccessEffect::class,
    ];

    /**
     * @return list<class-string<ChainEffect>>
     */
    public static function handlers(): array
    {
        return array_values(array_merge(self::CORE, self::TENANCY, self::INTEGRITY, self::ZRP));
    }
}
