<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Ops;

use App\Services\Chain\ChainActions;
use App\Services\Chain\ReasonCodes;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\ChainOpsFactory;
use Tests\Support\FeatureTestCase;

/**
 * The embedded block explorer (/admin/chain/explorer; prompt "Embedded Block Explorer"): the latest blocks from the
 * node with their decoded POTVMS events and every wallet resolved to its role and account ("Tenant A (Tendai Moyo)
 * confirmed tenancy TN-…"), the honest labels (demo re-enactment, not prepared by POTVMS), the index when the node is
 * down, the JSON the page polls (shape, auth, no audit per poll), the search, and the role boundaries (TC15).
 */
final class BlockExplorerTest extends FeatureTestCase
{
    private ChainFake $chain;

    /**
     * Blocks 48 and 49 hold a tenancy's two-party attestation; block 45 an event POTVMS never prepared.
     *
     * @return array<string, mixed>
     */
    private function scenario(): array
    {
        $this->chain = ChainFake::install($this, $this->db);
        $this->chain->head(50);
        $ops = new ChainOpsFactory($this->factory, $this->chain);
        $s = $this->factory->activeTenancyScenario();
        $this->db->run('UPDATE users SET display_name = ? WHERE id = ?', ['Tendai Moyo', $s['tenant']['user_id']]);
        $this->db->run('UPDATE users SET display_name = ? WHERE id = ?', ['Farai Ncube', $s['landlord_id']]);
        $wallets = new ChainFactory($this->factory);
        $wallets->bind($s['tenant']['user_id'], ChainFactory::WALLETS['tenant'], ReasonCodes::ROLE_TENANT);
        $wallets->bind($s['landlord_id'], ChainFactory::WALLETS['landlord'], ReasonCodes::ROLE_LANDLORD);
        $key = '0x' . str_repeat('7a', 32);
        $proposed = $ops->confirmed(ChainActions::PROPOSE_TENANCY, 'tenancy', $s['tenancy_id'], [
            'key' => $key, 'landlord' => ChainFactory::WALLETS['landlord'], 'tenant' => ChainFactory::WALLETS['tenant'],
            'contentHash' => '0x' . str_repeat('c0', 32), 'startDate' => '1748728800', 'endDate' => '0',
        ], 48, ChainFactory::WALLETS['landlord'], 181513);
        $confirmed = $ops->confirmed(ChainActions::CONFIRM_TENANCY, 'tenancy', $s['tenancy_id'], [
            'key' => $key, 'tenant' => ChainFactory::WALLETS['tenant'], 'contentHash' => '0x' . str_repeat('c0', 32),
        ], 49, ChainFactory::WALLETS['tenant'], 129366);
        $stray = $ops->event('PropertyAnchor', 'PropertyAnchored', [
            'key' => '0x' . str_repeat('5e', 32), 'standHash' => '0x' . str_repeat('01', 32), 'contentHash' => '0x' . str_repeat('02', 32),
            'manager' => '0x1111111111111111111111111111111111111111',
        ], 45, '0x1111111111111111111111111111111111111111');

        return $s + [
            'reference' => (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$s['tenancy_id']]),
            'key' => $key,
            'proposed' => $proposed,
            'confirmed' => $confirmed,
            'stray' => $stray,
            'admin' => $this->factory->user('platform_admin'),
        ];
    }

    public function testTc15OnlyThePlatformAdminExploresTheChain(): void
    {
        $this->scenario();
        foreach (['institution.auditor', 'institution.verifier', 'institution.supervisor', 'landlord', 'institution.endorser'] as $role) {
            $this->actingAs($this->factory->user($role));
            $this->get('/admin/chain/explorer')->assertForbidden();
            $this->withHeaders(['Accept' => 'application/json'])->get('/admin/chain/explorer/blocks')->assertForbidden();
            $this->withHeaders([]);
        }
        $this->actingAs($this->factory->tenant()['user_id'])->get('/admin/chain/explorer')->assertForbidden();
        $this->asGuest()->get('/admin/chain/explorer/blocks')->assertRedirect('/login');
    }

    public function testTheLatestBlocksReadAsWhoDidWhatWithHonestLabels(): void
    {
        $s = $this->scenario();
        // By default only the blocks that hold a POTVMS event, from the index (a dev chain mines many empty blocks).
        $default = $this->actingAs($s['admin'])->get('/admin/chain/explorer')->assertOk()
            ->assertSee('POTVMS blocks')
            ->assertSee('from the index; empty blocks left out')
            ->assertSeeRaw('<a class="chip" href="' . e(url('/admin/chain/explorer')) . '" aria-current="true">Blocks with POTVMS events</a>')
            ->body();
        preg_match_all('/<li class="explorer-block[^"]*" data-block="(\d+)">/', $default, $withEvents);
        $this->assertSame([49, 48, 45], array_map('intval', $withEvents[1]));
        $this->assertStringContainsString('data-explorer-url="' . e(url('/admin/chain/explorer/blocks')) . '"', $default);

        // Every block, from the node.
        $page = $this->get('/admin/chain/explorer', ['filter' => 'all'])->assertOk()
            ->assertSee('Following the node')
            ->assertSee('Demo re-enactment')
            ->assertSee('Not prepared by POTVMS')
            ->assertSee('Empty block')
            ->assertSee('Wallets on this chain')
            ->assertSee('Older blocks');
        $body = $page->body();
        // Twelve blocks from the head down, newest first; the poll's markup contract.
        preg_match_all('/<li class="explorer-block[^"]*" data-block="(\d+)">/', $body, $blocks);
        $this->assertSame(range(50, 39), array_map('intval', $blocks[1]));
        $this->assertStringContainsString('data-explorer-after="50"', $body);
        $this->assertStringContainsString('data-explorer-url="' . e(url('/admin/chain/explorer/blocks', ['filter' => 'all'])) . '"', $body);
        $this->assertStringContainsString('/assets/js/chain/explorer.js', $body);
        // The tenant's own attestation, named by her demo wallet and her account, and the landlord's proposal.
        $this->assertStringContainsString(
            '<strong>Tenant A (Tendai Moyo)</strong> confirmed tenancy <span class="ref">' . e($s['reference']) . '</span>',
            $body,
        );
        $this->assertStringContainsString('<strong>Landlord A (Farai Ncube)</strong> proposed tenancy <span class="ref">' . e($s['reference'])
            . '</span> to Tenant A (Tendai Moyo)', $body);
        $this->assertStringContainsString($s['confirmed']['tx'], $body);
        $this->assertStringContainsString('129,366', $body, 'the gas its receipt recorded');
        $this->assertStringContainsString('Unlinked wallet 0x1111…1111', $body);
        $this->assertAudited('chain.explorer.view', 'success');

        // Older blocks, from a cursor.
        $older = $this->get('/admin/chain/explorer', ['filter' => 'all', 'before' => '39'])->assertOk()->assertSee('Back to the head')->body();
        preg_match_all('/data-block="(\d+)"/', $older, $more);
        $this->assertSame(range(38, 27), array_map('intval', $more[1]));
        $this->assertStringNotContainsString('data-explorer-url', $older, 'an older page does not follow the head');
    }

    public function testThePollAnswersNewBlocksAsJsonWithTheirRowAndIsNotAudited(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['admin'])->get('/admin/chain/explorer', ['filter' => 'all'])->assertOk();
        $views = $this->auditCount('chain.explorer.view');

        $json = $this->withHeaders(['Accept' => 'application/json'])
            ->get('/admin/chain/explorer/blocks', ['filter' => 'all', 'after' => '47'])->assertOk()->json();
        $this->assertSame(['enabled', 'source', 'reachable', 'head', 'blocks', 'gap', 'older'], array_keys($json));
        $this->assertTrue($json['enabled']);
        $this->assertSame('node', $json['source']);
        $this->assertSame(50, $json['head']);
        $this->assertFalse($json['gap']);
        $this->assertSame([50, 49, 48], array_column($json['blocks'], 'number'));
        $block = $json['blocks'][1];
        $this->assertSame(['number', 'hash', 'timestamp', 'iso', 'time', 'day', 'gas_used', 'tx_count', 'event_count', 'summary', 'more',
            'dev_chain', 'html'], array_keys($block));
        $this->assertSame(1, $block['tx_count']);
        $this->assertSame('Tenant A (Tendai Moyo) confirmed tenancy ' . $s['reference'], $block['summary']);
        $this->assertStringStartsWith('<li class="explorer-block" data-block="49">', trim($block['html']));
        $this->assertStringContainsString('Demo re-enactment', $block['html']);

        // Nothing new after the head; a head far ahead of the cursor says it skipped blocks.
        $this->assertSame([], $this->get('/admin/chain/explorer/blocks', ['filter' => 'all', 'after' => '50'])->assertOk()->json()['blocks']);
        $this->assertTrue($this->get('/admin/chain/explorer/blocks', ['filter' => 'all', 'after' => '3'])->json()['gap']);
        $indexed = $this->get('/admin/chain/explorer/blocks', ['after' => '0'])->json();
        $this->assertSame([49, 48, 45], array_column($indexed['blocks'], 'number'));
        $this->assertSame($views, $this->auditCount('chain.explorer.view'), 'the poll is the same view refreshing: never audited');
    }

    public function testWithTheNodeDownTheIndexAnswersAndSaysSo(): void
    {
        $s = $this->scenario();
        $this->chain->chainDown();
        $body = $this->actingAs($s['admin'])->get('/admin/chain/explorer', ['filter' => 'all'])->assertOk()
            ->assertSee('The node is unreachable')
            ->assertSee('empty blocks are not listed')
            ->body();
        preg_match_all('/<li class="explorer-block[^"]*" data-block="(\d+)">/', $body, $blocks);
        $this->assertSame([49, 48, 45], array_map('intval', $blocks[1]));
        $json = $this->withHeaders(['Accept' => 'application/json'])
            ->get('/admin/chain/explorer/blocks', ['filter' => 'all', 'after' => '0'])->json();
        $this->assertSame('index', $json['source']);
        $this->assertFalse($json['reachable']);
    }

    public function testTheSearchFindsTransactionsBlocksWalletsKeysAndReferences(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['admin']);

        $this->get('/admin/chain/explorer', ['query' => strtoupper($s['confirmed']['tx'])])->assertOk()
            ->assertSee('Transaction')
            ->assertSee('Mined in block 49.')
            ->assertSee('TenancyAttestation');
        $this->get('/admin/chain/explorer', ['query' => '48'])->assertOk()
            ->assertSee('Block 48')
            ->assertSeeRaw('<details class="explorer-block-details" open>');
        $this->get('/admin/chain/explorer', ['query' => ChainFactory::WALLETS['tenant']])->assertOk()
            ->assertSee('Tenant A (Tendai Moyo)')
            ->assertSee('Demo seed (a published development key)')
            ->assertSee('TENANT');
        $this->get('/admin/chain/explorer', ['query' => $s['key']])->assertOk()
            ->assertSee('Tenancy ' . $s['reference'])
            ->assertSee('2 transactions');
        $this->get('/admin/chain/explorer', ['query' => strtolower($s['reference'])])->assertOk()
            ->assertSee('Tenancy ' . $s['reference'])
            ->assertSee('Compare this record with the chain')
            ->assertSeeRaw('href="' . e(url('/admin/chain/integrity/tenancy/' . $s['tenancy_id'])) . '"');

        $this->get('/admin/chain/explorer', ['query' => 'nothing-by-this-name'])->assertOk()
            ->assertSee('Nothing on the chain matches');
        // Searches are audited with a digest, never the words searched for.
        $entries = $this->auditEntries('chain.explorer.search');
        $this->assertCount(6, $entries);
        $last = $entries[5];
        $this->assertSame('no_match', $last['outcome']);
        $this->assertNotEmpty($last['query_digest']);
        foreach ($entries as $entry) {
            $this->assertStringNotContainsString('nothing-by-this-name', (string) $entry['context']);
            $this->assertStringNotContainsString($s['reference'], (string) $entry['context']);
        }
    }

    public function testP29APrefixOfEightOrMoreHexDigitsFindsTransactionsAndRecordKeys(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['admin']);

        // One transaction starts with these digits: shown as if its whole hash had been typed (with or without 0x).
        $tx = (string) $s['confirmed']['tx'];
        $this->get('/admin/chain/explorer', ['query' => substr($tx, 0, 12)])->assertOk()
            ->assertSee('Mined in block 49.')
            ->assertSee('TenancyAttestation');
        $this->get('/admin/chain/explorer', ['query' => substr($tx, 2, 10)])->assertOk()->assertSee('Mined in block 49.');
        // One record key: the record, with both its transactions.
        $this->get('/admin/chain/explorer', ['query' => substr((string) $s['key'], 0, 14)])->assertOk()
            ->assertSee('Tenancy ' . $s['reference'])
            ->assertSee('2 transactions');
        // Two keys share the prefix: both listed together.
        $ops = new ChainOpsFactory($this->factory, $this->chain);
        $ops->event('PropertyAnchor', 'PropertyAnchored', [
            'key' => '0x7a7a7a7a' . str_repeat('00', 28), 'standHash' => '0x' . str_repeat('03', 32),
            'contentHash' => '0x' . str_repeat('04', 32), 'manager' => ChainFactory::WALLETS['landlord'],
        ], 46, ChainFactory::WALLETS['landlord']);
        $this->get('/admin/chain/explorer', ['query' => '0x7a7a7a7a'])->assertOk()
            ->assertSee('Hash prefix')
            ->assertSee('2 hashes start with 0x7a7a7a7a')
            ->assertSee('3 transactions');
        // Fewer than eight digits is not a prefix search.
        $this->get('/admin/chain/explorer', ['query' => '0x7a7a7a'])->assertOk()->assertSee('Nothing on the chain matches');
    }

    public function testP320APublishedDevelopmentKeyIsTaggedHoweverTheWalletWasLinked(): void
    {
        $s = $this->scenario();
        // The verifier's demo wallet, linked by signature (the wallet binding flow): its key is still a public one.
        $verifier = $this->factory->user('institution.verifier');
        $this->chain->bindWallet($verifier, ChainFactory::WALLETS['verifier'], ReasonCodes::ROLE_INSTITUTION);
        $ops = new ChainOpsFactory($this->factory, $this->chain);
        $ops->event('POTVMSRegistry', 'RoleGranted', [
            'account' => ChainFactory::WALLETS['verifier'], 'role' => ReasonCodes::ROLE_INSTITUTION,
        ], 44, ChainFactory::WALLETS['admin']);

        $body = $this->actingAs($s['admin'])->get('/admin/chain/explorer')->assertOk()->body();
        $this->assertStringContainsString('0x3e5e…f9a9</span> · 0 transactions · demo key', $body);
        $this->get('/admin/chain/explorer', ['query' => ChainFactory::WALLETS['verifier']])->assertOk()
            ->assertSee('Proved by signature (a published development key)');
        // An address outside the published set is never tagged.
        $this->assertStringContainsString('0x1111…1111</span> · 1 transaction · not linked', $body);
    }
}
