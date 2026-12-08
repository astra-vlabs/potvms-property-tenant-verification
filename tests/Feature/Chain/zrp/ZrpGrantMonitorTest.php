<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\zrp;

use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainAutostart;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\Zrp\ZrpGrantMonitorService;

/**
 * The supervisor's grant monitor (prompt feature 9; /zrp/monitor): every grant of the institution as the
 * InvestigativeAccess contract answers for it, read live (isAccessActive), with a countdown ring to the expiry the
 * contract holds; a grant the contract stops confirming greys out with no job; revoking ends access in POTVMS at once
 * and prepares the on-chain revocation for the supervisor's own wallet. Who may see and do what (TC15, TC32).
 */
final class ZrpGrantMonitorTest extends ZrpChainTestCase
{
    public function testTc15OnlySupervisorsReachTheMonitorAndOnlyTheirInstitutionsGrants(): void
    {
        $id = $this->grantOnChain();
        $reference = (string) $this->requestRow($id)['reference'];

        $this->actingAs($this->team['supervisor2_id'])->get('/zrp/monitor')->assertOk()->assertSee($reference);
        $this->actingAs($this->team['officer_id'])->get('/zrp/monitor')->assertForbidden();
        $this->actingAs($this->team['officer_id'])->get('/zrp/monitor/live', ['ids' => $id])->assertForbidden();
        foreach (['institution.verifier', 'institution.auditor', 'landlord', 'platform_admin'] as $role) {
            $this->actingAs($this->factory->user($role))->get('/zrp/monitor')->assertForbidden();
        }

        // A supervisor of another ZRP institution sees nothing of this one, and cannot ask about it.
        $other = $this->zrp->team();
        $this->actingAs($other['supervisor_id'])->get('/zrp/monitor')->assertOk()->assertDontSee($reference);
        $this->actingAs($other['supervisor_id'])->withHeaders(['Accept' => 'application/json'])
            ->get('/zrp/monitor/live', ['ids' => $id])->assertForbidden();
        $this->actingAs($other['supervisor_id'])->post('/zrp/monitor/' . $id . '/revoke', ['reason' => 'Not my institution at all.'])
            ->assertForbidden();
        $this->assertSame('approved', $this->requestRow($id)['status']);
    }

    public function testALiveGrantShowsItsCountdownScopeAndEveryOnChainStep(): void
    {
        $id = $this->grantOnChain([], 'identity_summary,current_residence');
        $row = $this->requestRow($id);
        $expires = ChainKeys::datetimeToChain((string) $row['expires_at']);
        $this->activeCalls = [];

        $page = $this->actingAs($this->team['supervisor_id'])->get('/zrp/monitor')->assertOk()
            ->assertSee('Live grants')
            ->assertSee((string) $row['reference'])
            ->assertSee('Active on chain')
            ->assertSee('The contract confirms this grant right now')
            ->assertSee('Requested on chain')
            ->assertSee('Approved on chain')
            ->assertSeeRaw('data-zrp-countdown')
            ->assertSeeRaw('data-zrp-end="' . $expires . '"')
            ->assertSeeRaw('data-zrp-live="1"')
            ->assertSeeRaw('pathLength="100"')
            ->assertSee('Revoke on chain');
        // The scope as the bitmask badge: identity summary (1) and current residence (2) = 3.
        $this->assertMatchesRegularExpression('/zrp-mask-value[^>]*>3</', $page->body());
        // The ring is drawn with attributes only (CSP): no style attribute.
        $this->assertDoesNotMatchRegularExpression('/<[^>]+\sstyle=/i', $page->body());

        // The contract was asked live, with the key and the scope bits the chain approved.
        $this->assertCount(1, $this->activeCalls);
        $this->assertSame(ChainKeys::zrpRequestKey($id), strtolower((string) $this->activeCalls[0]['key']));
        $this->assertSame(3, (int) $this->activeCalls[0]['requiredScope']);

        $context = json_decode((string) $this->auditEntries(ZrpGrantMonitorService::AUDIT_VIEW)[0]['context'], true);
        $this->assertSame(['chain' => true, 'grants' => 1, 'live' => 1, 'reachable' => true], $context);
    }

    public function testAGrantTheContractStopsConfirmingGreysOutWithNoJob(): void
    {
        $id = $this->grantOnChain();
        $this->chainAnswersActive(false);
        $this->chain->onView('InvestigativeAccess', 'statusOf', static fn (): array => [5]);   // EXPIRED

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/monitor')->assertOk()
            ->assertSee('No longer active on chain')
            ->assertSee('Expired on chain')
            ->assertSee('The contract stopped confirming it at its expiry')
            ->assertSee('POTVMS still counts this grant as active, but the contract no longer confirms it')
            ->assertSeeRaw('zrp-mon-card is-lapsed')
            ->assertSeeRaw('data-zrp-live="0"')
            ->assertSee('No grant of your institution is active on chain now.');
        $this->assertSame('approved', $this->requestRow($id)['status'], 'nothing ran: the contract alone decides');
    }

    public function testTheCountdownRunsOnTheChainsClockWhenItIsAhead(): void
    {
        $id = $this->grantOnChain();
        $ahead = time() + 3 * 86400;
        $this->chain->blockTime($ahead);

        $page = $this->actingAs($this->team['supervisor_id'])->get('/zrp/monitor')->assertOk()
            ->assertSee('clock reads')->assertSee('ahead of POTVMS');
        preg_match('/data-zrp-now="(\d+)"/', $page->body(), $now);
        $this->assertGreaterThanOrEqual($ahead, (int) ($now[1] ?? 0));
        $this->assertNotSame('', $id);
    }

    public function testTheLiveEndpointAsksTheContractAgain(): void
    {
        $id = $this->grantOnChain();
        $json = $this->actingAs($this->team['supervisor_id'])->withHeaders(['Accept' => 'application/json'])
            ->get('/zrp/monitor/live', ['ids' => $id . ',not-a-uuid'])->assertOk()->json();
        $this->assertSame([['id' => $id, 'active' => true, 'status' => 'APPROVED']], $json['grants']);

        $this->chainAnswersActive(false);
        $this->chain->onView('InvestigativeAccess', 'statusOf', static fn (): array => [5]);
        $json = $this->withHeaders(['Accept' => 'application/json'])->get('/zrp/monitor/live', ['ids' => $id])->assertOk()->json();
        $this->assertSame([['id' => $id, 'active' => false, 'status' => 'EXPIRED']], $json['grants']);

        $this->chain->chainDown();
        $json = $this->withHeaders(['Accept' => 'application/json'])->get('/zrp/monitor/live', ['ids' => $id])->assertOk()->json();
        $this->assertSame([['id' => $id, 'active' => null, 'status' => null]], $json['grants']);
        $this->assertSame(3, $this->auditCount(ZrpGrantMonitorService::AUDIT_LIVE));
    }

    public function testWhenTheChainDoesNotAnswerEveryGrantIsUnconfirmed(): void
    {
        $this->grantOnChain();
        $this->chain->chainDown();

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/monitor')->assertOk()
            ->assertSee('The chain did not answer.')
            ->assertSee('Chain not answering')
            ->assertSeeRaw('zrp-mon-card is-unknown');
        $context = json_decode((string) $this->auditEntries(ZrpGrantMonitorService::AUDIT_VIEW)[0]['context'], true);
        $this->assertFalse($context['reachable']);
    }

    public function testRevokingFromTheMonitorEndsAccessAtOnceAndOffersTheOnChainSignature(): void
    {
        $id = $this->grantOnChain();
        $this->actingAs($this->team['supervisor_id'])
            ->post('/zrp/monitor/' . $id . '/revoke', ['reason' => 'The suspect was arrested this morning.'])
            ->assertRedirect('/zrp/monitor')->follow()
            ->assertSee('Now sign the revocation on chain below')
            ->assertSee('Sign the revocation on chain')
            ->assertSeeRaw('data-chain-action')
            ->assertSeeRaw('value="/zrp/monitor"');

        $this->assertSame('revoked', $this->requestRow($id)['status'], 'a protective write never waits for the chain');
        $this->assertAudited('zrp.request.revoke', 'success', $id);
        $anchor = $this->latestAnchor($id, ChainActions::REVOKE_ACCESS);
        $this->assertSame(
            ['A', 'pending', $this->team['supervisor_id'], self::SUPERVISOR_WALLET],
            [$anchor['signing_path'], $anchor['status'], $anchor['actor_user_id'], $anchor['signer_address']],
            'Path A, for the supervisor\'s own linked wallet',
        );

        // A supervisor with no linked wallet still ends access at once, and is told honestly why nothing is on chain.
        $other = $this->grantOnChain();
        $this->actingAs($this->team['supervisor2_id'])
            ->post('/zrp/monitor/' . $other . '/revoke', ['reason' => 'The case was handed to another station.'])
            ->assertRedirect('/zrp/monitor')->follow()
            ->assertSee(ChainAutostart::WALLET_MESSAGE)
            ->assertSee('Link your wallet');
        $this->assertSame('revoked', $this->requestRow($other)['status']);
    }

    public function testRevokeIsGatedBySeparationOfDutiesAndAReason(): void
    {
        $id = $this->grantOnChain();

        $this->actingAs($this->team['supervisor_id'])->post('/zrp/monitor/' . $id . '/revoke', ['reason' => 'Too short'])
            ->assertRedirect('/zrp/monitor');
        $this->assertSame('approved', $this->requestRow($id)['status']);
        $this->actingAs($this->team['officer_id'])->post('/zrp/monitor/' . $id . '/revoke', ['reason' => 'An officer cannot revoke.'])
            ->assertForbidden();

        // A supervisor's own request (made when they were an officer): another supervisor must revoke it.
        $own = $this->zrp->approvedRequest($this->team['supervisor_id'], $this->team['supervisor2_id']);
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/monitor')->assertOk()
            ->assertSee('Your own request: another supervisor must revoke it.');
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/monitor/' . $own . '/revoke', ['reason' => 'I would revoke my own request.'])
            ->assertForbidden();
        $this->assertSame('approved', $this->requestRow($own)['status']);
    }

    public function testAGrantThatEndedInPotvmsButStillRunsOnChainIsRevokedThereInOneClick(): void
    {
        $id = $this->grantOnChain();
        $this->db->run("UPDATE investigative_access_requests SET closed_at = NOW() WHERE id = ?", [$id]);

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/monitor')->assertOk()
            ->assertSee('Access has ended in POTVMS, but the grant is still active on chain');
        $this->post('/zrp/monitor/' . $id . '/chain-revoke')
            ->assertRedirect('/zrp/monitor')->follow()
            ->assertSee('Sign the revocation on chain');
        $this->assertSame('pending', $this->latestAnchor($id, ChainActions::REVOKE_ACCESS)['status']);

        // A grant that is not active on chain has nothing to revoke there.
        $offChain = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor2_id'], ['closed_at' => date('Y-m-d H:i:s')]);
        $this->post('/zrp/monitor/' . $offChain . '/chain-revoke')->assertRedirect('/zrp/monitor');
        $this->assertSame([], $this->anchorsOf($offChain, ChainActions::REVOKE_ACCESS));
    }
}
