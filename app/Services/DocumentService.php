<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Storage;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\DocumentRepository;
use App\Services\Guards\DocumentGuard;

/**
 * Supporting documents (§5.11): lease agreements, ID copies, council endorsements.
 *
 * - Type and size validation on the server: size from the stored temp file (≤ uploads.max_bytes)
 *   and MIME type detected from the file CONTENT with finfo — the client's type and the file
 *   name's extension are never trusted. Allowed types come from uploads.allowed_mime.
 * - Files are stored outside the web root under storage/documents/<Y>/<m>/<uuid>.<ext>, the
 *   extension chosen from the detected type; the SHA-256 is recorded for integrity.
 * - Access by permission only (DocumentGuard), and only through a controller download.
 * - No delete path: documents are part of the history (§1.3 principle 5).
 *
 * [Blueprint decision] Who may attach what:
 *   tenant   → own tenant_profile (national_id, passport, utility_bill, other)
 *            → own verification_request while it is still open (other)
 *   landlord → own institution's property (council_endorsement, other)
 *            → own institution's tenancy (lease_agreement, other), in any status
 * [Blueprint decision] The name shown for a document is the sanitised original name with its
 * extension replaced by the one matching the detected content ("scan.exe" holding a PNG is
 * presented and downloaded as "scan.png").
 */
final class DocumentService
{
    /** Document types allowed per owner type. */
    public const TYPES_BY_OWNER = [
        'tenant_profile' => ['national_id', 'passport', 'utility_bill', 'other'],
        'verification_request' => ['other'],
        'property' => ['council_endorsement', 'other'],
        'tenancy' => ['lease_agreement', 'other'],
    ];

    /** Verification request statuses that still accept supporting documents. */
    public const OPEN_REQUEST_STATUSES = ['requested', 'under_review', 'more_info_requested'];

    public const ADMIN_PER_PAGE = 25;

    /** Detected MIME type → stored file extension. */
    private const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    private const REJECTIONS = [
        'missing' => 'Choose a file to upload.',
        'upload_failed' => 'The upload did not complete. Please try again.',
        'empty' => 'The file is empty.',
        'too_large' => 'The file is larger than the %s limit.',
        'type_not_allowed' => 'Only PDF, JPEG and PNG files are accepted. The file\'s content was checked, not its name.',
    ];

    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly DocumentGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Storage $storage,
        private readonly Config $config,
    ) {
    }

    /**
     * Tenant or landlord workspace: the documents the user may download and the records they
     * may attach new ones to. Audited as document.list.
     *
     * @return array<string, mixed> documents, targets, types_by_owner, max_bytes, as_at
     */
    public function workspace(AuthUser $user): array
    {
        $this->guard->authorize($user, 'list', []);

        return $this->db->transaction(function () use ($user): array {
            $rows = $user->isTenant()
                ? $this->documents->forTenantUser($user->id)
                : $this->documents->forInstitution((string) $user->institutionId);
            $documents = $this->visible($user, $rows);
            $targets = $user->isTenant() ? $this->tenantTargets($user) : $this->landlordTargets($user);
            $this->audit->record(
                'document.list',
                $user->isTenant() ? 'user' : 'institution',
                $user->isTenant() ? $user->id : $user->institutionId,
                context: ['scope' => $user->isTenant() ? 'tenant' : 'landlord', 'documents' => count($documents)],
            );

            return [
                'documents' => $documents,
                'targets' => $targets,
                'types_by_owner' => self::TYPES_BY_OWNER,
                'max_bytes' => $this->maxBytes(),
                'as_at' => $this->db->now(),
            ];
        });
    }

    /**
     * For other modules' screens (e.g. the admin identity review of a tenant_profile or the
     * certificate-request review of a verification_request): the documents attached to one
     * record that this user may download, shaped for display (id, original_name, document_type,
     * fingerprint, size_label, created_at ...). Link each one to /admin/documents/{id} (admin)
     * or the workspace download route. Audited as document.list.
     *
     * @return list<array<string, mixed>>
     */
    public function listForOwner(AuthUser $user, string $ownerType, string $ownerId): array
    {
        if (!isset(self::TYPES_BY_OWNER[$ownerType])) {
            throw new \InvalidArgumentException("Unknown document owner type: {$ownerType}");
        }

        return $this->db->transaction(function () use ($user, $ownerType, $ownerId): array {
            $documents = $this->visible($user, $this->documents->forOwner($ownerType, $ownerId));
            $this->audit->record('document.list', $ownerType, $ownerId, context: ['scope' => 'owner', 'documents' => count($documents)]);

            return $documents;
        });
    }

    /**
     * Platform-wide document list (admin), newest first. Audited as document.list.
     *
     * @return array{documents: list<array<string, mixed>>, total: int, page: int, per_page: int, owner_type: string|null, as_at: string}
     */
    public function adminIndex(AuthUser $user, ?string $ownerType, int $page): array
    {
        $this->guard->authorize($user, 'list_all', []);
        if ($ownerType !== null && !isset(self::TYPES_BY_OWNER[$ownerType])) {
            $ownerType = null;
        }
        $page = max(1, $page);

        return $this->db->transaction(function () use ($user, $ownerType, $page): array {
            $rows = $this->documents->recent($ownerType, self::ADMIN_PER_PAGE, ($page - 1) * self::ADMIN_PER_PAGE);
            $documents = $this->visible($user, $rows);
            $total = $this->documents->count($ownerType);
            $this->audit->record('document.list', null, null, context: [
                'scope' => 'admin',
                'owner_type' => $ownerType,
                'page' => $page,
                'documents' => count($documents),
            ]);

            return [
                'documents' => $documents,
                'total' => $total,
                'page' => $page,
                'per_page' => self::ADMIN_PER_PAGE,
                'owner_type' => $ownerType,
                'as_at' => $this->db->now(),
            ];
        });
    }

    /**
     * Validate and store an uploaded file against an owner record. Rejected files are audited
     * as document.upload / failed with the reason; stored ones as document.upload / success.
     *
     * @param array{name?: string, type?: string, tmp_name?: string, error?: int, size?: int}|null $file entry from $_FILES
     * @return array<string, mixed> the stored document, shaped for display
     * @throws HttpException 403 when the owner record belongs to someone else
     * @throws ValidationException unknown owner, type not allowed for the owner, or a rejected file
     */
    public function upload(AuthUser $user, string $ownerType, string $ownerId, string $documentType, ?array $file): array
    {
        $owner = $this->documents->ownerContext($ownerType, $ownerId);
        if ($owner === null) {
            throw ValidationException::withMessage('owner', 'Choose the record this document belongs to.');
        }
        $this->guard->authorize($user, 'upload', $owner);

        $allowedTypes = self::TYPES_BY_OWNER[$ownerType];
        if (!in_array($documentType, $allowedTypes, true)) {
            throw ValidationException::withMessage('document_type', sprintf(
                'A %s cannot be attached to a %s. Allowed: %s.',
                str_replace('_', ' ', $documentType),
                str_replace('_', ' ', $ownerType),
                implode(', ', array_map(static fn (string $t): string => str_replace('_', ' ', $t), $allowedTypes)),
            ));
        }
        if ($ownerType === 'verification_request' && !in_array($owner['status'], self::OPEN_REQUEST_STATUSES, true)) {
            throw ValidationException::withMessage('owner', 'This certificate request has been decided; documents can no longer be added to it.');
        }

        [$tmpPath, $size, $mime, $problem] = $this->inspect($file);
        if ($problem !== null) {
            $this->db->transaction(fn () => $this->audit->record(
                'document.upload',
                $ownerType,
                $ownerId,
                Audit::OUTCOME_FAILED,
                context: ['reason' => $problem, 'document_type' => $documentType, 'size' => $size, 'detected_mime' => $mime],
            ));
            throw ValidationException::withMessage('file', sprintf(self::REJECTIONS[$problem], $this->maxLabel()));
        }

        $id = Uuid::v4();
        $extension = self::EXTENSIONS[$mime];
        $row = [
            'id' => $id,
            'owner_type' => (string) $owner['owner_type'],
            'owner_id' => (string) $owner['owner_id'],
            'document_type' => $documentType,
            'original_name' => $this->displayName((string) ($file['name'] ?? ''), $extension),
            'storage_path' => sprintf('documents/%s/%s/%s.%s', date('Y'), date('m'), $id, $extension),
            'mime_type' => $mime,
            'size_bytes' => $size,
            'sha256' => (string) hash_file('sha256', $tmpPath),
            'uploaded_by' => $user->id,
        ];
        $stored = false;

        try {
            return $this->db->transaction(function () use ($user, $owner, $row, $tmpPath, &$stored): array {
                $this->documents->insert($row);
                $this->audit->record('document.upload', 'document', $row['id'], context: [
                    'owner_type' => $row['owner_type'],
                    'owner_id' => $row['owner_id'],
                    'document_type' => $row['document_type'],
                    'mime' => $row['mime_type'],
                    'size' => $row['size_bytes'],
                    'sha256' => $row['sha256'],
                ]);
                // Last step: if the move fails the row and its audit entry roll back together.
                $this->storage->moveUpload($tmpPath, $row['storage_path']);
                $stored = true;

                return $this->present($row + ['owner_label' => (string) $owner['owner_label'], 'created_at' => $this->db->now()], $user);
            });
        } catch (\Throwable $e) {
            if ($stored) {
                $this->storage->delete($row['storage_path']);
            }
            throw $e;
        }
    }

    /**
     * Authorise and audit a download; returns what the controller streams.
     *
     * @return array{path: string, name: string, mime: string}
     * @throws HttpException 404 unknown document or missing file, 403 not permitted
     */
    public function download(AuthUser $user, string $documentId): array
    {
        $document = $this->documents->find($documentId) ?? throw HttpException::notFound();
        $this->guard->authorize($user, 'download', $document);

        $available = $this->storage->exists((string) $document['storage_path']);
        $this->db->transaction(fn () => $this->audit->record(
            'document.download',
            'document',
            (string) $document['id'],
            $available ? Audit::OUTCOME_SUCCESS : Audit::OUTCOME_FAILED,
            context: array_filter([
                'owner_type' => (string) $document['owner_type'],
                'document_type' => (string) $document['document_type'],
                'reason' => $available ? null : 'file_missing',
            ]),
        ));
        if (!$available) {
            throw HttpException::notFound('The file is no longer available.');
        }

        return [
            'path' => $this->storage->path((string) $document['storage_path']),
            'name' => (string) $document['original_name'],
            'mime' => (string) $document['mime_type'],
        ];
    }

    /**
     * Check an uploaded file entry. Size is measured on the temp file and the type is detected
     * from its content; the client-supplied size, type and name are ignored.
     *
     * @param array<string, mixed>|null $file
     * @return array{0: string, 1: int, 2: string, 3: string|null} [tmp path, size, detected MIME, problem code]
     */
    private function inspect(?array $file): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($file === null || $error === UPLOAD_ERR_NO_FILE) {
            return ['', 0, '', 'missing'];
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return ['', 0, '', 'too_large'];
        }
        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || $tmpPath === '' || !is_file($tmpPath)) {
            return ['', 0, '', 'upload_failed'];
        }
        $size = (int) filesize($tmpPath);
        if ($size === 0) {
            return [$tmpPath, 0, '', 'empty'];
        }
        if ($size > $this->maxBytes()) {
            return [$tmpPath, $size, '', 'too_large'];
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath);
        $allowed = (array) $this->config->get('uploads.allowed_mime', []);
        if (!in_array($mime, $allowed, true) || !isset(self::EXTENSIONS[$mime])) {
            return [$tmpPath, $size, $mime, 'type_not_allowed'];
        }

        return [$tmpPath, $size, $mime, null];
    }

    /**
     * Sanitised display name: base name only, no control/format characters (e.g. right-to-left
     * overrides), whitespace collapsed, and the extension of the detected type.
     */
    private function displayName(string $clientName, string $extension): string
    {
        $name = mb_check_encoding($clientName, 'UTF-8') ? $clientName : '';
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/\p{C}+/u', '', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $stem = trim(pathinfo($name, PATHINFO_FILENAME), ' .');
        if ($stem === '') {
            $stem = 'document';
        }

        return mb_substr($stem, 0, 150) . '.' . $extension;
    }

    /**
     * Records a tenant may attach documents to.
     *
     * @return list<array{owner_type: string, owner_id: string, reference: string, detail: string|null}>
     */
    private function tenantTargets(AuthUser $user): array
    {
        $targets = [];
        $profile = $this->documents->tenantProfileForUser($user->id);
        if ($profile !== null) {
            $targets[] = [
                'owner_type' => 'tenant_profile',
                'owner_id' => (string) $profile['id'],
                'reference' => (string) $profile['tvms_reference'],
                'detail' => null,
            ];
        }
        foreach ($this->documents->verificationRequestsForTenantUser($user->id, self::OPEN_REQUEST_STATUSES) as $request) {
            $targets[] = [
                'owner_type' => 'verification_request',
                'owner_id' => (string) $request['id'],
                'reference' => (string) $request['reference'],
                'detail' => (string) $request['status'],
            ];
        }

        return $this->uploadable($user, $targets);
    }

    /**
     * Records a landlord may attach documents to. Each also carries the stand number, unit label
     * and (for a tenancy) status separately, so the form can name the stand in sentence form.
     *
     * @return list<array{owner_type: string, owner_id: string, reference: string, detail: string|null,
     *     stand_number: string, unit_label: string|null, status: string|null}>
     */
    private function landlordTargets(AuthUser $user): array
    {
        $institutionId = (string) $user->institutionId;
        $targets = [];
        foreach ($this->documents->propertiesForInstitution($institutionId) as $property) {
            $targets[] = [
                'owner_type' => 'property',
                'owner_id' => (string) $property['id'],
                'reference' => (string) $property['stand_number'],
                'detail' => (string) $property['city'],
                'stand_number' => (string) $property['stand_number'],
                'unit_label' => null,
                'status' => null,
            ];
        }
        foreach ($this->documents->tenanciesForInstitution($institutionId) as $tenancy) {
            $targets[] = [
                'owner_type' => 'tenancy',
                'owner_id' => (string) $tenancy['id'],
                'reference' => (string) $tenancy['reference'],
                'detail' => trim($tenancy['stand_number'] . ' ' . ($tenancy['unit_label'] ?? ''))
                    . ' · ' . str_replace('_', ' ', (string) $tenancy['status']),
                'stand_number' => (string) $tenancy['stand_number'],
                'unit_label' => $tenancy['unit_label'] !== null ? (string) $tenancy['unit_label'] : null,
                'status' => (string) $tenancy['status'],
            ];
        }

        return $this->uploadable($user, $targets);
    }

    /**
     * Keep only targets the guard lets this user attach to (defence in depth over the scoped queries).
     *
     * @param list<array{owner_type: string, owner_id: string, reference: string, detail: string|null}> $targets
     * @return list<array{owner_type: string, owner_id: string, reference: string, detail: string|null}>
     */
    private function uploadable(AuthUser $user, array $targets): array
    {
        $out = [];
        foreach ($targets as $target) {
            $context = $user->isTenant()
                ? ['owner_type' => $target['owner_type'], 'tenant_user_id' => $user->id]
                : ['owner_type' => $target['owner_type'], 'owner_institution_id' => $user->institutionId];
            if ($this->guard->can($user, 'upload', $context)) {
                $out[] = $target;
            }
        }

        return $out;
    }

    /**
     * Keep only rows this user may download, shaped for display.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function visible(AuthUser $user, array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ($this->guard->can($user, 'download', $row)) {
                $out[] = $this->present($row, $user);
            }
        }

        return $out;
    }

    /**
     * Shape a document for display: never the storage path; a short content fingerprint as
     * the human reference; a readable size and who uploaded it.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row, AuthUser $user): array
    {
        unset($row['storage_path'], $row['owner_institution_id'], $row['tenant_user_id']);
        $row['fingerprint'] = strtoupper(substr((string) $row['sha256'], 0, 12));
        $row['size_label'] = $this->sizeLabel((int) $row['size_bytes']);
        $row['uploaded_by_label'] = match (true) {
            (string) $row['uploaded_by'] === $user->id => 'You',
            !empty($row['uploaded_by_institution']) => (string) $row['uploaded_by_institution'],
            default => (string) ($row['uploaded_by_name'] ?? '—'),
        };

        return $row;
    }

    private function maxBytes(): int
    {
        return (int) $this->config->get('uploads.max_bytes', 5 * 1024 * 1024);
    }

    private function maxLabel(): string
    {
        return $this->sizeLabel($this->maxBytes());
    }

    private function sizeLabel(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.') . ' MB',
            $bytes >= 1024 => rtrim(rtrim(number_format($bytes / 1024, 1), '0'), '.') . ' KB',
            default => $bytes . ' bytes',
        };
    }
}
