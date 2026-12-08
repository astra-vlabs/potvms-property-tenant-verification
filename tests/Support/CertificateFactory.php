<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Hasher;
use App\Core\Uuid;

/**
 * Test builders for the Certificates module (requests, certificates, consent codes, verifiers).
 * Certificates built here are inserted directly with a known token and no PDF; tests that need
 * the real issuance path go through the admin approve route instead.
 */
final class CertificateFactory
{
    public function __construct(private readonly Factory $factory)
    {
    }

    /**
     * Landlord institution + endorsed property + tenant + active tenancy, with knobs for the
     * eligibility rules.
     *
     * @param array<string, mixed> $propertyOverrides
     * @param array<string, mixed> $tenancyOverrides
     * @return array{landlord_id: string, institution_id: string, property_id: string, tenancy_id: string, admin_id: string,
     *     tenant: array{user_id: string, profile_id: string, national_id: string, tvms_reference: string}}
     */
    public function scenario(string $trustTier = 'tenancy_confirmed', array $propertyOverrides = [], array $tenancyOverrides = []): array
    {
        $institutionId = $this->factory->institution('managing_agency');
        $landlordId = $this->factory->user('landlord', ['institution_id' => $institutionId]);
        $propertyId = $this->factory->property($institutionId, $landlordId, $propertyOverrides + [
            'address_encrypted' => $this->factory->crypto()->encrypt('14 King George Road, Avondale'),
        ]);
        $tenant = $this->factory->tenant($trustTier);
        $tenancyId = $this->factory->tenancy($propertyId, $tenant['profile_id'], $tenancyOverrides);

        return [
            'landlord_id' => $landlordId,
            'institution_id' => $institutionId,
            'property_id' => $propertyId,
            'tenancy_id' => $tenancyId,
            'admin_id' => $this->factory->user('platform_admin'),
            'tenant' => $tenant,
        ];
    }

    /**
     * A verification request row (status 'requested' unless overridden).
     *
     * @param array{tenancy_id: string, tenant: array{user_id: string, profile_id: string}} $scenario
     * @param array<string, mixed> $overrides
     */
    public function request(array $scenario, array $overrides = []): string
    {
        $id = Uuid::v4();
        $this->factory->db->insert('verification_requests', $overrides + [
            'id' => $id,
            'reference' => 'VR-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4),
            'tenancy_id' => $scenario['tenancy_id'],
            'tenant_profile_id' => $scenario['tenant']['profile_id'],
            'requested_by' => $scenario['tenant']['user_id'],
            'disclose_address' => 1,
            'status' => 'requested',
        ]);

        return $id;
    }

    /**
     * An issued certificate with a known verify token (approved request created alongside).
     * Like real issuance, it certifies the tenancy's current address, city, unit and holder name
     * (copied into its certified_* / holder_name_encrypted columns, migration 132).
     *
     * @param array{tenancy_id: string, admin_id: string, tenant: array{user_id: string, profile_id: string}} $scenario
     * @param array<string, mixed> $overrides
     * @return array{id: string, token: string, reference: string, request_id: string}
     */
    public function certificate(array $scenario, array $overrides = []): array
    {
        $requestId = $this->request($scenario, ['status' => 'approved', 'decided_by' => $scenario['admin_id'], 'decided_at' => date('Y-m-d H:i:s')]);
        $token = Hasher::randomToken(32);
        $id = Uuid::v4();
        $reference = 'POR-' . date('Y') . '-' . Hasher::randomCode(6);
        $status = $overrides['status'] ?? 'valid';
        $certified = (array) $this->factory->db->fetchOne(
            'SELECT p.address_encrypted AS certified_address_encrypted, p.city AS certified_city,
                    u.label AS certified_unit_label, tp.full_name_encrypted AS holder_name_encrypted
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units u ON u.id = t.unit_id
               JOIN tenant_profiles tp ON tp.id = ?
              WHERE t.id = ?',
            [$scenario['tenant']['profile_id'], $scenario['tenancy_id']],
        );
        $this->factory->db->insert('certificates', $overrides + $certified + [
            'id' => $id,
            'reference' => $reference,
            'verification_request_id' => $requestId,
            'tenancy_id' => $scenario['tenancy_id'],
            'tenant_profile_id' => $scenario['tenant']['profile_id'],
            'token_encrypted' => $this->factory->crypto()->encrypt($token),
            'token_hash' => $this->factory->hasher()->lookup($token, Hasher::KIND_TOKEN),
            'disclose_address' => 1,
            'issued_by' => $scenario['admin_id'],
            'issued_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('+88 days')),
            'status' => $status,
            'revoked_at' => $status === 'revoked' ? date('Y-m-d H:i:s', strtotime('-1 hour')) : null,
            'revoked_reason' => $status === 'revoked' ? 'Tenancy ended' : null,
        ]);

        return ['id' => $id, 'token' => $token, 'reference' => (string) ($overrides['reference'] ?? $reference), 'request_id' => $requestId];
    }

    /**
     * A consent code for a certificate; returns the plain code (as the tenant would read it).
     *
     * @param array<string, mixed> $overrides
     * @return array{id: string, code: string}
     */
    public function consent(string $certificateId, string $tenantProfileId, array $overrides = []): array
    {
        $code = Hasher::randomCode(8);
        $id = Uuid::v4();
        $this->factory->db->insert('consent_tokens', $overrides + [
            'id' => $id,
            'tenant_profile_id' => $tenantProfileId,
            'certificate_id' => $certificateId,
            'token_hash' => $this->factory->hasher()->lookup($code, Hasher::KIND_TOKEN),
            'institution_id' => null,
            'expires_at' => date('Y-m-d H:i:s', strtotime('+72 hours')),
            'max_uses' => 1,
        ]);

        return ['id' => $id, 'code' => $code];
    }

    /**
     * An institution verifier at an institution with the given access level.
     *
     * @return array{user_id: string, institution_id: string}
     */
    public function verifier(string $accessLevel = 'confirmation', string $type = 'bank'): array
    {
        $institutionId = $this->factory->institution($type, $accessLevel);

        return [
            'user_id' => $this->factory->user('institution.verifier', ['institution_id' => $institutionId]),
            'institution_id' => $institutionId,
        ];
    }
}
