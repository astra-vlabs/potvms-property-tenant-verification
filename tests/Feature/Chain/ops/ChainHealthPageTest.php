<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Ops;

use App\Services\Chain\ChainActions;
use App\Services\Chain\IntegrityHeartbeat;
use Tests\Support\ChainFake;
use Tests\Support\ChainOpsFactory;
use Tests\Support\FeatureTestCase;

/**
 * The chain health dashboard and the integrity heartbeat (/admin/chain, /audit/chain, /admin; prompt "Chain Health
 * Dashboard" and "Integrity Heartbeat"): honest off state, the tier's state from the node, the indexer (lag UNKNOWN
 * while it cannot see the node, §15 F3), the bridge and the queue, gas and the indicative cost at stated
 * assumptions, the heartbeat's day states from real runs, and the role boundaries (TC15).
 */
final class ChainHealthPageTest extends FeatureTestCase
{
    /**
     * The layer on with a small register: three confirmed anchors (gas 181,000 + 129,000 + 135,000), one queued,
     * one that failed on chain and one withdrawn before sending.
     *
     * @return array{chain: ChainFake, ops: ChainOpsFactory}
     */
    private function chainOn(): array
    {
        $chain = ChainFake::install($this, $this->db);
        $chain->head(50);
        $ops = new ChainOpsFactory($this->factory, $chain);
        $tenancy = 'a0000000-0000-4000-8000-000000000001';
        $certificate = 'a0000000-0000-4000-8000-000000000002';
        $ops->confirmed(ChainActions::PROPOSE_TENANCY, 'tenancy', $tenancy, [], 48, '0x22d491bde2303f2f43325b2108d26f1eaba1e32b', 181000);
        $ops->confirmed(ChainActions::CONFIRM_TENANCY, 'tenancy', $tenancy, [], 49, '0xd03ea8624c8c5987235048901fb614fdca89b117', 129000);
        $ops->confirmed(ChainActions::ISSUE_CERTIFICATE, 'certificate', $certificate, [], 50, ChainFake::SYSTEM_SIGNER, 135000);
        $ops->anchor(ChainActions::ISSUE_CERTIFICATE, 'certificate', 'a0000000-0000-4000-8000-000000000003', 'pending');
        $ops->anchor(ChainActions::REVOKE_CERTIFICATE, 'certificate', $certificate, 'failed', ['last_error' => 'CertificateNotValid']);
        $ops->anchor(ChainActions::CONFIRM_TENANCY, 'tenancy', 'a0000000-0000-4000-8000-000000000004', 'failed', ['last_error' => 'superseded']);

        return ['chain' => $chain, 'ops' => $ops];
    }

    public function testWithTheLayerOffEveryOpsPageSaysSoHonestlyAndTheDashboardIsUnchanged(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->get('/admin/chain')->assertOk()
            ->assertSee('The blockchain layer is switched off.')
            ->assertSee('Switch it on with')
            ->assertDontSee('Block height')
            ->assertDontSee('Integrity heartbeat');
        $this->get('/admin/chain/explorer')->assertOk()
            ->assertSee('The blockchain layer is switched off.')
            ->assertDontSee('data-explorer-url');
        $this->assertSame(
            ['enabled' => false, 'source' => null, 'reachable' => null, 'head' => null, 'blocks' => [], 'gap' => false],
            $this->withHeaders(['Accept' => 'application/json'])->get('/admin/chain/explorer/blocks')->assertOk()->json(),
        );
        $this->withHeaders([]);
        // Nothing changes on the dashboard while the layer is off (§7).
        $this->get('/admin')->assertOk()->assertDontSee('admin-heartbeat')->assertDontSee('What the indexer last reported');
        $this->assertAudited('chain.health.view', 'success');
        $this->assertAudited('chain.explorer.view', 'success');

        // The auditor reads the same honest page; how to switch it on is the administrator's business.
        $this->actingAs($this->factory->user('institution.auditor'))->get('/audit/chain')->assertOk()
            ->assertSee('The blockchain layer is switched off.')
            ->assertDontSee('Switch it on with');

        // With earlier real runs kept in the register, the off page still shows the heartbeat.
        $ops = new ChainOpsFactory($this->factory, ChainFake::install($this, $this->db, ['enabled' => false]));
        $ops->run(date('Y-m-d H:i:s', strtotime('-1 day')), 'cron', 'clean');
        $this->actingAs($admin)->get('/admin/chain')->assertOk()
            ->assertSee('The blockchain layer is switched off.')
            ->assertSee('The register matched the chain on the one day checked');
    }

    public function testTc15TheDashboardIsTheAdminsAndReadOnlyAnOversightAuditors(): void
    {
        $this->chainOn();
        $admin = $this->factory->user('platform_admin');
        $auditor = $this->factory->user('institution.auditor');
        $this->actingAs($admin)->get('/admin/chain')->assertOk()->assertSee('Block explorer');
        $this->get('/audit/chain')->assertOk();
        $this->actingAs($auditor)->get('/audit/chain')->assertOk()
            ->assertSee('Chain health')
            ->assertDontSee('Run the full check now')
            ->assertDontSee('/admin/chain/explorer');
        $this->get('/admin/chain')->assertForbidden();
        foreach (['tenant', 'landlord', 'institution.verifier', 'institution.officer', 'institution.supervisor', 'institution.endorser'] as $role) {
            $user = $role === 'tenant' ? $this->factory->tenant()['user_id'] : $this->factory->user($role);
            $this->actingAs($user)->get('/admin/chain')->assertForbidden();
            $this->get('/audit/chain')->assertForbidden();
        }
        // The record guard, past the role: an auditor of an institution without oversight access reads nothing.
        $notOversight = $this->factory->user('institution.auditor', [
            'institution_id' => $this->factory->institution('audit_body', 'validity'),
        ]);
        $this->actingAs($notOversight)->get('/audit/chain')->assertForbidden();
    }

    public function testTheTierTheQueueGasAndTheIndicativeCost(): void
    {
        $this->chainOn();
        $admin = $this->factory->user('platform_admin');
        $page = $this->actingAs($admin)->get('/admin/chain')->assertOk()
            ->assertSee('The chain is live and the index is caught up.')
            ->assertSee('Reachable · block 50')
            ->assertSee('Following · caught up')
            ->assertSee('caught up with the head')
            ->assertSee('Anchor success rate')
            ->assertSee('3 of 4 settled')          // 1 withdrawn before sending is not counted against the chain
            ->assertSee('1 withdrawn before sending')
            ->assertSee('CertificateNotValid')
            ->assertSee('queued for the system signer')
            ->assertSee('3 transactions in the last 48 hours')
            // Gas per call, live from the receipts, and the register's cost at the stated assumptions.
            ->assertSee('Tenancy proposed costs the most gas: 181,000 on average')
            ->assertSee('proposeTenancy')
            ->assertSee('445,000')
            ->assertSee('indicative, at 10 gwei and $2,500 per ETH')
            ->assertSee('$11')
            ->assertSee('Development chain: its gas costs nothing real.');
        $this->assertStringContainsString('<p class="sidebar-group" id="nav-group-1">Blockchain</p>', $page->body());
        $this->assertStringContainsString('<ul aria-labelledby="nav-group-1">', $page->body());
        $entry = $this->auditEntries('chain.health.view')[0];
        $context = json_decode((string) $entry['context'], true);
        $this->assertSame(
            ['enabled' => true, 'state' => 'healthy', 'reachable' => true, 'head' => 50, 'lag' => 0, 'waiting' => 1, 'failed' => 1],
            $context,
        );
    }

    public function testOutagesAreSaidHonestlyAndTheLagIsUnknownWithoutAWatchingIndexer(): void
    {
        ['chain' => $chain] = $this->chainOn();
        $admin = $this->factory->user('platform_admin');

        // TC35: the node stops answering; records still save and the queue says so.
        $chain->chainDown();
        $this->actingAs($admin)->get('/admin/chain')->assertOk()
            ->assertSee('The chain is unreachable.')
            ->assertSee('Records still save in POTVMS and wait to be anchored')
            ->assertSee('1 anchor is waiting')
            ->assertSee('Not answering');
        $chain->chainUp();

        // The indexer has not beaten for ten minutes: its lag is unknown, never "caught up" (§15 F3).
        $this->db->run(
            'UPDATE chain_state SET indexer_heartbeat_at = NOW() - INTERVAL 10 MINUTE, rpc_ok_at = NOW() - INTERVAL 10 MINUTE WHERE id = 1',
        );
        $this->get('/admin/chain')->assertOk()
            ->assertSee('The indexer has stopped.')
            ->assertSee('Stopped · lag unknown')
            ->assertSee('Unknown')
            ->assertDontSee('caught up with the head');

        // A development chain whose clock was moved ahead (evm_increaseTime) explains the status mismatches it causes.
        $chain->head(50);
        $chain->blockTime(time() + 90 * 86400);
        $this->get('/admin/chain')->assertOk()
            ->assertSee("The chain's clock is 90 days ahead of real time.")
            ->assertSee('its clock runs 90 days ahead');
    }

    public function testTheHeartbeatTakesEachDaysMostSeriousRegisterRunAndNeverADemoRun(): void
    {
        ['ops' => $ops] = $this->chainOn();
        $day = static fn (int $ago, string $time): string => date('Y-m-d', strtotime('-' . $ago . ' days')) . ' ' . $time;
        $ops->run($day(3, '02:00:00'), 'cron', 'clean');
        $ops->run($day(3, '15:10:00'), 'manual', 'mismatch', 12, 1);   // found later that day: the day is red
        $ops->run($day(2, '02:00:00'), 'cron', 'pending', 12, 0, 2);
        $ops->run($day(1, '11:00:00'), 'demo', 'mismatch', 1, 1);     // one record, a demo: not the register
        $ops->run($day(0, '02:00:00'), 'cron', 'error');
        $ops->run($day(0, '02:05:00'), 'manual', 'running');

        $hb = $this->container()->get(IntegrityHeartbeat::class)->build(date('Y-m-d H:i:s'));
        $states = array_map(static fn (array $d): string => $d['state'], $hb['daily']);
        $this->assertSame([
            date('Y-m-d', strtotime('-3 days')) => 'mismatch',
            date('Y-m-d', strtotime('-2 days')) => 'pending',
            date('Y-m-d') => 'error',
        ], $states);
        $this->assertSame(3, $hb['days_checked']);
        $this->assertSame(1, $hb['days_mismatch']);
        // The calendar starts at the first counted run (at least a month is drawn), not 13 weeks of "No check".
        $this->assertSame(4, $hb['days']);
        $this->assertSame(IntegrityHeartbeat::MIN_WEEKS, $hb['weeks']);
        $this->assertSame(
            '2 integrity runs: 1 mismatch found, 1 clean. The last at 15:10 (manual).',
            $hb['daily'][date('Y-m-d', strtotime('-3 days'))]['note'],
        );
        $this->assertSame('mismatch', IntegrityHeartbeat::dayState(['clean', 'error', 'mismatch', 'pending']));
        $this->assertNull(IntegrityHeartbeat::dayState(['running']));

        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->get('/admin/chain')->assertOk()
            ->assertSee('A mismatch was found on 1 of 3 days checked')
            ->assertSee('Mismatch found')
            ->assertSee('Chain not read')
            ->assertSee('Days with a mismatch');
        // The dashboard carries the same heartbeat (13 weeks) beside the chain at a glance, reading no node.
        $this->get('/admin')->assertOk()
            ->assertSee('admin-heartbeat')
            ->assertSee('What the indexer last reported')
            ->assertSee('Block 50, caught up');
    }

    public function testP02RunsOnAnEarlierChainInstanceAndTamperRehearsalsNeverColourADay(): void
    {
        ['chain' => $chain, 'ops' => $ops] = $this->chainOn();
        $genesis = $chain->deployment->genesisHash();
        $dead = '0x' . str_repeat('9d', 32);
        $at = static fn (int $ago, string $time): string => date('Y-m-d', strtotime('-' . $ago . ' days')) . ' ' . $time;
        $tenancy = 'a0000000-0000-4000-8000-0000000000aa';
        $broken = [
            'records' => [['type' => 'tenancy', 'id' => $tenancy, 'key' => '0x01', 'state' => 'mismatch', 'findings' => []]],
            'counts' => ['mismatch' => 1, 'batch_problems' => 0, 'anomalies' => 0],
        ];

        // Two days ago, on a chain instance since reset: a mismatch that concerns anchors which no longer exist.
        $ops->run($at(2, '08:09:05'), 'cron', 'mismatch', 190, 28, 0, ['chain' => ['genesis' => $dead]]);
        // Yesterday, the rehearsal on THIS instance: tamper (demo), a full run while broken, restore (demo).
        $here = ['chain' => ['genesis' => $genesis]];
        $one = $here + ['scope' => ['type' => 'tenancy', 'id' => $tenancy]];
        $ops->run($at(1, '07:20:19'), 'demo', 'mismatch', 1, 1, 0, $one + $broken);
        $ops->run($at(1, '07:20:20'), 'manual', 'mismatch', 192, 1, 0, $here + ['scope' => 'register'] + $broken);
        $ops->run($at(1, '07:20:34'), 'demo', 'clean', 1, 0, 0, $one);
        // Today, the nightly run on this instance: clean.
        $ops->run($at(0, '02:00:00'), 'cron', 'clean', 192, 0, 0, ['chain' => ['genesis' => $genesis]]);

        $hb = $this->container()->get(IntegrityHeartbeat::class)->build(date('Y-m-d H:i:s'), 26, $genesis);
        $this->assertSame([date('Y-m-d') => 'clean'], array_map(static fn (array $d): string => $d['state'], $hb['daily']));
        $this->assertSame(['earlier_instance' => 1, 'rehearsal' => 1], $hb['left_out']);
        $this->assertSame(0, $hb['days_mismatch']);
        $this->assertSame('clean', $hb['latest']['status']);

        // A real finding on this instance still turns the day red: a mismatch the demo did not cause...
        $other = $broken;
        $other['records'][0]['id'] = 'a0000000-0000-4000-8000-0000000000bb';
        $ops->run($at(0, '09:00:00'), 'manual', 'mismatch', 192, 1, 0, ['chain' => ['genesis' => $genesis]] + $other);
        $hb = $this->container()->get(IntegrityHeartbeat::class)->build(date('Y-m-d H:i:s'), 26, $genesis);
        $this->assertSame('mismatch', $hb['daily'][date('Y-m-d')]['state']);
        // ...and so does the tampered record once the rehearsal is over and it was put back: it is not under a tamper.
        $ops->run($at(0, '10:00:00'), 'cron', 'mismatch', 192, 1, 0, ['chain' => ['genesis' => $genesis]] + $broken);
        $hb = $this->container()->get(IntegrityHeartbeat::class)->build(date('Y-m-d H:i:s'), 26, $genesis);
        $this->assertSame(['earlier_instance' => 1, 'rehearsal' => 1], $hb['left_out']);

        // The pages: /admin/chain and /audit/chain name what was left out; /admin carries the same heartbeat.
        $this->db->run('DELETE FROM integrity_checks WHERE run_at >= ?', [$at(0, '09:00:00')]);
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->get('/admin/chain')->assertOk()
            ->assertSee('The register matched the chain on the one day checked')
            ->assertSee('Left out: 1 run on an earlier chain instance and 1 run during a tamper rehearsal');
        $this->actingAs($this->factory->user('institution.auditor'))->get('/audit/chain')->assertOk()
            ->assertSee('The register matched the chain on the one day checked');
        $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertSee('The register matched the chain on the one day checked')
            ->assertDontSee('A mismatch was found');
    }

    public function testP214TransactionsPerHourAreBarsWithTheAxisNamingDays(): void
    {
        $this->chainOn();
        $body = $this->actingAs($this->factory->user('platform_admin'))->get('/admin/chain')->assertOk()->body();
        preg_match('/<figure[^>]*id="chain-tx-hourly".*?<\/figure>/s', $body, $figure);
        $this->assertNotEmpty($figure);
        $this->assertStringContainsString('chart-bar', $figure[0]);
        $this->assertStringNotContainsString('chart-line', $figure[0]);
        // A day name at a midnight within the 48 hours, and no hour-by-hour tick labels.
        $this->assertStringContainsString('>' . date('D j M') . '</text>', $figure[0]);
        $this->assertDoesNotMatchRegularExpression('/class="chart-xtick[^"]*"[^>]*>(0[1-9]|1[013-9]|2[0-3]):00</', $figure[0]);
    }
}
