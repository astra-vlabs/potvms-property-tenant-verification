<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\zrp;

use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainAutostart;
use Tests\Support\ZrpFactory;

/**
 * ZRP saves lead straight into their on-chain step (docs/CHAIN-ARCHITECTURE.md §20, TC32): the officer's submitted
 * request, and the supervisor's decision, extension and revocation, land on the page that renders the step with
 * data-chain-autostart, so MetaMask opens with the transaction; with no linked wallet the page links /account/wallet.
 */
final class ZrpSaveLeadsOnChainTest extends ZrpChainTestCase
{
    private const AUTOSTART = 'data-chain-autostart="1"';

    public function testASubmittedRequestOpensTheOfficersSignatureOnce(): void
    {
        $this->actingAs($this->team['officer_id'])->post('/zrp/requests', [
            'docket_reference' => ZrpFactory::DOCKET,
            'lawful_purpose' => ZrpFactory::PURPOSE,
            'authorisation_basis' => ZrpFactory::BASIS,
            'scope_identity_summary' => '1',
            'requested_expires_at' => date('Y-m-d\TH:i', strtotime('+10 days')),
            'subject_1_type' => 'national_id',
            'subject_1_identifier' => '70-111222 K 33',
            'subject_1_label' => 'Suspect Alpha',
        ])->assertRedirect();
        $id = (string) $this->db->fetchValue(
            'SELECT id FROM investigative_access_requests WHERE officer_user_id = ? ORDER BY created_at DESC, id DESC LIMIT 1',
            [$this->team['officer_id']],
        );
        $anchor = $this->latestAnchor($id, ChainActions::REQUEST_ACCESS);
        $this->get('/zrp/requests/' . $id)->assertOk()->assertSeeRaw('data-chain-anchor="' . $anchor['id'] . '"')->assertSeeRaw(self::AUTOSTART);
        $this->get('/zrp/requests/' . $id)->assertOk()->assertDontSeeRaw('data-chain-autostart');
    }

    public function testTheSupervisorsDecisionExtensionAndRevocationOpenMetaMask(): void
    {
        $id = $this->requestOnChain();
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, [
            'decision' => 'approve', 'approve_identity_summary' => '1', 'approve_current_residence' => '1', 'approve_tenancy_history' => '1',
        ])->assertRedirect('/zrp/review/' . $id)->follow()->assertSee('Sign your approval on chain')->assertSeeRaw(self::AUTOSTART);

        $granted = $this->grantOnChain();
        $extension = $this->zrp->extension($granted, $this->team['officer_id'], date('Y-m-d H:i:00', strtotime('+20 days')));
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/approvals/extensions/' . $extension, ['decision' => 'approve'])
            ->assertRedirect('/zrp/requests/' . $granted)->follow()->assertSee('Sign the extension on chain')->assertSeeRaw(self::AUTOSTART);

        $this->db->run("UPDATE chain_anchors SET status = 'failed', last_error = 'superseded' WHERE record_id = ? AND action = ?", [
            $granted, ChainActions::EXTEND_ACCESS,
        ]);
        $this->post('/zrp/grants/' . $granted . '/revoke', ['reason' => 'The case was solved this morning.'])
            ->assertRedirect('/zrp/requests/' . $granted)->follow()->assertSee('Sign the revocation on chain')->assertSeeRaw(self::AUTOSTART);
        $this->assertSame('revoked', $this->requestRow($granted)['status']);
    }

    public function testASupervisorWithoutAWalletIsLedToLinkOne(): void
    {
        $id = $this->requestOnChain();
        $this->actingAs($this->team['supervisor2_id'])->post('/zrp/review/' . $id, [
            'decision' => 'approve', 'approve_identity_summary' => '1', 'approve_current_residence' => '1', 'approve_tenancy_history' => '1',
        ])->assertRedirect('/zrp/review/' . $id)->follow()->assertSee('Link your wallet')->assertSeeRaw('/account/wallet"');
        $this->assertSame('pending', $this->requestRow($id)['status'], 'a decision exists only on chain');

        $granted = $this->grantOnChain();
        $this->actingAs($this->team['supervisor2_id'])->post('/zrp/grants/' . $granted . '/revoke', ['reason' => 'Handed to another station.'])
            ->assertRedirect('/zrp/grants')->follow()->assertSee(ChainAutostart::WALLET_MESSAGE)->assertSee('Link your wallet');
        $this->assertSame('revoked', $this->requestRow($granted)['status'], 'the revocation still ends access at once');
    }
}
