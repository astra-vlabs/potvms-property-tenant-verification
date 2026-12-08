<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * chain_secrets (migration 177; docs/CHAIN-ARCHITECTURE.md §18): installation secrets of the chain layer, stored
 * encrypted. Rows are created once and never updated (key rotation re-encrypts them in place, the value stays).
 */
final class ChainSecretRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The secret's row (a plain consistent read), or null.
     *
     * @return array{id: string, name: string, secret_encrypted: string}|null
     */
    public function find(string $name): ?array
    {
        /** @var array{id: string, name: string, secret_encrypted: string}|null $row */
        $row = $this->db->fetchOne('SELECT id, name, secret_encrypted FROM chain_secrets WHERE name = ?', [$name]);

        return $row;
    }

    /**
     * The secret's row as committed now (a locking read), after insertIfMissing(): inside a transaction a plain read
     * would still see the snapshot taken before another transaction won the insert.
     *
     * @return array{id: string, name: string, secret_encrypted: string}|null
     */
    public function findCommitted(string $name): ?array
    {
        /** @var array{id: string, name: string, secret_encrypted: string}|null $row */
        $row = $this->db->fetchOne(
            'SELECT id, name, secret_encrypted FROM chain_secrets WHERE name = ? LOCK IN SHARE MODE',
            [$name],
        );

        return $row;
    }

    /**
     * Stores a secret unless one with that name exists already (the first writer wins).
     *
     * @param array{id: string, name: string, secret_encrypted: string} $row
     */
    public function insertIfMissing(array $row): void
    {
        $this->db->run(
            'INSERT IGNORE INTO chain_secrets (id, name, secret_encrypted) VALUES (?, ?, ?)',
            [$row['id'], $row['name'], $row['secret_encrypted']],
        );
    }
}
