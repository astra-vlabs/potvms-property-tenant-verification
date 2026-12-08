<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Integrity;

use App\Core\Container;
use App\Jobs\IntegrityCheckJob;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use Tests\Support\CertificateFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\IntegrityFactory;

/**
 * The admin integrity panel (/admin/chain/integrity; docs/CHAIN-ARCHITECTURE.md §9): TC30 through the UI, with the
 * demo-only "Simulate tampering" control, the honest states of records not on chain yet (TC35), and the routes'
 * role boundaries (TC15).
 */
final class IntegrityPanelTest extends FeatureTestCase
{
    private ?IntegrityFactory $it = null;

    private function chainOn(bool $demo = false): IntegrityFactory
    {
        $chain = ChainFake::install($this, $this->db);
        if ($demo) {
            IntegrityFactory::demoMode($this);
        }
        $this->it = new IntegrityFactory($this->factory, $chain, fn (): Container => $this->container());
        $this->it->emulate();

        return $this->it;
    }

    public function testWithTheChainLayerOffThePanelSaysSoAndNothingRuns(): void
    {
        $admin = $this->factory->user('platform_admin');
        $tenancy = $this->factory->activeTenancyScenario()['tenancy_id'];

        $this->actingAs($admin)->get('/admin/chain/integrity')->assertOk()
            ->assertSee('The blockchain layer is switched off.')
            ->assertDontSee('Run the full check now');
        $this->post('/admin/chain/integrity/run')->assertNotFound();
        $this->get('/admin/chain/integrity/tenancy/' . $tenancy)->assertNotFound();
        $this->post('/admin/chain/integrity/tenancy/' . $tenancy . '/tamper')->assertNotFound();
        $this->assertSame('chain layer off', $this->container()->get(IntegrityCheckJob::class)->run());
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM integrity_checks'));
    }

    public function testTc15OnlyThePlatformAdminReachesThePanel(): void
    {
        $it = $this->chainOn(true);
        $t = $it->anchoredTenancy();
        $routes = [
            ['GET', '/admin/chain/integrity'],
            ['GET', '/admin/chain/integrity/tenancy/' . $t['tenancy_id']],
            ['POST', '/admin/chain/integrity/run'],
            ['POST', '/admin/chain/integrity/tenancy/' . $t['tenancy_id'] . '/tamper'],
            ['POST', '/admin/chain/integrity/tenancy/' . $t['tenancy_id'] . '/restore'],
        ];
        $others = [
            $this->factory->tenant()['user_id'],
            $t['landlord_id'],
            $this->factory->user('institution.verifier'),
            $this->factory->user('institution.auditor'),
            $this->factory->user('institution.supervisor'),
        ];
        foreach ($others as $user) {
            foreach ($routes as [$method, $path]) {
                $this->actingAs($user)->send($method, $path)->assertForbidden();
            }
        }
        $this->actingAs($t['admin_id'])->get('/admin/chain/integrity')->assertOk();
        $this->get('/admin/chain/integrity/tenancy/' . $t['tenancy_id'])->assertOk();
        $this->get('/admin/chain/integrity/nonsense/' . $t['tenancy_id'])->assertNotFound();
        $this->assertAudited('chain.integrity.inspect', 'success', $t['tenancy_id']);
    }

    public function testTheListPutsWhatNeedsAPersonFirstAndStaysHonestAboutRecordsNotOnChain(): void
    {
        $it = $this->chainOn();
        $tampered = $it->anchoredTenancy();
        $clean = $it->anchoredTenancy();
        $it->sync();
        $certs = new CertificateFactory($this->factory);
        $queued = $certs->certificate($clean);
        $refused = $certs->certificate($clean);
        $anchors = $it->c()->get(AnchorService::class);
        $anchors->prepare(ChainActions::ISSUE_CERTIFICATE, ['id' => $queued['id']], null);
        $failed = $anchors->prepare(ChainActions::ISSUE_CERTIFICATE, ['id' => $refused['id']], null);
        $it->chain->revert($failed->id, 'TenancyNotActive');
        $this->db->run('UPDATE tenancies SET start_date = DATE_SUB(start_date, INTERVAL 30 DAY) WHERE id = ?', [$tampered['tenancy_id']]);
        $reference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$tampered['tenancy_id']]);

        $body = $this->actingAs($clean['admin_id'])->get('/admin/chain/integrity')->assertOk()
            ->assertSee('Tamper detected')
            ->assertSee('1 anchored record no longer matches the chain.')
            ->assertSee('Changed since it was anchored: start date.')
            ->assertSee('Awaiting anchor')
            ->assertSee('Queued for the chain (issue certificate).')
            ->assertSee('Not anchored')
            ->assertSee('The chain did not take it (TenancyNotActive).')
            ->body();
        // What needs a person first: the tampered tenancy is the first row.
        $rows = explode('chain-integrity-row ', $body);
        $this->assertStringContainsString('is-mismatch', $rows[1]);
        $this->assertStringContainsString($reference, $rows[1]);
        $pending = $this->actingAs($clean['admin_id'])->get('/admin/chain/integrity', ['filter' => 'pending'])->assertOk()
            ->assertSee((string) $queued['reference'])->body();
        $this->assertStringNotContainsString('chain-integrity-row is-mismatch', $pending, 'only the rows of the filter');
        $this->assertAudited('chain.integrity.view', 'success');
    }

    public function testTc30SimulatedTamperingTurnsTheRecordRedAndRestoreTurnsItBack(): void
    {
        $it = $this->chainOn(true);
        $t = $it->anchoredTenancy(['start_date' => '2026-04-01']);
        $it->sync();
        $page = '/admin/chain/integrity/tenancy/' . $t['tenancy_id'];

        $this->actingAs($t['admin_id'])->get($page)->assertOk()
            ->assertSee('Matches the chain')
            ->assertSee('Simulate tampering');

        $this->post($page . '/tamper')->assertRedirect($page)->follow()->assertOk()
            ->assertSee('Tampered')
            ->assertSee('The register no longer says what was anchored.')
            ->assertSee('start_date')
            ->assertSee('2026-04-01')
            ->assertSee('2026-01-01')
            ->assertSee('Restore the anchored value');
        $this->assertSame('2026-01-01', $this->db->fetchValue('SELECT start_date FROM tenancies WHERE id = ?', [$t['tenancy_id']]));
        $entry = $this->auditEntries('chain.demo.tamper')[0];
        $this->assertSame(['field' => 'start_date', 'anchor_id' => $t['anchor_id'], 'demo' => true], json_decode((string) $entry['context'], true));
        $check = (array) $this->db->fetchOne('SELECT * FROM integrity_checks WHERE trigger_source = ? ORDER BY run_at DESC LIMIT 1', ['demo']);
        $this->assertSame(['mismatch', 1, 1], [$check['status'], (int) $check['records_checked'], (int) $check['mismatches_found']]);
        $this->assertStringNotContainsString('2026-04-01', (string) $check['report_json']);
        $this->assertStringNotContainsString('2026-01-01', (string) $this->db->fetchValue(
            'SELECT context FROM audit_logs WHERE action = ? AND subject_id = ? ORDER BY created_at DESC LIMIT 1',
            ['chain.integrity.inspect', $t['tenancy_id']],
        ));
        $this->get('/admin/chain/integrity')->assertSee('1 anchored record no longer matches the chain.');

        $this->post($page . '/restore')->assertRedirect($page)->follow()->assertOk()
            ->assertSee('Matches the chain')
            ->assertSee('Restored: the start date is back to the value anchored on chain.');
        $this->assertSame('2026-04-01', $this->db->fetchValue('SELECT start_date FROM tenancies WHERE id = ?', [$t['tenancy_id']]));
        $this->assertAudited('chain.demo.restore', 'success', $t['tenancy_id']);
        $statuses = array_column($this->db->fetchAll('SELECT status FROM integrity_checks WHERE trigger_source = ?', ['demo']), 'status');
        sort($statuses);
        $this->assertSame(['clean', 'mismatch'], $statuses, 'one demo check red, then one green');
    }

    public function testSimulatedTamperingDoesNotExistOutsideDemoMode(): void
    {
        $it = $this->chainOn();
        $t = $it->anchoredTenancy();
        $page = '/admin/chain/integrity/tenancy/' . $t['tenancy_id'];

        $this->actingAs($t['admin_id'])->get($page)->assertOk()->assertDontSee('Simulate tampering');
        $this->post($page . '/tamper')->assertNotFound();
        $this->assertSame(0, $this->auditCount('chain.demo.tamper'));
    }

    public function testTheFullCheckRunsOnDemand(): void
    {
        $it = $this->chainOn();
        $t = $it->anchoredTenancy();
        $it->issuedCertificate($t);
        $it->sync();

        $this->actingAs($t['admin_id'])->post('/admin/chain/integrity/run')->assertRedirect('/admin/chain/integrity')->follow()
            ->assertSee('Integrity check complete: all 2 anchored records and 0 audit batches match the chain.')
            ->assertSee('Every anchored record matches its commitment.')
            ->assertSee('Manual');
        $this->assertSame('clean', $this->db->fetchValue('SELECT status FROM integrity_checks WHERE trigger_source = ?', ['manual']));
    }
}
