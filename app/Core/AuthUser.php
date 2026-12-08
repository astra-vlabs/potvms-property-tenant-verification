<?php

declare(strict_types=1);

namespace App\Core;

/**
 * The authenticated user for the current request, loaded fresh from the database by AuthMiddleware.
 */
final class AuthUser
{
    public const ROLE_TENANT = 'tenant';
    public const ROLE_LANDLORD = 'landlord';
    public const ROLE_INSTITUTION = 'institution';
    public const ROLE_PLATFORM_ADMIN = 'platform_admin';

    public const INSTITUTION_VERIFIER = 'verifier';
    public const INSTITUTION_OFFICER = 'officer';
    public const INSTITUTION_SUPERVISOR = 'supervisor';
    public const INSTITUTION_AUDITOR = 'auditor';
    /** A council's staff member who endorses properties (docs/CHAIN-ARCHITECTURE.md §2 C9). */
    public const INSTITUTION_ENDORSER = 'endorser';

    public function __construct(
        public readonly string $id,
        public readonly string $identifier,
        public readonly string $displayName,
        public readonly string $role,
        public readonly ?string $institutionId,
        public readonly ?string $institutionRole,
        public readonly ?string $institutionName,
        public readonly ?string $institutionType,
        public readonly ?string $accessLevel,
    ) {
    }

    /**
     * Build from a joined users + institutions row (see UserRepository::findAuthRow).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['id'],
            (string) $row['identifier'],
            (string) $row['display_name'],
            (string) $row['role'],
            isset($row['institution_id']) ? (string) $row['institution_id'] : null,
            isset($row['institution_role']) ? (string) $row['institution_role'] : null,
            isset($row['institution_name']) ? (string) $row['institution_name'] : null,
            isset($row['institution_type']) ? (string) $row['institution_type'] : null,
            isset($row['access_level']) ? (string) $row['access_level'] : null,
        );
    }

    /**
     * Role key used by RoleMiddleware: "tenant", "landlord", "platform_admin" or "institution.<role>".
     */
    public function roleKey(): string
    {
        if ($this->role === self::ROLE_INSTITUTION) {
            return self::ROLE_INSTITUTION . '.' . (string) $this->institutionRole;
        }

        return $this->role;
    }

    public function isTenant(): bool
    {
        return $this->role === self::ROLE_TENANT;
    }

    public function isLandlord(): bool
    {
        return $this->role === self::ROLE_LANDLORD;
    }

    public function isPlatformAdmin(): bool
    {
        return $this->role === self::ROLE_PLATFORM_ADMIN;
    }

    public function isInstitution(?string $institutionRole = null): bool
    {
        if ($this->role !== self::ROLE_INSTITUTION) {
            return false;
        }

        return $institutionRole === null || $this->institutionRole === $institutionRole;
    }

    /**
     * Home path of this user's workspace.
     */
    public function homePath(): string
    {
        return match ($this->roleKey()) {
            'tenant' => '/tenant',
            'landlord' => '/landlord',
            'platform_admin' => '/admin',
            'institution.officer', 'institution.supervisor' => '/zrp',
            'institution.auditor' => '/audit',
            'institution.endorser' => '/council',
            default => '/institution',
        };
    }
}
