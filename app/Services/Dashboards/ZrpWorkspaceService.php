<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\AuthUser;
use App\Services\InvestigativeAccessService;
use App\Services\InvestigativeCaseService;
use DateTimeImmutable;

/**
 * The ZRP list pages that show grants as cards with the time left on each (§5.9, FR14, FR15).
 *
 * Authorisation, scope and the audit entry stay in the existing services: the officer's
 * active cases come from InvestigativeCaseService::activeCases (guard `list-own`, audited
 * `zrp.case.list`), the supervisor's grants from InvestigativeAccessService::activeGrants
 * (guard `supervise`, audited `zrp.grant.list`). This class only adds the grant window
 * (ZrpGrantWindow) to rows the viewer already sees.
 */
final class ZrpWorkspaceService
{
    public function __construct(
        private readonly InvestigativeCaseService $cases,
        private readonly InvestigativeAccessService $access,
    ) {
    }

    /**
     * The officer's own active cases (soonest end first), each with its window.
     *
     * @return list<array<string, mixed>>
     */
    public function cases(AuthUser $officer, ?DateTimeImmutable $now = null): array
    {
        return $this->withWindows($this->cases->activeCases($officer), $now ?? new DateTimeImmutable());
    }

    /**
     * The supervisor's institution's active grants (soonest end first), each with its window.
     *
     * @return list<array<string, mixed>>
     */
    public function grants(AuthUser $supervisor, ?DateTimeImmutable $now = null): array
    {
        return $this->withWindows($this->access->activeGrants($supervisor), $now ?? new DateTimeImmutable());
    }

    /**
     * One active case (InvestigativeCaseService::viewCase: guard `access`, audited per subject
     * as `zrp.access.view`) plus the time left on its grant.
     *
     * @return array<string, mixed>
     */
    public function caseView(AuthUser $officer, string $id, ?DateTimeImmutable $now = null): array
    {
        $data = $this->cases->viewCase($officer, $id);
        $data['window'] = ZrpGrantWindow::of($data['request'], $now ?? new DateTimeImmutable());

        return $data;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withWindows(array $rows, DateTimeImmutable $now): array
    {
        // The repositories already order grants by expiry, soonest first.
        return array_map(static fn (array $row): array => $row + ['window' => ZrpGrantWindow::of($row, $now)], $rows);
    }
}
