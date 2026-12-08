<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Password;
use App\Core\Uuid;

/**
 * Helpers shared by the seed files (loaded by 00_base.php). Seeds write rows directly: they
 * are fixtures, not application code, but they respect every schema constraint.
 */
final class DemoSeed
{
    public const PASSWORD = 'Demo-Pass-2026';

    private static ?string $passwordHash = null;

    public static function passwordHash(): string
    {
        return self::$passwordHash ??= Password::hash(self::PASSWORD);
    }

    /**
     * Id of an existing row matched by a unique column, or null.
     */
    public static function idBy(Database $db, string $table, string $column, string $value): ?string
    {
        $allowed = [
            'institutions' => ['code'],
            'users' => ['identifier'],
            'properties' => ['stand_number'],
            'tenancies' => ['reference'],
            'tenant_profiles' => ['tvms_reference'],
        ];
        if (!in_array($column, $allowed[$table] ?? [], true)) {
            throw new InvalidArgumentException("idBy not allowed for {$table}.{$column}");
        }
        $id = $db->fetchValue("SELECT id FROM `{$table}` WHERE `{$column}` = ?", [$value]);

        return $id === null ? null : (string) $id;
    }

    /**
     * An institution, created once. $createdAt is when it was onboarded: a new row gets it, and an
     * existing row created later than that (by an earlier run of an older seed) is moved back to it,
     * so charts never show a long-standing institution as onboarded the day the seed ran.
     */
    public static function institution(
        Database $db,
        string $code,
        string $name,
        string $type,
        string $accessLevel,
        ?string $createdAt = null,
    ): string {
        $existing = self::idBy($db, 'institutions', 'code', $code);
        if ($existing !== null) {
            if ($createdAt !== null) {
                $db->run(
                    'UPDATE institutions SET updated_at = updated_at, created_at = ? WHERE id = ? AND created_at > ?',
                    [$createdAt, $existing, $createdAt],
                );
            }

            return $existing;
        }
        $id = Uuid::v4();
        $db->insert('institutions', [
            'id' => $id, 'name' => $name, 'code' => $code, 'type' => $type,
            'access_level' => $accessLevel, 'status' => 'active',
        ] + ($createdAt !== null ? ['created_at' => $createdAt, 'updated_at' => $createdAt] : []));

        return $id;
    }

    /**
     * "Y-m-d H:i:s" $days before today at $time, moved off a weekend (office hours): to the Monday
     * after, or to the Friday before when that Monday is still to come. For dates that must stay before
     * activity other seeds generate relative to the day they run.
     */
    public static function daysAgo(int $days, string $time = '09:30:00'): string
    {
        $today = new DateTimeImmutable('today');
        $day = $today->modify('-' . $days . ' days');
        if ((int) $day->format('N') >= 6) {
            $monday = $day->modify('next monday');
            $day = $monday < $today ? $monday : $day->modify('last friday');
        }

        return $day->format('Y-m-d') . ' ' . $time;
    }

    public static function user(
        Database $db,
        string $identifier,
        string $displayName,
        string $role,
        ?string $institutionId = null,
        ?string $institutionRole = null,
        ?string $registryNumber = null,
        ?string $createdAt = null,
    ): string {
        $existing = self::idBy($db, 'users', 'identifier', $identifier);
        if ($existing !== null) {
            if ($createdAt !== null) {
                // Only moves an account back in time. The email confirmation and first password that an
                // earlier run stamped at creation move with it; a later sign-in or password change stays.
                // (Assignments run left to right, so created_at changes last.)
                $db->run(
                    'UPDATE users
                        SET updated_at = updated_at,
                            email_verified_at = CASE WHEN ABS(TIMESTAMPDIFF(SECOND, email_verified_at, created_at)) < 60
                                                     THEN ? ELSE email_verified_at END,
                            password_changed_at = CASE WHEN ABS(TIMESTAMPDIFF(SECOND, password_changed_at, created_at)) < 60
                                                       THEN ? ELSE password_changed_at END,
                            created_at = ?
                      WHERE id = ? AND created_at > ?',
                    [$createdAt, $createdAt, $createdAt, $existing, $createdAt],
                );
            }

            return $existing;
        }
        $id = Uuid::v4();
        $db->insert('users', [
            'id' => $id,
            'identifier' => $identifier,
            'registry_number' => $registryNumber,
            'display_name' => $displayName,
            'password_hash' => self::passwordHash(),
            'role' => $role,
            'institution_id' => $institutionId,
            'institution_role' => $institutionRole,
            'status' => 'active',
            'password_changed_at' => $createdAt ?? date('Y-m-d H:i:s'),
        ] + ($createdAt !== null ? ['created_at' => $createdAt, 'updated_at' => $createdAt] : []));

        return $id;
    }

    /**
     * Tenant user + encrypted identity profile. $registeredAt dates the account and the profile (moving
     * existing rows back, as user() does); $checkedAt is when the identity check happened (default: at
     * registration) for any tier but pending.
     *
     * @return array{user_id: string, profile_id: string}
     */
    public static function tenant(
        Container $c,
        string $identifier,
        string $fullName,
        string $nationalId,
        string $tvmsReference,
        string $trustTier,
        ?string $registeredAt = null,
        ?string $checkedAt = null,
    ): array {
        $db = $c->get(Database::class);
        $userId = self::user($db, $identifier, $fullName, 'tenant', createdAt: $registeredAt);
        $checkedAt = $trustTier === 'pending' ? null : ($checkedAt ?? $registeredAt ?? date('Y-m-d H:i:s'));
        $existing = self::idBy($db, 'tenant_profiles', 'tvms_reference', $tvmsReference);
        if ($existing !== null) {
            if ($registeredAt !== null) {
                // An identity check that an earlier run stamped at creation moves with the profile.
                $db->run(
                    'UPDATE tenant_profiles
                        SET updated_at = updated_at,
                            identity_checked_at = CASE
                                WHEN ? IS NOT NULL AND ABS(TIMESTAMPDIFF(SECOND, identity_checked_at, created_at)) < 60
                                THEN ? ELSE identity_checked_at END,
                            created_at = ?
                      WHERE id = ? AND created_at > ?',
                    [$checkedAt, $checkedAt, $registeredAt, $existing, $registeredAt],
                );
            }

            return ['user_id' => $userId, 'profile_id' => $existing];
        }
        $crypto = $c->get(Crypto::class);
        $hasher = $c->get(Hasher::class);
        $profileId = Uuid::v4();
        $db->insert('tenant_profiles', [
            'id' => $profileId,
            'user_id' => $userId,
            'tvms_reference' => $tvmsReference,
            'full_name_encrypted' => $crypto->encrypt($fullName),
            'national_id_encrypted' => $crypto->encrypt($nationalId),
            'national_id_hash' => $hasher->lookup($nationalId, Hasher::KIND_NATIONAL_ID),
            'trust_tier' => $trustTier,
            'identity_checked_at' => $checkedAt,
        ] + ($registeredAt !== null ? ['created_at' => $registeredAt, 'updated_at' => $registeredAt] : []));

        return ['user_id' => $userId, 'profile_id' => $profileId];
    }

    /** The unambiguous alphabet of Hasher::randomCode(), so stable codes look like real ones. */
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** Columns existing() may search, like idBy(): code-defined identifiers only. */
    private const LOOKUP_COLUMNS = [
        'institutions' => ['code'],
        'users' => ['identifier'],
        'properties' => ['stand_number'],
        'tenancies' => ['reference'],
        'tenant_profiles' => ['tvms_reference'],
        'verification_requests' => ['reference'],
        'certificates' => ['reference'],
        'verification_records' => ['reference'],
        'investigative_access_requests' => ['reference'],
    ];

    /**
     * A code from the reference alphabet derived from $key (same key, same code, on every
     * run), so a seed can create references that look real and still find its own rows again.
     */
    public static function stableCode(string $key, int $length): string
    {
        $bytes = hash('sha256', 'potvms-demo|' . $key, true);
        while (strlen($bytes) < $length) {
            $bytes .= hash('sha256', $bytes, true);
        }
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= self::CODE_ALPHABET[ord($bytes[$i]) % 32];
        }

        return $code;
    }

    /**
     * Stable "PFX-XXXX-XXXX" reference (the Reference::make() shape).
     */
    public static function stableReference(string $prefix, string $key): string
    {
        $code = self::stableCode($prefix . '|' . $key, 8);

        return $prefix . '-' . substr($code, 0, 4) . '-' . substr($code, 4);
    }

    /**
     * Stable "PFX-YYYY-XXXXXX" reference (the Reference::yearly() shape) for a given year.
     */
    public static function stableYearlyReference(string $prefix, string $year, string $key, int $length = 6): string
    {
        return $prefix . '-' . $year . '-' . self::stableCode($prefix . '|' . $key, $length);
    }

    /**
     * Which of $values already exist in a unique column: value => id.
     *
     * @param list<string> $values
     * @return array<string, string>
     */
    public static function existing(Database $db, string $table, string $column, array $values): array
    {
        if (!in_array($column, self::LOOKUP_COLUMNS[$table] ?? [], true)) {
            throw new InvalidArgumentException("existing() not allowed for {$table}.{$column}");
        }
        $found = [];
        foreach (array_chunk(array_values(array_unique($values)), 500) as $chunk) {
            $rows = $db->fetchAll(
                "SELECT id, `{$column}` AS v FROM `{$table}` WHERE `{$column}` IN (" . Database::placeholders($chunk) . ')',
                $chunk,
            );
            foreach ($rows as $row) {
                $found[(string) $row['v']] = (string) $row['id'];
            }
        }

        return $found;
    }

    /**
     * Insert many rows with multi-row INSERT statements (every row must have the same columns,
     * in the same order). Column names come from code, never from input.
     *
     * @param list<array<string, mixed>> $rows
     * @return int rows inserted
     */
    public static function insertMany(Database $db, string $table, array $rows, int $chunkSize = 200): int
    {
        if ($rows === []) {
            return 0;
        }
        $columns = array_keys($rows[0]);
        foreach ([$table, ...$columns] as $identifier) {
            if (!preg_match('/^[a-z_][a-z0-9_]*$/', $identifier)) {
                throw new InvalidArgumentException("Invalid SQL identifier: {$identifier}");
            }
        }
        $tuple = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            $params = [];
            foreach ($chunk as $row) {
                if (array_keys($row) !== $columns) {
                    throw new InvalidArgumentException("insertMany: every {$table} row needs the same columns in the same order");
                }
                array_push($params, ...array_values($row));
            }
            $db->run(
                'INSERT INTO `' . $table . '` (`' . implode('`, `', $columns) . '`) VALUES '
                    . implode(', ', array_fill(0, count($chunk), $tuple)),
                $params,
            );
        }

        return count($rows);
    }

    /**
     * A one-page PDF with a title and a few lines of text, for sample documents. Every sample
     * says it is demo data, so nobody mistakes it for a real lease or identity document.
     *
     * @param list<string> $lines
     */
    public static function samplePdf(string $title, array $lines): string
    {
        $escape = static fn (string $s): string => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
        $stream = 'BT /F1 18 Tf 72 740 Td (' . $escape($title) . ") Tj ET\n";
        $y = 708;
        foreach ($lines as $line) {
            $stream .= 'BT /F1 11 Tf 72 ' . $y . ' Td (' . $escape($line) . ") Tj ET\n";
            $y -= 18;
        }
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream',
        ];
        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($out);
            $out .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        return $out . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }
}
