<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Hasher;
use App\Core\Uuid;
use App\Services\Analytics\AnalyticsRefreshService;

/**
 * Builders for the analytics module (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md; TC46–TC53): an area of
 * verified households in current tenancies in a city of its own (so a test's figures never mix with another's),
 * household members with dates of birth, institution users of each analytics type, and the snapshot refresh.
 */
final class AnalyticsFactory
{
    private HouseholdFactory $households;

    public function __construct(private readonly Factory $factory)
    {
        $this->households = new HouseholdFactory($factory);
    }

    /**
     * $count verified households, each the head's household in a current tenancy of its own single-occupancy
     * property in $city (a new landlord institution unless one is given). Every head gets the members in
     * $members (relationship => date of birth, or null for none).
     *
     * @param list<array{0: string, 1: string|null}> $members
     * @return array{city: string, institution_id: string, landlord_id: string, property_ids: list<string>, tenancy_ids: list<string>,
     *     household_ids: list<string>, profile_ids: list<string>, national_ids: list<string>, names: list<string>, references: list<string>}
     */
    public function area(int $count, string $city, array $members = [], array $opts = []): array
    {
        $institutionId = $opts['institution_id'] ?? $this->factory->institution('managing_agency');
        $landlordId = $opts['landlord_id'] ?? $this->factory->user('landlord', ['institution_id' => $institutionId]);
        $start = $opts['start_date'] ?? date('Y-m-d', strtotime('-24 months'));
        $out = ['city' => $city, 'institution_id' => $institutionId, 'landlord_id' => $landlordId, 'property_ids' => [], 'tenancy_ids' => [],
            'household_ids' => [], 'profile_ids' => [], 'national_ids' => [], 'names' => [], 'references' => []];
        for ($i = 0; $i < $count; $i++) {
            $propertyId = $this->factory->property($institutionId, $landlordId, [
                'city' => $city,
                'locality' => $opts['locality'] ?? 'Northside',
                'ward' => $opts['ward'] ?? 'Ward 9',
                'district' => $opts['district'] ?? null,
                'province' => $opts['province'] ?? null,
            ]);
            $name = 'Analytics Tenant ' . Hasher::randomCode(6);
            $tenant = $this->factory->tenant('tenancy_confirmed', [
                'full_name_encrypted' => $this->factory->crypto()->encrypt($name),
            ]);
            $tenancyId = $this->factory->tenancy($propertyId, $tenant['profile_id'], ['start_date' => $start]);
            [$householdId] = $this->households->household($tenant['profile_id'], $tenancyId, $tenant['user_id']);
            foreach ($members as [$relationship, $dob]) {
                $this->member($householdId, $tenant['user_id'], $relationship, $dob);
            }
            $out['property_ids'][] = $propertyId;
            $out['tenancy_ids'][] = $tenancyId;
            $out['household_ids'][] = $householdId;
            $out['profile_ids'][] = $tenant['profile_id'];
            $out['national_ids'][] = $tenant['national_id'];
            $out['names'][] = $name;
            $out['references'][] = (string) $this->factory->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$tenancyId]);
            $out['references'][] = (string) $this->factory->db->fetchValue('SELECT reference FROM households WHERE id = ?', [$householdId]);
            $out['references'][] = $tenant['tvms_reference'];
        }

        return $out;
    }

    /**
     * A household member without an account (a household_persons row), active or delisted at $delistedAt.
     */
    public function member(string $householdId, string $registeredBy, string $relationship, ?string $dob, ?string $delistedAt = null): string
    {
        $db = $this->factory->db;
        $crypto = $this->factory->crypto();
        $number = HouseholdFactory::nationalId();
        $hash = $this->factory->hasher()->lookup(Hasher::normalise($number, Hasher::KIND_NATIONAL_ID), Hasher::KIND_NATIONAL_ID);
        $personId = Uuid::v4();
        $registered = date('Y-m-d H:i:s', strtotime('-400 days'));
        $db->insert('household_persons', [
            'id' => $personId,
            'full_name_encrypted' => $crypto->encrypt('Member ' . Hasher::randomCode(5)),
            'date_of_birth_encrypted' => $dob !== null ? $crypto->encrypt($dob) : null,
            'id_type' => 'national_id',
            'id_number_encrypted' => $crypto->encrypt($number),
            'id_hash' => $hash,
            'created_by' => $registeredBy,
        ]);
        $memberId = Uuid::v4();
        $db->insert('household_members', [
            'id' => $memberId,
            'household_id' => $householdId,
            'person_type' => 'household_person',
            'household_person_id' => $personId,
            'relationship' => $relationship,
            'dependent_role' => $relationship === 'dependent' ? 'Maid' : null,
            'full_name_encrypted' => $crypto->encrypt('Member'),
            'date_of_birth_encrypted' => $dob !== null ? $crypto->encrypt($dob) : null,
            'identity_kind' => 'national_id',
            'identity_number_encrypted' => $crypto->encrypt($number),
            'identity_hash' => $hash,
            'status' => $delistedAt === null ? 'active' : 'delisted',
            'registered_at' => $registered,
            'registered_by' => $registeredBy,
            'delisted_at' => $delistedAt,
            'delisted_by' => $delistedAt !== null ? $registeredBy : null,
            'delisted_by_role' => $delistedAt !== null ? 'head' : null,
        ]);
        if ($delistedAt === null) {
            $db->insert('household_active_identities', ['identity_hash' => $hash, 'household_id' => $householdId, 'member_id' => $memberId]);
        }

        return $memberId;
    }

    /**
     * A user of an institution of $type with $role (e.g. a bank verifier, a ZIMRA verifier, a council endorser
     * whose jurisdiction is $jurisdiction).
     */
    public function institutionUser(string $roleKey, string $type, string $level = 'confirmation', ?string $jurisdiction = null): string
    {
        $institutionId = $this->factory->institution($type, $level, $jurisdiction !== null ? ['jurisdiction_city' => $jurisdiction] : []);

        return $this->factory->user($roleKey, ['institution_id' => $institutionId]);
    }

    /**
     * Today's snapshot, computed inside the test's transaction.
     *
     * @return array{date: string, rows: int, areas: int, pruned: int}
     */
    public function refresh(): array
    {
        return $this->factory->container->get(AnalyticsRefreshService::class)->refresh();
    }
}
