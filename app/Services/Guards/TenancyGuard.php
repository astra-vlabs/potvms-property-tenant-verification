<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;
use App\Repositories\TenantProfileRepository;

/**
 * Record-level policy for tenancies (POTVMS.md §8.3, §4.2, §5.5).
 *
 * Landlord abilities (the tenancy's landlord institution must be the user's institution):
 *   view, update, send, withdraw, renew, end, terminate, dispute, resolve
 * Landlord abilities checked against a PROPERTY row (managed_by_institution_id):
 *   create
 * Tenant abilities (the tenancy's tenant_profile_id must be the user's own profile, and the
 * tenancy must not be a draft — drafts stay private to the landlord until sent):
 *   view, confirm, reject, move_out
 * Collection abilities (record = []):
 *   list_landlord, tenant_lookup  (landlord with an institution)
 *   list_tenant                   (tenant)
 *
 * The platform administrator may only `view` (reviewing a certificate request needs the
 * tenancy) and can never create or change a tenancy (§4.2). Institution users have no
 * tenancy abilities. Status rules (which transitions are legal) live in TenancyService;
 * this guard only answers "is this the right user for this record?".
 */
final class TenancyGuard extends Guard
{
    private const LANDLORD_ABILITIES = ['view', 'update', 'send', 'withdraw', 'renew', 'end', 'terminate', 'dispute', 'resolve'];

    private const TENANT_ABILITIES = ['view', 'confirm', 'reject', 'move_out'];

    /** @var array<string, string|null> user id => tenant profile id (per request) */
    private array $profileIds = [];

    public function __construct(private readonly TenantProfileRepository $profiles)
    {
    }

    /**
     * @param array<string, mixed> $record a tenancies row, a properties row (create) or [] (collections)
     */
    public function can(AuthUser $user, string $ability, array $record): bool
    {
        if ($user->isLandlord()) {
            return $this->landlordCan($user, $ability, $record);
        }
        if ($user->isTenant()) {
            return $this->tenantCan($user, $ability, $record);
        }
        if ($user->isPlatformAdmin()) {
            return $ability === 'view' && $record !== [];
        }

        return false;
    }

    /**
     * The signed-in tenant's profile id, or null when the tenant has no identity profile yet.
     */
    public function tenantProfileId(AuthUser $user): ?string
    {
        if (!$user->isTenant()) {
            return null;
        }
        if (!array_key_exists($user->id, $this->profileIds)) {
            $profile = $this->profiles->findByUserId($user->id);
            $this->profileIds[$user->id] = $profile !== null ? (string) $profile['id'] : null;
        }

        return $this->profileIds[$user->id];
    }

    /**
     * @param array<string, mixed> $record
     */
    private function landlordCan(AuthUser $user, string $ability, array $record): bool
    {
        if ($user->institutionId === null) {
            return false;
        }
        if ($ability === 'list_landlord' || $ability === 'tenant_lookup') {
            return true;
        }
        if ($ability === 'create') {
            return isset($record['managed_by_institution_id'])
                && $record['managed_by_institution_id'] === $user->institutionId;
        }

        return in_array($ability, self::LANDLORD_ABILITIES, true)
            && isset($record['landlord_institution_id'])
            && $record['landlord_institution_id'] === $user->institutionId;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function tenantCan(AuthUser $user, string $ability, array $record): bool
    {
        if ($ability === 'list_tenant') {
            return true;
        }
        if (!in_array($ability, self::TENANT_ABILITIES, true)) {
            return false;
        }
        // A draft is the landlord's work in progress: invisible to the tenant until it is sent.
        if (($record['status'] ?? null) === 'draft') {
            return false;
        }
        $profileId = $this->tenantProfileId($user);

        return $profileId !== null
            && isset($record['tenant_profile_id'])
            && $record['tenant_profile_id'] === $profileId;
    }
}
