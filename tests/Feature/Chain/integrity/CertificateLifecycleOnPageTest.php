<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Integrity;

use App\Services\Chain\ChainActions;
use Tests\Support\CertificateFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;

/**
 * Path B saves stay automatic (docs/CHAIN-ARCHITECTURE.md §6, §20): an administrator's certificate issue or revocation
 * is queued for the worker, never signed in MetaMask, and the page the save lands on shows its Transaction Lifecycle
 * Indicator (queued → sent → confirmed), which wallet.js follows live. With the chain layer off the page is as before.
 */
final class CertificateLifecycleOnPageTest extends FeatureTestCase
{
    private CertificateFactory $certs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->certs = new CertificateFactory($this->factory);
    }

    /**
     * @param array<string, mixed> $s
     */
    private function approve(array $s): string
    {
        $requestId = $this->certs->request($s);
        $this->actingAs($s['admin_id']);
        $this->post('/admin/verification-requests/' . $requestId . '/review')->assertRedirect();
        $this->post('/admin/verification-requests/' . $requestId . '/approve')->assertRedirect('/admin/verification-requests/' . $requestId);

        return $requestId;
    }

    public function testTheIssueAndTheRevocationAreFollowedLiveOnThePageTheySavedTo(): void
    {
        $chain = ChainFake::install($this, $this->db);
        $s = $this->certs->scenario();
        $requestId = $this->approve($s);
        $page = '/admin/verification-requests/' . $requestId;
        $certificateId = (string) $this->db->fetchValue('SELECT id FROM certificates WHERE verification_request_id = ?', [$requestId]);
        $issue = (array) $this->db->fetchOne(
            'SELECT * FROM chain_anchors WHERE record_id = ? AND action = ?',
            [$certificateId, ChainActions::ISSUE_CERTIFICATE],
        );

        $this->get($page)->assertOk()->assertSee('Certificate on chain')
            ->assertSeeRaw('data-chain-anchor="' . $issue['id'] . '"')
            ->assertSeeRaw('data-chain-stage="queued"')
            ->assertSee('POTVMS signs it with its own key')
            ->assertDontSeeRaw('data-chain-autostart')
            ->assertDontSeeRaw('data-chain-send');
        // The indicator's own poll: the admin is the anchor's actor.
        $this->withHeaders(['Accept' => 'application/json'])->get('/chain/anchors/' . $issue['id'])->assertOk();

        $chain->confirm((string) $issue['id']);
        $this->get($page)->assertOk()->assertSeeRaw('data-chain-stage="confirmed"');

        $this->post('/admin/certificates/' . $certificateId . '/revoke', ['reason' => 'Suspected forged lease agreement.'])->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('Revocation on chain')->assertSeeRaw('data-chain-stage="queued"');
    }

    public function testWithTheChainLayerOffThePageIsUnchanged(): void
    {
        $s = $this->certs->scenario();
        $requestId = $this->approve($s);
        $this->get('/admin/verification-requests/' . $requestId)->assertOk()->assertDontSeeRaw('data-chain-action');
    }
}
