<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * certificates (and related verification tables). Owned by the Certificates module.
 *
 * Every read that feeds a screen exposes `live_status`: a certificate stored as 'valid' whose
 * expires_at has passed is reported as 'expired' immediately, before the expiry job has run.
 * No method here (or anywhere) sets status back to 'valid'; migration 131 also blocks it in SQL.
 */
final class CertificateRepository
{
    /** Status as the outside world must see it right now. */
    private const LIVE_STATUS = 'CASE WHEN c.status = \'valid\' AND c.expires_at <= NOW() THEN \'expired\' ELSE c.status END';

    /**
     * Certificate joined with its tenancy, holder and request (encrypted columns as stored).
     * What the certificate certifies (address, city, unit, holder name) comes only from its own
     * certified_* / holder_name_encrypted columns, frozen at issue (migration 132): the live
     * property and profile columns are deliberately not selected, so no screen can show them
     * as certified.
     */
    private const DETAIL_SELECT = 'SELECT c.*, ' . self::LIVE_STATUS . ' AS live_status,
            t.reference AS tenancy_reference, t.status AS tenancy_status, t.start_date AS tenancy_start_date,
            t.end_date AS tenancy_end_date, (t.start_date > CURDATE()) AS tenancy_not_started,
            tp.user_id AS tenant_user_id, tp.tvms_reference, tp.national_id_hash AS tenant_national_id_hash,
            vr.reference AS request_reference
       FROM certificates c
       JOIN tenancies t ON t.id = c.tenancy_id
       JOIN tenant_profiles tp ON tp.id = c.tenant_profile_id
       JOIN verification_requests vr ON vr.id = c.verification_request_id';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM certificates WHERE id = ?', [$id]);
    }

    /**
     * Valid, unexpired certificates issued on a tenancy, locked for revocation. A certificate
     * stored as 'valid' whose expiry has passed is not included: it is expired, not revoked
     * (see dueForExpiryOnTenancyForUpdate).
     *
     * @return list<array<string, mixed>>
     */
    public function validForTenancyForUpdate(string $tenancyId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM certificates WHERE tenancy_id = ? AND status = ? AND expires_at > NOW() FOR UPDATE',
            [$tenancyId, 'valid'],
        );
    }

    /**
     * Valid, unexpired certificates on any tenancy of a property, locked for revocation.
     *
     * @return list<array<string, mixed>>
     */
    public function validForPropertyForUpdate(string $propertyId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM certificates
              WHERE status = ? AND expires_at > NOW()
                AND tenancy_id IN (SELECT id FROM tenancies WHERE property_id = ?)
              ORDER BY issued_at
                FOR UPDATE',
            ['valid', $propertyId],
        );
    }

    /**
     * Certificates of a tenancy still stored as 'valid' although their expiry has passed
     * (the expiry job has not run yet), locked so they can be marked expired first.
     *
     * @return list<array<string, mixed>>
     */
    public function dueForExpiryOnTenancyForUpdate(string $tenancyId): array
    {
        return $this->db->fetchAll(
            'SELECT id, reference, tenancy_id FROM certificates
              WHERE tenancy_id = ? AND status = ? AND expires_at <= NOW() FOR UPDATE',
            [$tenancyId, 'valid'],
        );
    }

    /**
     * As dueForExpiryOnTenancyForUpdate, for every tenancy of a property.
     *
     * @return list<array<string, mixed>>
     */
    public function dueForExpiryOnPropertyForUpdate(string $propertyId): array
    {
        return $this->db->fetchAll(
            'SELECT id, reference, tenancy_id FROM certificates
              WHERE status = ? AND expires_at <= NOW()
                AND tenancy_id IN (SELECT id FROM tenancies WHERE property_id = ?)
                FOR UPDATE',
            ['valid', $propertyId],
        );
    }

    /**
     * Revoke a valid certificate. A revoked certificate can never become valid again.
     */
    public function revoke(string $id, ?string $revokedBy, string $reason): void
    {
        $this->db->run(
            'UPDATE certificates SET status = ?, revoked_at = NOW(), revoked_by = ?, revoked_reason = ?
              WHERE id = ? AND status = ?',
            ['revoked', $revokedBy, mb_substr($reason, 0, 255), $id, 'valid'],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('certificates', $row);
    }

    /**
     * Certificate with tenancy, property and holder details, plus live_status.
     *
     * @return array<string, mixed>|null
     */
    public function findDetailed(string $id): ?array
    {
        return $this->db->fetchOne(self::DETAIL_SELECT . ' WHERE c.id = ?', [$id]);
    }

    /**
     * Locking read of the bare row (admin revocation).
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT c.*, ' . self::LIVE_STATUS . ' AS live_status FROM certificates c WHERE c.id = ? FOR UPDATE',
            [$id],
        );
    }

    /**
     * Look up by the human certificate reference (institutional verification).
     *
     * @return array<string, mixed>|null
     */
    public function findDetailedByReference(string $reference): ?array
    {
        return $this->db->fetchOne(self::DETAIL_SELECT . ' WHERE c.reference = ?', [strtoupper(trim($reference))]);
    }

    /**
     * Look up by the HMAC of the QR/verify token (the token itself is never searched).
     *
     * @return array<string, mixed>|null
     */
    public function findDetailedByTokenHash(string $tokenHash): ?array
    {
        return $this->db->fetchOne(self::DETAIL_SELECT . ' WHERE c.token_hash = ?', [$tokenHash]);
    }

    /**
     * The public verify page's view of a certificate: status and dates only, never the holder.
     *
     * @return array{id: string, reference: string, issued_at: string, expires_at: string, live_status: string}|null
     */
    public function findPublicByTokenHash(string $tokenHash): ?array
    {
        /** @var array{id: string, reference: string, issued_at: string, expires_at: string, live_status: string}|null */
        return $this->db->fetchOne(
            'SELECT c.id, c.reference, c.issued_at, c.expires_at, ' . self::LIVE_STATUS . ' AS live_status
               FROM certificates c WHERE c.token_hash = ?',
            [$tokenHash],
        );
    }

    /**
     * A tenant's certificates, newest first (city and unit as certified at issue).
     *
     * @return list<array<string, mixed>>
     */
    public function forTenantProfile(string $tenantProfileId): array
    {
        return $this->db->fetchAll(
            'SELECT c.id, c.reference, c.issued_at, c.expires_at, c.status, c.revoked_at, c.disclose_address,
                    ' . self::LIVE_STATUS . ' AS live_status,
                    t.reference AS tenancy_reference, p.stand_number, c.certified_city AS city, c.certified_unit_label AS unit_label
               FROM certificates c
               JOIN tenancies t ON t.id = c.tenancy_id
               JOIN properties p ON p.id = t.property_id
              WHERE c.tenant_profile_id = ?
              ORDER BY c.issued_at DESC',
            [$tenantProfileId],
        );
    }

    /**
     * One page of every certificate on the platform (platform administrator), newest first.
     * Only references, statuses and dates: no name, address or other personal data.
     *
     * @param string|null $liveStatus valid | expired | revoked (as the outside world sees it now), or null for all
     * @param string|null $term part of the certificate, tenancy or holder (TVMS) reference
     * @return list<array<string, mixed>>
     */
    public function adminList(?string $liveStatus, ?string $term, int $limit, int $offset): array
    {
        [$where, $params] = $this->adminWhere($liveStatus, $term);
        $params[] = $limit;
        $params[] = $offset;

        return $this->db->fetchAll(
            'SELECT c.id, c.reference, c.verification_request_id, c.issued_at, c.expires_at, c.revoked_at,
                    ' . self::LIVE_STATUS . ' AS live_status,
                    t.reference AS tenancy_reference, tp.tvms_reference
               FROM certificates c
               JOIN tenancies t ON t.id = c.tenancy_id
               JOIN tenant_profiles tp ON tp.id = c.tenant_profile_id
               ' . $where . '
              ORDER BY c.issued_at DESC, c.reference DESC
              LIMIT ? OFFSET ?',
            $params,
        );
    }

    /**
     * Total for adminList() with the same filters.
     */
    public function adminCount(?string $liveStatus, ?string $term): int
    {
        [$where, $params] = $this->adminWhere($liveStatus, $term);

        return (int) $this->db->fetchValue(
            'SELECT COUNT(*)
               FROM certificates c
               JOIN tenancies t ON t.id = c.tenancy_id
               JOIN tenant_profiles tp ON tp.id = c.tenant_profile_id
               ' . $where,
            $params,
        );
    }

    /**
     * The certificate issued for a verification request, if any.
     *
     * @return array<string, mixed>|null
     */
    public function findByRequest(string $verificationRequestId): ?array
    {
        return $this->db->fetchOne(
            'SELECT c.*, ' . self::LIVE_STATUS . ' AS live_status FROM certificates c WHERE c.verification_request_id = ?',
            [$verificationRequestId],
        );
    }

    /**
     * Record where the generated PDF is stored and its SHA-256 (tamper check on download).
     */
    public function setPdf(string $id, string $relativePath, string $sha256): void
    {
        $this->db->run('UPDATE certificates SET pdf_path = ?, pdf_sha256 = ? WHERE id = ?', [$relativePath, $sha256, $id]);
    }

    /**
     * Valid certificates whose expiry time has passed, locked for the expiry job.
     *
     * @return list<array<string, mixed>>
     */
    public function dueForExpiryForUpdate(): array
    {
        return $this->db->fetchAll(
            'SELECT id, reference, tenancy_id FROM certificates WHERE status = ? AND expires_at <= NOW() FOR UPDATE',
            ['valid'],
        );
    }

    /**
     * valid → expired. Returns 1 when the row changed (never touches revoked/expired rows).
     */
    public function markExpired(string $id): int
    {
        return $this->db->run(
            'UPDATE certificates SET status = ? WHERE id = ? AND status = ? AND expires_at <= NOW()',
            ['expired', $id, 'valid'],
        )->rowCount();
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function adminWhere(?string $liveStatus, ?string $term): array
    {
        $clauses = [];
        $params = [];
        if ($liveStatus !== null) {
            $clauses[] = '(' . self::LIVE_STATUS . ') = ?';
            $params[] = $liveStatus;
        }
        if ($term !== null) {
            $clauses[] = '(c.reference LIKE ? OR t.reference LIKE ? OR tp.tvms_reference LIKE ?)';
            $like = '%' . addcslashes(strtoupper(trim($term)), '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }

        return [$clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses), $params];
    }
}
