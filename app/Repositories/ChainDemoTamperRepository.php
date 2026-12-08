<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

/**
 * DEMO ONLY (docs/CHAIN-ARCHITECTURE.md §9, TC30). The one place in POTVMS that edits a tenancy behind its
 * service's back, the way an operator with raw database access could: a direct UPDATE of one committed column,
 * with no status history and no domain audit entry. It exists so the "Simulate tampering" control can prove that
 * the integrity layer detects exactly this.
 *
 * Used ONLY by App\Services\Chain\TamperSimulationService, which refuses unless the chain layer is on in demo
 * mode (APP_ENV=local and CHAIN_DEMO_MODE) and audits every use (chain.demo.tamper / chain.demo.restore).
 */
final class ChainDemoTamperRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The tenancy row, locked for the demo edit.
     *
     * @return array<string, mixed>|null
     */
    public function lockTenancy(string $id): ?array
    {
        return $this->db->fetchOne('SELECT id, reference, start_date, end_date, status FROM tenancies WHERE id = ? FOR UPDATE', [$id]);
    }

    /**
     * Rewrites the tenancy's start date directly (a back-dated residence claim). Returns the rows changed.
     */
    public function overwriteTenancyStartDate(string $id, string $startDate): int
    {
        return $this->db->run('UPDATE tenancies SET start_date = ? WHERE id = ?', [$startDate, $id])->rowCount();
    }
}
