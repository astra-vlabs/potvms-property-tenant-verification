<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Repositories\KeyRotationRepository;

/**
 * Rotates the encryption key (APP_KEY) and/or the lookup-hash pepper (HASH_PEPPER) across
 * the whole database (FR12, POTVMS.md §5.15 "Encryption key backup and rotation procedure",
 * §12.1 "key rotation plan"). Driven by bin/rotate-keys.php; the runbook is
 * docs/backup-restore.md §4.1.
 *
 * rotate() does everything in ONE transaction, together with its security.key_rotation audit
 * entry, so a failure anywhere leaves the database exactly as it was:
 *   - rehashAll(): recompute every lookup hash that has an encrypted source (HASH_SOURCES, and
 *     SELECTED_HASH_SOURCES where a discriminator column picks the source per row, e.g. an
 *     identity-conflict claim or a household member's identity) with the new pepper and the
 *     Hasher kind it is searched with, then re-copy the hashes that are copies (COPIED_HASHES).
 *   - reEncryptAll(): decrypt every *_encrypted value of every table with the old keyring and
 *     encrypt it with the new key, then check no value is left under another key.
 *   - invalidateSecrets(): secrets stored only as a pepper hash can't be recomputed, so on a
 *     pepper rotation they are closed: unused password reset links (marked used, as a newer
 *     link would), unused email verification links (expired), usable consent codes (revoked)
 *     and the rate-limit counters (deleted).
 *
 * Deliberately NOT rewritten: audit_logs.query_digest and verification_records.query_digest.
 * Both are append-only records of what was searched; digests written before a pepper
 * rotation can no longer be compared with new ones (the audit entry names both pepper ids).
 *
 * A pepper rotation is refused while rows have a lookup hash but no encrypted source (written
 * before migration 010 added the encrypted copies), unless $allowLegacy: those hashes are then
 * reported and left unchanged, and never match a lookup again.
 *
 * This is system-level work with no web route and no AuthUser (like BackupService), so there
 * is no guard; the CLI is the access control. The Crypto and Hasher instances are arguments,
 * so tests run the whole rotation inside their rolled-back transaction.
 */
final class KeyRotationService
{
    /** Rows read per batch while walking a table by primary key. */
    public const BATCH_SIZE = 500;

    /**
     * Lookup hashes that can be recomputed: "table.encrypted_source" => [hash column => Hasher kind].
     * Where a source feeds two hash columns (a ZRP subject is a national ID OR a passport), the
     * one that is set decides the kind.
     */
    public const HASH_SOURCES = [
        'certificates.token_encrypted' => ['token_hash' => Hasher::KIND_TOKEN],
        // Household and individual proofs of residence (migrations 181, 196): the public verify token.
        'household_por.token_encrypted' => ['token_hash' => Hasher::KIND_TOKEN],
        'household_member_por.token_encrypted' => ['token_hash' => Hasher::KIND_TOKEN],
        'investigative_access_requests.docket_reference_encrypted' => ['docket_reference_hash' => Hasher::KIND_DOCKET],
        'investigative_access_subjects.subject_identifier_encrypted' => [
            'subject_national_id_hash' => Hasher::KIND_NATIONAL_ID,
            'subject_passport_hash' => Hasher::KIND_PASSPORT,
        ],
        'tenancies.invited_national_id_encrypted' => ['invited_national_id_hash' => Hasher::KIND_NATIONAL_ID],
        'tenant_profiles.national_id_encrypted' => ['national_id_hash' => Hasher::KIND_NATIONAL_ID],
        'tenant_profiles.passport_encrypted' => ['passport_hash' => Hasher::KIND_PASSPORT],
    ];

    /**
     * Lookup hashes whose encrypted source is chosen per row by a discriminator column:
     * "table.hash_column" => [discriminator column, [discriminator value => [source column, Hasher kind]]].
     * An identity-conflict claim (migration 011) keeps the claimed number in national_id_encrypted
     * or passport_encrypted, as claimed_identity_kind says; a profile may hold another number of
     * the other kind at the same time, so the claim cannot share HASH_SOURCES' "the set hash
     * decides" rule.
     */
    public const SELECTED_HASH_SOURCES = [
        'tenant_profiles.claimed_identity_hash' => ['claimed_identity_kind', [
            'national_id' => ['national_id_encrypted', Hasher::KIND_NATIONAL_ID],
            'passport' => ['passport_encrypted', Hasher::KIND_PASSPORT],
        ]],
        // Households (migration 181, TC45): a person's and a membership's identity number, of the kind its row names.
        'household_persons.id_hash' => ['id_type', [
            'national_id' => ['id_number_encrypted', Hasher::KIND_NATIONAL_ID],
            'passport' => ['id_number_encrypted', Hasher::KIND_PASSPORT],
            'birth_certificate' => ['id_number_encrypted', Hasher::KIND_BIRTH_CERTIFICATE],
        ]],
        'household_members.identity_hash' => ['identity_kind', [
            'national_id' => ['identity_number_encrypted', Hasher::KIND_NATIONAL_ID],
            'passport' => ['identity_number_encrypted', Hasher::KIND_PASSPORT],
            'birth_certificate' => ['identity_number_encrypted', Hasher::KIND_BIRTH_CERTIFICATE],
        ]],
    ];

    /**
     * Lookup hashes that are exact copies of a hash recomputed above, re-copied after it:
     * "table.hash_column" => [source table, foreign key column in "table", source hash column].
     * household_active_identities (the one-active-household-per-person guarantee, plan §1 A4) keys
     * each active membership by its identity hash, so it follows household_members.identity_hash.
     */
    public const COPIED_HASHES = [
        'household_active_identities.identity_hash' => ['household_members', 'member_id', 'identity_hash'],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly KeyRotationRepository $repository,
        private readonly Audit $audit,
    ) {
    }

    /**
     * Rotate the key, the pepper or both, in one transaction with its audit entry. With
     * $dryRun nothing is written (no audit entry either): every value is still decrypted and
     * every new hash computed, so the report shows what a real run would do and anything that
     * would make it fail.
     *
     * @param Crypto $oldKeyring the installed keyring (APP_KEY + APP_PREVIOUS_KEYS)
     * @param Crypto $newKeyring the new key (plus retired keys); same key id as $oldKeyring = key not rotated
     * @param Hasher $oldHasher the installed pepper
     * @param Hasher $newHasher the new pepper; same pepper id as $oldHasher = pepper not rotated
     * @return array{
     *     dry_run: bool, key_rotated: bool, pepper_rotated: bool,
     *     old_key_id: string, new_key_id: string, old_pepper_id: string, new_pepper_id: string,
     *     re_encrypted: array<string, int>, rehashed: array<string, int>, invalidated: array<string, int>,
     *     legacy: array<string, list<string>>, legacy_count: int, blocked_by_legacy: bool,
     *     undecryptable: array<string, list<string>>, seconds: float
     * }
     * @throws \InvalidArgumentException when neither the key nor the pepper changes
     * @throws \RuntimeException when refused (legacy hashes) or a value can't be decrypted (nothing is written)
     */
    public function rotate(
        Crypto $oldKeyring,
        Crypto $newKeyring,
        Hasher $oldHasher,
        Hasher $newHasher,
        bool $allowLegacy = false,
        bool $dryRun = false,
    ): array {
        $keyRotated = $oldKeyring->keyId() !== $newKeyring->keyId();
        $pepperRotated = $oldHasher->pepperId() !== $newHasher->pepperId();
        if (!$keyRotated && !$pepperRotated) {
            throw new \InvalidArgumentException('Nothing to rotate: the new key and pepper equal the installed ones.');
        }
        $started = microtime(true);

        $run = function () use ($oldKeyring, $newKeyring, $oldHasher, $newHasher, $keyRotated, $pepperRotated, $allowLegacy, $dryRun): array {
            $legacy = $pepperRotated ? $this->legacyHashes() : [];
            $legacyCount = array_sum(array_map('count', $legacy));
            $blocked = $legacyCount > 0 && !$allowLegacy;
            if ($blocked && !$dryRun) {
                throw new \RuntimeException('Pepper rotation refused: ' . $legacyCount . ' lookup hash(es) have no encrypted source to '
                    . 'recompute them from (' . self::describe($legacy) . ') and would never match again. '
                    . 'Re-run with --allow-legacy to accept that, or rotate only the key.');
            }

            [$rehashed, $failedSources] = $pepperRotated ? $this->rehashAll($oldKeyring, $newHasher, !$dryRun) : [[], []];
            [$reEncrypted, $failedValues] = $keyRotated ? $this->reEncryptAll($oldKeyring, $newKeyring, !$dryRun) : [[], []];
            $undecryptable = $failedValues;
            foreach ($failedSources as $column => $ids) {
                $undecryptable[$column] = array_values(array_unique([...($undecryptable[$column] ?? []), ...$ids]));
            }
            self::failIfUndecryptable($dryRun ? [] : $undecryptable);
            $invalidated = $pepperRotated ? $this->invalidateSecrets(!$dryRun) : [];

            $report = [
                'dry_run' => $dryRun,
                'key_rotated' => $keyRotated,
                'pepper_rotated' => $pepperRotated,
                'old_key_id' => $oldKeyring->keyId(),
                'new_key_id' => $newKeyring->keyId(),
                'old_pepper_id' => $oldHasher->pepperId(),
                'new_pepper_id' => $newHasher->pepperId(),
                're_encrypted' => $reEncrypted,
                'rehashed' => $rehashed,
                'invalidated' => $invalidated,
                'legacy' => $legacy,
                'legacy_count' => $legacyCount,
                'blocked_by_legacy' => $blocked,
                'undecryptable' => $undecryptable,
            ];
            if (!$dryRun) {
                $this->audit->record('security.key_rotation', 'keyring', $newKeyring->keyId(), context: [
                    'rotated' => array_keys(array_filter(['key' => $keyRotated, 'pepper' => $pepperRotated])),
                    'old_key_id' => $report['old_key_id'],
                    'new_key_id' => $report['new_key_id'],
                    'old_pepper_id' => $report['old_pepper_id'],
                    'new_pepper_id' => $report['new_pepper_id'],
                    're_encrypted' => $reEncrypted,
                    'rehashed' => $rehashed,
                    'invalidated' => $invalidated,
                    'legacy_hashes_left' => array_map('count', $legacy),
                ]);
            }

            return $report;
        };

        $report = $dryRun ? $run() : $this->db->transaction($run);
        $report['seconds'] = round(microtime(true) - $started, 2);

        return $report;
    }

    /**
     * Re-encrypt every *_encrypted column of every table in the current schema: decrypt with
     * $oldKeyring, encrypt with $newKeyring's current key. Values already under the new key
     * are left alone. With $write, the rows are updated in one transaction, which is rolled
     * back if any value can't be decrypted or any value is left under another key afterwards.
     *
     * @return array{0: array<string, int>, 1: array<string, list<string>>}
     *     [values re-encrypted per "table.column", undecryptable row ids per "table.column"]
     * @throws \RuntimeException when a table with encrypted columns has no single-column primary key
     */
    public function reEncryptAll(Crypto $oldKeyring, Crypto $newKeyring, bool $write = true): array
    {
        $work = function () use ($oldKeyring, $newKeyring, $write): array {
            $counts = [];
            $failed = [];
            foreach ($this->repository->encryptedColumns() as $table => $columns) {
                $primaryKey = $this->primaryKeyOf($table);
                $keep = $this->repository->autoUpdatedColumns($table);
                foreach ($columns as $column) {
                    $counts[$table . '.' . $column] = 0;
                }
                $after = '';
                do {
                    $rows = $this->repository->batch($table, $primaryKey, $columns, $columns, $after, self::BATCH_SIZE);
                    foreach ($rows as $row) {
                        $after = (string) $row['pk'];
                        $changes = [];
                        foreach ($columns as $column) {
                            $value = $row[$column];
                            if ($value === null || $newKeyring->isCurrent((string) $value)) {
                                continue;
                            }
                            try {
                                $changes[$column] = $newKeyring->encrypt($oldKeyring->decrypt((string) $value));
                            } catch (\RuntimeException) {
                                $failed[$table . '.' . $column][] = $after;
                            }
                        }
                        if ($changes !== [] && $write) {
                            $this->repository->updateRow($table, $primaryKey, $after, $changes, $keep);
                        }
                        foreach (array_keys($changes) as $column) {
                            $counts[$table . '.' . $column]++;
                        }
                    }
                } while (count($rows) === self::BATCH_SIZE);
            }
            if ($write) {
                self::failIfUndecryptable($failed);
                $this->assertAllUnder($newKeyring);
            }

            return [$counts, $failed];
        };

        return $write ? $this->db->transaction($work) : $work();
    }

    /**
     * Recompute every lookup hash in HASH_SOURCES from its decrypted source with $newHasher.
     * Rows whose hash has no source (see legacyHashes()) are left unchanged. With $write the
     * transaction is rolled back if any source can't be decrypted.
     *
     * @return array{0: array<string, int>, 1: array<string, list<string>>}
     *     [hashes recomputed per "table.hash_column", undecryptable row ids per "table.source_column"]
     */
    public function rehashAll(Crypto $keyring, Hasher $newHasher, bool $write = true): array
    {
        $work = function () use ($keyring, $newHasher, $write): array {
            $counts = [];
            $failed = [];
            foreach (self::HASH_SOURCES as $source => $hashes) {
                [$table, $sourceColumn] = explode('.', $source, 2);
                $primaryKey = $this->primaryKeyOf($table);
                $keep = $this->repository->autoUpdatedColumns($table);
                $hashColumns = array_keys($hashes);
                foreach ($hashColumns as $column) {
                    $counts[$table . '.' . $column] ??= 0;
                }
                $after = '';
                do {
                    $rows = $this->repository->batch(
                        $table,
                        $primaryKey,
                        [$sourceColumn, ...$hashColumns],
                        [$sourceColumn],
                        $after,
                        self::BATCH_SIZE,
                    );
                    foreach ($rows as $row) {
                        $after = (string) $row['pk'];
                        $set = array_values(array_filter($hashColumns, static fn (string $c): bool => $row[$c] !== null));
                        if (count($set) !== 1) {
                            continue; // no hash to recompute (or an ambiguous row, reported by legacyHashes())
                        }
                        try {
                            $plain = $keyring->decrypt((string) $row[$sourceColumn]);
                        } catch (\RuntimeException) {
                            $failed[$source][] = $after;
                            continue;
                        }
                        $column = $set[0];
                        if ($write) {
                            $hash = $newHasher->lookup($plain, $hashes[$column]);
                            $this->repository->updateRow($table, $primaryKey, $after, [$column => $hash], $keep);
                        }
                        $counts[$table . '.' . $column]++;
                    }
                } while (count($rows) === self::BATCH_SIZE);
            }
            $this->rehashSelected($keyring, $newHasher, $write, $counts, $failed);
            if ($write) {
                self::failIfUndecryptable($failed);
            }
            foreach (self::COPIED_HASHES as $target => [$sourceTable, $foreignKey, $sourceColumn]) {
                [$table, $hashColumn] = explode('.', $target, 2);
                $counts[$target] = $write
                    ? $this->repository->copyHash($table, $hashColumn, $foreignKey, $sourceTable, $sourceColumn)
                    : $this->repository->countRows($table);
            }

            return [$counts, $failed];
        };

        return $write ? $this->db->transaction($work) : $work();
    }

    /**
     * rehashAll() for SELECTED_HASH_SOURCES: each set hash is recomputed from the source its
     * row's discriminator names (rows without a usable source are reported by legacyHashes()).
     *
     * @param array<string, int> $counts hashes recomputed per "table.hash_column" (added to)
     * @param array<string, list<string>> $failed undecryptable row ids per "table.source_column" (added to)
     */
    private function rehashSelected(Crypto $keyring, Hasher $newHasher, bool $write, array &$counts, array &$failed): void
    {
        foreach (self::SELECTED_HASH_SOURCES as $target => [$discriminator, $sources]) {
            [$table, $hashColumn] = explode('.', $target, 2);
            $primaryKey = $this->primaryKeyOf($table);
            $keep = $this->repository->autoUpdatedColumns($table);
            $sourceColumns = array_values(array_unique(array_map(static fn (array $s): string => $s[0], $sources)));
            $counts[$target] ??= 0;
            $after = '';
            do {
                $rows = $this->repository->batch(
                    $table,
                    $primaryKey,
                    [$hashColumn, $discriminator, ...$sourceColumns],
                    [$hashColumn],
                    $after,
                    self::BATCH_SIZE,
                );
                foreach ($rows as $row) {
                    $after = (string) $row['pk'];
                    [$sourceColumn, $kind] = $sources[(string) $row[$discriminator]] ?? [null, null];
                    if ($sourceColumn === null || $kind === null || $row[$sourceColumn] === null) {
                        continue; // no source to recompute from: reported by legacyHashes()
                    }
                    try {
                        $plain = $keyring->decrypt((string) $row[$sourceColumn]);
                    } catch (\RuntimeException) {
                        $failed[$table . '.' . $sourceColumn][] = $after;
                        continue;
                    }
                    if ($write) {
                        $this->repository->updateRow($table, $primaryKey, $after, [$hashColumn => $newHasher->lookup($plain, $kind)], $keep);
                    }
                    $counts[$target]++;
                }
            } while (count($rows) === self::BATCH_SIZE);
        }
    }

    /**
     * Rows whose lookup hash cannot be recomputed under a new pepper: the hash is set but its
     * encrypted source is NULL (rows written before migration 010), or a ZRP subject has both
     * a national ID and a passport hash for one source.
     *
     * @return array<string, list<string>> "table.hash_column(s)" => row ids (UUIDs, no PII)
     */
    public function legacyHashes(): array
    {
        $legacy = [];
        foreach (self::HASH_SOURCES as $source => $hashes) {
            [$table, $sourceColumn] = explode('.', $source, 2);
            $primaryKey = $this->primaryKeyOf($table);
            $hashColumns = array_keys($hashes);
            $ids = $this->repository->rowsWithHashButNoSource($table, $primaryKey, $sourceColumn, $hashColumns);
            if (count($hashColumns) > 1) {
                $both = $this->repository->rowsWithAllOf($table, $primaryKey, $hashColumns);
                $ids = array_values(array_unique([...$ids, ...$both]));
            }
            if ($ids !== []) {
                $legacy[$table . '.' . implode('|', $hashColumns)] = $ids;
            }
        }
        foreach (self::SELECTED_HASH_SOURCES as $target => [$discriminator, $sources]) {
            [$table, $hashColumn] = explode('.', $target, 2);
            $sourceByValue = array_map(static fn (array $s): string => $s[0], $sources);
            $ids = $this->repository->rowsWithHashButNoSelectedSource(
                $table,
                $this->primaryKeyOf($table),
                $hashColumn,
                $discriminator,
                $sourceByValue,
            );
            if ($ids !== []) {
                $legacy[$target] = $ids;
            }
        }

        return $legacy;
    }

    /**
     * Close the secrets that exist only as a pepper hash: unused password reset links (marked
     * used), unused email verification links (expired), usable consent codes (revoked) and
     * the rate-limit counters (deleted). Without $write only counts them.
     *
     * @return array{password_resets: int, email_verifications: int, consent_tokens: int, login_attempts: int}
     */
    public function invalidateSecrets(bool $write = true): array
    {
        $work = function () use ($write): array {
            $resets = $this->repository->openPasswordResetIds();
            $verifications = $this->repository->tableExists('email_verifications') ? $this->repository->openEmailVerificationIds() : [];
            $consents = $this->repository->activeConsentTokenIds();
            $attempts = $this->repository->loginAttemptIds();
            if (!$write) {
                return [
                    'password_resets' => count($resets),
                    'email_verifications' => count($verifications),
                    'consent_tokens' => count($consents),
                    'login_attempts' => count($attempts),
                ];
            }

            return [
                'password_resets' => $this->repository->closePasswordResets($resets),
                'email_verifications' => $this->repository->expireEmailVerifications($verifications),
                'consent_tokens' => $this->repository->revokeConsentTokens($consents),
                'login_attempts' => $this->repository->deleteLoginAttempts($attempts),
            ];
        };

        return $write ? $this->db->transaction($work) : $work();
    }

    /**
     * After re-encryption every non-null *_encrypted value must carry the new key id.
     */
    private function assertAllUnder(Crypto $keyring): void
    {
        $prefix = $keyring->currentPrefix();
        foreach ($this->repository->encryptedColumns() as $table => $columns) {
            foreach ($columns as $column) {
                $left = $this->repository->countWithoutPrefix($table, $column, $prefix);
                if ($left > 0) {
                    throw new \RuntimeException("Re-encryption incomplete: {$left} value(s) in {$table}.{$column} are not under key "
                        . $keyring->keyId() . '.');
                }
            }
        }
    }

    private function primaryKeyOf(string $table): string
    {
        $primaryKey = $this->repository->primaryKey($table);
        if ($primaryKey === null) {
            throw new \RuntimeException("Table {$table} has no single-column primary key; it cannot be walked for key rotation.");
        }

        return $primaryKey;
    }

    /**
     * Abort (and so roll back the transaction) when any value could not be decrypted.
     *
     * @param array<string, list<string>> $failed row ids per "table.column"
     */
    private static function failIfUndecryptable(array $failed): void
    {
        if ($failed !== []) {
            throw new \RuntimeException('Rotation aborted, nothing was changed: the installed keyring cannot decrypt '
                . self::describe($failed) . '. Add the missing key to APP_PREVIOUS_KEYS or repair those rows first.');
        }
    }

    /**
     * "table.column (n), ..." for an error message (counts only, never values).
     *
     * @param array<string, list<string>> $idsByColumn
     */
    private static function describe(array $idsByColumn): string
    {
        $parts = [];
        foreach ($idsByColumn as $column => $ids) {
            $parts[] = $column . ' (' . count($ids) . ')';
        }

        return implode(', ', $parts);
    }
}
