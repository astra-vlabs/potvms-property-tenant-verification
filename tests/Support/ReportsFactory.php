<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Hasher;
use App\Core\Uuid;

/**
 * Test data for the Reports / Audit module: verification records, certificate requests,
 * certificates, ZRP requests, units, tenancy status history and raw audit entries.
 * Every builder returns the new row's id.
 */
final class ReportsFactory
{
    public function __construct(private readonly Factory $factory)
    {
    }

    /**
     * An institutional verification record (§5.7) at the given time.
     */
    public function verificationRecord(
        string $institutionId,
        string $requesterId,
        string $outcome,
        string $purpose = 'kyc',
        ?string $createdAt = null,
        string $lookupType = 'certificate_reference',
    ): string {
        $id = Uuid::v4();
        $this->factory->db->insert('verification_records', [
            'id' => $id,
            'reference' => 'VF-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4),
            'requester_user_id' => $requesterId,
            'institution_id' => $institutionId,
            'purpose_code' => $purpose,
            'lookup_type' => $lookupType,
            'query_digest' => str_repeat('b', 64),
            'outcome' => $outcome,
            'created_at' => $createdAt ?? date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    /**
     * A certificate request (verification_requests row).
     */
    public function certificateRequest(
        string $tenancyId,
        string $profileId,
        string $requestedBy,
        string $status = 'requested',
        ?string $createdAt = null,
        ?string $decidedAt = null,
        ?string $decidedBy = null,
        ?string $reason = null,
    ): string {
        $id = Uuid::v4();
        $this->factory->db->insert('verification_requests', [
            'id' => $id,
            'reference' => 'VR-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4),
            'tenancy_id' => $tenancyId,
            'tenant_profile_id' => $profileId,
            'requested_by' => $requestedBy,
            'status' => $status,
            'decided_by' => $decidedBy,
            'decided_at' => $decidedAt,
            'decision_reason' => $reason,
            'created_at' => $createdAt ?? date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    /**
     * A certificate on an approved request.
     */
    public function certificate(
        string $requestId,
        string $tenancyId,
        string $profileId,
        string $issuedBy,
        string $status = 'valid',
        ?string $issuedAt = null,
    ): string {
        $id = Uuid::v4();
        $token = Hasher::randomToken();
        $issued = $issuedAt ?? date('Y-m-d H:i:s');
        $this->factory->db->insert('certificates', [
            'id' => $id,
            'reference' => 'POR-2026-' . Hasher::randomCode(6),
            'verification_request_id' => $requestId,
            'tenancy_id' => $tenancyId,
            'tenant_profile_id' => $profileId,
            'token_encrypted' => $this->factory->crypto()->encrypt($token),
            'token_hash' => $this->factory->hasher()->lookup($token, Hasher::KIND_TOKEN),
            'issued_by' => $issuedBy,
            'issued_at' => $issued,
            'expires_at' => date('Y-m-d H:i:s', (int) strtotime($issued . ' +90 days')),
            'status' => $status,
            'revoked_at' => $status === 'revoked' ? date('Y-m-d H:i:s') : null,
            'revoked_reason' => $status === 'revoked' ? 'Tenancy ended' : null,
        ]);

        return $id;
    }

    /**
     * A ZRP investigative access request in a non-approved status (pending or denied).
     */
    public function investigativeRequest(
        string $officerId,
        string $institutionId,
        string $status = 'pending',
        ?string $decidedBy = null,
        ?string $createdAt = null,
    ): string {
        $id = Uuid::v4();
        $crypto = $this->factory->crypto();
        $this->factory->db->insert('investigative_access_requests', [
            'id' => $id,
            'reference' => 'IA-2026-' . Hasher::randomCode(6),
            'officer_user_id' => $officerId,
            'institution_id' => $institutionId,
            'docket_reference_encrypted' => $crypto->encrypt('CR 1/01/2026'),
            'docket_reference_hash' => $this->factory->hasher()->lookup('CR 1/01/2026', Hasher::KIND_DOCKET),
            'lawful_purpose_encrypted' => $crypto->encrypt('Locate a witness in an ongoing investigation.'),
            'authorisation_basis_encrypted' => $crypto->encrypt('Criminal Procedure and Evidence Act'),
            'requested_scope' => 'current_residence',
            'requested_expires_at' => date('Y-m-d H:i:s', strtotime('+7 days')),
            'status' => $status,
            'decided_by' => $decidedBy,
            'decided_at' => $decidedBy !== null ? date('Y-m-d H:i:s') : null,
            'created_at' => $createdAt ?? date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    /**
     * A unit of a multi-occupancy property.
     */
    public function unit(string $propertyId, string $label, string $createdBy): string
    {
        $id = Uuid::v4();
        $this->factory->db->insert('units', [
            'id' => $id,
            'property_id' => $propertyId,
            'label' => $label,
            'created_by' => $createdBy,
        ]);

        return $id;
    }

    /**
     * Append a tenancy status change.
     */
    public function statusChange(string $tenancyId, ?string $from, string $to, ?string $changedBy, ?string $reason = null): void
    {
        $this->factory->db->insert('tenancy_status_history', [
            'id' => Uuid::v4(),
            'tenancy_id' => $tenancyId,
            'from_status' => $from,
            'to_status' => $to,
            'changed_by' => $changedBy,
            'reason' => $reason,
        ]);
    }

    /**
     * A raw audit entry (the table is append-only; INSERT is the only permitted write).
     *
     * @param array<string, mixed> $overrides
     */
    public function auditEntry(string $action, array $overrides = []): string
    {
        $id = Uuid::v4();
        $this->factory->db->insert('audit_logs', $overrides + [
            'id' => $id,
            'actor_user_id' => null,
            'actor_institution_id' => null,
            'actor_role' => 'system',
            'action' => $action,
            'outcome' => 'success',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
        ]);

        return (string) ($overrides['id'] ?? $id);
    }

    /**
     * The user's institution id.
     */
    public function institutionOf(string $userId): string
    {
        return (string) $this->factory->db->fetchValue('SELECT institution_id FROM users WHERE id = ?', [$userId]);
    }
}
