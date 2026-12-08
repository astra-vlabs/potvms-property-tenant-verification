<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Password;
use App\Core\Uuid;

/**
 * Test data builders for the core entities. Every builder returns the new row's id and
 * accepts overrides for any column. Module-specific builders live in their own
 * tests/Support/<Module>Factory.php (e.g. PropertyFactory) and may use this class.
 *
 * Default password for every user: Factory::PASSWORD.
 */
final class Factory
{
    public const PASSWORD = 'Test-Pass-12345';

    private static ?string $hash = null;

    public function __construct(public readonly Container $container, public readonly Database $db)
    {
    }

    public function crypto(): Crypto
    {
        return $this->container->get(Crypto::class);
    }

    public function hasher(): Hasher
    {
        return $this->container->get(Hasher::class);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public function institution(string $type = 'managing_agency', string $accessLevel = 'none', array $overrides = []): string
    {
        $id = Uuid::v4();
        $this->db->insert('institutions', $overrides + [
            'id' => $id,
            'name' => 'Test ' . $type . ' ' . substr($id, 0, 6),
            'code' => strtoupper(substr(str_replace('-', '', $id), 0, 12)),
            'type' => $type,
            'access_level' => $accessLevel,
            'status' => 'active',
        ]);

        return $id;
    }

    /**
     * Create a user. Role keys: tenant, landlord, platform_admin, institution.<role>.
     * Landlords and institution users get a new institution unless institution_id is given.
     *
     * @param array<string, mixed> $overrides
     */
    public function user(string $roleKey = 'tenant', array $overrides = []): string
    {
        [$role, $institutionRole] = array_pad(explode('.', $roleKey, 2), 2, null);
        $institutionId = $overrides['institution_id'] ?? null;
        if ($institutionId === null && $role === 'landlord') {
            $institutionId = $this->institution('managing_agency', 'none');
        }
        if ($institutionId === null && $role === 'institution') {
            [$type, $level] = match ($institutionRole) {
                'officer', 'supervisor' => ['zrp', 'investigative'],
                'auditor' => ['audit_body', 'oversight'],
                default => ['bank', 'confirmation'],
            };
            $institutionId = $this->institution($type, $level);
        }

        $id = Uuid::v4();
        $this->db->insert('users', array_merge([
            'id' => $id,
            'identifier' => 'user-' . substr($id, 0, 13) . '@test.local',
            'display_name' => 'Test ' . $roleKey,
            'password_hash' => self::$hash ??= Password::hash(self::PASSWORD),
            'role' => $role,
            'institution_id' => $institutionId,
            'institution_role' => $institutionRole,
            'status' => 'active',
        ], $overrides, ['institution_id' => $institutionId]));

        return $id;
    }

    /**
     * Tenant user with an identity profile.
     *
     * @param array<string, mixed> $profileOverrides
     * @return array{user_id: string, profile_id: string, national_id: string, tvms_reference: string}
     */
    public function tenant(string $trustTier = 'identity_checked', array $profileOverrides = [], ?string $nationalId = null): array
    {
        $userId = $this->user('tenant');
        $nationalId ??= sprintf('%02d-%06d %s %02d', random_int(1, 99), random_int(100000, 999999), chr(random_int(65, 90)), random_int(10, 99));
        $reference = 'TV-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4);
        $profileId = Uuid::v4();
        $this->db->insert('tenant_profiles', $profileOverrides + [
            'id' => $profileId,
            'user_id' => $userId,
            'tvms_reference' => $reference,
            'full_name_encrypted' => $this->crypto()->encrypt('Test Tenant ' . substr($profileId, 0, 4)),
            'national_id_encrypted' => $this->crypto()->encrypt($nationalId),
            'national_id_hash' => $this->hasher()->lookup($nationalId, Hasher::KIND_NATIONAL_ID),
            'trust_tier' => $trustTier,
        ]);

        return ['user_id' => $userId, 'profile_id' => $profileId, 'national_id' => $nationalId, 'tvms_reference' => $reference];
    }

    /**
     * Property managed by an institution (endorsed by default).
     *
     * @param array<string, mixed> $overrides
     */
    public function property(string $institutionId, string $createdBy, array $overrides = []): string
    {
        $id = Uuid::v4();
        $this->db->insert('properties', $overrides + [
            'id' => $id,
            'stand_number' => 'STAND ' . strtoupper(substr(str_replace('-', '', $id), 0, 10)),
            'address_encrypted' => $this->crypto()->encrypt('12 Test Avenue, Avondale'),
            'city' => 'Harare',
            'locality' => 'Avondale',
            'property_type' => 'residential',
            'occupancy_type' => 'single',
            'endorsement_status' => 'endorsed',
            'managed_by_institution_id' => $institutionId,
            'created_by' => $createdBy,
        ]);
        $this->db->insert('property_management_history', [
            'id' => Uuid::v4(),
            'property_id' => $id,
            'institution_id' => $institutionId,
            'from_date' => date('Y-m-d'),
            'changed_by' => $createdBy,
        ]);

        return $id;
    }

    /**
     * Tenancy (active by default) between a property and a tenant profile.
     *
     * @param array<string, mixed> $overrides
     */
    public function tenancy(string $propertyId, string $tenantProfileId, array $overrides = []): string
    {
        $property = $this->db->fetchOne('SELECT managed_by_institution_id, created_by FROM properties WHERE id = ?', [$propertyId]);
        $id = Uuid::v4();
        $status = $overrides['status'] ?? 'active';
        $this->db->insert('tenancies', $overrides + [
            'id' => $id,
            'reference' => 'TN-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4),
            'property_id' => $propertyId,
            'tenant_profile_id' => $tenantProfileId,
            'landlord_institution_id' => $property['managed_by_institution_id'],
            'created_by' => $property['created_by'],
            'start_date' => date('Y-m-d', strtotime('-30 days')),
            'end_date' => null,
            'status' => $status,
            'confirmed_at' => $status === 'active' ? date('Y-m-d H:i:s') : null,
        ]);

        return $id;
    }

    /**
     * The landlord user + institution + endorsed property + tenant + active tenancy, in one call.
     *
     * @return array{landlord_id: string, institution_id: string, property_id: string,
     *               tenant: array{user_id: string, profile_id: string, national_id: string, tvms_reference: string},
     *               tenancy_id: string}
     */
    public function activeTenancyScenario(): array
    {
        $institutionId = $this->institution('managing_agency');
        $landlordId = $this->user('landlord', ['institution_id' => $institutionId]);
        $propertyId = $this->property($institutionId, $landlordId);
        $tenant = $this->tenant('tenancy_confirmed');
        $tenancyId = $this->tenancy($propertyId, $tenant['profile_id']);

        return [
            'landlord_id' => $landlordId,
            'institution_id' => $institutionId,
            'property_id' => $propertyId,
            'tenant' => $tenant,
            'tenancy_id' => $tenancyId,
        ];
    }
}
