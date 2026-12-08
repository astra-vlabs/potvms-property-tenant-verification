<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Hasher;
use App\Core\Uuid;

/**
 * Test builders for the Accounts, Onboarding & Tenant Identity module (password resets,
 * identity change requests, identity documents). Core entities come from Factory.
 */
final class AccountsFactory
{
    public function __construct(private readonly Factory $factory)
    {
    }

    /**
     * Store a reset link for a user and return the raw token (only its hash is stored).
     */
    public function resetToken(string $userId, int $minutesValid = 60, ?string $issuedBy = null): string
    {
        $token = Hasher::randomToken();
        $this->factory->db->insert('password_resets', [
            'id' => Uuid::v4(),
            'user_id' => $userId,
            'token_hash' => $this->factory->hasher()->lookup($token, Hasher::KIND_TOKEN),
            'issued_by' => $issuedBy,
            'expires_at' => date('Y-m-d H:i:s', time() + $minutesValid * 60),
        ]);

        return $token;
    }

    /**
     * An identity change request with the proposed value encrypted.
     */
    public function changeRequest(string $tenantProfileId, string $field, string $newValue, string $status = 'pending'): string
    {
        $id = Uuid::v4();
        $this->factory->db->insert('identity_change_requests', [
            'id' => $id,
            'tenant_profile_id' => $tenantProfileId,
            'field' => $field,
            'new_value_encrypted' => $this->factory->crypto()->encrypt($newValue),
            'reason' => 'Updated identity document issued',
            'status' => $status,
        ]);

        return $id;
    }

    /**
     * A documents row owned by a tenant profile (metadata only; no file is written).
     */
    public function identityDocument(string $tenantProfileId, string $uploadedBy, string $name = 'national-id.pdf'): string
    {
        $id = Uuid::v4();
        $this->factory->db->insert('documents', [
            'id' => $id,
            'owner_type' => 'tenant_profile',
            'owner_id' => $tenantProfileId,
            'document_type' => 'national_id',
            'original_name' => $name,
            'storage_path' => 'documents/test/' . $id . '.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 20480,
            'sha256' => hash('sha256', $id),
            'uploaded_by' => $uploadedBy,
        ]);

        return $id;
    }

    /**
     * An open tenancy invitation addressed to a national ID that no profile has claimed yet,
     * shaped as TenancyService stores it: the lookup hash plus the normalised number encrypted
     * (so a pepper rotation can recompute the hash).
     *
     * @return array{tenancy_id: string, landlord_id: string}
     */
    public function inviteByNationalId(string $nationalId): array
    {
        $hash = $this->factory->hasher()->lookup($nationalId, Hasher::KIND_NATIONAL_ID);
        $institution = $this->factory->institution();
        $landlord = $this->factory->user('landlord', ['institution_id' => $institution]);
        $property = $this->factory->property($institution, $landlord);
        // The profile argument is overridden: the invitation has no tenant profile yet.
        $tenancyId = $this->factory->tenancy($property, 'unclaimed', [
            'status' => 'awaiting_tenant_confirmation',
            'tenant_profile_id' => null,
            'invited_national_id_hash' => $hash,
            'invited_national_id_encrypted' => $this->factory->crypto()->encrypt(Hasher::normalise($nationalId, Hasher::KIND_NATIONAL_ID)),
        ]);

        return ['tenancy_id' => $tenancyId, 'landlord_id' => $landlord];
    }

    /**
     * Sign-in identifier of a user.
     */
    public function identifier(string $userId): string
    {
        return (string) $this->factory->db->fetchValue('SELECT identifier FROM users WHERE id = ?', [$userId]);
    }
}
