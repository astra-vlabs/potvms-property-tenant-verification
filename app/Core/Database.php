<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

/**
 * PDO wrapper. Real prepared statements only (emulation off), exceptions on error,
 * strict SQL mode and a fixed session time zone.
 *
 * Only repositories (and the audit writer) may call query methods. Services use
 * transaction() so an action and its audit entry commit or roll back together.
 */
final class Database
{
    private ?PDO $pdo = null;

    private int $savepointDepth = 0;

    /** @var list<string>|null statements recorded since recordStatements() (SQL text only), null = off */
    private ?array $statementLog = null;

    /**
     * @param array{host: string, port: int, name: string, user: string, password: string, time_zone?: string} $config
     */
    public function __construct(private readonly array $config)
    {
    }

    /**
     * The underlying connection, opened lazily.
     */
    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $this->config['host'],
                $this->config['port'],
                $this->config['name'],
            );
            $this->pdo = new PDO($dsn, $this->config['user'], $this->config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            $this->pdo->exec(
                "SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,"
                . "ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'"
            );
            $timeZone = $this->config['time_zone'] ?? '+02:00';
            $stmt = $this->pdo->prepare('SET time_zone = ?');
            $stmt->execute([$timeZone]);
        }

        return $this->pdo;
    }

    /**
     * Prepare and execute a statement with bound parameters.
     *
     * @param array<int|string, mixed> $params positional (?) or named (:name) parameters
     */
    public function run(string $sql, array $params = []): PDOStatement
    {
        if ($this->statementLog !== null) {
            $this->statementLog[] = $sql;
        }
        $stmt = $this->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : (str_starts_with($key, ':') ? $key : ':' . $key);
            $stmt->bindValue($name, $value, match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }
        $stmt->execute();

        return $stmt;
    }

    /**
     * First row or null.
     *
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    /**
     * All rows.
     *
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /**
     * First column of the first row, or null.
     *
     * @param array<int|string, mixed> $params
     */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * Insert a row. Column names come from code, never from user input.
     *
     * @param array<string, mixed> $row
     */
    public function insert(string $table, array $row): void
    {
        self::assertIdentifier($table);
        $columns = array_keys($row);
        array_walk($columns, [self::class, 'assertIdentifier']);
        $sql = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`, `', $columns),
            implode(', ', array_map(static fn (string $c): string => ':' . $c, $columns)),
        );
        $this->run($sql, $row);
    }

    /**
     * Update rows matching `id = :id`. Column names come from code, never from user input.
     *
     * @param array<string, mixed> $changes
     * @return int affected rows
     */
    public function updateById(string $table, string $id, array $changes): int
    {
        self::assertIdentifier($table);
        $sets = [];
        foreach (array_keys($changes) as $column) {
            self::assertIdentifier($column);
            $sets[] = "`{$column}` = :{$column}";
        }
        $changes['__id'] = $id;
        $sql = sprintf('UPDATE `%s` SET %s WHERE `id` = :__id', $table, implode(', ', $sets));

        return $this->run($sql, $changes)->rowCount();
    }

    /**
     * Run a callback inside a transaction. A nested call (a service calling another service,
     * or any call inside a test's wrapping transaction) uses a SAVEPOINT, so a failing inner
     * step rolls back only its own writes and the outer unit stays atomic.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        if ($this->statementLog !== null) {
            $this->statementLog[] = '-- transaction';
        }
        if ($pdo->inTransaction()) {
            $savepoint = 'sp_' . (++$this->savepointDepth);
            $pdo->exec("SAVEPOINT {$savepoint}");
            try {
                $result = $callback();
                $pdo->exec("RELEASE SAVEPOINT {$savepoint}");

                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    try {
                        $pdo->exec("ROLLBACK TO SAVEPOINT {$savepoint}");
                    } catch (\PDOException) {
                        // InnoDB already rolled back the whole transaction (e.g. deadlock): the
                        // savepoint is gone with it. Re-throw the original cause, not this.
                    }
                }
                throw $e;
            } finally {
                $this->savepointDepth--;
            }
        }

        $pdo->beginTransaction();
        try {
            $result = $callback();
            $pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Start recording the SQL text of every statement run() executes and every transaction()
     * started — never the bound values. For tests that prove two code paths do exactly the
     * same database work (e.g. a public form for an existing and an unknown account).
     */
    public function recordStatements(): void
    {
        $this->statementLog = [];
    }

    /**
     * Stop recording and return what was recorded since recordStatements(), in order.
     *
     * @return list<string>
     */
    public function recordedStatements(): array
    {
        $log = $this->statementLog ?? [];
        $this->statementLog = null;

        return $log;
    }

    public function inTransaction(): bool
    {
        return $this->pdo !== null && $this->pdo->inTransaction();
    }

    /**
     * Close the connection now instead of when this object is destroyed (a long-running
     * process, bin/worker.php, releases each pass's connection explicitly). A later query
     * opens a new connection. Refused inside a transaction, which would be lost.
     */
    public function disconnect(): void
    {
        if ($this->inTransaction()) {
            throw new \LogicException('Cannot disconnect inside a transaction.');
        }
        // PDO closes the connection when its last reference goes; statements are never kept.
        $this->pdo = null;
        $this->savepointDepth = 0;
    }

    /**
     * Whether a connection is open (opened lazily by the first query).
     */
    public function isConnected(): bool
    {
        return $this->pdo !== null;
    }

    /**
     * Current database time as 'Y-m-d H:i:s' (consistent with stored DATETIME values).
     */
    public function now(): string
    {
        return (string) $this->fetchValue('SELECT DATE_FORMAT(NOW(), \'%Y-%m-%d %H:%i:%s\')');
    }

    /**
     * Build a "?, ?, ?" placeholder list for an IN (...) clause.
     *
     * @param array<mixed> $values
     */
    public static function placeholders(array $values): string
    {
        if ($values === []) {
            throw new \InvalidArgumentException('IN list must not be empty.');
        }

        return implode(', ', array_fill(0, count($values), '?'));
    }

    private static function assertIdentifier(string $name): void
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException("Invalid SQL identifier: {$name}");
        }
    }
}
