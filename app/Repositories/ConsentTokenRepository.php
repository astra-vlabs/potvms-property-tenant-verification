<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * consent_tokens: short-lived codes a tenant gives a Level 2 institution so it can confirm
 * current residence (§4.3, §5.7). Only the HMAC of a code is ever stored.
 */
final class ConsentTokenRepository
{
    /** active | used | expired | revoked, computed against database time. */
    private const STATE = 'CASE WHEN ct.revoked_at IS NOT NULL THEN \'revoked\'
            WHEN ct.used_count >= ct.max_uses THEN \'used\'
            WHEN ct.expires_at <= NOW() THEN \'expired\'
            ELSE \'active\' END';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function insert(array $row): void
    {
        $this->db->insert('consent_tokens', $row);
    }

    /**
     * Consent with its holder's user id and computed state.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT ct.*, ' . self::STATE . ' AS state, tp.user_id AS tenant_user_id
               FROM consent_tokens ct JOIN tenant_profiles tp ON tp.id = ct.tenant_profile_id
              WHERE ct.id = ?',
            [$id],
        );
    }

    /**
     * Locking lookup by code hash, with its computed state.
     *
     * @return array<string, mixed>|null
     */
    public function findByHashForUpdate(string $tokenHash): ?array
    {
        return $this->db->fetchOne(
            'SELECT ct.*, ' . self::STATE . ' AS state FROM consent_tokens ct WHERE ct.token_hash = ? FOR UPDATE',
            [$tokenHash],
        );
    }

    /**
     * Consents issued for a certificate, newest first (never the code itself).
     *
     * @return list<array<string, mixed>>
     */
    public function forCertificate(string $certificateId): array
    {
        return $this->db->fetchAll(
            'SELECT ct.id, ct.scope, ct.expires_at, ct.max_uses, ct.used_count, ct.revoked_at, ct.created_at,
                    ' . self::STATE . ' AS state, i.name AS institution_name
               FROM consent_tokens ct LEFT JOIN institutions i ON i.id = ct.institution_id
              WHERE ct.certificate_id = ?
              ORDER BY ct.created_at DESC',
            [$certificateId],
        );
    }

    /**
     * Use one of the code's uses, only if it is still active (race-safe).
     *
     * @return bool true when the use was recorded
     */
    public function consume(string $id): bool
    {
        return $this->db->run(
            'UPDATE consent_tokens SET used_count = used_count + 1
              WHERE id = ? AND revoked_at IS NULL AND used_count < max_uses AND expires_at > NOW()',
            [$id],
        )->rowCount() === 1;
    }

    /**
     * Revoke an unused, unexpired code.
     *
     * @return bool true when the code was revoked
     */
    public function revoke(string $id): bool
    {
        return $this->db->run(
            'UPDATE consent_tokens SET revoked_at = NOW()
              WHERE id = ? AND revoked_at IS NULL AND used_count < max_uses AND expires_at > NOW()',
            [$id],
        )->rowCount() === 1;
    }

    /**
     * Active Level 2 (confirmation) institutions a tenant may bind a consent code to.
     *
     * @return list<array{id: string, name: string}>
     */
    public function confirmationInstitutions(): array
    {
        /** @var list<array{id: string, name: string}> */
        return $this->db->fetchAll(
            'SELECT id, name FROM institutions WHERE access_level = ? AND status = ? ORDER BY name',
            ['confirmation', 'active'],
        );
    }
}
