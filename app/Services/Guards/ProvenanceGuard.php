<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Who may see a record's provenance timeline (prompt "Visual and interactive features" 1; docs/CHAIN-ARCHITECTURE.md
 * §15, §18.3): exactly who may see the record itself. The timeline shows keys, hashes, blocks, transactions and
 * actors by role, never more than the record's own page, so it borrows the record's guard.
 *
 * Abilities:
 *   certificate  the holder (CertificateGuard 'view'), or the platform administrator, who reviews certificates
 *                through the request they decided (record: a certificate row with tenant_user_id)
 *   tenancy      whoever may view the tenancy (TenancyGuard 'view': its landlord institution's landlords, its tenant
 *                once it is sent, the administrator)
 *   property     whoever may view the property (PropertyGuard 'view': its managing landlords and the administrator)
 *                or read it as the council (PropertyGuard 'council_view')
 */
final class ProvenanceGuard extends Guard
{
    public function __construct(
        private readonly CertificateGuard $certificates,
        private readonly TenancyGuard $tenancies,
        private readonly PropertyGuard $properties,
    ) {
    }

    /**
     * @param array<string, mixed> $record the certificate, tenancy or property row
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        if ($record === []) {
            return false;
        }

        return match ($ability) {
            'certificate' => $user->isPlatformAdmin() || $this->certificates->can($user, 'view', $record),
            'tenancy' => $this->tenancies->can($user, 'view', $record),
            'property' => $this->properties->can($user, 'view', $record) || $this->properties->can($user, 'council_view', $record),
            default => false,
        };
    }
}
