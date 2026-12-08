<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Reference;
use App\Core\Storage;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\CertificateRepository;
use App\Repositories\ConsentTokenRepository;
use App\Repositories\TenantProfileRepository;
use App\Repositories\VerificationRequestRepository;
use App\Services\Chain\CertificateAnchoring;
use App\Services\Chain\ReasonCodes;
use App\Services\Guards\CertificateGuard;

/**
 * Proof of Residence Certificates (§5.6). Owned by the Certificates module.
 *
 * Lifecycle: issued (valid) → expired | revoked. Only a 'valid' certificate ever changes
 * status, and nothing turns a revoked or expired certificate back into a valid one: a new
 * certificate must be issued (no code path does it; migration 131 also refuses it in SQL).
 *
 * The verify token is stored encrypted (so the PDF can be regenerated) and as an HMAC hash
 * (the only thing a lookup ever searches).
 *
 * What a certificate certifies (address, city, unit, holder name) is frozen on its row at issue
 * and read only from there. A later change of the property's address or city revokes its valid
 * certificates instead (revokeForProperty), so no certificate goes on vouching for an address
 * the register no longer holds.
 *
 * Chain layer (docs/CHAIN-ARCHITECTURE.md §2 C2, C11; CertificateAnchoring): while it is on, an issue and an
 * explicit revocation (the administrator's, an address change) also queue their system-signed chain write in
 * the same transaction, after the certificate is saved. A revocation because the tenancy ended is not queued:
 * the chain derives it from the tenancy (C11). Nothing here waits for, or depends on, the chain (TC35).
 */
final class CertificateService
{
    /** Status filters of the administrator's certificate list (live status). */
    public const LIST_FILTERS = ['all', 'valid', 'expired', 'revoked'];

    private const PER_PAGE = 25;

    public function __construct(
        private readonly CertificateRepository $certificates,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly VerificationRequestRepository $requests,
        private readonly ConsentTokenRepository $consents,
        private readonly TenantProfileRepository $profiles,
        private readonly CertificateGuard $guard,
        private readonly CertificatePdfBuilder $pdf,
        private readonly Storage $storage,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly Settings $settings,
        private readonly CertificateAnchoring $chain,
    ) {
    }

    /**
     * CONTRACT (called by TenancyService when a tenancy ends, is terminated or otherwise
     * stops being active, inside its transaction): revoke every valid certificate based on
     * that tenancy immediately. Revoked certificates never become valid again.
     *
     * A certificate still stored as 'valid' whose expiry has already passed (the expiry job has
     * not run yet) is marked expired, audited as certificate.expire like the job does, and is
     * not counted: it ran its natural course and was never revoked.
     *
     * @param string|null $revokedBy user who caused it, or null for an automatic/system action
     * @return int number of certificates revoked
     */
    public function revokeForTenancy(string $tenancyId, string $reason, ?string $revokedBy = null): int
    {
        return $this->db->transaction(function () use ($tenancyId, $reason, $revokedBy): int {
            $this->expireRows($this->certificates->dueForExpiryOnTenancyForUpdate($tenancyId));

            // No chain write: the chain derives this revocation from the tenancy's end (C11).
            return $this->revokeRows(
                $this->certificates->validForTenancyForUpdate($tenancyId),
                $reason,
                $revokedBy,
                ['reason' => 'tenancy_ended'],
                null,
            );
        });
    }

    /**
     * Called by PropertyService inside its transaction when an edit changes the address or city
     * of a property: every valid, unexpired certificate on any tenancy of that property certifies
     * an address that is no longer the property's, so it is revoked (audited certificate.revoke,
     * reason address_changed). Certificates already past their expiry are marked expired instead.
     *
     * @param string $reason stored as the revocation reason the holder reads
     * @param string|null $revokedBy user whose edit caused it, or null for a system action
     * @return int number of certificates revoked
     */
    public function revokeForProperty(string $propertyId, string $reason, ?string $revokedBy = null): int
    {
        return $this->db->transaction(function () use ($propertyId, $reason, $revokedBy): int {
            $this->expireRows($this->certificates->dueForExpiryOnPropertyForUpdate($propertyId));

            return $this->revokeRows(
                $this->certificates->validForPropertyForUpdate($propertyId),
                $reason,
                $revokedBy,
                ['reason' => 'address_changed', 'property_id' => $propertyId],
                ReasonCodes::CERTIFICATE_ADDRESS_CHANGED,
            );
        });
    }

    /**
     * Platform administrator: every certificate on the platform, newest first, filtered by live
     * status and by a reference (certificate, tenancy or holder TVMS reference). References,
     * statuses and dates only; each row links to the request screen where it can be revoked.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, status: string, q: string|null}
     */
    public function adminList(AuthUser $admin, string $status, ?string $search, int $page): array
    {
        $this->guard->authorize($admin, 'list', []);
        $status = in_array($status, self::LIST_FILTERS, true) ? $status : 'all';
        $search = $search === null || trim($search) === '' ? null : trim($search);
        $page = max(1, $page);

        return $this->db->transaction(function () use ($status, $search, $page): array {
            $liveStatus = $status === 'all' ? null : $status;
            $rows = $this->certificates->adminList($liveStatus, $search, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $total = $this->certificates->adminCount($liveStatus, $search);
            $this->audit->record(
                'certificate.list',
                queryDigest: $search === null ? null : $this->hasher->digest(['reference' => $search]),
                context: ['view' => 'admin', 'status' => $status, 'search' => $search !== null, 'page' => $page, 'count' => count($rows)],
            );

            return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => self::PER_PAGE, 'status' => $status, 'q' => $search];
        });
    }

    /**
     * The tenant's own certificates and certificate requests (tenant workspace list).
     *
     * @return array{has_profile: bool, certificates: list<array<string, mixed>>, requests: list<array<string, mixed>>}
     */
    public function tenantOverview(AuthUser $user): array
    {
        return $this->db->transaction(function () use ($user): array {
            // The lists are scoped in SQL to the signed-in user's own profile; the guard confirms
            // the caller is that profile's holder before anything is read from it.
            $profile = $this->profiles->findByUserId($user->id);
            if ($profile === null) {
                $this->audit->record('certificate.list', context: ['certificates' => 0, 'requests' => 0, 'profile' => false]);

                return ['has_profile' => false, 'certificates' => [], 'requests' => []];
            }
            $this->guard->authorize($user, 'view', ['tenant_user_id' => $profile['user_id']]);
            $profileId = (string) $profile['id'];
            $certificates = $this->certificates->forTenantProfile($profileId);
            $requests = $this->requests->forTenantProfile($profileId);
            $this->audit->record(
                'certificate.list',
                'tenant_profile',
                $profileId,
                context: ['certificates' => count($certificates), 'requests' => count($requests)],
            );

            return ['has_profile' => true, 'certificates' => $certificates, 'requests' => $requests];
        });
    }

    /**
     * One of the tenant's certificates: status, certified details, verify link and consent codes.
     *
     * @return array{certificate: array<string, mixed>, verify_url: string, consents: list<array<string, mixed>>,
     *     institutions: list<array{id: string, name: string}>}
     */
    public function tenantCertificate(AuthUser $user, string $id): array
    {
        return $this->db->transaction(function () use ($user, $id): array {
            $certificate = $this->certificates->findDetailed($id) ?? throw HttpException::notFound('Certificate not found.');
            $this->guard->authorize($user, 'view', $certificate);
            $isValid = $certificate['live_status'] === 'valid';
            $consents = $this->consents->forCertificate($id);
            $this->audit->record('certificate.view', 'certificate', $id, context: ['status' => $certificate['live_status']]);

            return [
                'certificate' => $this->present($certificate),
                'verify_url' => $this->verifyUrl($this->crypto->decrypt((string) $certificate['token_encrypted'])),
                'consents' => $consents,
                'institutions' => $isValid ? $this->consents->confirmationInstitutions() : [],
            ];
        });
    }

    /**
     * Resolve the PDF of a valid certificate for download (regenerated from the database if
     * the stored file is missing or fails its SHA-256 check).
     *
     * @return array{path: string, name: string}
     */
    public function download(AuthUser $user, string $id): array
    {
        $outcome = $this->db->transaction(function () use ($user, $id): array {
            $certificate = $this->certificates->findDetailed($id) ?? throw HttpException::notFound('Certificate not found.');
            $this->guard->authorize($user, 'download', $certificate);
            if ($certificate['live_status'] !== 'valid') {
                $this->audit->record('certificate.download', 'certificate', $id, Audit::OUTCOME_FAILED, context: [
                    'reason' => 'certificate_' . $certificate['live_status'],
                ]);

                return ['error' => (string) $certificate['live_status']];
            }
            $relative = $this->ensurePdf($certificate);
            $this->audit->record('certificate.download', 'certificate', $id);

            return ['path' => $this->storage->path($relative), 'name' => $certificate['reference'] . '.pdf'];
        });
        if (isset($outcome['error'])) {
            throw ValidationException::withMessage(
                'certificate',
                'Only a valid certificate can be downloaded. This certificate is ' . $outcome['error'] . '.',
                '/tenant/certificates/' . $id,
            );
        }

        return $outcome;
    }

    /**
     * Issue the certificate for an approved request (called by VerificationRequestService::approve
     * inside its transaction, after the eligibility rules were re-checked on a locked tenancy).
     *
     * - reference POR-<year>-XXXXXX; token = 32 random bytes, stored encrypted + HMAC hash
     * - expires_at = min(now + certificate_validity_days, tenancy end date 23:59:59): a
     *   certificate never outlives its tenancy
     * - the address, city, unit label and holder name are frozen on the certificate row
     *   (migration 132); the PDF, every later screen and the Level 2 result read only those
     * - the PDF is generated, stored under storage/certificates/<year>/ and its SHA-256 kept
     *
     * @param array<string, mixed> $request the verification request row
     * @param array<string, mixed> $tenancy the locked tenancy row (VerificationRequestRepository::tenancyForCertificate)
     * @return array<string, mixed> the issued certificate (detailed row)
     */
    public function issueForRequest(AuthUser $admin, array $request, array $tenancy): array
    {
        $this->guard->authorize($admin, 'issue', $request);

        return $this->db->transaction(function () use ($admin, $request, $tenancy): array {
            $token = Hasher::randomToken(32);
            $issuedAt = new \DateTimeImmutable('now');
            [$expiresAt, $cappedByTenancy] = $this->expiryFor($issuedAt, $tenancy['end_date'] ?? null);
            $id = Uuid::v4();
            $this->certificates->insert([
                'id' => $id,
                'reference' => Reference::yearly('POR'),
                'verification_request_id' => (string) $request['id'],
                'tenancy_id' => (string) $request['tenancy_id'],
                'tenant_profile_id' => (string) $request['tenant_profile_id'],
                'token_encrypted' => $this->crypto->encrypt($token),
                'token_hash' => $this->hasher->lookup($token, Hasher::KIND_TOKEN),
                'disclose_address' => (int) $request['disclose_address'],
                // What the certificate certifies, frozen now (ciphertext copied as stored): later
                // edits to the property, unit or holder profile never change an issued certificate.
                'certified_address_encrypted' => (string) $tenancy['address_encrypted'],
                'certified_city' => (string) $tenancy['city'],
                'certified_unit_label' => $tenancy['unit_label'] ?? null,
                'holder_name_encrypted' => (string) $tenancy['full_name_encrypted'],
                'issued_by' => $admin->id,
                'issued_at' => $issuedAt->format('Y-m-d H:i:s'),
                'expires_at' => $expiresAt,
                'status' => 'valid',
            ]);
            $certificate = $this->certificates->findDetailed($id) ?? throw new \LogicException('Issued certificate not found.');
            $this->writePdf($certificate, $token);
            $this->audit->record('certificate.issue', 'certificate', $id, context: [
                'verification_request_id' => (string) $request['id'],
                'tenancy_id' => (string) $request['tenancy_id'],
                'expires_at' => $expiresAt,
                'capped_by_tenancy' => $cappedByTenancy,
                'disclose_address' => (bool) $request['disclose_address'],
            ]);
            $this->chain->issued($id, $admin);

            return $this->certificates->findDetailed($id) ?? $certificate;
        });
    }

    /**
     * Platform administrator revokes a valid certificate (fraud, administrative action).
     *
     * @return array<string, mixed> the certificate row after revocation
     */
    public function revokeByAdmin(AuthUser $admin, string $id, string $reason): array
    {
        $outcome = $this->db->transaction(function () use ($admin, $id, $reason): array {
            $certificate = $this->certificates->findForUpdate($id) ?? throw HttpException::notFound('Certificate not found.');
            $this->guard->authorize($admin, 'revoke', $certificate);
            if ($certificate['live_status'] !== 'valid') {
                $this->audit->record('certificate.revoke', 'certificate', $id, Audit::OUTCOME_FAILED, context: [
                    'reason' => 'certificate_' . $certificate['live_status'],
                ]);

                return ['error' => (string) $certificate['live_status'], 'certificate' => $certificate];
            }
            $this->certificates->revoke($id, $admin->id, $reason);
            $this->audit->record('certificate.revoke', 'certificate', $id, context: ['reason' => 'admin_action']);
            $this->chain->revoked($id, ReasonCodes::CERTIFICATE_ADMIN_REVOKED, $admin);

            return ['certificate' => $this->certificates->find($id) ?? $certificate];
        });
        if (isset($outcome['error'])) {
            throw ValidationException::withMessage(
                'reason',
                'Only a valid certificate can be revoked. This certificate is already ' . $outcome['error'] . '.',
                '/admin/verification-requests/' . $outcome['certificate']['verification_request_id'],
            );
        }

        return $outcome['certificate'];
    }

    /**
     * Scheduled job (system actor): mark valid certificates past their expiry time as expired.
     * Revoked and expired certificates are never touched.
     *
     * @return int number of certificates expired
     */
    public function expireDue(): int
    {
        return $this->db->transaction(fn (): int => $this->expireRows($this->certificates->dueForExpiryForUpdate()));
    }

    /**
     * CONTRACT (the chain layer's CertificateRevokedEffect, inside ChainSyncService's transaction): the chain has
     * CONFIRMED a revocation of this certificate. POTVMS revokes before it queues a revocation, so the row is
     * normally revoked already and nothing changes. A certificate still valid here is revoked now (system actor,
     * audited certificate.revoke with reason chain_revocation and the on-chain reason code); an expired one is
     * left as it is (it proves nothing either way).
     *
     * @return bool whether the row changed
     */
    public function revokeConfirmedOnChain(string $id, int $reasonCode): bool
    {
        return $this->db->transaction(function () use ($id, $reasonCode): bool {
            $certificate = $this->certificates->findForUpdate($id);
            if ($certificate === null || $certificate['live_status'] !== 'valid') {
                return false;
            }
            $label = ReasonCodes::CERTIFICATE_REVOKE[$reasonCode] ?? 'OTHER';
            $this->certificates->revoke($id, null, 'Revoked on chain (' . strtolower(str_replace('_', ' ', $label)) . ')');
            $this->audit->record('certificate.revoke', 'certificate', $id, context: [
                'reason' => 'chain_revocation',
                'reason_code' => $reasonCode,
                'tenancy_id' => (string) $certificate['tenancy_id'],
            ]);

            return true;
        });
    }

    /**
     * The address exactly as certified at issue (unit label + street address), decrypted.
     *
     * @param array<string, mixed> $certificate certificate row with certified_address_encrypted and certified_unit_label
     */
    public function certifiedAddress(array $certificate): string
    {
        return $this->joinAddress($certificate['certified_unit_label'] ?? null, (string) $certificate['certified_address_encrypted']);
    }

    /**
     * The property's current address (unit label + street address), decrypted: what a
     * certificate issued now would certify. For request and tenancy rows only, never for an
     * issued certificate (use certifiedAddress).
     *
     * @param array<string, mixed> $row request or tenancy row with address_encrypted and unit_label
     */
    public function propertyAddress(array $row): string
    {
        return $this->joinAddress($row['unit_label'] ?? null, (string) $row['address_encrypted']);
    }

    /**
     * What an issued certificate certifies, decrypted from its frozen columns: holder name, city
     * and the address (null when the holder chose to withhold it from the certificate).
     *
     * @param array<string, mixed> $certificate certificate row (certified_* and holder_name_encrypted)
     * @return array{holder_name: string, address: string|null, city: string, disclose_address: bool}
     */
    public function certifiedDetails(array $certificate): array
    {
        $disclose = (int) $certificate['disclose_address'] === 1;

        return [
            'holder_name' => $this->crypto->decrypt((string) $certificate['holder_name_encrypted']),
            'address' => $disclose ? $this->certifiedAddress($certificate) : null,
            'city' => (string) $certificate['certified_city'],
            'disclose_address' => $disclose,
        ];
    }

    /**
     * A certificate row without its token and encrypted columns, safe to hand to a view.
     *
     * @param array<string, mixed> $certificate
     * @return array<string, mixed>
     */
    public static function withoutSecrets(array $certificate): array
    {
        unset(
            $certificate['token_encrypted'],
            $certificate['token_hash'],
            $certificate['certified_address_encrypted'],
            $certificate['holder_name_encrypted'],
            $certificate['tenant_national_id_hash'],
        );

        return $certificate;
    }

    /**
     * Public verification URL for a token (what the QR code encodes).
     */
    public function verifyUrl(string $token): string
    {
        return url('/verify/' . $token);
    }

    /**
     * Pull the verify token out of whatever was pasted: a full verify link, a path or the bare token.
     */
    public static function extractToken(string $input): string
    {
        $value = trim($input);
        $position = strripos($value, '/verify/');
        if ($position !== false) {
            $value = substr($value, $position + strlen('/verify/'));
        }
        $value = (string) preg_replace('/[?#].*$/s', '', $value);

        return trim(rawurldecode(rtrim($value, '/')));
    }

    /**
     * Decrypted, display-ready view of a certificate for its holder.
     *
     * @param array<string, mixed> $certificate detailed row
     * @return array<string, mixed>
     */
    private function present(array $certificate): array
    {
        $details = $this->certifiedDetails($certificate);
        $view = self::withoutSecrets($certificate);
        $view['holder_name'] = $details['holder_name'];
        $view['certified_address'] = $details['address'];
        $view['city'] = $details['city'];

        return $view;
    }

    /**
     * Mark certificates still stored as 'valid' but past their expiry as expired, audited as
     * certificate.expire exactly as the expiry job records it.
     *
     * @param list<array<string, mixed>> $rows locked rows (id, tenancy_id)
     * @return int number of certificates expired
     */
    private function expireRows(array $rows): int
    {
        $count = 0;
        foreach ($rows as $certificate) {
            if ($this->certificates->markExpired((string) $certificate['id']) !== 1) {
                continue;
            }
            $count++;
            $this->audit->record(
                'certificate.expire',
                'certificate',
                (string) $certificate['id'],
                context: ['tenancy_id' => (string) $certificate['tenancy_id']],
            );
        }

        return $count;
    }

    /**
     * Revoke locked, valid and unexpired certificates, one audit entry each.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, scalar|null> $context audit context (reason code first); each row's tenancy id is added
     * @param int|null $chainReason the ReasonCodes::CERTIFICATE_* code of the chain revocation to queue, or null
     *                              when the chain derives the revocation itself (a tenancy's end, C11)
     * @return int number of certificates revoked
     */
    private function revokeRows(array $rows, string $reason, ?string $revokedBy, array $context, ?int $chainReason): int
    {
        foreach ($rows as $certificate) {
            $this->certificates->revoke((string) $certificate['id'], $revokedBy, $reason);
            $this->audit->record(
                'certificate.revoke',
                'certificate',
                (string) $certificate['id'],
                context: $context + ['tenancy_id' => (string) $certificate['tenancy_id']],
            );
            if ($chainReason !== null) {
                $this->chain->revoked((string) $certificate['id'], $chainReason, null);
            }
        }

        return count($rows);
    }

    private function joinAddress(mixed $unitLabel, string $addressEncrypted): string
    {
        $unit = is_string($unitLabel) && $unitLabel !== '' ? $unitLabel . ', ' : '';

        return $unit . $this->crypto->decrypt($addressEncrypted);
    }

    /**
     * @return array{0: string, 1: bool} [expires_at, whether the tenancy end date set it]
     */
    private function expiryFor(\DateTimeImmutable $issuedAt, mixed $tenancyEndDate): array
    {
        $cap = $issuedAt->modify('+' . $this->settings->int('certificate_validity_days') . ' days');
        if (is_string($tenancyEndDate) && $tenancyEndDate !== '') {
            $tenancyEnd = new \DateTimeImmutable($tenancyEndDate . ' 23:59:59');
            if ($tenancyEnd < $cap) {
                return [$tenancyEnd->format('Y-m-d H:i:s'), true];
            }
        }

        return [$cap->format('Y-m-d H:i:s'), false];
    }

    /**
     * Return the stored PDF path, regenerating the file when it is missing or tampered with.
     *
     * @param array<string, mixed> $certificate detailed row
     */
    private function ensurePdf(array $certificate): string
    {
        $relative = $certificate['pdf_path'] ?? null;
        $reason = 'not_generated';
        if (is_string($relative) && $relative !== '') {
            if ($this->storage->exists($relative)) {
                if (hash_equals((string) $certificate['pdf_sha256'], (string) hash_file('sha256', $this->storage->path($relative)))) {
                    return $relative;
                }
                $reason = 'checksum_mismatch';
            } else {
                $reason = 'file_missing';
            }
        }
        $relative = $this->writePdf($certificate, $this->crypto->decrypt((string) $certificate['token_encrypted']));
        $this->audit->record('certificate.pdf_regenerated', 'certificate', (string) $certificate['id'], context: ['reason' => $reason]);

        return $relative;
    }

    /**
     * Render and store the PDF from the certified (frozen) values; returns its storage-relative path.
     *
     * @param array<string, mixed> $certificate detailed row
     */
    private function writePdf(array $certificate, string $token): string
    {
        $details = $this->certifiedDetails($certificate);
        $bytes = $this->pdf->render([
            'reference' => (string) $certificate['reference'],
            'holder_name' => $details['holder_name'],
            'disclose_address' => $details['disclose_address'],
            'address' => $details['address'],
            'city' => $details['city'],
            'issued_at' => (string) $certificate['issued_at'],
            'expires_at' => (string) $certificate['expires_at'],
            'verify_url' => $this->verifyUrl($token),
        ]);
        $relative = sprintf('certificates/%s/%s.pdf', substr((string) $certificate['issued_at'], 0, 4), $certificate['reference']);
        $this->storage->put($relative, $bytes);
        $this->certificates->setPdf((string) $certificate['id'], $relative, hash('sha256', $bytes));

        return $relative;
    }
}
