<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * settings key/value table and the verification_purposes reference list.
 */
final class SettingsRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->fetchAll('SELECT `key`, value, description, updated_by, updated_at FROM settings ORDER BY `key`');
    }

    public function get(string $key): ?string
    {
        $value = $this->db->fetchValue('SELECT value FROM settings WHERE `key` = ?', [$key]);

        return $value === null ? null : (string) $value;
    }

    public function update(string $key, string $value, string $updatedBy): void
    {
        $this->db->run('UPDATE settings SET value = ?, updated_by = ? WHERE `key` = ?', [$value, $updatedBy, $key]);
    }

    /**
     * Every verification purpose, active or not, in display order (the admin settings page).
     * With $forUpdate the rows are locked, so the "at least one active" rule holds under
     * concurrent saves.
     *
     * @return list<array{code: string, label: string, requires_text: int, active: int, sort_order: int}>
     */
    public function allPurposes(bool $forUpdate = false): array
    {
        /** @var list<array{code: string, label: string, requires_text: int, active: int, sort_order: int}> */
        return $this->db->fetchAll(
            'SELECT code, label, requires_text, active, sort_order FROM verification_purposes ORDER BY sort_order, code'
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
    }

    public function updatePurpose(string $code, string $label, bool $active, bool $requiresText): void
    {
        $this->db->run(
            'UPDATE verification_purposes SET label = ?, active = ?, requires_text = ? WHERE code = ?',
            [$label, $active ? 1 : 0, $requiresText ? 1 : 0, $code],
        );
    }

    /**
     * @return list<array{code: string, label: string, requires_text: int}>
     */
    public function activePurposes(): array
    {
        /** @var list<array{code: string, label: string, requires_text: int}> */
        return $this->db->fetchAll(
            'SELECT code, label, requires_text FROM verification_purposes WHERE active = 1 ORDER BY sort_order, label'
        );
    }
}
