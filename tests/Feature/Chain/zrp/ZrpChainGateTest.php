<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\zrp;

use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRpcException;

/**
 * The chain's say before investigative case data reaches an officer (docs/CHAIN-ZRP.md; prompt contract 6):
 * with the blockchain layer on, InvestigativeCaseService asks InvestigativeAccess.isAccessActive(key, scope)
 * AFTER POTVMS's own checks passed. The chain saying no (revoked, expired, paused, never approved, the officer's
 * role lost, a narrower scope) withholds everything even though POTVMS says approved, audited as
 * zrp.access.denied_by_chain; a chain that does not answer withholds everything too (fail closed), with an
 * honest page. Nothing about the subjects is on those pages.
 */
final class ZrpChainGateTest extends ZrpChainTestCase
{
    /** @var array{user_id: string, profile_id: string, national_id: string, tvms_reference: string} */
    private array $resident;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resident = $this->factory->tenant('identity_checked', [], '45-678901 D 23');
    }

    private function grantWithSubject(string $scope = 'identity_summary,current_residence,tenancy_history'): string
    {
        return $this->grantOnChain([['national_id' => $this->resident['national_id'], 'label' => 'Suspect Alpha']], $scope);
    }

    /**
     * statusOf answers $status (InvestigativeAccess.Status) and paused() answers $paused.
     */
    private function chainExplains(int $status, bool $paused = false, int $grantScope = 7): void
    {
        $this->chainAnswersActive(false);
        $this->chain->onView('POTVMSRegistry', 'paused', static fn (): array => [$paused]);
        $this->chain->onView('InvestigativeAccess', 'statusOf', static fn (): array => [$status]);
        $zero = '0x' . str_repeat('0', 64);
        $this->chain->onView('InvestigativeAccess', 'grantOf', static fn (): array => [[
            $zero, $zero, '0x' . str_repeat('0', 40), 0, '0x' . str_repeat('0', 40), 0, 0, 0, 0, 7, $grantScope, $status, false,
        ]]);
    }

    /**
     * @return array<string, mixed> the one zrp.access.denied_by_chain context
     */
    private function refusal(): array
    {
        $entries = $this->auditEntries('zrp.access.denied_by_chain');
        $this->assertCount(1, $entries);
        $this->assertSame('denied', $entries[0]['outcome']);
        $this->assertSame('zrp_investigation', $entries[0]['purpose']);

        return (array) json_decode((string) $entries[0]['context'], true);
    }

    public function testTheCaseIsShownOnlyAfterTheChainConfirmsTheGrantForTheScopeShown(): void
    {
        $id = $this->grantWithSubject('identity_summary,tenancy_history');
        $this->activeCalls = [];

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()
            ->assertSee($this->resident['tvms_reference'])->assertSee('Active case');

        $this->assertCount(1, $this->activeCalls, 'one live eth_call per case view');
        $this->assertSame([ChainKeys::zrpRequestKey($id), 5], [$this->activeCalls[0]['key'], (int) $this->activeCalls[0]['requiredScope']]);
        $view = $this->auditEntries('zrp.access.view');
        $this->assertCount(1, $view);
        $this->assertTrue(json_decode((string) $view[0]['context'], true)['chain_verified']);
        $this->assertSame(0, $this->auditCount('zrp.access.denied_by_chain'));
    }

    public function testARevocationOnChainWithholdsTheDataEvenThoughPotvmsSaysApproved(): void
    {
        $id = $this->grantWithSubject();
        $this->chainExplains(4);

        $page = $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertStatus(403)
            ->assertSee('Case data withheld')->assertSee('The blockchain says this grant was revoked')
            ->assertSee('isAccessActive(key, requiredScope)')->assertSee(ChainKeys::zrpRequestKey($id));
        $page->assertDontSee($this->resident['tvms_reference'])->assertDontSee('Suspect Alpha')->assertDontSee('12 Test Avenue');

        $this->assertSame('approved', $this->requestRow($id)['status'], 'POTVMS still says approved');
        $this->assertSame(
            ['reason' => 'revoked', 'record_key' => ChainKeys::zrpRequestKey($id), 'required_scope' => 7, 'chain_status' => 'REVOKED'],
            $this->refusal(),
        );
        $this->assertSame(0, $this->auditCount('zrp.access.view'), 'no data was released, so no view is recorded');
    }

    public function testEveryOtherChainRefusalIsExplainedHonestly(): void
    {
        $cases = [
            'expired' => [5, false, 7, 'The blockchain says this grant has expired'],
            'not_on_chain' => [0, false, 7, 'The blockchain holds no grant for this request'],
            'pending' => [1, false, 7, 'still holds this request as awaiting a decision'],
            'denied' => [3, false, 7, 'holds this request as denied'],
            'paused' => [2, true, 7, 'The register is paused'],
            'officer_inactive' => [2, false, 7, 'your wallet no longer holds the officer role'],
            'scope' => [2, false, 1, 'does not cover the scope POTVMS would show'],
        ];
        $id = $this->grantWithSubject();
        foreach ($cases as $reason => [$status, $paused, $grantScope, $text]) {
            $this->chainExplains($status, $paused, $grantScope);
            $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertStatus(403)->assertSee($text)
                ->assertDontSee($this->resident['tvms_reference']);
            $entries = $this->auditEntries('zrp.access.denied_by_chain');
            $this->assertSame($reason, json_decode((string) $entries[count($entries) - 1]['context'], true)['reason'], $reason);
        }
        $this->assertSame(0, $this->auditCount('zrp.access.view'));
    }

    public function testAnUnreachableChainWithholdsTheDataFailClosed(): void
    {
        $id = $this->grantWithSubject();
        $this->chain->chainDown();

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertStatus(403)
            ->assertSee('The blockchain could not be reached')->assertSee('fails closed')->assertSee('Check again')
            ->assertSee('Why this fails closed')->assertDontSee($this->resident['tvms_reference']);

        $this->assertSame('unreachable', $this->refusal()['reason']);
        $this->assertSame(0, $this->auditCount('zrp.access.view'));

        // Back up: the same grant opens again.
        $this->chain->chainUp();
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk()->assertSee($this->resident['tvms_reference']);
    }

    public function testANodeErrorIsTreatedAsNoAnswer(): void
    {
        $id = $this->grantWithSubject();
        $this->chain->onView('InvestigativeAccess', 'isAccessActive', static function (): array {
            throw new ChainRpcException('eth_call: header not found', -32000);
        });

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertStatus(403)->assertSee('could not be reached');
        $this->assertSame('unreachable', $this->refusal()['reason']);
    }

    public function testPotvmsStillSaysNoFirst(): void
    {
        $id = $this->grantWithSubject();
        $this->db->run("UPDATE investigative_access_requests SET status = 'revoked', revoked_by = ?, revoked_at = NOW() WHERE id = ?", [
            $this->team['supervisor_id'], $id,
        ]);
        $this->activeCalls = [];

        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertForbidden()->assertDontSee($this->resident['tvms_reference']);
        $this->assertSame([], $this->activeCalls, 'the chain is asked only once POTVMS itself would release the data');
        $this->assertSame(0, $this->auditCount('zrp.access.denied_by_chain'));
        $this->assertAudited('zrp.access.view', 'denied', $id);
    }

    public function testAnotherOfficerNeverReachesTheChainCheck(): void
    {
        $id = $this->grantWithSubject();
        $this->activeCalls = [];

        $this->actingAs($this->team['officer2_id'])->get('/zrp/cases/' . $id)->assertForbidden();
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/cases/' . $id)->assertForbidden();
        $this->assertSame([], $this->activeCalls);
    }

    public function testTheRequestPageSaysWhenTheChainNoLongerHoldsTheGrant(): void
    {
        $id = $this->grantWithSubject();
        // The officer's wallet loses its role on chain (as the indexer records it): the contract suspends the grant.
        $this->db->run('UPDATE chain_accounts SET chain_role = NULL WHERE user_id = ?', [$this->team['officer_id']]);

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/requests/' . $id)->assertOk()
            ->assertSee('Suspended on chain')->assertSee('POTVMS and the chain disagree')
            ->assertSee('no longer holds the officer role on chain')->assertSeeRaw('data-zrp-state="suspended"');
    }
}
