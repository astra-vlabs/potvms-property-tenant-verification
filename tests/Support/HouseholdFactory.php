<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Hasher;
use App\Core\Uuid;

/**
 * Builders for the Households module (migration 181). Rows are written exactly as
 * HouseholdService writes them: encrypted names and numbers, lookup hashes, and one
 * household_active_identities row per active membership.
 */
final class HouseholdFactory
{
    public function __construct(private readonly Factory $factory)
    {
    }

    /**
     * A head of household: landlord + endorsed property + identity-checked tenant with a current
     * (active, started) tenancy, and optionally a household in it.
     *
     * @return array{scenario: array<string, mixed>, household_id: string|null, head_member_id: string|null}
     */
    public function head(?string $status = 'active'): array
    {
        $scenario = $this->factory->activeTenancyScenario();
        if ($status === null) {
            return ['scenario' => $scenario, 'household_id' => null, 'head_member_id' => null];
        }
        [$householdId, $memberId] = $this
            ->household($scenario['tenant']['profile_id'], $scenario['tenancy_id'], $scenario['tenant']['user_id'], $status);

        return ['scenario' => $scenario, 'household_id' => $householdId, 'head_member_id' => $memberId];
    }

    /**
     * A household for an existing profile and tenancy, with its head member.
     *
     * @return array{0: string, 1: string} [household id, head member id]
     */
    public function household(string $profileId, string $tenancyId, string $userId, string $status = 'active'): array
    {
        $db = $this->factory->db;
        $profile = $db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$profileId]);
        $id = Uuid::v4();
        $db->insert('households', [
            'id' => $id,
            'reference' => 'HH-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4),
            'head_tenant_profile_id' => $profileId,
            'tenancy_id' => $tenancyId,
            'status' => $status,
            'verified_at' => $status === 'active' ? date('Y-m-d H:i:s', strtotime('-1 hour')) : null,
            'created_by' => $userId,
            'created_at' => date('Y-m-d H:i:s', strtotime('-2 hours')),
        ]);
        $memberId = Uuid::v4();
        $db->insert('household_members', [
            'id' => $memberId,
            'household_id' => $id,
            'person_type' => 'tenant_profile',
            'tenant_profile_id' => $profileId,
            'relationship' => 'head_of_household',
            'full_name_encrypted' => $profile['full_name_encrypted'],
            'identity_kind' => 'national_id',
            'identity_number_encrypted' => $profile['national_id_encrypted'],
            'identity_hash' => $profile['national_id_hash'],
            'status' => 'active',
            'registered_at' => date('Y-m-d H:i:s', strtotime('-2 hours')),
            'registered_by' => $userId,
        ]);
        $db->insert('household_active_identities', ['identity_hash' => $profile['national_id_hash'], 'household_id' => $id,
            'member_id' => $memberId]);

        return [$id, $memberId];
    }

    /**
     * A random well-formed national ID number.
     */
    public static function nationalId(): string
    {
        return sprintf('%02d-%06d %s %02d', random_int(1, 99), random_int(100000, 999999), chr(random_int(65, 90)), random_int(10, 99));
    }

    /**
     * The form fields for registering a member.
     *
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    public static function memberForm(string $relationship = 'child', array $overrides = []): array
    {
        return $overrides + [
            'full_name' => 'Chiedza Test ' . Hasher::randomCode(4),
            'relationship' => $relationship,
            'id_type' => 'national_id',
            'identity_number' => self::nationalId(),
            'date_of_birth' => '2001-04-12',
            'dependent_role' => $relationship === 'dependent' ? 'Maid' : '',
        ];
    }
}
