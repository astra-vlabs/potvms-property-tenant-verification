<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;

/**
 * Turns household rows into what a view may show (plan §4, spec §6.3): names decrypted,
 * identity numbers MASKED (never shown in full on a screen or a proof), dates of birth decrypted
 * for the head's own household only, ciphertext and hashes dropped. Presentation only: no
 * guard, no audit; the services that call it authorise and audit first.
 */
final class HouseholdPresenter
{
    /** Relationship codes a head can register, with their labels. */
    public const RELATIONSHIPS = [
        'spouse' => 'Spouse',
        'child' => 'Child',
        'extended_family' => 'Extended family',
        'dependent' => 'Dependent',
    ];

    /** Identity documents a person can be registered with (plan §1 A2). */
    public const ID_TYPES = [
        'national_id' => 'National ID',
        'passport' => 'Passport',
        'birth_certificate' => 'Birth certificate',
    ];

    public function __construct(private readonly Crypto $crypto)
    {
    }

    public static function relationshipLabel(string $relationship, ?string $dependentRole = null): string
    {
        if ($relationship === 'head_of_household') {
            return 'Head of household';
        }
        $label = self::RELATIONSHIPS[$relationship] ?? label($relationship);

        return $relationship === 'dependent' && $dependentRole !== null && $dependentRole !== ''
            ? $label . ' (' . $dependentRole . ')'
            : $label;
    }

    /**
     * @param array<string, mixed> $member household_members row
     * @return array<string, mixed>
     */
    public function member(array $member, bool $withBirthDate = false): array
    {
        $dob = null;
        if ($withBirthDate && ($member['date_of_birth_encrypted'] ?? null) !== null) {
            $dob = $this->crypto->decrypt((string) $member['date_of_birth_encrypted']);
        }

        return [
            'id' => (string) $member['id'],
            'name' => $this->crypto->decrypt((string) $member['full_name_encrypted']),
            'relationship' => (string) $member['relationship'],
            'relationship_label' => self::relationshipLabel((string) $member['relationship'], $member['dependent_role'] ?? null),
            'dependent_role' => $member['dependent_role'] ?? null,
            'is_head' => $member['relationship'] === 'head_of_household',
            'id_type' => (string) $member['identity_kind'],
            'id_type_label' => self::ID_TYPES[(string) $member['identity_kind']] ?? label((string) $member['identity_kind']),
            'id_masked' => TenantProfileService::mask($this->crypto->decrypt((string) $member['identity_number_encrypted'])),
            'date_of_birth' => $dob,
            'status' => (string) $member['status'],
            'registered_at' => (string) $member['registered_at'],
            'delisted_at' => $member['delisted_at'] ?? null,
            'delisted_by_role' => $member['delisted_by_role'] ?? null,
            'delisted_by_name' => $member['delisted_by_name'] ?? null,
            'has_account' => $member['person_type'] === 'tenant_profile' || ($member['person_profile_id'] ?? null) !== null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $members
     * @return list<array<string, mixed>>
     */
    public function members(array $members, bool $withBirthDate = false): array
    {
        return array_map(fn (array $m): array => $this->member($m, $withBirthDate), $members);
    }

    /**
     * A detailed household row (HouseholdRepository::findDetailed) without ciphertext.
     *
     * @param array<string, mixed> $household
     * @return array<string, mixed>
     */
    public function household(array $household): array
    {
        return [
            'id' => (string) $household['id'],
            'reference' => (string) $household['reference'],
            'status' => (string) $household['status'],
            'created_at' => (string) $household['created_at'],
            'verified_at' => $household['verified_at'] ?? null,
            'verified_by_name' => $household['verified_by_name'] ?? null,
            'suspended_at' => $household['suspended_at'] ?? null,
            'suspension_reason' => $household['suspension_reason'] ?? null,
            'dissolved_at' => $household['dissolved_at'] ?? null,
            'head_name' => $this->crypto->decrypt((string) $household['head_name_encrypted']),
            'head_tvms_reference' => (string) $household['head_tvms_reference'],
            'head_trust_tier' => (string) $household['head_trust_tier'],
            'tenancy_id' => (string) $household['tenancy_id'],
            'tenancy_reference' => (string) $household['tenancy_reference'],
            'tenancy_status' => (string) $household['tenancy_status'],
            'tenancy_start_date' => (string) $household['tenancy_start_date'],
            'tenancy_end_date' => $household['tenancy_end_date'] ?? null,
            'address' => $this->address($household),
            'city' => (string) $household['city'],
            'stand_number' => (string) $household['stand_number'],
        ];
    }

    /**
     * A tenancy row with the property's address decrypted (unit label first).
     *
     * @param array<string, mixed> $row row with address_encrypted and unit_label
     */
    public function address(array $row): string
    {
        $unit = is_string($row['unit_label'] ?? null) && $row['unit_label'] !== '' ? $row['unit_label'] . ', ' : '';

        return $unit . $this->crypto->decrypt((string) $row['address_encrypted']);
    }

    /**
     * Current tenancies offered when creating (or moving) a household.
     *
     * @param list<array<string, mixed>> $tenancies
     * @return list<array<string, mixed>>
     */
    public function tenancies(array $tenancies): array
    {
        return array_map(fn (array $t): array => [
            'id' => (string) $t['id'],
            'reference' => (string) $t['reference'],
            'status' => (string) $t['status'],
            'start_date' => (string) $t['start_date'],
            'end_date' => $t['end_date'] ?? null,
            'address' => $this->address($t),
            'city' => (string) $t['city'],
        ], $tenancies);
    }

    /**
     * A proof row with its live status: valid while the household is active, the proof is not
     * archived and its validity has not ended; expired otherwise (plan §3 rules 4 and 5).
     *
     * @param array<string, mixed> $proof household_por row (household_status optional)
     * @return array<string, mixed>
     */
    public static function proof(array $proof, ?string $householdStatus = null): array
    {
        $status = self::liveStatus($proof, $householdStatus ?? ($proof['household_status'] ?? 'active'));
        $endedOn = $proof['archived_at'] !== null && substr((string) $proof['archived_at'], 0, 10) < (string) $proof['valid_to']
            ? substr((string) $proof['archived_at'], 0, 10)
            : (string) $proof['valid_to'];

        return [
            'id' => (string) $proof['id'],
            'reference' => (string) $proof['reference'],
            'live_status' => $status,
            'valid_from' => (string) $proof['valid_from'],
            'valid_to' => (string) $proof['valid_to'],
            'ends_on' => $status === 'valid' ? (string) $proof['valid_to'] : $endedOn,
            'member_count' => (int) $proof['member_count'],
            'issued_at' => (string) $proof['issued_at'],
            'download_count' => (int) ($proof['download_count'] ?? 0),
            'last_downloaded_at' => $proof['last_downloaded_at'] ?? null,
            'issued_by_name' => $proof['issued_by_name'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $proof
     */
    public static function liveStatus(array $proof, string $householdStatus): string
    {
        $valid = $proof['status'] !== 'archived'
            && $householdStatus === 'active'
            && (string) $proof['valid_to'] >= date('Y-m-d');

        return $valid ? 'valid' : 'expired';
    }
}
