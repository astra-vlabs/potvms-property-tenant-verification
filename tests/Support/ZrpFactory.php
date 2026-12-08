<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Hasher;
use App\Core\Uuid;
use App\Repositories\InvestigativeSubjectDataRepository;

/**
 * Test builders for ZRP investigative access (§5.9): a ZRP team, requests in any state,
 * subjects, extensions, flags and notes. Rows are written directly, the way the services
 * would store them (encrypted text, keyed hashes).
 *
 *   $zrp = new ZrpFactory($this->factory);
 *   $team = $zrp->team();
 *   $id = $zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], [], [['national_id' => $nid]]);
 */
final class ZrpFactory
{
    public const DOCKET = 'CR 123/09/2026';
    public const PURPOSE = 'Locate a suspect in an armed robbery investigation (docket CR 123/09/2026).';
    public const BASIS = 'Criminal Procedure and Evidence Act, section 50; warrant W-2026-114';

    public function __construct(private readonly Factory $factory)
    {
    }

    /**
     * A ZRP institution (investigative access level) with two officers and two supervisors.
     *
     * @return array{institution_id: string, officer_id: string, officer2_id: string, supervisor_id: string, supervisor2_id: string}
     */
    public function team(): array
    {
        $institution = $this->factory->institution('zrp', 'investigative');

        return [
            'institution_id' => $institution,
            'officer_id' => $this->factory->user('institution.officer', ['institution_id' => $institution, 'display_name' => 'Sgt. Test Officer']),
            'officer2_id' => $this->factory->user('institution.officer', ['institution_id' => $institution, 'display_name' => 'Cst. Second Officer']),
            'supervisor_id' => $this->factory->user('institution.supervisor', [
                'institution_id' => $institution,
                'display_name' => 'Insp. Test Supervisor',
            ]),
            'supervisor2_id' => $this->factory->user('institution.supervisor', [
                'institution_id' => $institution,
                'display_name' => 'Insp. Second Supervisor',
            ]),
        ];
    }

    /**
     * A pending request by an officer (the institution is the officer's own).
     *
     * @param array<string, mixed> $overrides columns of investigative_access_requests
     * @param list<array<string, mixed>> $subjects each: national_id|passport, label?, profile_id?, status?, added_by?
     */
    public function request(string $officerId, array $overrides = [], array $subjects = []): string
    {
        $institutionId = (string) $this->factory->db->fetchValue('SELECT institution_id FROM users WHERE id = ?', [$officerId]);
        $crypto = $this->factory->crypto();
        $docket = (string) ($overrides['docket'] ?? self::DOCKET);
        unset($overrides['docket']);
        $id = Uuid::v4();
        $this->factory->db->insert('investigative_access_requests', $overrides + [
            'id' => $id,
            'reference' => 'IA-2026-' . Hasher::randomCode(6),
            'officer_user_id' => $officerId,
            'institution_id' => $institutionId,
            'docket_reference_encrypted' => $crypto->encrypt($docket),
            'docket_reference_hash' => $this->factory->hasher()->lookup($docket, Hasher::KIND_DOCKET),
            'lawful_purpose_encrypted' => $crypto->encrypt(self::PURPOSE),
            'authorisation_basis_encrypted' => $crypto->encrypt(self::BASIS),
            'requested_scope' => 'identity_summary,current_residence,tenancy_history',
            'requested_expires_at' => date('Y-m-d H:i:s', strtotime('+10 days')),
            'status' => 'pending',
        ]);
        $status = (string) ($overrides['status'] ?? 'pending');
        $subjectStatus = match ($status) {
            'pending' => 'pending',
            'denied' => 'denied',
            default => 'approved',
        };
        foreach ($subjects as $subject) {
            $this->subject($id, $officerId, $subject + [
                'status' => $subjectStatus,
                'decided_by' => $overrides['decided_by'] ?? null,
            ]);
        }

        return $id;
    }

    /**
     * An approved, active grant decided by a supervisor (expires in 7 days by default).
     *
     * @param array<string, mixed> $overrides
     * @param list<array{national_id?: string, passport?: string, label?: string, profile_id?: string|null, status?: string}> $subjects
     */
    public function approvedRequest(string $officerId, string $supervisorId, array $overrides = [], array $subjects = []): string
    {
        return $this->request($officerId, $overrides + [
            'status' => 'approved',
            'approved_scope' => $overrides['requested_scope'] ?? 'identity_summary,current_residence,tenancy_history',
            'expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
            'decided_by' => $supervisorId,
            'decided_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
        ], $subjects);
    }

    /**
     * A subject of a request. Identify it by national_id or passport; profile_id is resolved
     * from the hash unless given, the way submission resolves it (InvestigativeSubjectDataRepository:
     * identity-checked profiles on active accounts only).
     *
     * @param array<string, mixed> $spec national_id|passport, label?, profile_id?, status?, decided_by?, added_by?
     */
    public function subject(string $requestId, string $addedBy, array $spec): string
    {
        $hasher = $this->factory->hasher();
        $nationalHash = isset($spec['national_id']) ? $hasher->lookup($spec['national_id'], Hasher::KIND_NATIONAL_ID) : null;
        $passportHash = isset($spec['passport']) ? $hasher->lookup($spec['passport'], Hasher::KIND_PASSPORT) : null;
        $subjects = $this->factory->container->get(InvestigativeSubjectDataRepository::class);
        $profileId = array_key_exists('profile_id', $spec) ? $spec['profile_id'] : match (true) {
            $nationalHash !== null => $subjects->profileIdByNationalIdHash($nationalHash),
            $passportHash !== null => $subjects->profileIdByPassportHash($passportHash),
            default => null,
        };
        $status = $spec['status'] ?? 'pending';
        $identifier = isset($spec['national_id'])
            ? Hasher::normalise($spec['national_id'], Hasher::KIND_NATIONAL_ID)
            : Hasher::normalise((string) ($spec['passport'] ?? ''), Hasher::KIND_PASSPORT);
        $id = Uuid::v4();
        $this->factory->db->insert('investigative_access_subjects', [
            'id' => $id,
            'request_id' => $requestId,
            'tenant_profile_id' => $profileId,
            'subject_national_id_hash' => $nationalHash,
            'subject_passport_hash' => $passportHash,
            'subject_identifier_encrypted' => $this->factory->crypto()->encrypt($identifier),
            'subject_label_encrypted' => isset($spec['label']) ? $this->factory->crypto()->encrypt($spec['label']) : null,
            'status' => $status,
            'added_by' => $spec['added_by'] ?? $addedBy,
            'decided_by' => $status === 'pending' ? null : ($spec['decided_by'] ?? null),
            'decided_at' => $status === 'pending' ? null : date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    /**
     * A tenant notice (§5.9 notification policy), scheduled and due in 30 days by default.
     *
     * @param array<string, mixed> $overrides columns of investigative_access_notices
     */
    public function notice(string $requestId, string $subjectId, string $profileId, array $overrides = []): string
    {
        $id = Uuid::v4();
        $this->factory->db->insert('investigative_access_notices', $overrides + [
            'id' => $id,
            'request_id' => $requestId,
            'subject_id' => $subjectId,
            'tenant_profile_id' => $profileId,
            'status' => 'scheduled',
            'due_at' => date('Y-m-d H:i:s', strtotime('+30 days')),
        ]);

        return (string) ($overrides['id'] ?? $id);
    }

    /**
     * A pending extension request.
     */
    public function extension(
        string $requestId,
        string $requestedBy,
        string $requestedExpiresAt,
        string $reason = 'Suspect still at large; need more time.',
    ): string {
        $id = Uuid::v4();
        $this->factory->db->insert('investigative_extensions', [
            'id' => $id,
            'request_id' => $requestId,
            'requested_by' => $requestedBy,
            'requested_expires_at' => $requestedExpiresAt,
            'reason_encrypted' => $this->factory->crypto()->encrypt($reason),
            'status' => 'pending',
        ]);

        return $id;
    }

    /**
     * An open flag.
     */
    public function flag(string $requestId, string $raisedBy, string $type = 'urgent', string $note = 'Suspect may flee the country tonight.'): string
    {
        $id = Uuid::v4();
        $this->factory->db->insert('investigative_flags', [
            'id' => $id,
            'request_id' => $requestId,
            'raised_by' => $raisedBy,
            'flag_type' => $type,
            'note_encrypted' => $this->factory->crypto()->encrypt($note),
            'status' => 'open',
        ]);

        return $id;
    }

    /**
     * A tenant with an active tenancy at a named address (and optionally an ended one before it).
     *
     * @return array{
     *     tenant: array{user_id: string, profile_id: string, national_id: string, tvms_reference: string},
     *     name: string,
     *     address: string,
     *     previous_address: string
     * }
     */
    public function residentTenant(
        string $name = 'Tendai Test Moyo',
        string $address = '14 King George Road, Avondale',
        string $previousAddress = '3 Tongogara Avenue, Belvedere',
    ): array {
        $crypto = $this->factory->crypto();
        $tenant = $this->factory->tenant('tenancy_confirmed', ['full_name_encrypted' => $crypto->encrypt($name)]);
        $institution = $this->factory->institution('managing_agency');
        $landlord = $this->factory->user('landlord', ['institution_id' => $institution]);
        $current = $this->factory->property($institution, $landlord, ['address_encrypted' => $crypto->encrypt($address)]);
        $previous = $this->factory->property($institution, $landlord, ['address_encrypted' => $crypto->encrypt($previousAddress)]);
        $this->factory->tenancy($previous, $tenant['profile_id'], [
            'status' => 'ended',
            'start_date' => '2024-01-01',
            'end_date' => '2025-05-31',
        ]);
        $this->factory->tenancy($current, $tenant['profile_id'], ['start_date' => '2025-06-01']);

        return ['tenant' => $tenant, 'name' => $name, 'address' => $address, 'previous_address' => $previousAddress];
    }

    /**
     * A tenancy (active by default) for a tenant profile at a new property with this address.
     *
     * @param array<string, mixed> $overrides columns of tenancies (start_date, end_date, status, ...)
     */
    public function tenancyAt(string $profileId, string $address, array $overrides = []): string
    {
        $institution = $this->factory->institution('managing_agency');
        $landlord = $this->factory->user('landlord', ['institution_id' => $institution]);
        $property = $this->factory->property($institution, $landlord, ['address_encrypted' => $this->factory->crypto()->encrypt($address)]);

        return $this->factory->tenancy($property, $profileId, $overrides);
    }
}
