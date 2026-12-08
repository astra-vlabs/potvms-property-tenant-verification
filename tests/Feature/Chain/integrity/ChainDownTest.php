<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Integrity;

use App\Core\Container;
use App\Core\Crypto;
use App\Jobs\AnchorChainJob;
use App\Jobs\IntegrityCheckJob;
use App\Services\Chain\ChainActions;
use Tests\Support\CertificateFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\IntegrityFactory;

/**
 * TC35: with the chain stopped, records still save and are queued for anchoring, and the UI says so honestly;
 * when the chain comes back, the queue drains and the pages show the on-chain proof (docs/CHAIN-ARCHITECTURE.md §7).
 */
final class ChainDownTest extends FeatureTestCase
{
    public function testTc35ACertificateIssuedWhileTheChainIsDownSavesWaitsAndIsAnchoredLater(): void
    {
        $chain = ChainFake::install($this, $this->db);
        $it = new IntegrityFactory($this->factory, $chain, fn (): Container => $this->container());
        $it->emulate();
        $t = $it->anchoredTenancy();
        $it->sync();
        $chain->chainDown();

        // The admin approves: the certificate is issued in POTVMS at once.
        $certs = new CertificateFactory($this->factory);
        $requestId = $certs->request($t);
        $this->actingAs($t['admin_id']);
        $this->post('/admin/verification-requests/' . $requestId . '/review')->assertRedirect();
        $this->post('/admin/verification-requests/' . $requestId . '/approve')->assertRedirect()->follow()->assertOk();
        $certificate = (array) $this->db->fetchOne('SELECT * FROM certificates WHERE verification_request_id = ?', [$requestId]);
        $this->assertSame('valid', $certificate['status']);
        $token = $it->c()->get(Crypto::class)->decrypt((string) $certificate['token_encrypted']);
        $anchor = fn (): array => (array) $this->db->fetchOne(
            'SELECT * FROM chain_anchors WHERE record_type = ? AND record_id = ? AND action = ?',
            ['certificate', $certificate['id'], ChainActions::ISSUE_CERTIFICATE],
        );
        $this->assertSame('pending', $anchor()['status']);

        // The queue retries with back-off; nothing is lost and nothing is marked failed.
        $this->assertStringContainsString('retry later 1', $it->c()->get(AnchorChainJob::class)->run());
        $this->assertSame(['pending', 1, 'bridge_unavailable'], [$anchor()['status'], (int) $anchor()['attempts'], $anchor()['last_error']]);

        // The pages are honest: the register answers, the chain check is unavailable, the panel says "awaiting anchor".
        $this->asGuest()->get('/verify/' . $token)->assertOk()
            ->assertSee('Valid')
            ->assertSee('On-chain check unavailable');
        $this->actingAs($t['admin_id'])->get('/admin/chain/integrity', ['filter' => 'pending'])->assertOk()
            ->assertSee((string) $certificate['reference'])
            ->assertSee('Queued for the chain (issue certificate).');
        $this->get('/admin/verification-requests/' . $requestId)->assertOk()
            ->assertSee('Issue queued for the chain: the chain is not answering, it is retried automatically');
        $this->assertStringStartsWith('error:', $it->c()->get(IntegrityCheckJob::class)->run(), 'the chain half is retried later');

        // The chain is back: the queue drains, the indexer confirms, the proof appears.
        $chain->chainUp();
        $this->db->run('UPDATE chain_anchors SET next_attempt_at = NOW() WHERE id = ?', [$anchor()['id']]);
        $this->assertStringContainsString('anchors: submitted 1', $it->c()->get(AnchorChainJob::class)->run());
        $chain->confirm((string) $anchor()['id']);
        $it->sync();
        $this->assertSame('confirmed', $anchor()['status']);
        $this->asGuest()->get('/verify/' . $token)->assertOk()
            ->assertSee('Chain: Valid')
            ->assertSee('The chain agrees with the register.');
        $block = (int) $anchor()['block_number'];
        $this->actingAs($t['admin_id'])->get('/admin/verification-requests/' . $requestId)->assertOk()
            ->assertSee('Issue anchored in block ' . number_format($block))
            ->assertSee('Compare with the chain');
        $this->db->run('UPDATE integrity_checks SET run_at = DATE_SUB(run_at, INTERVAL 61 MINUTE)');
        $this->assertStringStartsWith('clean: 2 records (2 match', $it->c()->get(IntegrityCheckJob::class)->run());
    }
}
