<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use App\Core\Container;
use App\Core\RequestContext;
use App\Jobs\ExpireInvestigativeAccessJob;
use App\Jobs\SendInvestigativeNoticesJob;
use App\Services\Mailer;
use Tests\Support\ZrpFactory;

/**
 * Shared scenario for the §5.9 tenant notice tests (Notices*Test): a ZRP team, a grant whose
 * case the officer has actually viewed, and helpers to end access and run the jobs.
 * Use from a FeatureTestCase and call setUpNotices() in setUp().
 */
trait NoticesScenario
{
    private ZrpFactory $zrp;

    /** @var array{institution_id: string, officer_id: string, officer2_id: string, supervisor_id: string, supervisor2_id: string} */
    private array $team;

    private function setUpNotices(): void
    {
        $this->zrp = new ZrpFactory($this->factory);
        $this->team = $this->zrp->team();
    }

    /**
     * An active grant naming one resident tenant (approved), whose case the officer has viewed.
     *
     * @param array<string, mixed> $overrides columns of investigative_access_requests
     * @return array{request_id: string, subject_id: string, resident: array<string, mixed>}
     */
    private function viewedGrant(array $overrides = [], ?array $resident = null): array
    {
        $resident ??= $this->zrp->residentTenant();
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], $overrides, [
            ['national_id' => $resident['tenant']['national_id'], 'label' => 'Witness Alpha'],
        ]);
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk();

        return [
            'request_id' => $id,
            'subject_id' => (string) $this->db->fetchValue('SELECT id FROM investigative_access_subjects WHERE request_id = ?', [$id]),
            'resident' => $resident,
        ];
    }

    /**
     * The officer closes the case (ends access now).
     */
    private function closeCase(string $requestId): void
    {
        $this->actingAs($this->team['officer_id'])->post('/zrp/cases/' . $requestId . '/close')->assertRedirect('/zrp/requests/' . $requestId);
    }

    /**
     * A viewed grant whose case is closed and whose notice is already due.
     *
     * @return array{request_id: string, subject_id: string, notice_id: string, resident: array<string, mixed>}
     */
    private function dueNotice(?array $resident = null): array
    {
        $grant = $this->viewedGrant([], $resident);
        $this->closeCase($grant['request_id']);
        $noticeId = (string) $this->noticeFor($grant['subject_id'])['id'];
        $this->db->run('UPDATE investigative_access_notices SET due_at = ? WHERE id = ?', [date('Y-m-d H:i:s', strtotime('-1 minute')), $noticeId]);

        return $grant + ['notice_id' => $noticeId];
    }

    /**
     * The notice row of a subject.
     *
     * @return array<string, mixed>
     */
    private function noticeFor(string $subjectId): array
    {
        $row = $this->db->fetchOne('SELECT * FROM investigative_access_notices WHERE subject_id = ?', [$subjectId]);
        $this->assertNotNull($row, 'Expected a tenant notice for the subject.');

        return $row;
    }

    private function noticeCount(string $requestId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM investigative_access_notices WHERE request_id = ?', [$requestId]);
    }

    /**
     * Run the send-investigative-notices job as cron would; returns [summary, mail sent].
     *
     * @return array{0: string, 1: list<array<string, mixed>>}
     */
    private function runSendJob(): array
    {
        $container = $this->cliContainer('send-investigative-notices');
        $summary = $container->get(SendInvestigativeNoticesJob::class)->run();

        return [$summary, $container->get(Mailer::class)->sent()];
    }

    private function runExpireJob(): string
    {
        return $this->cliContainer('expire-investigative-access')->get(ExpireInvestigativeAccessJob::class)->run();
    }

    private function cliContainer(string $job): Container
    {
        $container = $this->container();
        $container->get(RequestContext::class)->setCli($job);

        return $container;
    }

    private function setSetting(string $key, string $value): void
    {
        $this->db->run('UPDATE settings SET value = ? WHERE `key` = ?', [$value, $key]);
    }
}
