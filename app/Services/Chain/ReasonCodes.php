<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * The PHP mirror of contracts/REASON-CODES.md: uint8 codes written on chain in place of free text (the
 * text stays in MySQL; it may identify a person). The two lists must stay identical, and the contracts
 * reject any other code with InvalidReasonCode. 0 means "no reason" and is never a valid code.
 */
final class ReasonCodes
{
    // TenancyAttestation.endTenancy / importTenancy (ENDED)
    public const TENANCY_LEASE_COMPLETED = 1;
    public const TENANCY_TERMINATED_EARLY = 2;
    public const TENANCY_DISPUTE_ENDED = 3;
    public const TENANCY_OTHER = 255;

    // CertificateRegistry.revokeCertificate / importCertificate
    public const CERTIFICATE_TENANCY_ENDED = 1;
    public const CERTIFICATE_ADDRESS_CHANGED = 2;
    public const CERTIFICATE_ADMIN_REVOKED = 3;
    public const CERTIFICATE_OTHER = 255;

    public const TENANCY_END = [
        self::TENANCY_LEASE_COMPLETED => 'LEASE_COMPLETED',
        self::TENANCY_TERMINATED_EARLY => 'TERMINATED_EARLY',
        self::TENANCY_DISPUTE_ENDED => 'DISPUTE_ENDED',
        self::TENANCY_OTHER => 'OTHER',
    ];

    public const CERTIFICATE_REVOKE = [
        self::CERTIFICATE_TENANCY_ENDED => 'TENANCY_ENDED',
        self::CERTIFICATE_ADDRESS_CHANGED => 'ADDRESS_CHANGED',
        self::CERTIFICATE_ADMIN_REVOKED => 'ADMIN_REVOKED',
        self::CERTIFICATE_OTHER => 'OTHER',
    ];

    /** POTVMSRegistry.Role (enum order). */
    public const ROLE_NONE = 0;
    public const ROLE_PLATFORM_ADMIN = 1;
    public const ROLE_ISSUER = 2;
    public const ROLE_COUNCIL = 3;
    public const ROLE_LANDLORD = 4;
    public const ROLE_TENANT = 5;
    public const ROLE_INSTITUTION = 6;
    public const ROLE_ZRP_OFFICER = 7;
    public const ROLE_ZRP_SUPERVISOR = 8;
    public const ROLE_AUDITOR = 9;

    public const ROLES = [
        self::ROLE_NONE => 'NONE',
        self::ROLE_PLATFORM_ADMIN => 'PLATFORM_ADMIN',
        self::ROLE_ISSUER => 'ISSUER',
        self::ROLE_COUNCIL => 'COUNCIL',
        self::ROLE_LANDLORD => 'LANDLORD',
        self::ROLE_TENANT => 'TENANT',
        self::ROLE_INSTITUTION => 'INSTITUTION',
        self::ROLE_ZRP_OFFICER => 'ZRP_OFFICER',
        self::ROLE_ZRP_SUPERVISOR => 'ZRP_SUPERVISOR',
        self::ROLE_AUDITOR => 'AUDITOR',
    ];

    /** POTVMSRegistry access levels by institutions.access_level (§4.3). */
    public const ACCESS_LEVELS = [
        'none' => 0,
        'validity' => 1,
        'confirmation' => 2,
        'investigative' => 3,
        'oversight' => 4,
    ];

    public static function isTenancyEndReason(int $code): bool
    {
        return isset(self::TENANCY_END[$code]);
    }

    public static function isCertificateRevokeReason(int $code): bool
    {
        return isset(self::CERTIFICATE_REVOKE[$code]);
    }
}
