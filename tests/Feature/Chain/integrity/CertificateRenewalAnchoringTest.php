<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Integrity;

use App\Services\Chain\AnchorQueueService;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainErrorText;
use App\Services\Chain\ReasonCodes;
use Tests\Support\CertificateFactory;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\IntegrityFactory;

/**
 * Review finding (medium, "Certificates / renewal"): a certificate issued between a MySQL-first renewal and its
 * on-chain re-commit asked for more than the on-chain term, the contract refused it (CertificateOutlivesTenancy),
 * and the anchor-chain job failed it for good, while the public page kept saying "not anchored yet".
 * CHAIN-ARCHITECTURE.md §18: the issue waits ('tenancy_term_behind') while the tenancy's term on chain is behind
 * MySQL, and a renewal applied on chain queues again any issue that had failed that way.
 */
final class CertificateRenewalAnchoringTest extends FeatureTestCase
{
    private ChainFake $chain;
    private IntegrityFactory $it;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = ChainFake::install($this, $this->db);
        $this->it = new IntegrityFactory($this->factory, $this->chain, fn () => $this->container());
    }

    /**
     * @return array<string, mixed>
     */
    private function anchor(string $id): array
    {
        return (array) $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$id]);
    }

    /**
     * A tenancy on chain ending in 20 days, and a certificate of it queued for issue (not sent yet).
     *
     * @return array{tenancy: array<string, mixed>, certificate: array<string, mixed>, issue: string}
     */
    private function queuedIssue(bool $renewedInMysqlFirst): array
    {
        $t = $this->it->anchoredTenancy(['end_date' => date('Y-m-d', strtotime('+20 days'))]);
        if ($renewedInMysqlFirst) {
            // TenancyService::renew saves the new end date in MySQL at once; its chain re-commit follows later.
            $this->db->run('UPDATE tenancies SET end_date = ? WHERE id = ?', [date('Y-m-d', strtotime('+380 days')), $t['tenancy_id']]);
        }
        $certificate = (new CertificateFactory($this->factory))->certificate($t, [
            'expires_at' => date('Y-m-d H:i:s', strtotime('+90 days')),
        ]);
        $issue = $this->it->c()->get(AnchorService::class)->prepare(
            ChainActions::ISSUE_CERTIFICATE,
            ['id' => $certificate['id']],
            $this->it->actor($t['admin_id']),
        );

        return ['tenancy' => $t, 'certificate' => $certificate, 'issue' => $issue->id];
    }

    private function contractRefusesTheTerm(): void
    {
        $this->chain->answerNext('/anchor/certificate', 409, [
            'error' => 'CONTRACT_REVERT', 'message' => 'execution reverted', 'revert' => ['name' => 'CertificateOutlivesTenancy'],
        ]);
    }

    private function queue(): AnchorQueueService
    {
        return $this->it->c()->get(AnchorQueueService::class);
    }

    public function testAnIssueRefusedWhileTheRenewalIsNotOnChainWaitsInsteadOfFailingForGood(): void
    {
        $s = $this->queuedIssue(true);
        $this->contractRefusesTheTerm();

        $counts = $this->queue()->submitDue($this->chain->deployment);

        $this->assertSame(1, $counts['rescheduled']);
        $anchor = $this->anchor($s['issue']);
        $this->assertSame(['pending', 'tenancy_term_behind'], [$anchor['status'], $anchor['last_error']]);
        $this->assertNotNull($anchor['next_attempt_at'], 'it is tried again with back-off');
        $this->assertStringContainsString('renewal on chain', (string) ChainErrorText::for('tenancy_term_behind'));

        // Once the chain holds the renewal, the next attempt goes through.
        $this->db->run('UPDATE chain_anchors SET next_attempt_at = NOW() WHERE id = ?', [$s['issue']]);
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertSame('submitted', $this->anchor($s['issue'])['status']);
    }

    public function testWithoutAPendingRenewalTheRefusalIsStillAPermanentFailure(): void
    {
        $s = $this->queuedIssue(false);
        $this->contractRefusesTheTerm();

        $this->queue()->submitDue($this->chain->deployment);

        $anchor = $this->anchor($s['issue']);
        $this->assertSame(['failed', 'CertificateOutlivesTenancy'], [$anchor['status'], $anchor['last_error']]);
    }

    public function testARenewalAppliedOnChainQueuesAgainTheIssuesThatFailedOnTheOldTerm(): void
    {
        // An issue that failed for good on the old term (as it did before §18).
        $s = $this->queuedIssue(false);
        $this->contractRefusesTheTerm();
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertSame('failed', $this->anchor($s['issue'])['status']);

        // The landlord renews: MySQL first, then the re-commit signed from the landlord's wallet and confirmed.
        $t = $s['tenancy'];
        $this->db->run('UPDATE tenancies SET end_date = ? WHERE id = ?', [date('Y-m-d', strtotime('+380 days')), $t['tenancy_id']]);
        $this->chain->bindWallet($t['landlord_id'], ChainFactory::WALLETS['landlord'], ReasonCodes::ROLE_LANDLORD);
        $renewal = $this->it->c()->get(AnchorService::class)->prepare(
            ChainActions::RENEW_TENANCY,
            ['id' => $t['tenancy_id']],
            $this->it->actor($t['landlord_id']),
        );
        $this->chain->confirm($renewal->id);
        $this->it->sync();

        $issues = $this->db->fetchAll(
            'SELECT * FROM chain_anchors WHERE record_id = ? AND action = ? ORDER BY created_at, id',
            [$s['certificate']['id'], ChainActions::ISSUE_CERTIFICATE],
        );
        $this->assertCount(2, $issues);
        $requeued = $issues[1]['id'] === $s['issue'] ? $issues[0] : $issues[1];
        $this->assertSame(['pending', 'B'], [$requeued['status'], $requeued['signing_path']]);
        $this->assertNotNull($requeued['next_attempt_at'], 'the anchor-chain job sends it');
        $this->assertAudited('chain.anchor.requeue', 'success', $s['certificate']['id']);

        // Applying the renewal again changes nothing: one requeue, never two.
        $this->it->sync();
        $this->assertSame(1, $this->auditCount('chain.anchor.requeue'));
    }
}
