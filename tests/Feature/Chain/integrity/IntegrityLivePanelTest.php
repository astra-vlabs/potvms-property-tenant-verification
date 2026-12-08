<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Integrity;

use App\Core\Container;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ReasonCodes;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\IntegrityFactory;

/**
 * The live tamper-detection panel (stage 7; docs/CHAIN-INTEGRITY.md §7; TC30, TC15): the record page's live check
 * (GET /admin/chain/integrity/{type}/{id}/check), the demo controls answering JSON to the page's script, the
 * redesigned integrity page (the verdict, every record as one square by type, the demo spotlight) and the panel
 * embedded on a property's and a certificate's own admin pages.
 */
final class IntegrityLivePanelTest extends FeatureTestCase
{
    private function chainOn(bool $demo = false): IntegrityFactory
    {
        $chain = ChainFake::install($this, $this->db);
        if ($demo) {
            IntegrityFactory::demoMode($this);
        }
        $it = new IntegrityFactory($this->factory, $chain, fn (): Container => $this->container());
        $it->emulate();

        return $it;
    }

    public function testWithTheChainLayerOffTheLiveCheckDoesNotExist(): void
    {
        $admin = $this->factory->user('platform_admin');
        $tenancy = $this->factory->activeTenancyScenario()['tenancy_id'];

        $this->actingAs($admin)->get('/admin/chain/integrity/tenancy/' . $tenancy . '/check')->assertNotFound();
        $this->get('/admin/chain/integrity/tenancy/' . $tenancy . '/check', ['panel' => '1'])->assertNotFound();
    }

    public function testTc15OnlyThePlatformAdminReachesTheLiveCheck(): void
    {
        $it = $this->chainOn(true);
        $t = $it->anchoredTenancy();
        $path = '/admin/chain/integrity/tenancy/' . $t['tenancy_id'] . '/check';
        foreach (
            [
            $this->factory->tenant()['user_id'],
            $t['landlord_id'],
            $this->factory->user('institution.verifier'),
            $this->factory->user('institution.auditor'),
            $this->factory->user('institution.officer'),
            $this->factory->user('institution.supervisor'),
            ] as $user
        ) {
            $this->actingAs($user)->get($path)->assertForbidden();
            $this->actingAs($user)->get($path, ['panel' => '1'])->assertForbidden();
        }
        $this->actingAs($t['admin_id'])->get($path)->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->get('/admin/chain/integrity/nonsense/' . $t['tenancy_id'] . '/check')->assertNotFound();
        $this->get('/admin/chain/integrity/tenancy/00000000-0000-4000-8000-000000000000/check')->assertNotFound();
    }

    public function testTc30TheLiveCheckSeesAnEditMadeBehindPotvmsBackAndOnlyThenFetchesThePanel(): void
    {
        $it = $this->chainOn();
        $t = $it->anchoredTenancy(['start_date' => '2026-04-01']);
        $it->sync();
        $path = '/admin/chain/integrity/tenancy/' . $t['tenancy_id'] . '/check';

        $page = $this->actingAs($t['admin_id'])->get('/admin/chain/integrity/tenancy/' . $t['tenancy_id'])->assertOk()
            ->assertSee('Verified against block')
            ->assertSee('Matches the chain')
            ->assertSeeRaw('data-iv-live')
            ->assertSeeRaw('data-iv-check-url="' . e(url($path)) . '"')
            ->assertSeeRaw('js/chain/integrity-live.js');
        preg_match('/data-iv-live[^>]*data-iv-fingerprint="([0-9a-f]{24})"/', $page->body(), $m);
        $this->assertNotEmpty($m, 'the page carries the fingerprint the script starts from');

        $inspections = $this->auditCount('chain.integrity.inspect');
        $clean = $this->get($path)->assertOk()->json();
        $this->assertSame(
            ['state', 'fingerprint', 'checked_at', 'content_hash', 'recomputed', 'block_number', 'codes', 'fields'],
            array_keys($clean),
        );
        $this->assertSame(['match', $m[1], [], []], [$clean['state'], $clean['fingerprint'], $clean['codes'], $clean['fields']]);
        $this->assertSame($clean['content_hash'], $clean['recomputed']);
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', (string) $clean['content_hash']);
        $this->assertIsInt($clean['block_number']);
        $this->assertSame($inspections, $this->auditCount('chain.integrity.inspect'), 'a poll shows no value and is not audited');

        // Someone with raw database access edits the row: the next poll sees it, with the field NAME only.
        $this->db->run('UPDATE tenancies SET start_date = ? WHERE id = ?', ['2026-01-01', $t['tenancy_id']]);
        $body = $this->get($path)->assertOk()->body();
        $seen = json_decode($body, true);
        $this->assertSame(['mismatch', ['commitment_mismatch'], ['start_date']], [$seen['state'], $seen['codes'], $seen['fields']]);
        $this->assertNotSame($clean['fingerprint'], $seen['fingerprint']);
        $this->assertNotSame($seen['content_hash'], $seen['recomputed']);
        $this->assertStringNotContainsString('2026-01-01', $body, 'never a value');
        $this->assertStringNotContainsString('2026-04-01', $body);

        // The page then fetches the panel itself: red, with the diff, audited with the field names.
        $panel = $this->get($path, ['panel' => '1'])->assertOk()->json();
        $this->assertSame(['state', 'fingerprint', 'checked_at', 'html'], array_keys($panel));
        $this->assertSame(['mismatch', $seen['fingerprint']], [$panel['state'], $panel['fingerprint']]);
        $expected = ['Tampered: no longer matches block', 'What changed', 'start_date', '2026-04-01', '2026-01-01', 'data-iv-state="mismatch"'];
        foreach ($expected as $text) {
            $this->assertStringContainsString($text, (string) $panel['html']);
        }
        $this->assertStringNotContainsString('<html', (string) $panel['html'], 'the panel alone, not a page');
        $entry = $this->auditEntries('chain.integrity.inspect');
        $context = json_decode((string) $entry[count($entry) - 1]['context'], true);
        $this->assertSame(['mismatch', ['start_date'], 'page'], [$context['state'], $context['fields'], $context['view']]);
        $this->assertStringNotContainsString('2026-01-01', (string) $entry[count($entry) - 1]['context']);
    }

    public function testTc30TheDemoControlsAnswerTheLivePanelsScriptInJson(): void
    {
        $it = $this->chainOn(true);
        $t = $it->anchoredTenancy(['start_date' => '2026-04-01']);
        $it->sync();
        $page = '/admin/chain/integrity/tenancy/' . $t['tenancy_id'];

        $this->actingAs($t['admin_id'])->get($page)->assertOk()
            ->assertSeeRaw('data-iv-demo="tamper"')
            ->assertSee('Simulate tampering');

        $tampered = $this->withHeaders(['Accept' => 'application/json'])->post($page . '/tamper')->assertOk()->json();
        $this->assertSame(
            ['ok' => true, 'action' => 'tamper', 'field' => 'start_date', 'days' => 90, 'check' => 'mismatch'],
            array_diff_key($tampered, ['message' => 1]),
        );
        $this->assertSame('2026-01-01', $this->db->fetchValue('SELECT start_date FROM tenancies WHERE id = ?', [$t['tenancy_id']]));
        $this->assertAudited('chain.demo.tamper', 'success', $t['tenancy_id']);
        $this->assertSame('mismatch', $this->get($page . '/check')->json()['state']);
        $this->assertStringContainsString('data-iv-demo="restore"', (string) $this->get($page . '/check', ['panel' => '1'])->json()['html']);

        $restored = $this->post($page . '/restore')->assertOk()->json();
        $this->assertSame([true, 'restore', 'clean'], [$restored['ok'], $restored['action'], $restored['check']]);
        $this->assertSame('match', $this->get($page . '/check')->json()['state']);

        // Restoring what already matches is refused, as JSON the script can show.
        $refused = $this->post($page . '/restore');
        $refused->assertStatus(422);
        $this->assertSame(['ok' => false, 'message' => 'The start date already matches what was anchored on chain.'], $refused->json());
        $this->withHeaders([]);
    }

    public function testTheIntegrityPageLeadsWithTheVerdictAndShowsEveryRecordAsOneSquareByType(): void
    {
        $it = $this->chainOn(true);
        $t = $it->anchoredTenancy();
        $second = $it->anchoredTenancy();
        $it->issuedCertificate($t);
        $it->sync();
        $reference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$t['tenancy_id']]);

        $body = $this->actingAs($t['admin_id'])->get('/admin/chain/integrity')->assertOk()
            ->assertSee('Every anchored record matches its commitment.')
            ->assertSeeRaw('iv-verdict is-match')
            ->assertSee('Every anchored record, one square each')
            ->assertSeeRaw('/admin/chain/integrity?type=tenancy#integrity-records')
            ->assertSeeRaw('/admin/chain/integrity?type=certificate#integrity-records')
            ->assertSee('Live tamper demonstration')
            ->body();
        $this->assertMatchesRegularExpression('#/admin/chain/integrity/tenancy/(' . $t['tenancy_id'] . '|' . $second['tenancy_id'] . ')"#', $body);

        // One type only: the list shows that type, its chips count within it.
        $typed = $this->get('/admin/chain/integrity', ['type' => 'certificate'])->assertOk()
            ->assertSee('Certificates on chain')
            ->body();
        $list = substr($typed, (int) strpos($typed, 'id="integrity-records"'));
        $this->assertSame(1, substr_count($list, 'chain-integrity-row '));
        $this->assertStringNotContainsString($reference, $list, 'no tenancy in the certificates list');
        $this->get('/admin/chain/integrity', ['type' => 'nonsense'])->assertRedirect('/admin/chain/integrity');

        // Tampered: the verdict turns red and names it; the demo spotlight offers to restore it.
        $this->db->run('UPDATE tenancies SET start_date = DATE_SUB(start_date, INTERVAL 90 DAY) WHERE id = ?', [$t['tenancy_id']]);
        $this->get('/admin/chain/integrity')->assertOk()
            ->assertSee('Tamper detected')
            ->assertSeeRaw('iv-verdict is-mismatch')
            ->assertSee('1 anchored record no longer matches the chain.')
            ->assertSee('is tampered right now: restore it and its panel turns green.')
            ->assertSeeRaw('/admin/chain/integrity/tenancy/' . $t['tenancy_id'] . '"');
    }

    public function testWhatOnlyAFullCheckCanSeeKeepsTheVerdictRedUntilTheNextFullCheck(): void
    {
        $it = $this->chainOn();
        $t = $it->anchoredTenancy();
        $certificate = $it->issuedCertificate($t);
        $it->sync();
        // The chain reads the certificate REVOKED while the register holds it valid: a status disagreement, which the
        // live list (register against anchors) cannot see; only a run that reads the chain can.
        $it->certificateStatus[$certificate['key']] = 3;
        $this->actingAs($t['admin_id'])->post('/admin/chain/integrity/run')->assertRedirect('/admin/chain/integrity');

        $this->get('/admin/chain/integrity')->assertOk()
            ->assertSeeRaw('iv-verdict is-drift')
            ->assertSee('The last full check found 1 problem with the chain.')
            ->assertSee('Certificate ' . $certificate['reference'])
            ->assertSee('Status differs: the register says valid, the chain revoked.')
            ->assertSee('Run the full check again')
            ->assertDontSee('they match their commitments again now');

        // Once the chain agrees again, the next full run clears it (the first run moved a minute back: runs are ordered
        // by their start time, to the second).
        $this->db->run(
            'UPDATE integrity_checks
                SET run_at = DATE_SUB(run_at, INTERVAL 1 MINUTE), finished_at = DATE_SUB(finished_at, INTERVAL 1 MINUTE)',
        );
        $it->certificateStatus[$certificate['key']] = 1;
        $this->post('/admin/chain/integrity/run');
        $this->get('/admin/chain/integrity')->assertOk()
            ->assertSeeRaw('iv-verdict is-match')
            ->assertSee('Every anchored record matches its commitment.')
            // What the last full run read is labelled as such, never as live (review P2-12).
            ->assertSee('Chain read at the last full check')
            ->assertSee('Audit batch roots at the last full check');
    }

    public function testThePanelIsEmbeddedOnAnAnchoredPropertysAndCertificatesOwnAdminPages(): void
    {
        $it = $this->chainOn();
        $t = $it->anchoredTenancy();
        $certificate = $it->issuedCertificate($t);
        $request = $it->c()->get(AnchorService::class)->prepare(
            ChainActions::IMPORT_PROPERTY,
            ['id' => $t['property_id']],
            $it->actor($t['admin_id']),
            ['manager' => null, 'endorsed' => false],
        );
        $it->chain->confirm($request->id);
        $it->sync();

        $this->actingAs($t['admin_id'])->get('/admin/properties/' . $t['property_id'])->assertOk()
            ->assertSeeRaw('iv-panel is-match iv-panel-embed')
            ->assertSeeRaw('/admin/chain/integrity/property/' . $t['property_id'])
            ->assertSee('Open the live comparison with the chain')
            ->assertSee('Transfer management');
        $this->get('/admin/verification-requests/' . $certificate['request_id'])->assertOk()
            ->assertSeeRaw('iv-panel is-match iv-panel-embed')
            ->assertSeeRaw('/admin/chain/integrity/certificate/' . $certificate['id']);
        $this->assertSame(0, $this->auditCount('chain.integrity.inspect'), 'a matching embed shows no values and is not an inspection');

        // A property never anchored has no panel.
        $other = $this->factory->property($t['institution_id'], $t['landlord_id']);
        $this->get('/admin/properties/' . $other)->assertOk()->assertDontSee('iv-panel-embed');
    }

    public function testWithTheChainLayerOffTheRecordPagesHaveNoPanel(): void
    {
        $scenario = $this->factory->activeTenancyScenario();
        $admin = $this->factory->user('platform_admin');

        $this->actingAs($admin)->get('/admin/properties/' . $scenario['property_id'])->assertOk()->assertDontSee('iv-panel');
    }

    public function testP213EachChainWriteNamesTheWalletThatSignedItAsTheExplorerDoes(): void
    {
        $it = $this->chainOn();
        $t = $it->anchoredTenancy();
        // A personal (Path A) write signed by the landlord's demo wallet, linked to his account.
        $landlord = $this->factory->user('landlord', ['display_name' => 'Farai Ncube']);
        (new ChainFactory($this->factory))->bind($landlord, ChainFactory::WALLETS['landlord'], ReasonCodes::ROLE_LANDLORD);
        $this->db->run(
            'UPDATE chain_anchors SET signing_path = ?, signer_address = ? WHERE id = ?',
            ['A', ChainFactory::WALLETS['landlord'], $t['anchor_id']],
        );

        $this->actingAs($t['admin_id'])->get('/admin/chain/integrity/tenancy/' . $t['tenancy_id'])->assertOk()
            ->assertSee('Signed by')
            ->assertSee('Landlord A (Farai Ncube)')
            ->assertDontSee("The person's wallet");
    }
}
