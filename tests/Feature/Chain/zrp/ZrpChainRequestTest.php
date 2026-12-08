<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\zrp;

use App\Services\Chain\Abi;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainAutostart;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRecordBuilder;
use Tests\Support\ZrpFactory;

/**
 * The officer's request on chain (docs/CHAIN-ZRP.md; FR13, FR16): with the chain layer on, the pending request is
 * stored in MySQL first, whatever the chain says, and requestAccess is attached for the officer's own wallet
 * (Path A): the request key, the salted commitment as docketHash, the scope bits and the expiry, and nothing
 * that could identify anyone. A refusal (no wallet, a revert the preflight found, an unreachable node) never
 * undoes the request: it is audited, shown honestly, and the step can be prepared again from the request page.
 */
final class ZrpChainRequestTest extends ZrpChainTestCase
{
    private const NID = '70-111222 K 33';

    /**
     * @return array<string, string>
     */
    private function form(): array
    {
        return [
            'docket_reference' => ZrpFactory::DOCKET,
            'lawful_purpose' => ZrpFactory::PURPOSE,
            'authorisation_basis' => ZrpFactory::BASIS,
            'scope_identity_summary' => '1',
            'scope_current_residence' => '1',
            'requested_expires_at' => date('Y-m-d\TH:i', strtotime('+10 days')),
            'subject_1_type' => 'national_id',
            'subject_1_identifier' => self::NID,
            'subject_1_label' => 'Suspect Alpha',
        ];
    }

    private function submitted(): string
    {
        return (string) $this->db->fetchValue(
            'SELECT id FROM investigative_access_requests WHERE officer_user_id = ? ORDER BY created_at DESC, id DESC LIMIT 1',
            [$this->team['officer_id']],
        );
    }

    public function testASubmittedRequestIsStoredAndOfferedForTheOfficersSignature(): void
    {
        $response = $this->actingAs($this->team['officer_id'])->post('/zrp/requests', $this->form());

        $id = $this->submitted();
        $response->assertRedirect('/zrp/requests/' . $id);
        $this->assertSame('pending', $this->requestRow($id)['status'], 'the request is saved in MySQL first');
        $anchor = $this->latestAnchor($id, ChainActions::REQUEST_ACCESS);
        $this->assertSame(
            ['A', 'pending', self::OFFICER_WALLET, $this->team['officer_id'], 'InvestigativeAccess', 'requestAccess'],
            [$anchor['signing_path'], $anchor['status'], $anchor['signer_address'], $anchor['actor_user_id'],
                $anchor['contract_name'], $anchor['function_name']],
        );
        $this->assertNull($anchor['next_attempt_at'], 'the officer\'s wallet sends it, never the system');

        $call = Abi::decodeFunctionCall($this->chain->deployment->function('InvestigativeAccess', 'requestAccess'), (string) $anchor['calldata']);
        $row = $this->requestRow($id);
        $this->assertSame(ChainKeys::zrpRequestKey($id), $call['key']);
        $this->assertSame($anchor['content_hash'], $call['docketHash'], 'the docket hash is the request\'s salted commitment');
        $this->assertSame(3, (int) $call['scopeMask'], 'identity summary (1) and current residence (2)');
        $this->assertSame(ChainKeys::datetimeToChain((string) $row['requested_expires_at']), (int) $call['expiresAt']);
        $this->assertSame(
            ChainRecordBuilder::requestDigest(self::OFFICER_WALLET, (string) $anchor['content_hash'], 3, (int) $call['expiresAt']),
            $anchor['expected_digest'],
            'the digest a supervisor will pin (§12 F1)',
        );
        $this->assertAudited('zrp.chain.prepare', 'success', $id);

        $page = $this->actingAs($this->team['officer_id'])->get('/zrp/requests/' . $id)->assertOk();
        $page->assertSee('Record this request on chain')->assertSeeRaw('data-chain-action')
            ->assertSeeRaw('data-chain-anchor="' . $anchor['id'] . '"')->assertSee('On-chain record')->assertSee('Not on chain yet');
    }

    public function testNoPersonalDataLeavesMysqlWithTheRequest(): void
    {
        $this->actingAs($this->team['officer_id'])->post('/zrp/requests', $this->form());
        $id = $this->submitted();
        $anchor = $this->latestAnchor($id, ChainActions::REQUEST_ACCESS);
        $audit = json_encode($this->db->fetchAll(
            "SELECT action, context FROM audit_logs WHERE action LIKE 'zrp.chain.%' OR action = 'chain.anchor.prepare'",
        ));
        $normalisedId = strtoupper(str_replace([' ', '-'], '', self::NID));
        foreach ([ZrpFactory::DOCKET, 'CR123', ZrpFactory::PURPOSE, ZrpFactory::BASIS, 'Suspect Alpha', $normalisedId] as $secret) {
            foreach ([(string) $anchor['calldata'], (string) $anchor['record_key'], (string) $audit] as $public) {
                $this->assertStringNotContainsStringIgnoringCase($secret, $public);
                $this->assertStringNotContainsString(bin2hex($secret), $public);
            }
        }
        $this->assertStringNotContainsString(ZrpFactory::DOCKET, (string) $anchor['canonical_encrypted'], 'the canonical JSON is stored encrypted');
    }

    public function testAnOfficerWithoutAWalletStillSubmitsAndCanRecordTheRequestLater(): void
    {
        $this->db->run('DELETE FROM chain_accounts WHERE user_id = ?', [$this->team['officer_id']]);

        $this->actingAs($this->team['officer_id'])->post('/zrp/requests', $this->form())->follow()
            ->assertSee(ChainAutostart::WALLET_MESSAGE)->assertSee('Link your wallet')->assertSeeRaw('/account/wallet"');
        $id = $this->submitted();
        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertSame([], $this->anchorsOf($id), 'nothing was prepared');
        $refusal = $this->auditEntries('zrp.chain.refused');
        $this->assertCount(1, $refusal);
        $this->assertSame(['step' => 'request', 'reason' => 'wallet_unbound'], json_decode((string) $refusal[0]['context'], true));

        $this->chain->bindWallet($this->team['officer_id'], self::OFFICER_WALLET, \App\Services\Chain\ReasonCodes::ROLE_ZRP_OFFICER);
        $this->actingAs($this->team['officer_id'])->post('/zrp/requests/' . $id . '/chain/request')
            ->assertRedirect('/zrp/requests/' . $id)->follow()->assertSee('ready to sign on chain')->assertSeeRaw('data-chain-action');
        $this->assertCount(1, $this->anchorsOf($id, ChainActions::REQUEST_ACCESS));
    }

    public function testAPreflightRevertIsRefusedBeforeAnythingIsOffered(): void
    {
        $this->chain->onView('InvestigativeAccess', 'requestAccess', static function (array $args): array {
            throw new \App\Services\Chain\ChainRpcException(
                'eth_call: execution reverted',
                3,
                Abi::selector('InvalidExpiry(uint64)') . substr(Abi::encode(['uint64'], [(int) $args['expiresAt']]), 2),
            );
        });

        $this->actingAs($this->team['officer_id'])->post('/zrp/requests', $this->form())->follow()
            ->assertSee('The contract would refuse this transaction')->assertSee('at most 30 days');
        $id = $this->submitted();
        $this->assertSame('pending', $this->requestRow($id)['status'], 'the request is kept');
        $this->assertSame([], $this->anchorsOf($id), 'the refused anchor was rolled back');
        $this->assertSame('InvalidExpiry', json_decode((string) $this->auditEntries('zrp.chain.refused')[0]['context'], true)['reason']);
    }

    public function testAnUnreachableChainNeverLosesTheRequest(): void
    {
        $this->chain->chainDown();

        $this->actingAs($this->team['officer_id'])->post('/zrp/requests', $this->form())->follow()
            ->assertSee('not reachable right now');
        $id = $this->submitted();
        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertSame([], $this->anchorsOf($id));
        $this->assertAudited('zrp.chain.refused', 'failed', $id);

        $this->chain->chainUp();
        $this->actingAs($this->team['officer_id'])->post('/zrp/requests/' . $id . '/chain/request')->assertRedirect('/zrp/requests/' . $id);
        $this->assertCount(1, $this->anchorsOf($id, ChainActions::REQUEST_ACCESS));
    }

    public function testTheChainCapsTheAccessWindowAtThirtyDays(): void
    {
        $this->db->run('UPDATE settings SET value = ? WHERE `key` = ?', ['60', 'zrp_max_access_days']);

        $this->actingAs($this->team['officer_id'])->get('/zrp/requests/new')->assertOk()->assertSee('At most 30 days from now');
        $form = ['requested_expires_at' => date('Y-m-d\TH:i', strtotime('+45 days'))] + $this->form();
        $this->actingAs($this->team['officer_id'])->post('/zrp/requests', $form)->assertRedirect('/zrp/requests/new');
        $this->assertAudited('zrp.request.submit', 'failed');
        $this->assertSame(0, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM investigative_access_requests WHERE officer_user_id = ?',
            [$this->team['officer_id']],
        ), 'more than the contract\'s 30 days is refused before anything is stored');
    }

    public function testTheRecordRouteIsTheOwningOfficersOnly(): void
    {
        $id = $this->zrp->request($this->team['officer_id']);

        $this->actingAs($this->team['officer2_id'])->post('/zrp/requests/' . $id . '/chain/request')->assertForbidden();
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/requests/' . $id . '/chain/request')->assertForbidden();
        $this->actingAs($this->factory->user('institution.auditor'))->post('/zrp/requests/' . $id . '/chain/request')->assertForbidden();
        $this->assertSame([], $this->anchorsOf($id));

        $decided = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id']);
        $this->actingAs($this->team['officer_id'])->post('/zrp/requests/' . $decided . '/chain/request')
            ->assertRedirect('/zrp/requests/' . $decided)->follow()->assertSee('Only a request awaiting a decision');
        $this->assertSame([], $this->anchorsOf($decided));
    }

    public function testARequestAlreadyOnChainIsNotPreparedTwice(): void
    {
        $id = $this->requestOnChain();

        $this->actingAs($this->team['officer_id'])->post('/zrp/requests/' . $id . '/chain/request')
            ->assertRedirect('/zrp/requests/' . $id)->follow()->assertSee('The chain already holds this request')
            ->assertSee('Requested on chain')->assertDontSee('Prepare the request for signing');
        $this->assertCount(1, $this->anchorsOf($id, ChainActions::REQUEST_ACCESS));
    }
}
