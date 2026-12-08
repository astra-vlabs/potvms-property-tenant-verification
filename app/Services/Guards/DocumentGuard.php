<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;

/**
 * Record-level rules for supporting documents (§5.11: "access by permission only").
 *
 * Records carry their owner context (see DocumentRepository): owner_type, owner_institution_id
 * (managing institution of a property / landlord institution of a tenancy) and tenant_user_id
 * (the tenant behind a profile, a verification request or a tenancy).
 *
 * Abilities:
 *   list       own workspace list (record ignored): a tenant, or a landlord bound to an institution
 *   list_all   platform-wide document list (record ignored): platform admin
 *   upload     an owner context: tenants attach to their own profile / verification requests;
 *              landlords attach to their own institution's properties / tenancies
 *   download   a documents row with owner context: the uploader's side (as for upload), the
 *              tenant of a tenancy for its lease agreement, or a platform admin (identity and
 *              certificate review)
 *
 * [Blueprint decision] Platform admins may download any document but never upload one: the
 * evidence always comes from the parties themselves, and the admin only reviews it.
 */
final class DocumentGuard extends Guard
{
    /** Owner types each side may attach documents to. */
    public const TENANT_OWNER_TYPES = ['tenant_profile', 'verification_request'];
    public const LANDLORD_OWNER_TYPES = ['property', 'tenancy'];

    /**
     * @param array<string, mixed> $record
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        return match ($ability) {
            'list' => $user->isTenant() || ($user->isLandlord() && $user->institutionId !== null),
            'list_all' => $user->isPlatformAdmin(),
            'upload' => $this->ownsOwner($user, $record),
            'download' => $user->isPlatformAdmin() || $this->ownsOwner($user, $record) || $this->isTenantsLease($user, $record),
            default => false,
        };
    }

    /**
     * The user is on the side that owns the record the document is (or would be) attached to.
     *
     * @param array<string, mixed> $record
     */
    private function ownsOwner(AuthUser $user, array $record): bool
    {
        $ownerType = (string) ($record['owner_type'] ?? '');
        if ($user->isTenant()) {
            return in_array($ownerType, self::TENANT_OWNER_TYPES, true)
                && isset($record['tenant_user_id'])
                && (string) $record['tenant_user_id'] === $user->id;
        }
        if ($user->isLandlord() && $user->institutionId !== null) {
            return in_array($ownerType, self::LANDLORD_OWNER_TYPES, true)
                && isset($record['owner_institution_id'])
                && (string) $record['owner_institution_id'] === $user->institutionId;
        }

        return false;
    }

    /**
     * A tenant may download the lease agreement of their own tenancy (uploaded by the landlord).
     *
     * @param array<string, mixed> $record
     */
    private function isTenantsLease(AuthUser $user, array $record): bool
    {
        return $user->isTenant()
            && ($record['owner_type'] ?? null) === 'tenancy'
            && ($record['document_type'] ?? null) === 'lease_agreement'
            && isset($record['tenant_user_id'])
            && (string) $record['tenant_user_id'] === $user->id;
    }
}
