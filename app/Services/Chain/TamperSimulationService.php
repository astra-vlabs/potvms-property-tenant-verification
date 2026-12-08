<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\ChainDemoTamperRepository;
use App\Repositories\IntegrityRepository;
use App\Services\Audit;
use App\Services\Guards\ChainIntegrityGuard;

/**
 * "Simulate tampering" (docs/CHAIN-ARCHITECTURE.md §9, TC30): the defence demo's thirty seconds. It edits one
 * committed field of an anchored tenancy directly in SQL (back-dating its start, as someone with raw database
 * access could), then runs a targeted integrity check (trigger 'demo'), so the admin integrity panel turns red
 * with the changed field named. restore() puts the field back to the value the anchored snapshot holds, and the
 * panel turns green again: the chain never changed, only the register did.
 *
 * Available ONLY in demo mode (ChainMode::demoMode(): the chain layer on, CHAIN_DEMO_MODE and APP_ENV=local);
 * otherwise it does not exist (404). Only the platform admin (ChainIntegrityGuard demo.tamper), and every use is
 * audited (chain.demo.tamper / chain.demo.restore, with the field NAME, never a value) in the same transaction
 * as the edit, so the demo itself leaves a trail.
 */
final class TamperSimulationService
{
    /** The committed field the demo edits, and how far it is moved back. */
    public const FIELD = 'start_date';
    public const BACKDATE_DAYS = 90;

    private const TENANCY_COMMITS = [ChainActions::PROPOSE_TENANCY, ChainActions::IMPORT_TENANCY, ChainActions::RENEW_TENANCY];

    public function __construct(
        private readonly Database $db,
        private readonly ChainMode $mode,
        private readonly ChainIntegrityGuard $guard,
        private readonly ChainDemoTamperRepository $tamper,
        private readonly IntegrityRepository $repo,
        private readonly IntegrityChecker $checker,
        private readonly Audit $audit,
    ) {
    }

    public function available(): bool
    {
        return $this->mode->demoMode();
    }

    /**
     * Back-dates an anchored tenancy's start date behind the service's back, then checks it.
     *
     * @return array<string, mixed> the demo integrity check (IntegrityChecker::run)
     */
    public function tamper(AuthUser $admin, string $tenancyId): array
    {
        $this->authorize($admin);
        $this->db->transaction(function () use ($tenancyId): void {
            [$row, $anchor] = $this->anchoredTenancy($tenancyId);
            $moved = (new \DateTimeImmutable((string) $row['start_date']))->modify('-' . self::BACKDATE_DAYS . ' days')->format('Y-m-d');
            $this->tamper->overwriteTenancyStartDate($tenancyId, $moved);
            $this->audit->record('chain.demo.tamper', 'tenancy', $tenancyId, context: [
                'field' => self::FIELD,
                'anchor_id' => (string) $anchor['id'],
                'demo' => true,
            ]);
        });

        return $this->checker->run('demo', $admin, ['tenancy', $tenancyId]);
    }

    /**
     * Puts the demo field back to the value the anchored snapshot holds, then checks it.
     *
     * @return array<string, mixed> the demo integrity check
     */
    public function restore(AuthUser $admin, string $tenancyId): array
    {
        $this->authorize($admin);
        $this->db->transaction(function () use ($tenancyId): void {
            [$row, $anchor] = $this->anchoredTenancy($tenancyId);
            $committed = $this->checker->snapshot($anchor)[self::FIELD] ?? null;
            if (!is_string($committed) || ChainKeys::parseDate($committed) === null) {
                throw ValidationException::withMessage(
                    'tamper',
                    'The anchored snapshot of this tenancy cannot be read, so there is nothing to restore from.',
                    self::page($tenancyId),
                );
            }
            if ((string) $row['start_date'] === $committed) {
                throw ValidationException::withMessage(
                    'tamper',
                    'The start date already matches what was anchored on chain.',
                    self::page($tenancyId),
                );
            }
            $this->tamper->overwriteTenancyStartDate($tenancyId, $committed);
            $this->audit->record('chain.demo.restore', 'tenancy', $tenancyId, context: [
                'field' => self::FIELD,
                'anchor_id' => (string) $anchor['id'],
                'demo' => true,
            ]);
        });

        return $this->checker->run('demo', $admin, ['tenancy', $tenancyId]);
    }

    private function authorize(AuthUser $admin): void
    {
        $this->guard->authorize($admin, 'demo.tamper', []);
        if (!$this->mode->demoMode()) {
            throw HttpException::notFound('Simulated tampering exists only in demo mode.');
        }
    }

    /**
     * The locked tenancy and its current confirmed commitment (the demo needs something anchored to break).
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function anchoredTenancy(string $tenancyId): array
    {
        $row = $this->tamper->lockTenancy($tenancyId) ?? throw HttpException::notFound('Tenancy not found.');
        $anchors = $this->repo->confirmedCommitmentsOf('tenancy', (string) $row['id'], self::TENANCY_COMMITS);
        $anchor = $anchors === [] ? null : $anchors[count($anchors) - 1];
        if ($anchor === null) {
            throw ValidationException::withMessage(
                'tamper',
                'This tenancy is not anchored on chain yet, so there is nothing to compare an edit with.',
                self::page($tenancyId),
            );
        }

        return [$row, $anchor];
    }

    private static function page(string $tenancyId): string
    {
        return '/admin/chain/integrity/tenancy/' . $tenancyId;
    }
}
