<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\zrp;

use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ReasonCodes;
use App\Services\Chain\Zrp\ZrpChainRefusedException;

/**
 * TC32 — a ZRP officer can never decide their own investigative access request; separation of duties is enforced
 * twice with the blockchain layer on (docs/CHAIN-ZRP.md; §4.2, FR14):
 *  1. in POTVMS: the role middleware and InvestigativeAccessGuard refuse the officer, and the CHECK constraint
 *     chk_iar_not_self_decided refuses the row even to raw SQL;
 *  2. on chain: InvestigativeAccess.decide reverts with SelfDecision when msg.sender is the wallet that made the
 *     request, whoever holds that wallet now (the contract's own Hardhat tests prove it on the real contract;
 *     here the node answers as the contract does, on the sender alone).
 * POTVMS refuses to offer a decision whose signer would be the requesting wallet, the preflight of the exact
 * prepared call shows the revert, a mined self-decision reverts and changes nothing, and even a confirmed one
 * could not be applied (the guard, then the CHECK constraint).
 */
final class ZrpChainSeparationOfDutiesTest extends ZrpChainTestCase
{
    public function testTc32TheDatabaseFlowStillRefusesTheOfficer(): void
    {
        $id = $this->requestOnChain();

        $this->actingAs($this->team['officer_id'])->post('/zrp/review/' . $id, ['decision' => 'approve', 'approve_identity_summary' => '1'])
            ->assertForbidden();
        // The officer promoted to supervisor still never decides a request they submitted.
        $this->db->run('UPDATE users SET institution_role = ? WHERE id = ?', ['supervisor', $this->team['officer_id']]);
        $this->actingAs($this->team['officer_id'])->get('/zrp/review/' . $id)->assertForbidden();
        $this->actingAs($this->team['officer_id'])->post('/zrp/review/' . $id, ['decision' => 'approve', 'approve_identity_summary' => '1'])
            ->assertForbidden();
        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertSame([], $this->anchorsOf($id, ChainActions::DECIDE_ACCESS), 'nothing was prepared for signing');

        try {
            $this->db->transaction(fn () => $this->db->run(
                "UPDATE investigative_access_requests SET status = 'denied', decided_by = officer_user_id, decided_at = NOW() WHERE id = ?",
                [$id],
            ));
            $this->fail('the CHECK constraint refuses a self-decision');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('chk_iar_not_self_decided', $e->getMessage());
        }
    }

    public function testTc32TheRequestingWalletIsRefusedEvenWhenAnotherSupervisorNowHoldsIt(): void
    {
        $id = $this->requestOnChain();
        // The officer's wallet changes hands: unlinked from the officer, linked (with a supervisor role) to a supervisor.
        // POTVMS alone would see two different people; the contract sees the requesting wallet.
        $this->db->run('DELETE FROM chain_accounts WHERE user_id = ?', [$this->team['officer_id']]);
        $this->chain->bindWallet($this->team['supervisor2_id'], self::OFFICER_WALLET, ReasonCodes::ROLE_ZRP_SUPERVISOR);

        $this->actingAs($this->team['supervisor2_id'])->get('/zrp/review/' . $id)->assertOk();
        $this->post('/zrp/review/' . $id, ['decision' => 'approve', 'approve_identity_summary' => '1', 'approve_current_residence' => '1',
            'approve_tenancy_history' => '1'])->assertRedirect('/zrp/review/' . $id)->follow()
            ->assertSee('Your linked wallet is the wallet that made this request on chain')->assertSee('SelfDecision');

        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertSame([], $this->anchorsOf($id, ChainActions::DECIDE_ACCESS), 'no transaction that would revert is ever offered');
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM investigative_chain_steps WHERE request_id = ?', [$id]));
        $refused = $this->auditEntries('zrp.chain.refused');
        $this->assertCount(1, $refused);
        $this->assertSame(['step' => 'decide', 'reason' => 'self_decision'], json_decode((string) $refused[0]['context'], true));
        $this->assertSame($this->team['supervisor2_id'], $refused[0]['actor_user_id']);

        // Another supervisor, with their own wallet, decides normally.
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, ['decision' => 'approve', 'approve_identity_summary' => '1'])
            ->assertRedirect('/zrp/review/' . $id);
        $this->assertCount(1, $this->anchorsOf($id, ChainActions::DECIDE_ACCESS));
    }

    public function testTc32ThePreparedSelfDecisionWouldRevertAtTheNode(): void
    {
        $id = $this->requestOnChain();
        $officer = $this->user($this->team['officer_id']);
        $supervisor = $this->user($this->team['supervisor_id']);
        $c = $this->app();
        $anchors = $c->get(AnchorService::class);
        $service = $c->get(\App\Services\Chain\Zrp\ZrpChainService::class);

        // The officer's own wallet signing a decision on their request (a client bypassing POTVMS): the exact
        // prepared call, preflighted from that wallet, is refused by the contract's SelfDecision rule.
        $own = $this->db->transaction(fn () => $anchors->prepare(ChainActions::DECIDE_ACCESS, ['id' => $id], $officer, [
            'approved' => true, 'approved_scope' => 'identity_summary,current_residence,tenancy_history',
        ]));
        $this->assertSame(self::OFFICER_WALLET, $own->from);
        try {
            $service->preflight($own);
            $this->fail('the officer\'s decision would revert');
        } catch (ZrpChainRefusedException $e) {
            $this->assertSame('SelfDecision', $e->reason);
            $this->assertStringContainsString('cannot decide a request they made themselves', $e->getMessage());
        }

        // The same decision from the supervisor's wallet passes the preflight.
        $theirs = $this->db->transaction(fn () => $anchors->prepare(ChainActions::DECIDE_ACCESS, ['id' => $id], $supervisor, [
            'approved' => true, 'approved_scope' => 'identity_summary',
        ]));
        $service->preflight($theirs);
        $this->assertSame(self::SUPERVISOR_WALLET, $theirs->from);
    }

    public function testTc32AMinedSelfDecisionRevertsAndChangesNothing(): void
    {
        $id = $this->requestOnChain();
        $officer = $this->user($this->team['officer_id']);
        $anchors = $this->app()->get(AnchorService::class);
        $own = $this->db->transaction(fn () => $anchors->prepare(ChainActions::DECIDE_ACCESS, ['id' => $id], $officer, [
            'approved' => true, 'approved_scope' => 'identity_summary',
        ]));

        // The officer sends it anyway; it is mined and reverts.
        $this->withHeaders(['Accept' => 'application/json']);
        $this->actingAs($this->team['officer_id'])
            ->post('/chain/anchors/' . $own->id . '/tx', ['tx_hash' => $this->chain->sent($own->id)])->assertOk();
        $this->chain->revert($own->id, 'SelfDecision');
        $this->sync();

        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertSame(0, $this->auditCount('zrp.request.decide'));
        $status = $this->actingAs($this->team['officer_id'])->get('/chain/anchors/' . $own->id)->assertOk()->json();
        $this->assertSame(['failed', 'SelfDecision'], [$status['stage'], $status['error']]);
        $this->assertSame('A supervisor cannot decide a request they made themselves.', $status['error_text']);
    }

    public function testTc32EvenAConfirmedSelfDecisionCouldNeverBeApplied(): void
    {
        $id = $this->requestOnChain();
        $officer = $this->user($this->team['officer_id']);
        $anchors = $this->app()->get(AnchorService::class);
        $own = $this->db->transaction(fn () => $anchors->prepare(ChainActions::DECIDE_ACCESS, ['id' => $id], $officer, [
            'approved' => true, 'approved_scope' => 'identity_summary',
        ]));
        // Suppose a broken or hostile indexer confirmed it: POTVMS's guard still refuses the officer.
        $this->confirmDecision($own->id);

        $this->assertSame(1, $this->sync()['failed']);
        $anchor = (array) $this->db->fetchOne('SELECT applied_at, apply_error FROM chain_anchors WHERE id = ?', [$own->id]);
        $this->assertSame([null, 'forbidden'], [$anchor['applied_at'], $anchor['apply_error']]);
        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertNull($this->requestRow($id)['decided_by']);
    }

    public function testTc32TheRequestingWalletCannotExtendOrRevokeEither(): void
    {
        $id = $this->grantOnChain();
        $this->db->run('DELETE FROM chain_accounts WHERE user_id = ?', [$this->team['officer_id']]);
        $this->chain->bindWallet($this->team['supervisor2_id'], self::OFFICER_WALLET, ReasonCodes::ROLE_ZRP_SUPERVISOR);
        $extension = $this->zrp->extension($id, $this->team['officer_id'], date('Y-m-d H:i:s', strtotime('+12 days')));

        $this->actingAs($this->team['supervisor2_id'])->post('/zrp/approvals/extensions/' . $extension, ['decision' => 'approve'])
            ->assertRedirect('/zrp/approvals')->follow()->assertSee('Your linked wallet is the wallet that made this request on chain');
        $this->assertSame('pending', $this->db->fetchValue('SELECT status FROM investigative_extensions WHERE id = ?', [$extension]));
        $this->assertSame([], $this->anchorsOf($id, ChainActions::EXTEND_ACCESS));

        // A revocation is protective: it ends access in POTVMS at once; only the on-chain signature is refused.
        $this->actingAs($this->team['supervisor2_id'])->post('/zrp/grants/' . $id . '/revoke', ['reason' => 'Case transferred to another unit.'])
            ->assertRedirect('/zrp/grants')->follow()->assertSee('The revocation is not on chain yet');
        $this->assertSame('revoked', $this->requestRow($id)['status']);
        $this->assertSame([], $this->anchorsOf($id, ChainActions::REVOKE_ACCESS));
        $reasons = array_map(
            static fn (array $e): string => (string) json_decode((string) $e['context'], true)['reason'],
            $this->auditEntries('zrp.chain.refused'),
        );
        $this->assertSame(['self_decision', 'self_decision'], $reasons);
        $this->assertSame(ChainKeys::zrpRequestKey($id), $this->latestAnchor($id, ChainActions::REQUEST_ACCESS)['record_key']);
    }
}
