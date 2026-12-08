<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\zrp;

use App\Core\Crypto;
use App\Services\Chain\Abi;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;

/**
 * The supervisor's decision on chain (docs/CHAIN-ZRP.md; FR14, TC29 for ZRP): the same rules as without the
 * chain run first, then decide(key, the pinned request digest, approved, narrowed scope, narrowed expiry) is
 * prepared for the supervisor's own wallet. The request stays pending on a posted hash and on a reverted
 * transaction; it changes only when ChainSyncService applies the CONFIRMED anchor (DecideAccessEffect), with
 * exactly the scope and expiry the chain holds, as the supervisor who signed, with the reason they wrote.
 */
final class ZrpChainDecisionTest extends ZrpChainTestCase
{
    private const NID = '70-111222 K 33';

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function approve(array $extra = []): array
    {
        return $extra + [
            'decision' => 'approve',
            'approve_identity_summary' => '1',
            'approve_current_residence' => '1',
            'approve_tenancy_history' => '1',
        ];
    }

    public function testAnApprovalIsSignedOnChainAndRecordedOnlyOnceTheChainConfirmsIt(): void
    {
        $id = $this->requestOnChain([], [['national_id' => self::NID, 'label' => 'Suspect Alpha']]);
        $expiry = date('Y-m-d\TH:i', strtotime('+5 days'));

        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, [
            'decision' => 'approve',
            'approve_current_residence' => '1',
            'expires_at' => $expiry,
            'reason' => 'Residence only; identity already known.',
        ])->assertRedirect('/zrp/review/' . $id)->follow()
            ->assertSee('ready to sign on chain')->assertSee('Sign your approval on chain')->assertSeeRaw('data-chain-action')
            ->assertSee('Change your decision');

        $row = $this->requestRow($id);
        $this->assertSame(['pending', null, null], [$row['status'], $row['decided_by'], $row['approved_scope']], 'nothing is decided yet');
        $anchor = $this->latestAnchor($id, ChainActions::DECIDE_ACCESS);
        $this->assertSame(['A', 'pending', self::SUPERVISOR_WALLET], [$anchor['signing_path'], $anchor['status'], $anchor['signer_address']]);
        $call = Abi::decodeFunctionCall($this->chain->deployment->function('InvestigativeAccess', 'decide'), (string) $anchor['calldata']);
        $request = $this->latestAnchor($id, ChainActions::REQUEST_ACCESS);
        $this->assertSame($request['expected_digest'], $call['expectedRequestDigest'], 'the supervisor pins the request the officer made (§12 F1)');
        $this->assertSame([true, 2], [$call['approved'], (int) $call['narrowedScopeMask']], 'current residence only');
        $narrowed = ChainKeys::datetimeToChain(str_replace('T', ' ', $expiry) . ':00');
        $this->assertSame($narrowed, (int) $call['narrowedExpiresAt'], 'a shorter expiry narrows it');
        $step = (array) $this->db->fetchOne('SELECT * FROM investigative_chain_steps WHERE anchor_id = ?', [$anchor['id']]);
        $this->assertSame(['decide', 'approve', 'current_residence'], [$step['step'], $step['decision'], $step['approved_scope']]);
        $this->assertStringNotContainsString('Residence only', (string) $step['note_encrypted'], 'the reason waits encrypted');

        // The supervisor's browser reports a hash: still nothing changes in MySQL (TC29).
        $this->withHeaders(['Accept' => 'application/json']);
        $this->actingAs($this->team['supervisor_id'])
            ->post('/chain/anchors/' . $anchor['id'] . '/tx', ['tx_hash' => $this->chain->sent((string) $anchor['id'])])->assertOk();
        $this->withHeaders([]);
        $this->sync();
        $this->assertSame('pending', $this->requestRow($id)['status'], 'never on a posted hash alone');

        $this->confirmDecision((string) $anchor['id']);
        $this->assertSame(1, $this->sync()['applied']);

        $row = $this->requestRow($id);
        $this->assertSame(
            ['approved', 'current_residence', $this->team['supervisor_id'], str_replace('T', ' ', $expiry) . ':00'],
            [$row['status'], $row['approved_scope'], $row['decided_by'], $row['expires_at']],
        );
        $reason = $this->container()->get(Crypto::class)->decrypt((string) $row['decision_reason_encrypted']);
        $this->assertSame('Residence only; identity already known.', $reason);
        $this->assertSame('approved', $this->db->fetchValue('SELECT status FROM investigative_access_subjects WHERE request_id = ?', [$id]));
        $decide = $this->auditEntries('zrp.request.decide');
        $this->assertCount(1, $decide);
        $context = json_decode((string) $decide[0]['context'], true);
        $this->assertSame(
            ['approve', true, true, $anchor['id']],
            [$context['decision'], $context['narrowed'], $context['signed_on_chain'], $context['anchor_id']],
        );
        $this->assertSame($this->team['supervisor_id'], $decide[0]['actor_user_id'], 'recorded as the supervisor who signed');
        $this->assertNotNull($this->db->fetchValue('SELECT applied_at FROM investigative_chain_steps WHERE anchor_id = ?', [$anchor['id']]));

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/requests/' . $id)->assertOk()
            ->assertSee('Active on chain')->assertSee('Approved on chain')->assertSeeRaw('data-zrp-state="active"')
            ->assertDontSee('Sign your approval on chain');
    }

    public function testADenialIsSignedOnChainToo(): void
    {
        $id = $this->requestOnChain([], [['national_id' => self::NID]]);

        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, [
            'decision' => 'deny',
            'reason' => 'No link between the subject and the docket.',
        ])->assertRedirect('/zrp/review/' . $id)->follow()->assertSee('Sign your denial on chain');
        $this->assertSame('pending', $this->requestRow($id)['status']);
        $anchor = $this->latestAnchor($id, ChainActions::DECIDE_ACCESS);
        $call = Abi::decodeFunctionCall($this->chain->deployment->function('InvestigativeAccess', 'decide'), (string) $anchor['calldata']);
        $this->assertSame([false, 0, 0], [$call['approved'], (int) $call['narrowedScopeMask'], (int) $call['narrowedExpiresAt']]);

        $this->confirmDecision((string) $anchor['id']);
        $this->sync();
        $row = $this->requestRow($id);
        $this->assertSame(['denied', $this->team['supervisor_id']], [$row['status'], $row['decided_by']]);
        $reason = $this->container()->get(Crypto::class)->decrypt((string) $row['decision_reason_encrypted']);
        $this->assertSame('No link between the subject and the docket.', $reason);
        $this->assertSame('denied', $this->db->fetchValue('SELECT status FROM investigative_access_subjects WHERE request_id = ?', [$id]));
    }

    public function testAMinedButRevertedDecisionChangesNothing(): void
    {
        $id = $this->requestOnChain();
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, $this->approve());
        $anchor = $this->latestAnchor($id, ChainActions::DECIDE_ACCESS);

        $this->chain->revert((string) $anchor['id'], 'OfficerNotActive');
        $this->sync();

        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertSame(0, $this->auditCount('zrp.request.decide'));
        $this->withHeaders(['Accept' => 'application/json']);
        $status = $this->actingAs($this->team['supervisor_id'])->get('/chain/anchors/' . $anchor['id'])->assertOk()->json();
        $this->assertSame(['failed', 'OfficerNotActive'], [$status['stage'], $status['error']]);
        $this->assertStringContainsString('no longer holds the officer role', (string) $status['error_text']);
    }

    public function testAnApprovalNeedsTheRequestOnChainButADenialDoesNot(): void
    {
        $id = $this->zrp->request($this->team['officer_id'], [], [['national_id' => self::NID]]);

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/review/' . $id)->assertOk()
            ->assertSee('has not recorded this request on chain yet')->assertSee('Deny request');
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, $this->approve())
            ->assertRedirect('/zrp/review/' . $id)->follow()->assertSee('cannot be approved');
        $this->assertSame('pending', $this->requestRow($id)['status']);
        $this->assertSame([], $this->anchorsOf($id, ChainActions::DECIDE_ACCESS));
        $refused = $this->auditEntries('zrp.chain.refused');
        $this->assertSame(['step' => 'decide', 'reason' => 'not_on_chain'], json_decode((string) $refused[0]['context'], true));

        // Denying grants nothing, so a request the chain never held is denied in POTVMS as usual.
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, [
            'decision' => 'deny',
            'reason' => 'The officer never recorded it on chain.',
        ])->assertRedirect('/zrp/review');
        $this->assertSame('denied', $this->requestRow($id)['status']);
        $this->assertSame([], $this->anchorsOf($id, ChainActions::DECIDE_ACCESS));
    }

    public function testTheSameValidationRunsBeforeAnythingIsPrepared(): void
    {
        $id = $this->requestOnChain();
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/review/' . $id)->assertOk();

        $this->post('/zrp/review/' . $id, ['decision' => 'approve'])->assertRedirect()->follow()->assertSee('Approve at least one scope');
        $this->post('/zrp/review/' . $id, ['decision' => 'deny', 'reason' => 'short'])
            ->assertRedirect()->follow()->assertSee('at least 10 characters');
        $this->assertSame([], $this->anchorsOf($id, ChainActions::DECIDE_ACCESS));
    }

    public function testPreparingAgainReplacesTheUnsignedDecision(): void
    {
        $id = $this->requestOnChain();
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, $this->approve());
        $first = $this->latestAnchor($id, ChainActions::DECIDE_ACCESS);
        $this->actingAs($this->team['supervisor_id'])
            ->post('/zrp/review/' . $id, ['decision' => 'deny', 'reason' => 'On reflection, not justified.']);

        $this->assertCount(2, $this->anchorsOf($id, ChainActions::DECIDE_ACCESS));
        $old = (array) $this->db->fetchOne('SELECT status, last_error FROM chain_anchors WHERE id = ?', [$first['id']]);
        $this->assertSame(['failed', 'superseded'], [$old['status'], $old['last_error']], 'the unsigned approval is closed');
        $this->assertSame(1, (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM chain_anchors WHERE record_id = ? AND action = 'decide_access' AND status = 'pending'",
            [$id],
        ));
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/review/' . $id)->assertOk()->assertSee('Sign your denial on chain')
            ->assertDontSee('Sign your approval on chain');
    }

    public function testTheDecisionEffectIsIdempotentAndNeverOverridesADifferentDecision(): void
    {
        $id = $this->requestOnChain();
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, $this->approve());
        $anchor = $this->latestAnchor($id, ChainActions::DECIDE_ACCESS);
        $this->confirmDecision((string) $anchor['id']);
        $this->sync();
        $this->assertSame(['applied' => 0, 'unchanged' => 0, 'retrying' => 0, 'failed' => 0], $this->sync(), 'a second run finds nothing');
        $this->assertSame(1, $this->auditCount('zrp.request.decide'));

        // History the demo seed re-enacts: the request is already approved in MySQL, the chain now agrees.
        $again = $this->requestOnChain();
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $again, $this->approve());
        $replay = $this->latestAnchor($again, ChainActions::DECIDE_ACCESS);
        $this->db->run(
            "UPDATE investigative_access_requests SET status = 'approved', approved_scope = requested_scope, expires_at = requested_expires_at,
                    decided_by = ?, decided_at = NOW() WHERE id = ?",
            [$this->team['supervisor2_id'], $again],
        );
        $this->confirmDecision((string) $replay['id']);
        $this->assertSame(1, $this->sync()['applied']);
        $this->assertSame($this->team['supervisor2_id'], $this->requestRow($again)['decided_by'], 'already in that state: unchanged');
        $this->assertSame(1, $this->auditCount('zrp.request.decide'));

        // POTVMS denied it meanwhile: the chain's approval cannot be reconciled; it is kept for review, never applied.
        $conflict = $this->requestOnChain();
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $conflict, $this->approve());
        $clash = $this->latestAnchor($conflict, ChainActions::DECIDE_ACCESS);
        $this->db->run(
            "UPDATE investigative_access_requests SET status = 'denied', decided_by = ?, decided_at = NOW() WHERE id = ?",
            [$this->team['supervisor2_id'], $conflict],
        );
        $this->confirmDecision((string) $clash['id']);
        $this->assertSame(1, $this->sync()['failed']);
        $settled = (array) $this->db->fetchOne('SELECT applied_at, apply_error, apply_next_at FROM chain_anchors WHERE id = ?', [$clash['id']]);
        $this->assertSame([null, 'state_conflict', null], [$settled['applied_at'], $settled['apply_error'], $settled['apply_next_at']]);
        $this->assertSame('denied', $this->requestRow($conflict)['status']);
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/requests/' . $conflict)->assertOk()
            ->assertSee('POTVMS and the chain disagree')->assertSee('shows this request as denied, but the chain holds it as approved');
    }

    public function testChainModeOffDecidesInPotvmsAsBefore(): void
    {
        $this->onEachContainer(static function (\App\Core\Container $c): void {
            $items = require dirname(__DIR__, 4) . '/config/config.php';
            $items['chain']['enabled'] = false;
            $c->instance(\App\Core\Config::class, new \App\Core\Config($items));
        });
        $id = $this->zrp->request($this->team['officer_id']);

        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, $this->approve())->assertRedirect('/zrp/review');
        $this->assertSame('approved', $this->requestRow($id)['status']);
        $this->assertSame([], $this->anchorsOf($id));
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/requests/' . $id)->assertOk()
            ->assertDontSee('On-chain record')->assertDontSee('data-zrp-chain');
    }
}
