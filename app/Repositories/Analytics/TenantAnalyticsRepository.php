<?php

declare(strict_types=1);

namespace App\Repositories\Analytics;

use App\Core\Database;

/**
 * Read-only views of ONE tenant's own record for the tenant workspace home (POTVMS.md §5.4:
 * "tenant can view their own profile, tenancy history, certificates and ratings").
 *
 * Scope: every query is bound to a single tenant profile id, which the calling service resolves
 * from the signed-in user (TenancyGuard::tenantProfileId), never from input. Nothing here reads
 * another person's data, and nothing tells the tenant who checked their certificates: POTVMS.md
 * gives tenants no view of institutional verifications.
 *
 * Encrypted columns are returned as stored; the service decrypts only what the screen shows.
 */
final class TenantAnalyticsRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The tenant's certificate that is valid right now (stored valid and not past its expiry);
     * the one that runs longest when there are several. What it certifies comes only from its
     * frozen certified_* columns (migration 132). The encrypted verify token comes with it, so the
     * service can draw the certificate's own QR code; it never leaves the service.
     *
     * @return array<string, mixed>|null
     */
    public function currentCertificate(string $tenantProfileId): ?array
    {
        return $this->db->fetchOne(
            'SELECT c.id, c.reference, c.issued_at, c.expires_at, c.disclose_address, c.token_encrypted,
                    c.certified_address_encrypted, c.certified_city, c.certified_unit_label, c.holder_name_encrypted,
                    t.reference AS tenancy_reference, i.name AS landlord_institution_name
               FROM certificates c
               JOIN tenancies t ON t.id = c.tenancy_id
               JOIN institutions i ON i.id = t.landlord_institution_id
              WHERE c.tenant_profile_id = ? AND c.status = \'valid\' AND c.expires_at > NOW()
              ORDER BY c.expires_at DESC, c.reference
              LIMIT 1',
            [$tenantProfileId],
        );
    }

    /**
     * Number of the tenant's certificates by the status the outside world sees now (a stored
     * 'valid' certificate past its expiry counts as expired).
     *
     * @return array{valid: int, expired: int, revoked: int}
     */
    public function certificateCounts(string $tenantProfileId): array
    {
        $row = $this->db->fetchOne(
            'SELECT COALESCE(SUM(status = \'valid\' AND expires_at > NOW()), 0) AS valid_n,
                    COALESCE(SUM(status = \'expired\' OR (status = \'valid\' AND expires_at <= NOW())), 0) AS expired_n,
                    COALESCE(SUM(status = \'revoked\'), 0) AS revoked_n
               FROM certificates WHERE tenant_profile_id = ?',
            [$tenantProfileId],
        ) ?? [];

        return [
            'valid' => (int) ($row['valid_n'] ?? 0),
            'expired' => (int) ($row['expired_n'] ?? 0),
            'revoked' => (int) ($row['revoked_n'] ?? 0),
        ];
    }

    /**
     * The tenant's newest certificate request that is still open (requested, under review or
     * waiting for the tenant's answer).
     *
     * @return array{id: string, reference: string, status: string, created_at: string}|null
     */
    public function openRequest(string $tenantProfileId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT id, reference, status, created_at FROM verification_requests
              WHERE tenant_profile_id = ? AND status IN (\'requested\', \'under_review\', \'more_info_requested\')
              ORDER BY created_at DESC, reference
              LIMIT 1',
            [$tenantProfileId],
        );

        return $row === null ? null : [
            'id' => (string) $row['id'],
            'reference' => (string) $row['reference'],
            'status' => (string) $row['status'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * Where the tenant has lived: every tenancy the tenant confirmed (current, upcoming, ended or
     * terminated), oldest first, with the property's endorsement status (a certificate needs an
     * endorsed property). Invitations and declined tenancies are not places lived.
     *
     * @return list<array<string, mixed>>
     */
    public function residenceHistory(string $tenantProfileId): array
    {
        return $this->db->fetchAll(
            'SELECT t.id, t.reference, t.status, t.start_date, t.end_date, t.moved_out_on, t.confirmed_at,
                    (t.start_date > CURDATE()) AS upcoming,
                    p.stand_number, p.city, p.locality, p.endorsement_status, un.label AS unit_label,
                    i.name AS landlord_institution_name
               FROM tenancies t
               JOIN properties p ON p.id = t.property_id
               LEFT JOIN units un ON un.id = t.unit_id
               JOIN institutions i ON i.id = t.landlord_institution_id
              WHERE t.tenant_profile_id = ?
                AND t.confirmed_at IS NOT NULL
                AND t.status IN (\'active\', \'disputed\', \'ended\', \'terminated\')
              ORDER BY t.start_date, t.reference',
            [$tenantProfileId],
        );
    }

    /**
     * Identity review state of the profile: when it was checked, and the note of the last review
     * that sent it back (the tenant already sees this note on their profile).
     *
     * @return array{identity_checked_at: string|null, identity_review_note: string|null, identity_reviewed_at: string|null}
     */
    public function identityReview(string $tenantProfileId): array
    {
        $row = $this->db->fetchOne(
            'SELECT identity_checked_at, identity_review_note, identity_reviewed_at FROM tenant_profiles WHERE id = ?',
            [$tenantProfileId],
        ) ?? [];

        return [
            'identity_checked_at' => isset($row['identity_checked_at']) ? (string) $row['identity_checked_at'] : null,
            'identity_review_note' => isset($row['identity_review_note']) ? (string) $row['identity_review_note'] : null,
            'identity_reviewed_at' => isset($row['identity_reviewed_at']) ? (string) $row['identity_reviewed_at'] : null,
        ];
    }

    /**
     * The profile's trust tier (pending, identity_checked, tenancy_confirmed, biometric_verified).
     */
    public function trustTier(string $tenantProfileId): ?string
    {
        $tier = $this->db->fetchValue('SELECT trust_tier FROM tenant_profiles WHERE id = ?', [$tenantProfileId]);

        return $tier === null ? null : (string) $tier;
    }

    /**
     * Number of identity documents (national ID or passport copies) attached to the profile.
     */
    public function identityDocumentCount(string $tenantProfileId): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM documents
              WHERE owner_type = \'tenant_profile\' AND owner_id = ? AND document_type IN (\'national_id\', \'passport\')',
            [$tenantProfileId],
        );
    }

    /**
     * The tenant's investigative-access notices that have been SENT (§5.9: scheduled and
     * deferred notices do not exist for the tenant yet): how many, how many unread, and the
     * newest one's institution and date.
     *
     * @return array{sent: int, unread: int, latest: array{id: string, institution_name: string, sent_at: string, read: bool}|null}
     */
    public function noticeSummary(string $tenantProfileId): array
    {
        $counts = $this->db->fetchOne(
            'SELECT COUNT(*) AS sent_n, COALESCE(SUM(read_at IS NULL), 0) AS unread_n
               FROM investigative_access_notices
              WHERE tenant_profile_id = ? AND status = \'sent\'',
            [$tenantProfileId],
        ) ?? [];
        $latest = $this->db->fetchOne(
            'SELECT n.id, n.sent_at, n.read_at, i.name AS institution_name
               FROM investigative_access_notices n
               JOIN investigative_access_requests r ON r.id = n.request_id
               JOIN institutions i ON i.id = r.institution_id
              WHERE n.tenant_profile_id = ? AND n.status = \'sent\'
              ORDER BY n.sent_at DESC, n.id
              LIMIT 1',
            [$tenantProfileId],
        );

        return [
            'sent' => (int) ($counts['sent_n'] ?? 0),
            'unread' => (int) ($counts['unread_n'] ?? 0),
            'latest' => $latest === null ? null : [
                'id' => (string) $latest['id'],
                'institution_name' => (string) $latest['institution_name'],
                'sent_at' => (string) $latest['sent_at'],
                'read' => $latest['read_at'] !== null,
            ],
        ];
    }
}
