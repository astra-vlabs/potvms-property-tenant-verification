<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * SQL for key rotation (bin/rotate-keys.php, App\Services\KeyRotationService).
 *
 * Tables and columns are discovered from information_schema of the connected database, so a
 * column added by a later migration is covered without code changes. Identifiers can't be
 * bound as parameters, so every one is checked against a strict pattern and backtick-quoted
 * before it goes into SQL; every value is still a bound parameter.
 *
 * Reads are plain (non-locking) SELECTs and every write targets rows by primary key, so a
 * rotation only locks the rows it rewrites. Run it with the web server and cron stopped
 * (docs/backup-restore.md §4.1).
 */
final class KeyRotationRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Every column named *_encrypted in the base tables of the current schema.
     *
     * @return array<string, list<string>> table => columns, both sorted by name
     */
    public function encryptedColumns(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name
               FROM information_schema.COLUMNS c
               JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
              WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = \'BASE TABLE\'
                AND c.COLUMN_NAME LIKE \'%\\_encrypted\'
              ORDER BY c.TABLE_NAME, c.COLUMN_NAME',
        );
        $columns = [];
        foreach ($rows as $row) {
            $columns[(string) $row['table_name']][] = (string) $row['column_name'];
        }

        return $columns;
    }

    /**
     * Name of a table's primary key column, or null when it has none or a composite one.
     */
    public function primaryKey(string $table): ?string
    {
        $rows = $this->db->fetchAll(
            'SELECT COLUMN_NAME AS column_name FROM information_schema.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = \'PRIMARY\'',
            [$table],
        );

        return count($rows) === 1 ? (string) $rows[0]['column_name'] : null;
    }

    /**
     * Columns of a table that change by themselves on UPDATE (ON UPDATE CURRENT_TIMESTAMP).
     * A rotation re-assigns them to themselves, so re-encrypting a row doesn't make it look
     * edited.
     *
     * @return list<string>
     */
    public function autoUpdatedColumns(string $table): array
    {
        $rows = $this->db->fetchAll(
            'SELECT COLUMN_NAME AS column_name FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND LOWER(EXTRA) LIKE \'%on update%\'',
            [$table],
        );

        return array_map(static fn (array $r): string => (string) $r['column_name'], $rows);
    }

    /**
     * Whether a base table exists in the current schema.
     */
    public function tableExists(string $table): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND TABLE_TYPE = \'BASE TABLE\'',
            [$table],
        ) !== null;
    }

    /**
     * Next batch of rows (primary key above $after) with the given columns, in key order.
     * Only rows where at least one of $notNull is set are returned.
     *
     * @param list<string> $columns columns to read besides the key
     * @param list<string> $notNull
     * @return list<array<string, mixed>> each row has the key under "pk"
     */
    public function batch(string $table, string $primaryKey, array $columns, array $notNull, string $after, int $limit): array
    {
        $select = implode(', ', array_map([self::class, 'quote'], $columns));
        $where = implode(' OR ', array_map(static fn (string $c): string => self::quote($c) . ' IS NOT NULL', $notNull));
        $sql = sprintf(
            'SELECT %1$s AS pk, %2$s FROM %3$s WHERE %1$s > ? AND (%4$s) ORDER BY %1$s LIMIT ?',
            self::quote($primaryKey),
            $select,
            self::quote($table),
            $where,
        );

        return $this->db->fetchAll($sql, [$after, $limit]);
    }

    /**
     * Rewrite some columns of one row, keeping its ON UPDATE timestamps as they were.
     *
     * @param array<string, string> $changes column => new value
     * @param list<string> $keep auto-updated columns to leave unchanged
     */
    public function updateRow(string $table, string $primaryKey, string $id, array $changes, array $keep): void
    {
        $sets = [];
        foreach (array_keys($changes) as $column) {
            $sets[] = self::quote($column) . ' = ?';
        }
        foreach ($keep as $column) {
            $sets[] = sprintf('%1$s = %1$s', self::quote($column));
        }
        $sql = sprintf('UPDATE %s SET %s WHERE %s = ?', self::quote($table), implode(', ', $sets), self::quote($primaryKey));
        $this->db->run($sql, [...array_values($changes), $id]);
    }

    /**
     * How many values of a column are NOT stored with the given prefix (e.g. "v2:<kid>:").
     */
    public function countWithoutPrefix(string $table, string $column, string $prefix): int
    {
        $sql = sprintf(
            'SELECT COUNT(*) FROM %1$s WHERE %2$s IS NOT NULL AND LEFT(%2$s, ?) <> ?',
            self::quote($table),
            self::quote($column),
        );

        return (int) $this->db->fetchValue($sql, [strlen($prefix), $prefix]);
    }

    /**
     * Keys of rows that have a lookup hash but no encrypted source to recompute it from
     * (written before the encrypted copy existed).
     *
     * @param list<string> $hashColumns
     * @return list<string>
     */
    public function rowsWithHashButNoSource(string $table, string $primaryKey, string $source, array $hashColumns): array
    {
        $anyHash = implode(' OR ', array_map(static fn (string $c): string => self::quote($c) . ' IS NOT NULL', $hashColumns));
        $sql = sprintf(
            'SELECT %1$s AS pk FROM %2$s WHERE %3$s IS NULL AND (%4$s) ORDER BY %1$s',
            self::quote($primaryKey),
            self::quote($table),
            self::quote($source),
            $anyHash,
        );

        return array_map(static fn (array $r): string => (string) $r['pk'], $this->db->fetchAll($sql));
    }

    /**
     * Keys of rows whose lookup hash is set but cannot be recomputed from the source column its
     * discriminator selects: the discriminator names no known source, or that source is NULL.
     *
     * @param array<string, string> $sourceByValue discriminator value => encrypted source column
     * @return list<string>
     */
    public function rowsWithHashButNoSelectedSource(
        string $table,
        string $primaryKey,
        string $hashColumn,
        string $discriminator,
        array $sourceByValue,
    ): array {
        $usable = [];
        $params = [];
        foreach ($sourceByValue as $value => $source) {
            $usable[] = sprintf('(%s = ? AND %s IS NOT NULL)', self::quote($discriminator), self::quote($source));
            $params[] = (string) $value;
        }
        $sql = sprintf(
            'SELECT %1$s AS pk FROM %2$s WHERE %3$s IS NOT NULL AND NOT COALESCE(%4$s, 0) ORDER BY %1$s',
            self::quote($primaryKey),
            self::quote($table),
            self::quote($hashColumn),
            $usable === [] ? '0' : implode(' OR ', $usable),
        );

        return array_map(static fn (array $r): string => (string) $r['pk'], $this->db->fetchAll($sql, $params));
    }

    /**
     * Re-copy a hash column from the row its foreign key points at (a copy kept for a unique key,
     * e.g. household_active_identities.identity_hash from household_members.identity_hash).
     *
     * @return int rows whose copy changed
     */
    public function copyHash(string $table, string $hashColumn, string $foreignKey, string $sourceTable, string $sourceColumn): int
    {
        $sql = sprintf(
            'UPDATE %1$s t JOIN %2$s s ON s.`id` = t.%3$s SET t.%4$s = s.%5$s WHERE t.%4$s <> s.%5$s',
            self::quote($table),
            self::quote($sourceTable),
            self::quote($foreignKey),
            self::quote($hashColumn),
            self::quote($sourceColumn),
        );

        return $this->db->run($sql)->rowCount();
    }

    /**
     * Number of rows in a table (a dry run's count of copied hashes).
     */
    public function countRows(string $table): int
    {
        return (int) $this->db->fetchValue(sprintf('SELECT COUNT(*) FROM %s', self::quote($table)));
    }

    /**
     * Keys of rows where every one of the given columns is set.
     *
     * @param list<string> $columns
     * @return list<string>
     */
    public function rowsWithAllOf(string $table, string $primaryKey, array $columns): array
    {
        $all = implode(' AND ', array_map(static fn (string $c): string => self::quote($c) . ' IS NOT NULL', $columns));
        $sql = sprintf('SELECT %1$s AS pk FROM %2$s WHERE %3$s ORDER BY %1$s', self::quote($primaryKey), self::quote($table), $all);

        return array_map(static fn (array $r): string => (string) $r['pk'], $this->db->fetchAll($sql));
    }

    /**
     * Unused password reset links that have not expired yet.
     *
     * @return list<string>
     */
    public function openPasswordResetIds(): array
    {
        return $this->ids('SELECT id FROM password_resets WHERE used_at IS NULL AND expires_at > NOW() ORDER BY id');
    }

    /**
     * Close reset links (the convention PasswordResetRepository::closeOutstanding uses).
     *
     * @param list<string> $ids
     */
    public function closePasswordResets(array $ids): int
    {
        return $this->updateIds('UPDATE password_resets SET used_at = NOW() WHERE used_at IS NULL AND id IN (%s)', $ids);
    }

    /**
     * Unused email verification links that have not expired yet.
     *
     * @return list<string>
     */
    public function openEmailVerificationIds(): array
    {
        return $this->ids('SELECT id FROM email_verifications WHERE used_at IS NULL AND expires_at > NOW() ORDER BY id');
    }

    /**
     * Expire verification links (not "used": nobody followed them, a new link is needed).
     *
     * @param list<string> $ids
     */
    public function expireEmailVerifications(array $ids): int
    {
        return $this->updateIds('UPDATE email_verifications SET expires_at = NOW() WHERE used_at IS NULL AND id IN (%s)', $ids);
    }

    /**
     * Consent codes that could still be used (not revoked, uses left, not expired).
     *
     * @return list<string>
     */
    public function activeConsentTokenIds(): array
    {
        return $this->ids(
            'SELECT id FROM consent_tokens WHERE revoked_at IS NULL AND used_count < max_uses AND expires_at > NOW() ORDER BY id',
        );
    }

    /**
     * Revoke consent codes.
     *
     * @param list<string> $ids
     */
    public function revokeConsentTokens(array $ids): int
    {
        return $this->updateIds('UPDATE consent_tokens SET revoked_at = NOW() WHERE revoked_at IS NULL AND id IN (%s)', $ids);
    }

    /**
     * Every rate-limit counter row.
     *
     * @return list<string>
     */
    public function loginAttemptIds(): array
    {
        return $this->ids('SELECT id FROM login_attempts ORDER BY id');
    }

    /**
     * Delete rate-limit counter rows.
     *
     * @param list<string> $ids
     */
    public function deleteLoginAttempts(array $ids): int
    {
        return $this->updateIds('DELETE FROM login_attempts WHERE id IN (%s)', $ids);
    }

    /**
     * @return list<string>
     */
    private function ids(string $sql): array
    {
        return array_map(static fn (array $r): string => (string) $r['id'], $this->db->fetchAll($sql));
    }

    /**
     * Run an UPDATE/DELETE whose "%s" is an IN list, in chunks of 500 ids.
     *
     * @param list<string> $ids
     */
    private function updateIds(string $sqlWithInList, array $ids): int
    {
        $affected = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $affected += $this->db->run(sprintf($sqlWithInList, Database::placeholders($chunk)), $chunk)->rowCount();
        }

        return $affected;
    }

    /**
     * Backtick-quote an identifier that came from information_schema or code, after checking it.
     */
    private static function quote(string $identifier): string
    {
        if (!preg_match('/^[a-z_][a-z0-9_]{0,63}$/', $identifier)) {
            throw new \InvalidArgumentException('Invalid SQL identifier: ' . $identifier);
        }

        return '`' . $identifier . '`';
    }
}
