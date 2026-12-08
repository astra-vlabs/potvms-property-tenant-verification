<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

/**
 * Applies numbered SQL migration files and tracks them in the `migrations` table.
 *
 * Supports the mysql-client DELIMITER directive (needed for trigger bodies) and ignores
 * delimiters inside quotes and comments. MySQL DDL auto-commits, so a failed file can leave
 * a partial schema: fix forward with a new migration or use --fresh in development.
 */
final class MigrationRunner
{
    public function __construct(private readonly PDO $pdo, private readonly string $directory)
    {
    }

    /**
     * @param array{host: string, port: int, name: string, user: string, password: string} $db
     */
    public static function connect(array $db): PDO
    {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['name']),
            $db['user'],
            $db['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $pdo->exec("SET time_zone = '+02:00'");

        return $pdo;
    }

    /**
     * @param array{host: string, port: int, name: string, user: string, password: string} $db
     */
    public static function createDatabaseIfMissing(array $db): void
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $db['name'])) {
            throw new \InvalidArgumentException('Invalid database name.');
        }
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], $db['port']),
            $db['user'],
            $db['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$db['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    /**
     * Apply all pending migrations in filename order.
     *
     * @param callable(string): void|null $onApplied
     * @return int number applied
     */
    public function migrate(?callable $onApplied = null): int
    {
        $this->ensureTable();
        $applied = $this->appliedChecksums();
        $count = 0;
        foreach ($this->files() as $file => $path) {
            $sql = (string) file_get_contents($path);
            $checksum = hash('sha256', $sql);
            if (isset($applied[$file])) {
                if ($applied[$file] !== $checksum) {
                    throw new \RuntimeException("Applied migration {$file} has been edited since it ran. Add a new migration instead.");
                }
                continue;
            }
            foreach (self::split($sql) as $statement) {
                try {
                    $this->pdo->exec($statement);
                } catch (\PDOException $e) {
                    throw new \RuntimeException("{$file}: {$e->getMessage()}\n--- statement ---\n" . mb_substr($statement, 0, 400), 0, $e);
                }
            }
            $stmt = $this->pdo->prepare('INSERT INTO migrations (filename, checksum, applied_at) VALUES (?, ?, NOW())');
            $stmt->execute([$file, $checksum]);
            $count++;
            if ($onApplied !== null) {
                $onApplied($file);
            }
        }

        return $count;
    }

    /**
     * @return array<string, string> filename => "applied" | "pending" | "EDITED"
     */
    public function status(): array
    {
        $this->ensureTable();
        $applied = $this->appliedChecksums();
        $status = [];
        foreach ($this->files() as $file => $path) {
            if (!isset($applied[$file])) {
                $status[$file] = 'pending';
            } else {
                $status[$file] = $applied[$file] === hash('sha256', (string) file_get_contents($path)) ? 'applied' : 'EDITED';
            }
        }

        return $status;
    }

    /**
     * Names of migration files not yet applied (used by the smoke test).
     *
     * @return list<string>
     */
    public function pending(): array
    {
        return array_keys(array_filter($this->status(), static fn (string $s): bool => $s !== 'applied'));
    }

    /**
     * Drop every table (development/test only).
     */
    public function dropAllTables(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $this->pdo->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'')->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $row) {
            $this->pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string) $row[0]) . '`');
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * Split a SQL script into statements, honouring DELIMITER directives, quotes and comments.
     *
     * @return list<string>
     */
    public static function split(string $sql): array
    {
        $statements = [];
        $delimiter = ';';
        $buffer = '';
        $length = strlen($sql);
        $i = 0;
        $atLineStart = true;

        while ($i < $length) {
            // DELIMITER directive at the start of a line.
            if ($atLineStart && preg_match('/\G[ \t]*DELIMITER[ \t]+(\S+)[ \t]*(\r?\n|$)/Ai', $sql, $m, 0, $i)) {
                if (trim($buffer) !== '') {
                    $statements[] = trim($buffer);
                    $buffer = '';
                }
                $delimiter = $m[1];
                $i += strlen($m[0]);
                continue;
            }

            $char = $sql[$i];
            $atLineStart = false;

            // Line comment.
            if (($char === '-' && substr($sql, $i, 3) === '-- ') || $char === '#') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end + 1;
                $buffer .= "\n";
                $atLineStart = true;
                continue;
            }
            // Block comment.
            if ($char === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;
                continue;
            }
            // Quoted string or identifier.
            if ($char === "'" || $char === '"' || $char === '`') {
                $j = $i + 1;
                while ($j < $length) {
                    if ($sql[$j] === '\\' && $char !== '`') {
                        $j += 2;
                        continue;
                    }
                    if ($sql[$j] === $char) {
                        if (($sql[$j + 1] ?? '') === $char) {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $buffer .= substr($sql, $i, $j - $i + 1);
                $i = $j + 1;
                continue;
            }
            // Delimiter.
            if (substr($sql, $i, strlen($delimiter)) === $delimiter) {
                if (trim($buffer) !== '') {
                    $statements[] = trim($buffer);
                }
                $buffer = '';
                $i += strlen($delimiter);
                continue;
            }

            $buffer .= $char;
            $atLineStart = $char === "\n";
            $i++;
        }
        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    private function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS migrations (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                filename VARCHAR(190) NOT NULL,
                checksum CHAR(64) NOT NULL,
                applied_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_migrations_filename (filename)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /**
     * @return array<string, string>
     */
    private function appliedChecksums(): array
    {
        $rows = $this->pdo->query('SELECT filename, checksum FROM migrations')->fetchAll();
        $applied = [];
        foreach ($rows as $row) {
            $applied[(string) $row['filename']] = (string) $row['checksum'];
        }

        return $applied;
    }

    /**
     * @return array<string, string> filename => path, sorted
     */
    private function files(): array
    {
        $files = [];
        foreach (glob($this->directory . '/*.sql') ?: [] as $path) {
            $name = basename($path);
            if (!preg_match('/^\d{3}_[a-z0-9_]+\.sql$/', $name)) {
                throw new \RuntimeException("Migration filename must be NNN_snake_case.sql: {$name}");
            }
            $files[$name] = $path;
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
