<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Hasher;
use App\Core\Uuid;

/**
 * Builders for the stakeholder lookups (new-upgrade/LOOKUPS-PLAN.md; TC60–TC69): one identity-checked tenant with a
 * real history — a past tenancy with one landlord, a current tenancy with another (with a valid certificate), a
 * verified household in the current tenancy with a named spouse and child, and an earlier membership that ended —
 * plus verifiers and consent codes of either scope.
 */
final class LookupsFactory
{
    public const PAST_ADDRESS = '7 Jacaranda Close, Belvedere';
    public const CURRENT_ADDRESS = '22 Msasa Avenue, Avondale';
    public const PAST_LANDLORD = 'Belvedere Lettings Ltd';
    public const CURRENT_LANDLORD = 'Avondale Homes Agency';
    public const SPOUSE = 'Rufaro Lookupwife';
    public const CHILD = 'Tanaka Lookupchild';

    public readonly CertificateFactory $certificates;

    public function __construct(private readonly Factory $factory)
    {
        $this->certificates = new CertificateFactory($factory);
    }

    /**
     * @return array{tenant: array{user_id: string, profile_id: string, national_id: string, tvms_reference: string},
     *     past_property: string, current_property: string, past_stand: string, current_stand: string,
     *     current_tenancy: string, certificate: array{id: string, token: string, reference: string, request_id: string},
     *     household_id: string, admin_id: string, current_institution: string, past_institution: string}
     */
    public function person(string $city = 'Harare'): array
    {
        $f = $this->factory;
        $crypto = $f->crypto();
        $pastInstitution = $f->institution('managing_agency', 'none', ['name' => self::PAST_LANDLORD]);
        $pastLandlord = $f->user('landlord', ['institution_id' => $pastInstitution]);
        $pastStand = 'STAND ' . Hasher::randomCode(5) . ' BELVEDERE';
        $pastProperty = $f->property($pastInstitution, $pastLandlord, [
            'stand_number' => $pastStand,
            'address_encrypted' => $crypto->encrypt(self::PAST_ADDRESS),
            'city' => $city,
            'locality' => 'Belvedere',
        ]);
        $currentInstitution = $f->institution('managing_agency', 'none', ['name' => self::CURRENT_LANDLORD]);
        $currentLandlord = $f->user('landlord', ['institution_id' => $currentInstitution]);
        $currentStand = 'STAND ' . Hasher::randomCode(5) . ' AVONDALE';
        $currentProperty = $f->property($currentInstitution, $currentLandlord, [
            'stand_number' => $currentStand,
            'address_encrypted' => $crypto->encrypt(self::CURRENT_ADDRESS),
            'city' => $city,
            'locality' => 'Avondale',
        ]);
        $tenant = $f->tenant('tenancy_confirmed');
        $f->tenancy($pastProperty, $tenant['profile_id'], [
            'status' => 'ended',
            'start_date' => date('Y-m-d', strtotime('-40 months')),
            'end_date' => date('Y-m-d', strtotime('-16 months')),
            'confirmed_at' => date('Y-m-d H:i:s', strtotime('-40 months')),
            'ended_at' => date('Y-m-d H:i:s', strtotime('-16 months')),
        ]);
        $currentTenancy = $f->tenancy($currentProperty, $tenant['profile_id'], ['start_date' => date('Y-m-d', strtotime('-15 months'))]);
        $adminId = $f->user('platform_admin');
        $certificate = $this->certificates->certificate([
            'tenancy_id' => $currentTenancy,
            'admin_id' => $adminId,
            'tenant' => $tenant,
        ]);
        $householdId = $this->household($tenant, $currentTenancy);

        return [
            'tenant' => $tenant,
            'past_property' => $pastProperty,
            'current_property' => $currentProperty,
            'past_stand' => $pastStand,
            'current_stand' => $currentStand,
            'current_tenancy' => $currentTenancy,
            'certificate' => $certificate,
            'household_id' => $householdId,
            'admin_id' => $adminId,
            'current_institution' => $currentInstitution,
            'past_institution' => $pastInstitution,
        ];
    }

    /**
     * A consent code of a scope for the person's certificate.
     *
     * @param array<string, mixed> $person
     * @param array<string, mixed> $overrides
     * @return array{id: string, code: string}
     */
    public function consent(array $person, string $scope = 'history', array $overrides = []): array
    {
        return $this->certificates->consent($person['certificate']['id'], $person['tenant']['profile_id'], $overrides + ['scope' => $scope]);
    }

    /**
     * A verified household headed by the tenant in the tenancy, with a spouse (current), a child (current) and a
     * nephew who left.
     *
     * @param array{user_id: string, profile_id: string} $tenant
     */
    private function household(array $tenant, string $tenancyId): string
    {
        $db = $this->factory->db;
        $crypto = $this->factory->crypto();
        $hasher = $this->factory->hasher();
        [$householdId] = (new HouseholdFactory($this->factory))->household($tenant['profile_id'], $tenancyId, $tenant['user_id']);
        $members = [
            [self::SPOUSE, 'spouse', 'national_id', HouseholdFactory::nationalId(), null],
            [self::CHILD, 'child', 'birth_certificate', 'BC' . random_int(100000, 999999), null],
            [
                'Blessing Formernephew',
                'extended_family',
                'national_id',
                HouseholdFactory::nationalId(),
                date('Y-m-d H:i:s', strtotime('-20 minutes')),
            ],
        ];
        foreach ($members as [$name, $relationship, $kind, $number, $left]) {
            $kindHash = match ($kind) {
                'birth_certificate' => Hasher::KIND_BIRTH_CERTIFICATE,
                default => Hasher::KIND_NATIONAL_ID,
            };
            $personId = Uuid::v4();
            $db->insert('household_persons', [
                'id' => $personId,
                'full_name_encrypted' => $crypto->encrypt($name),
                'id_type' => $kind,
                'id_number_encrypted' => $crypto->encrypt($number),
                'id_hash' => $hasher->lookup($number, $kindHash),
                'created_by' => $tenant['user_id'],
            ]);
            $memberId = Uuid::v4();
            $db->insert('household_members', [
                'id' => $memberId,
                'household_id' => $householdId,
                'person_type' => 'household_person',
                'household_person_id' => $personId,
                'relationship' => $relationship,
                'full_name_encrypted' => $crypto->encrypt($name),
                'identity_kind' => $kind,
                'identity_number_encrypted' => $crypto->encrypt($number),
                'identity_hash' => $hasher->lookup($number, $kindHash),
                'status' => $left === null ? 'active' : 'delisted',
                'registered_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
                'registered_by' => $tenant['user_id'],
                'delisted_at' => $left,
                'delisted_by' => $left === null ? null : $tenant['user_id'],
                'delisted_by_role' => $left === null ? null : 'head',
            ]);
            if ($left === null) {
                $db->insert('household_active_identities', [
                    'identity_hash' => $hasher->lookup($number, $kindHash),
                    'household_id' => $householdId,
                    'member_id' => $memberId,
                ]);
            }
        }

        return $householdId;
    }
}
