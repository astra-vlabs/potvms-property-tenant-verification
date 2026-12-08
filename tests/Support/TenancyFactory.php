<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Hasher;
use App\Core\Uuid;

/**
 * Builders for the Tenancy module's tests (units, multi-occupancy properties, tenancies in
 * any status, certificates on a tenancy). Core rows come from Factory.
 */
final class TenancyFactory
{
    public function __construct(private readonly Factory $factory)
    {
    }

    /**
     * A landlord user with their own managing institution and one single-occupancy property.
     *
     * @param array<string, mixed> $propertyOverrides
     * @return array{landlord_id: string, institution_id: string, property_id: string}
     */
    public function landlord(array $propertyOverrides = []): array
    {
        $institutionId = $this->factory->institution('managing_agency');
        $landlordId = $this->factory->user('landlord', ['institution_id' => $institutionId]);

        return [
            'landlord_id' => $landlordId,
            'institution_id' => $institutionId,
            'property_id' => $this->factory->property($institutionId, $landlordId, $propertyOverrides),
        ];
    }

    /**
     * A 'multi' (let per unit) property of an institution.
     */
    public function multiProperty(string $institutionId, string $landlordId): string
    {
        return $this->factory->property($institutionId, $landlordId, ['occupancy_type' => 'multi']);
    }

    /**
     * A unit of a property ('single' or 'shared').
     */
    public function unit(
        string $propertyId,
        string $createdBy,
        string $label = 'Flat 1',
        string $occupancy = 'single',
        string $status = 'active',
    ): string {
        $id = Uuid::v4();
        $this->factory->db->insert('units', [
            'id' => $id,
            'property_id' => $propertyId,
            'label' => $label,
            'occupancy_type' => $occupancy,
            'status' => $status,
            'created_by' => $createdBy,
        ]);

        return $id;
    }

    /**
     * A tenancy in any status (defaults: active, open-ended, started 30 days ago).
     *
     * @param array<string, mixed> $overrides
     */
    public function tenancy(string $propertyId, ?string $tenantProfileId, array $overrides = []): string
    {
        $status = $overrides['status'] ?? 'active';
        $confirmed = in_array($status, ['active', 'ended', 'terminated', 'disputed'], true);
        $defaults = [
            'status' => $status,
            'confirmed_at' => $confirmed ? date('Y-m-d H:i:s', strtotime('-29 days')) : null,
        ];
        if ($tenantProfileId === null) {
            $defaults['tenant_profile_id'] = null;
            $defaults['invited_national_id_hash'] ??= $this->factory->hasher()->lookup('99-999999 Z 99', Hasher::KIND_NATIONAL_ID);
        }

        return $this->factory->tenancy($propertyId, $tenantProfileId ?? '', $overrides + $defaults);
    }

    /**
     * A certificate (and its approved verification request) on a tenancy.
     */
    public function certificate(string $tenancyId, string $profileId, string $status = 'valid'): string
    {
        $admin = $this->factory->user('platform_admin');
        $requestId = Uuid::v4();
        $this->factory->db->insert('verification_requests', [
            'id' => $requestId,
            'reference' => 'VR-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4),
            'tenancy_id' => $tenancyId,
            'tenant_profile_id' => $profileId,
            'requested_by' => $admin,
            'status' => 'approved',
        ]);
        $id = Uuid::v4();
        $token = Hasher::randomToken();
        $this->factory->db->insert('certificates', [
            'id' => $id,
            'reference' => 'POR-2026-' . Hasher::randomCode(6),
            'verification_request_id' => $requestId,
            'tenancy_id' => $tenancyId,
            'tenant_profile_id' => $profileId,
            'token_encrypted' => $this->factory->crypto()->encrypt($token),
            'token_hash' => $this->factory->hasher()->lookup($token, Hasher::KIND_TOKEN),
            'issued_by' => $admin,
            'issued_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('+89 days')),
            'status' => $status,
            'revoked_at' => $status === 'revoked' ? date('Y-m-d H:i:s') : null,
        ]);

        return $id;
    }

    /**
     * Current row of a tenancy.
     *
     * @return array<string, mixed>
     */
    public function row(string $tenancyId): array
    {
        return (array) $this->factory->db->fetchOne('SELECT * FROM tenancies WHERE id = ?', [$tenancyId]);
    }

    /**
     * Status history rows of a tenancy, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $tenancyId): array
    {
        return $this->factory->db->fetchAll(
            'SELECT from_status, to_status, changed_by, reason FROM tenancy_status_history WHERE tenancy_id = ? ORDER BY created_at, id',
            [$tenancyId],
        );
    }

    /**
     * The tenancy most recently created through the application on a property (ordered by its
     * microsecond history timestamp; rows inserted directly by builders have no history).
     *
     * @return array<string, mixed>
     */
    public function latestOn(string $propertyId): array
    {
        return (array) $this->factory->db->fetchOne(
            'SELECT t.* FROM tenancies t
              WHERE t.property_id = ?
              ORDER BY (SELECT MAX(h.created_at) FROM tenancy_status_history h WHERE h.tenancy_id = t.id) DESC,
                       t.created_at DESC
              LIMIT 1',
            [$propertyId],
        );
    }

    /**
     * Current status of a certificate (valid / expired / revoked).
     */
    public function certificateStatus(string $certificateId): string
    {
        return (string) $this->factory->db->fetchValue('SELECT status FROM certificates WHERE id = ?', [$certificateId]);
    }
}
