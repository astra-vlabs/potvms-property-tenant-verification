<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database;
use App\Core\Hasher;
use App\Core\Storage;
use App\Core\Uuid;

/**
 * Test builders for the Ratings & Documents module: tenancies in a given lifecycle state,
 * ratings, verification requests, stored documents and simulated file uploads.
 */
final class RatingFactory
{
    /** A minimal but genuine PDF (finfo detects application/pdf from its content). */
    public const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
        . "2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    /** 1×1 transparent PNG. */
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public function __construct(private readonly Factory $factory)
    {
    }

    /**
     * Bytes of a genuine 1×1 PNG (finfo detects image/png).
     */
    public static function png(): string
    {
        return (string) base64_decode(self::PNG_BASE64, true);
    }

    private function db(): Database
    {
        return $this->factory->db;
    }

    /**
     * Landlord institution + landlord + endorsed property + tenant + a tenancy in the given state.
     *
     * Same shape as Factory::activeTenancyScenario(): landlord_id, institution_id, property_id,
     * tenant {user_id, profile_id, national_id, tvms_reference}, tenancy_id.
     *
     * @return array<string, mixed>
     */
    public function scenario(string $status = 'ended', bool $confirmed = true): array
    {
        $institutionId = $this->factory->institution('managing_agency');
        $landlordId = $this->factory->user('landlord', ['institution_id' => $institutionId]);
        $propertyId = $this->factory->property($institutionId, $landlordId);
        $tenant = $this->factory->tenant('tenancy_confirmed');

        return [
            'landlord_id' => $landlordId,
            'institution_id' => $institutionId,
            'property_id' => $propertyId,
            'tenant' => $tenant,
            'tenancy_id' => $this->tenancy($propertyId, $tenant['profile_id'], $status, $confirmed),
        ];
    }

    /**
     * A tenancy in a given lifecycle state. Confirmed tenancies have confirmed_at set (the
     * tenant's side of the handshake); ended/terminated ones have an end date in the past.
     *
     * @param array<string, mixed> $overrides
     */
    public function tenancy(
        string $propertyId,
        string $tenantProfileId,
        string $status = 'ended',
        bool $confirmed = true,
        array $overrides = [],
    ): string {
        $past = in_array($status, ['ended', 'terminated'], true);

        return $this->factory->tenancy($propertyId, $tenantProfileId, $overrides + [
            'status' => $status,
            'confirmed_at' => $confirmed ? date('Y-m-d H:i:s', (int) strtotime('-300 days')) : null,
            'start_date' => date('Y-m-d', (int) strtotime('-400 days')),
            'end_date' => $past ? date('Y-m-d', (int) strtotime('-10 days')) : null,
            'ended_at' => $past ? date('Y-m-d H:i:s', (int) strtotime('-10 days')) : null,
        ]);
    }

    /**
     * A second landlord institution with its own tenancy for an existing tenant.
     *
     * @return array{landlord_id: string, institution_id: string, property_id: string, tenancy_id: string}
     */
    public function otherLandlordTenancy(string $tenantProfileId, string $status = 'ended'): array
    {
        $institutionId = $this->factory->institution('managing_agency');
        $landlordId = $this->factory->user('landlord', ['institution_id' => $institutionId]);
        $propertyId = $this->factory->property($institutionId, $landlordId);

        return [
            'landlord_id' => $landlordId,
            'institution_id' => $institutionId,
            'property_id' => $propertyId,
            'tenancy_id' => $this->tenancy($propertyId, $tenantProfileId, $status),
        ];
    }

    /**
     * A rating on a scenario's tenancy by its landlord institution.
     *
     * @param array{landlord_id: string, institution_id: string, tenancy_id: string, tenant?: array{profile_id: string}} $s
     * @param array<string, mixed> $overrides
     */
    public function rating(array $s, array $overrides = [], ?string $tenantProfileId = null): string
    {
        $id = Uuid::v4();
        $profileId = $tenantProfileId ?? $s['tenant']['profile_id'] ?? null;
        $this->db()->insert('ratings', $overrides + [
            'id' => $id,
            'tenancy_id' => $s['tenancy_id'],
            'landlord_institution_id' => $s['institution_id'],
            'tenant_profile_id' => $profileId,
            'rated_by' => $s['landlord_id'],
            'rent_payment' => 4,
            'property_care' => 4,
            'lease_compliance' => 4,
            'comment' => null,
            'comment_status' => 'none',
        ]);

        return $id;
    }

    /**
     * Column value of a rating row.
     */
    public function ratingValue(string $ratingId, string $column): mixed
    {
        $allowed = ['comment_status', 'dispute_status', 'tenant_reply', 'dispute_reason', 'moderated_by', 'dispute_resolution_note',
            'rent_payment', 'property_care', 'lease_compliance', 'comment', 'disputed_at', 'dispute_resolved_by', 'moderated_at'];
        if (!in_array($column, $allowed, true)) {
            throw new \InvalidArgumentException($column);
        }

        return $this->db()->fetchValue('SELECT `' . $column . '` FROM ratings WHERE id = ?', [$ratingId]);
    }

    /**
     * A certificate (verification) request on a tenancy.
     */
    public function verificationRequest(string $tenancyId, string $tenantProfileId, string $requestedBy, string $status = 'requested'): string
    {
        $id = Uuid::v4();
        $this->db()->insert('verification_requests', [
            'id' => $id,
            'reference' => 'VR-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4),
            'tenancy_id' => $tenancyId,
            'tenant_profile_id' => $tenantProfileId,
            'requested_by' => $requestedBy,
            'status' => $status,
        ]);

        return $id;
    }

    /**
     * A stored document (file written through the given Storage) and its row.
     */
    public function document(
        Storage $storage,
        string $ownerType,
        string $ownerId,
        string $documentType,
        string $uploadedBy,
        string $contents = self::PDF,
        string $mime = 'application/pdf',
    ): string {
        $id = Uuid::v4();
        $extension = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg'][$mime];
        $relative = 'documents/' . date('Y') . '/' . date('m') . '/' . $id . '.' . $extension;
        $storage->put($relative, $contents);
        $this->db()->insert('documents', [
            'id' => $id,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'document_type' => $documentType,
            'original_name' => $documentType . '.' . $extension,
            'storage_path' => $relative,
            'mime_type' => $mime,
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'uploaded_by' => $uploadedBy,
        ]);

        return $id;
    }

    /**
     * A $_FILES-style entry backed by a real temporary file in $dir. The client name and
     * type are whatever the "browser" claims; the service must not trust them.
     *
     * @return array{name: string, type: string, tmp_name: string, error: int, size: int}
     */
    public static function upload(string $dir, string $clientName, string $contents, string $clientType = 'application/pdf'): array
    {
        $tmp = (string) tempnam($dir, 'up');
        file_put_contents($tmp, $contents);

        return ['name' => $clientName, 'type' => $clientType, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($contents)];
    }
}
