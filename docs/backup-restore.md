# POTVMS backup and restore runbook

Covers FR12 and POTVMS.md §5.15 (Backup and Recovery), §8.5 (scheduled jobs), §10 (Reliability) and test cases TC10 and TC17.

| What | Where |
|---|---|
| Database backup job | `app/Jobs/BackupDatabaseJob.php` (`php bin/cron.php backup-database`) |
| File backup job (documents, certificate PDFs) | `app/Jobs/BackupFilesJob.php` (`php bin/cron.php backup-files`) |
| Backup and restore logic | `app/Services/BackupService.php` |
| Restore command | `bin/restore.php` (database, `--files` for file backups) |
| Key rotation | `bin/rotate-keys.php`, `app/Services/KeyRotationService.php` (§4.1) |
| Automated tests | `tests/Integration/BackupRestoreTest.php` (TC10, TC17), `tests/Integration/FileBackupTest.php` (files), `tests/Feature/KeyRotation/` (key rotation, backups across a rotation) |
| Settings | `config/config.php` → `backup.*`; binaries in `config/env.php` (`MYSQLDUMP_PATH`, `MYSQL_PATH`) |

## 1. What a backup contains

- **The whole database**, dumped with `mysqldump --single-transaction --routines --triggers --hex-blob --no-tablespaces --default-character-set=utf8mb4`. That means a consistent snapshot without locking the application, the append-only audit triggers, and binary-safe values.
- The dump is streamed through gzip and AES-256-GCM (`App\Core\Crypto`, the same `APP_KEY` as the field encryption). It is written to `storage/backups/potvms-YYYYmmdd-HHMMSS.sql.gz.enc`. **Plaintext SQL never touches the disk.**
- A manifest sits next to each backup, `potvms-YYYYmmdd-HHMMSS.manifest.json`. It records:
  - the creation time, the database name and the server version
  - the SHA-256 of the encrypted file and the SHA-256 of the SQL
  - **per-table row counts and two spot-check primary keys per table**, counted from the dump itself, so they describe exactly the snapshot that was taken
  - the trigger count and the list of applied migrations
  - `key_id`, a one-way fingerprint that names the `APP_KEY` needed to decrypt the backup. After a key rotation that key is kept in `APP_PREVIOUS_KEYS` (§4.1)
- After writing, the job decrypts and decompresses the file again. It checks every chunk's GCM tag and sequence number, the `-- MariaDB dump` / `-- MySQL dump` header, the `-- Dump completed` footer and the SQL checksum. A backup that fails any check is deleted and the job fails (`cron.run` outcome `failed`).

The database backup does not contain the files under `storage/`. Those are covered by the file backup (§1.1).

### File format `POTVMS-BACKUP v1`

```
POTVMS-BACKUP v1                       ← plain header line
v2:<key id>:<base64 iv|tag|ciphertext> ← chunk 0 = Crypto::encrypt(pack('NC', 0, isLast) . gzip bytes)
v2:<key id>:<base64 …>                 ← chunk 1 …, the last one has isLast = 1
```

Each chunk carries up to 4 MiB of gzip data. Backups written before the keyring existed have `v1:<base64 …>` chunk lines with no key id. They can still be read (§4.1). Because every chunk authenticates its own index and a last-chunk flag, reordered, dropped, truncated or edited chunks are all detected.

### 1.1 File backups (uploaded documents and certificate PDFs)

Uploaded documents (`storage/documents`) and certificate PDFs (`storage/certificates`) are not in the database, so a separate job backs them up. Certificate PDFs can be regenerated from the database, but uploaded documents cannot.

- `php bin/cron.php backup-files` streams every regular file in both directories into a POSIX tar archive. The archive goes through the **same gzip and chunked AES-256-GCM scheme** as the database backup and is written to `storage/backups/potvms-files-YYYYmmdd-HHMMSS.tar.gz.enc`. The tar is built as a stream, so **no plaintext archive touches the disk**. PharData is not used for this because it can only build an archive as a file on disk. Symbolic links are not followed, and `storage/sessions`, `storage/logs`, `storage/cache` and `storage/backups` are not included.
- The manifest `potvms-files-YYYYmmdd-HHMMSS.manifest.json` records:
  - the creation time and the SHA-256 of the encrypted file and of the tar
  - `file_count`, `total_bytes`, and **every file's path, size and SHA-256**. The paths are storage paths such as `documents/2026/09/<uuid>.pdf` or `certificates/2026/POR-2026-XXXXXX.pdf`. They contain no personal data.
  - `key_id`, which names the `APP_KEY` needed to decrypt the archive (the same key as the database backups)
- After writing, the job decrypts and unpacks the archive again in memory. It checks every chunk, the tar headers and checksums, and every file's size and SHA-256 against what was read. An archive that fails any check is deleted and the job fails.
- The file format is `POTVMS-FILES v1`. It has the same layout as `POTVMS-BACKUP v1` with a different first line (see above), so a file archive is never mistaken for a database backup. The decrypted, decompressed stream is a standard ustar `.tar`.
- The schedule, the `BACKUP_FORCE=1` override and the retention (`backup.keep_days`, the newest archive is always kept) are the same as for the database backup. Each run is audited as `cron.run` (subject `backup-files`) and each restore as `backup.restore_files`.

## 2. Schedule

`bin/cron.php all` may run every 15 minutes. Each backup job then **skips** while its newest backup is less than 20 hours old, which gives one backup of each kind a day (§10 "Daily encrypted mysqldump backups"). A dedicated nightly line is still recommended so that the backup time is predictable:

```cron
# m  h dom mon dow  command
*/15 *  *   *   *   cd /var/www/potvms && php bin/cron.php all >> storage/logs/cron.log 2>&1
30   1  *   *   *   cd /var/www/potvms && php bin/cron.php backup-database >> storage/logs/cron.log 2>&1
45   1  *   *   *   cd /var/www/potvms && php bin/cron.php backup-files >> storage/logs/cron.log 2>&1
0    2  *   *   *   rclone copy /var/www/potvms/storage/backups offsite:potvms-backups   # §4, set up by the operator
```

- To force a backup outside the schedule (before an upgrade or a migration), run `BACKUP_FORCE=1 php bin/cron.php backup-database` and `BACKUP_FORCE=1 php bin/cron.php backup-files`. On Windows use `set BACKUP_FORCE=1` first.
- **Retention:** backups older than `backup.keep_days` (14) are pruned after each successful backup, separately for database backups and file archives. The newest backup of each kind is never deleted, whatever its age. Stale `*.part` files older than a day are removed too.
- **Audit:** every run is written to `audit_logs` as `cron.run`, with a summary of the file name, size, table and row counts and the first 12 characters of the checksum. Every restore is written as `backup.restore`.
- **Monitoring:** the admin System health page shows the newest file in `storage/backups`. `php bin/restore.php --list` prints the database backups and the file archives, each with the newest one and its age. Alert if either is older than 26 hours.

## 3. Credentials and privileges

- mysqldump and mysql receive the credentials from `config/env.php` through a **temporary `--defaults-extra-file`**. That file is created in the system temp directory with permissions `0600` and deleted straight after the run. The password never appears on a command line or in `ps`. Both processes start without a shell.
- A least-privilege backup account (recommended in production) needs:

  ```sql
  CREATE USER 'potvms_backup'@'localhost' IDENTIFIED BY '…';
  GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES, EVENT ON potvms.* TO 'potvms_backup'@'localhost';
  -- MySQL 8.0.20+: GRANT SHOW_ROUTINE ON *.* …; MariaDB: GRANT SELECT ON mysql.proc …
  ```

  Restores run as an administrative account that can `CREATE DATABASE`, `CREATE TABLE` and `CREATE TRIGGER`. The application account (§8.4) must never be able to do this.

## 4. Keys and off-site copies (§5.15 "Encryption key backup")

`config/env.php` holds two secrets that the backups **do not** contain and **cannot be recovered without**:

| Secret | Loses what if lost |
|---|---|
| `APP_KEY` (and the retired keys in `APP_PREVIOUS_KEYS`) | every `*_encrypted` column **and every backup file**, database backups and file archives alike (they are encrypted with it) |
| `HASH_PEPPER` | every lookup hash (national ID, token and docket searches stop matching) and the meaning of audit `query_digest` values |

Procedure:

1. When the keys are generated (`php bin/generate-keys.php`), copy `APP_KEY` and `HASH_PEPPER` into **two** offline locations held by two different custodians, for example a password manager vault and a sealed envelope in a safe. Record the manifest `key_id` next to them. It is safe to write down, because it is only a fingerprint.
2. **Never** store the keys in the same place as the backups. An encrypted backup plus its key is a plaintext backup.
3. **Manual step, not automated:** copy `storage/backups/` to separate storage every night, such as another server, object storage or removable media kept off site. Copy the database backups, the file archives (`potvms-files-*.tar.gz.enc`) and all their manifests. The jobs only write to the local disk, so until this copy exists, losing the server also loses its backups. The operator sets the copy up (for example the `rclone` line in §2) and checks that it runs. The files are already encrypted, so the copy does not need a second layer of encryption. Keep off-site copies for at least 90 days, and include the manifests, because a restore refuses to run without them.
4. `storage/documents` and `storage/certificates` are backed up by the `backup-files` job (§1.1), encrypted with `APP_KEY`. The key escrow in step 1 therefore covers them too, and the off-site copy in step 3 must include the file archives.

### 4.1 Key rotation (`bin/rotate-keys.php`)

This section covers the §5.15 "Encryption key backup and rotation procedure" and the §12.1 "key rotation plan". The tool is `bin/rotate-keys.php`. The work is done by `app/Services/KeyRotationService.php`, and it is tested in `tests/Feature/KeyRotation/` and `tests/Unit/CryptoKeyringTest.php`.

**When to rotate**

- **Immediately** after a suspected compromise: a leaked `config/env.php`, a lost or stolen server disk or backup medium together with its key, or an exposed escrow copy.
- When a key custodian leaves (§4 step 1).
- Otherwise, **once a year**.

Rotate both secrets (`--key --pepper`) unless there is a reason not to. Users do not notice a key rotation (`--key`). A pepper rotation (`--pepper`) closes open links and consent codes (see *What changes for users* below), so announce it beforehand.

**How values carry their key.** Every encrypted value is now stored as `v2:<key id>:<base64 iv|tag|ciphertext>`. The key id is the first 8 hex characters of the key's SHA-256, and it is authenticated together with the value. The application always encrypts with `APP_KEY`. It decrypts with `APP_KEY` or with a retired key in `APP_PREVIOUS_KEYS`, whichever the key id names. Values written before the keyring existed (`v1:…`, no key id) are tried with `APP_KEY` first and then with each retired key, so they stay readable. Three one-way fingerprints are in use. All of them are safe to write down next to the escrowed secrets:

| Fingerprint | Names | Where you see it |
|---|---|---|
| key id (8 hex) | an `APP_KEY` | every encrypted value, the `security.key_rotation` audit entry, the tool's output |
| backup `key_id` (16 hex) | an `APP_KEY` | backup manifests (the format is unchanged, so old manifests still match), the tool's output |
| pepper id (8 hex) | a `HASH_PEPPER` | the `security.key_rotation` audit entry, the tool's output |

#### Procedure

Run the rotation in a maintenance window. Stop the web server (or show a maintenance page), the background worker (`bin/worker.php`, see `docs/operations.md`) and cron first, so that no request or job writes with the old keys while it runs.

```bash
# 1. See what would change. Decrypts every value and computes every new hash, but writes nothing.
php bin/rotate-keys.php --key --pepper --dry-run

# 2. Rotate. Takes a database backup with the old key and verifies it first.
php bin/rotate-keys.php --key --pepper --confirm

# 3. Check, then bring the application back.
php bin/smoke-test.php
php bin/restore.php --verify storage/backups/<the backup named in the output>
#    restart PHP-FPM / the web server (no process may keep the old keys), then the worker and cron

# 4. Take new backups under the new key (their manifests show the new backup key_id).
BACKUP_FORCE=1 php bin/cron.php backup-database
BACKUP_FORCE=1 php bin/cron.php backup-files

# 5. Escrow the new APP_KEY and HASH_PEPPER from config/env.php as in §4 step 1, with the key id,
#    backup key_id and pepper id that the tool printed.
```

To rotate only the encryption key, use `--key --confirm`. To rotate only the pepper, use `--pepper --confirm`.

Exit codes:

- **Dry run:** `0` when a real run would succeed, `1` when it would fail. The output says why.
- **Real run:** `0` on success, `1` when it failed (nothing was changed), `2` when it refused to start.

A real run goes through these steps in order:

1. **Checks.** The run refuses to start in any of these cases:
   - `--confirm` is missing.
   - `APP_ENV=testing` is set and the env file is `config/env.php`.
   - The env file does not hold the `APP_KEY` and `HASH_PEPPER` the application is running with.
   - The env file or its directory is not writable.
2. **Backup.** The tool takes a database backup with the old key and verifies it, using `BackupService::backup()` (the same code as the `backup-database` job). If the backup fails, the rotation does not start. Use `--skip-backup` only when a verified backup from this maintenance window already exists.
3. **One database transaction.** Everything below runs in a single transaction together with its audit entry. If any part fails, all of it rolls back.
   - `--key`: the tool finds every column named `*_encrypted` in every table through `information_schema`, so columns added by later migrations are covered too.
     - Each value is decrypted with the installed keyring and encrypted again with a newly generated `APP_KEY`. Legacy `v1:` values are upgraded.
     - `updated_at` is left unchanged, so re-encrypted rows do not look edited.
     - If any value is still under another key at the end, the transaction rolls back.
   - `--pepper`: every lookup hash that has an encrypted source is recomputed with a newly generated `HASH_PEPPER`. Each hash uses the same normalisation and kind as the searches that read it:

     | Hash | Recomputed from | Kind |
     |---|---|---|
     | `tenant_profiles.national_id_hash` | `national_id_encrypted` | national ID |
     | `tenant_profiles.passport_hash` | `passport_encrypted` | passport |
     | `certificates.token_hash` | `token_encrypted` | token |
     | `investigative_access_requests.docket_reference_hash` | `docket_reference_encrypted` | docket |
     | `tenancies.invited_national_id_hash` | `invited_national_id_encrypted` | national ID |
     | `investigative_access_subjects.subject_national_id_hash` / `subject_passport_hash` | `subject_identifier_encrypted` | whichever hash column is set |
     | `tenant_profiles.claimed_identity_hash` (identity-conflict claim, migration 011) | `national_id_encrypted` or `passport_encrypted`, as `claimed_identity_kind` says | national ID or passport, as `claimed_identity_kind` says |

     Queued mail (`mail_outbox.recipient_encrypted`, `text_encrypted`, `html_encrypted`) has no lookup hash; `--key` re-encrypts it like every other `*_encrypted` column.

   - `--pepper`: secrets stored only as a pepper hash cannot be recomputed, so they are closed (see the table below).
   - The audit entry `security.key_rotation` records which secrets were rotated, the old and new key ids, the old and new pepper ids, and the counts per column. It never records a key, a pepper or a value.
4. **Env file.**
   - Before the commit, the tool writes the new `config/env.php` to a temporary file next to it, with the same permission bits (and the same owner when run as root). It reads the file back and compares it entry by entry.
   - The new file holds the new `APP_KEY`, the old `APP_KEY` appended to `APP_PREVIOUS_KEYS`, and the new `HASH_PEPPER`. The old pepper is dropped because every hash was recomputed. Every other entry, comment and line ending stays the same.
   - After the commit, the temporary file is renamed over `config/env.php` in one atomic step.
   - If the rename fails after the commit, the tool prints the path of the prepared file. That file holds the new keys: move it over `config/env.php` by hand at once.

The tool generates the new secrets itself. It never accepts them on the command line, where they would end up in the shell history, and it never prints them. It prints only the fingerprints.

#### What changes for users, backups and records

| Item | After the rotation |
|---|---|
| Encrypted columns, including MFA secrets | Under the new key. Nobody has to re-enrol or re-enter anything. |
| Database and file backups taken before the rotation | They still verify and restore, because the old key is in `APP_PREVIOUS_KEYS`. `bin/restore.php` accepts a manifest `key_id` that names `APP_KEY` or any retired key. |
| Values outside the database encrypted with the old key | Still decrypt, through `APP_PREVIOUS_KEYS`. |
| Searches by national ID, passport, certificate QR token or docket, invitations waiting for a registration, and identity-conflict claims waiting for the administrator | Work with the new pepper, because the hashes were recomputed. |
| Unused password reset links (pepper rotation) | Closed: marked used, as a newer link would close them. The user asks for a new link. |
| Unused registration email verification links (pepper rotation) | Expired, not marked used. The tenant asks for a new link at `/register/resend`. |
| Consent codes that could still be used (pepper rotation) | Revoked. The tenant issues a new code for the institution. |
| Rate-limit counters in `login_attempts` (pepper rotation) | Deleted, so running lockouts end early. |
| MFA recovery codes, passwords | Unaffected. They use `password_hash()`, not the pepper. |
| `audit_logs.query_digest` and `verification_records.query_digest` | **Not rewritten.** They are append-only records of what was searched. After a pepper rotation, digests written before it cannot be compared with digests written after it. The `security.key_rotation` entry marks the boundary with both pepper ids. If older digests may need checking later, for example in an investigation of who searched for whom, keep the old pepper in escrow with its pepper id (§4). |

#### Hashes with no encrypted source (legacy rows)

Rows written before migration 010 have a lookup hash but no encrypted copy of the identity number, so their hash cannot be recomputed. This applies to:

- tenancy invitations to unregistered national IDs
- ZRP investigation subjects

An identity-conflict claim whose `claimed_identity_kind` names an empty column is reported the same way (registration always stores the claimed number encrypted, so this means the row was edited by hand).

The seeds backfill the demo data. The dry run lists any remaining rows by table and row id (UUIDs, no personal data). While any such rows exist, a pepper rotation **refuses to run**. You have three options:

- **Rotate only the key (`--key`).** Legacy rows do not matter when the pepper stays the same.
- **Deal with the rows first.** For example, the landlord withdraws an old invitation and issues it again, and the new one stores the encrypted copy.
- **Run with `--allow-legacy`.** The rows are listed and keep their old-pepper hashes, so **they never match a lookup again**:
  - An invitation is no longer linked when an administrator checks that person's identity. The landlord must invite them again.
  - A ZRP subject no longer matches a later search for the same identity number. Existing links between a subject and a tenant profile are kept.
  - The audit entry counts these rows as `legacy_hashes_left`.

#### Rehearsal on a restored copy (recommended the first time, and to time it)

```bash
php bin/restore.php storage/backups/potvms-YYYYmmdd-HHMMSS.sql.gz.enc --database=potvms_rotation_rehearsal
cp config/env.php /tmp/env-rehearsal.php          # holds the keys: keep it private, delete it afterwards
php bin/rotate-keys.php --key --pepper --confirm --database=potvms_rotation_rehearsal --env-file=/tmp/env-rehearsal.php
mysql -e "DROP DATABASE potvms_rotation_rehearsal" && shred -u /tmp/env-rehearsal.php
```

With `--database`, the tool takes no backup, because the copy is already a restored backup. It also refuses to write `config/env.php` in this mode, so rotating a copy can never change the live keys. The reverse also holds: it refuses to rotate the configured database while writing the keys to any file other than `config/env.php`.

#### Retiring an old key

Keep each key in `APP_PREVIOUS_KEYS` as long as any backup encrypted with it is kept: `backup.keep_days` plus the off-site retention period (at least 90 days, §4 step 3). After a rotation, no database value is left under a retired key, so once that period is over you can remove the key from `APP_PREVIOUS_KEYS` by hand. Before you do, check that no retained manifest still names its backup `key_id`, both in `php bin/restore.php --list` and in the off-site store. Keep the retired key in escrow until the last off-site copy that uses it has been deleted.

## 5. Restore procedure (TC10, TC17)

### 5.1 Integrity check only (no database changes)

```bash
php bin/restore.php --list
php bin/restore.php --verify storage/backups/potvms-20260924-124611.sql.gz.enc
# INTEGRITY OK: … 1 chunk(s), 108.0 KB of SQL, sha256 49e3… (0.00 s)
```

### 5.2 Test restore into a scratch database (do this monthly)

```bash
php bin/restore.php storage/backups/potvms-20260924-124611.sql.gz.enc --database=potvms_restore_check
mysql -e "DROP DATABASE potvms_restore_check"
```

The command runs these steps:

1. It checks that the file matches the manifest's SHA-256, which refuses corrupt or tampered files, and that the manifest's `key_id` names the installed `APP_KEY` or a retired key in `APP_PREVIOUS_KEYS`.
2. It refuses to restore over the live configured database, or into a database that already has tables, unless `--force` is given.
3. It creates the target database if it is missing (`utf8mb4_unicode_ci`).
4. It decrypts and decompresses the backup in memory and pipes the SQL straight into the `mysql` client. It also checks the SQL checksum against the manifest.
5. **Restore verification (§5.15):** every table's row count must equal the manifest, both spot-check keys of every table must exist, and the trigger count must match.
6. It prints the per-table report and the timings, and exits with `0` only on `RESTORE VERIFIED`. The restore is audited as `backup.restore` in the configured database.

### 5.3 Disaster recovery (live database lost or corrupted)

1. Stop the web server, the background worker (`bin/worker.php`) and cron, so that no writes reach a half-restored database.
2. Recover `config/env.php`. The keys come from escrow (§4). `APP_KEY` or `APP_PREVIOUS_KEYS` must hold the key that the chosen backup's `key_id` names. `APP_KEY` and `HASH_PEPPER` must be the keys that were live when that backup was taken. For a backup taken before a rotation, those are the keys from before it.
3. Choose the newest backup that verifies: run `php bin/restore.php --verify <file>` on the candidates.
4. Restore over the live database: `php bin/restore.php <file> --database=potvms --force`. Continue only on `RESTORE VERIFIED`.
5. Run `php database/migrate.php --status`. It should report every migration as applied, and the manifest lists the migrations the backup had. Then run `php bin/smoke-test.php`.
6. Restore `storage/documents` and `storage/certificates` from the newest file archive that verifies (§5.4): `php bin/restore.php --files <archive> --target=storage --force`. Continue only on `FILES RESTORE VERIFIED`.
7. Restart the web server, the worker and cron. Record the incident, the backup used, the data-loss window (backup time to failure) and the timings.

### 5.4 File backups: integrity check and test restore (do this monthly)

```bash
php bin/restore.php --verify storage/backups/potvms-files-20260924-130000.tar.gz.enc
# INTEGRITY OK: … 1 chunk(s), 5 file(s), 312.4 KB, every file matches the manifest (0.01 s)
php bin/restore.php --files storage/backups/potvms-files-20260924-130000.tar.gz.enc --target=/tmp/potvms-files-check
rm -rf /tmp/potvms-files-check
```

The `--files` restore runs these steps:

1. It checks the archive against the manifest's SHA-256, and the manifest's `key_id` against `APP_KEY` and `APP_PREVIOUS_KEYS`, like the database restore.
2. It refuses to restore into the live storage directory, or into a target that already holds files under `documents/` or `certificates/`, unless `--force` is given.
3. It decrypts and unpacks the archive as a stream into `<target>/documents` and `<target>/certificates`. Each file is written to a `.part` file first and moved into place only when its size and SHA-256 equal the manifest, so a damaged or altered entry never replaces a good file. Entries whose paths would leave the target (`..`, absolute paths, drive letters) are refused.
4. **Restore verification:** every file in the manifest is read back from disk and its size and SHA-256 are compared again. The command prints the expected and restored counts per directory and lists any mismatched or missing files. It also notes files in the target that the backup does not contain; those are left alone, not deleted.
5. It exits with `0` only on `FILES RESTORE VERIFIED`. The restore is audited as `backup.restore_files`.

## 6. Tested restores and timings

| Date | Source | Tables / rows | Restore | Verification | Result |
|---|---|---|---|---|---|
| 2026-09-24 | dev database `potvms` (demo seed), MariaDB 10.4.32, Windows 11 | 26 / 195 | 1.7 s | 0.28 s | RESTORE VERIFIED |
| every test run | test database `potvms_test` → `potvms_restore_test` (`tests/Integration/BackupRestoreTest.php`) | all tables | ≈ 2 s | < 1 s | asserted per table |
| every test run | temporary storage root → temporary target (`tests/Integration/FileBackupTest.php`) | 6 files, 5 MiB (2 chunks) | ≈ 0.1 s | < 0.1 s | SHA-256 asserted per file |

On this hardware the backup itself takes about 0.5 s for the demo database. Restore time grows roughly linearly with the number of rows, so time the monthly test restore and add it to this table.

## 7. Troubleshooting

| Symptom | Fix |
|---|---|
| `Could not start mysqldump` / test skipped | Set `MYSQLDUMP_PATH` / `MYSQL_PATH` in `config/env.php`, e.g. `C:/xampp/mysql/bin/mysqldump.exe` |
| `different APP_KEY (key id …)` | Add the escrowed key with that backup `key_id` to `APP_PREVIOUS_KEYS`, or restore from a checkout whose `env.php` has it as `APP_KEY` (§4, §4.1) |
| `Unknown encryption key id …` | A value was encrypted with a key that is in neither `APP_KEY` nor `APP_PREVIOUS_KEYS`. Add that retired key from escrow to `APP_PREVIOUS_KEYS` (§4.1) |
| `Pepper rotation refused: … lookup hash(es) have no encrypted source` | These are legacy rows. Rotate only `--key`, deal with the listed rows first, or use `--allow-legacy` (§4.1) |
| `Rotation aborted, nothing was changed: the installed keyring cannot decrypt …` | Some values were encrypted with a key that is not installed. Add it to `APP_PREVIOUS_KEYS`, or repair the rows that the dry run lists |
| `does not match its manifest checksum` | The file or manifest was damaged or altered. Use another backup or an off-site copy |
| `failed authentication` / `out of sequence` / `truncated` | The file is damaged or was tampered with. Use another copy |
| MySQL 8 `mysqldump` against MariaDB fails on column statistics | Use the server's own `mysqldump`, or a wrapper that adds `--column-statistics=0` |
| Restore fails creating triggers | The restoring account needs `TRIGGER` and, with binary logging, `SUPER` or `log_bin_trust_function_creators=1` |
| `changed while it was being backed up` | A document was being written during the file backup. Run `BACKUP_FORCE=1 php bin/cron.php backup-files` again |
| `Refusing to restore over the live storage directory` / `already contains … file(s)` | Restore into an empty directory, or add `--force` during disaster recovery (§5.3) |
| `FILES RESTORE FAILED VERIFICATION` / `MISMATCH:` | The listed files did not match the manifest and were not moved into place. Restore them from another archive or an off-site copy |
