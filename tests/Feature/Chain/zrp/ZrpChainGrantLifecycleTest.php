<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\zrp;

use App\Core\Crypto;
use App\Services\Chain\Abi;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\Effects\ChainEffects;
use App\Services\Chain\Effects\ChainEffectRegistry;
use App\Services\Chain\Effects\DecideAccessEffect;
use App\Services\Chain\Effects\ExpireAccessEffect;
use App\Services\Chain\Effects\ExtendAccessEffect;
use App\Services\Chain\Effects\RevokeAccessEffect;

/**
 * An active grant on chain (docs/CHAIN-ZRP.md): a supervisor's extension is signed on chain and moves the expiry
 * only once the chain confirms it; a revocation ends access in POTVMS at once (a protective write never waits for
 * the chain) and is signed on chain too, so the public record matches; a grant that ended in POTVMS but still
 * runs on chain can be revoked there; the supervisor's grants page shows each grant's chain state and every step
 * awaiting their signature. The effects are registered once each and idempotent.
 */
final class ZrpChainGrantLifecycleTest extends ZrpChainTestCase
{
    public function testTheZrpEffectsAreRegisteredOncePerAction(): void
    {
        $registry = $this->app()->get(ChainEffectRegistry::class);
        foreach (
            [
            ChainActions::DECIDE_ACCESS => DecideAccessEffect::class,
            ChainActions::EXTEND_ACCESS => ExtendAccessEffect::class,
            ChainActions::REVOKE_ACCESS => RevokeAccessEffect::class,
            ChainActions::EXPIRE_ACCESS => ExpireAccessEffect::class,
            ] as $action => $class
        ) {
            $this->assertInstanceOf($class, $registry->for($action), $action);
            $this->assertContains($class, ChainEffects::handlers());
        }
        $this->assertNull($registry->for(ChainActions::REQUEST_ACCESS), 'a request on chain changes no row: it is just marked applied');
    }

    public function testAnExtensionTakesEffectOnlyOnceTheChainConfirmsIt(): void
    {
        $id = $this->grantOnChain();
        $before = (string) $this->requestRow($id)['expires_at'];
        $target = date('Y-m-d H:i:00', strtotime('+20 days'));
        $extension = $this->zrp->extension($id, $this->team['officer_id'], $target);

        $this->actingAs($this->team['supervisor_id'])->post('/zrp/approvals/extensions/' . $extension, [
            'decision' => 'approve',
            'note' => 'Granted: the suspect has moved twice.',
        ])->assertRedirect('/zrp/requests/' . $id)->follow()
            ->assertSee('ready to sign on chain')->assertSee('Sign the extension on chain')->assertSeeRaw('data-chain-action');

        $this->assertSame('pending', $this->db->fetchValue('SELECT status FROM investigative_extensions WHERE id = ?', [$extension]));
        $this->assertSame($before, $this->requestRow($id)['expires_at'], 'the expiry is unchanged until the chain confirms');
        $anchor = $this->latestAnchor($id, ChainActions::EXTEND_ACCESS);
        $call = Abi::decodeFunctionCall($this->chain->deployment->function('InvestigativeAccess', 'extend'), (string) $anchor['calldata']);
        $this->assertSame(ChainKeys::datetimeToChain($target), (int) $call['newExpiresAt']);

        $this->confirmExtension((string) $anchor['id'], ChainKeys::datetimeToChain($before));
        $this->sync();

        $this->assertSame($target, $this->requestRow($id)['expires_at']);
        $ext = (array) $this->db->fetchOne('SELECT * FROM investigative_extensions WHERE id = ?', [$extension]);
        $this->assertSame(['approved', $this->team['supervisor_id']], [$ext['status'], $ext['decided_by']]);
        $note = $this->container()->get(Crypto::class)->decrypt((string) $ext['decision_note_encrypted']);
        $this->assertSame('Granted: the suspect has moved twice.', $note);
        $context = json_decode((string) $this->auditEntries('zrp.extension.decide')[0]['context'], true);
        $this->assertSame([true, $target, $before], [$context['signed_on_chain'], $context['expires_at'], $context['previous_expires_at']]);

        // Replayed (or re-enacted) the same extension changes nothing more.
        $again = $this->app()->get(\App\Services\InvestigativeAccessService::class)->applyChainExtension(
            $this->user($this->team['supervisor_id']),
            $id,
            $extension,
            $target,
            null,
            ['anchor_id' => (string) $anchor['id'], 'tx_hash' => null, 'block_number' => null],
        );
        $this->assertSame('unchanged', $again);
        $this->assertSame(1, $this->auditCount('zrp.extension.decide'));
    }

    public function testDenyingAnExtensionStaysInPotvms(): void
    {
        $id = $this->grantOnChain();
        $extension = $this->zrp->extension($id, $this->team['officer_id'], date('Y-m-d H:i:s', strtotime('+20 days')));

        $this->actingAs($this->team['supervisor_id'])->post('/zrp/approvals/extensions/' . $extension, ['decision' => 'deny'])
            ->assertRedirect('/zrp/approvals');
        $this->assertSame('denied', $this->db->fetchValue('SELECT status FROM investigative_extensions WHERE id = ?', [$extension]));
        $this->assertSame([], $this->anchorsOf($id, ChainActions::EXTEND_ACCESS));
    }

    public function testARevocationEndsAccessAtOnceAndIsSignedOnChainToo(): void
    {
        $id = $this->grantOnChain();

        $this->actingAs($this->team['supervisor_id'])->post('/zrp/grants/' . $id . '/revoke', ['reason' => 'The case was solved this morning.'])
            ->assertRedirect('/zrp/requests/' . $id)->follow()
            ->assertSee('Now sign the revocation on chain')->assertSee('Sign the revocation on chain')
            ->assertSee('POTVMS and the chain disagree')->assertSee('still active on chain');

        $this->assertSame('revoked', $this->requestRow($id)['status'], 'a protective write never waits for the chain');
        $this->assertAudited('zrp.request.revoke', 'success', $id);
        $anchor = $this->latestAnchor($id, ChainActions::REVOKE_ACCESS);
        $this->assertSame(['A', 'pending', self::SUPERVISOR_WALLET], [$anchor['signing_path'], $anchor['status'], $anchor['signer_address']]);
        // The officer is refused by POTVMS already (no chain call needed).
        $this->activeCalls = [];
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertForbidden();
        $this->assertSame([], $this->activeCalls);

        $this->confirmRevocation((string) $anchor['id']);
        $this->assertSame(1, $this->sync()['applied']);
        $this->assertSame(1, $this->auditCount('zrp.request.revoke'), 'already revoked: the effect changes nothing');
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/requests/' . $id)->assertOk()
            ->assertSee('Revoked on chain')->assertDontSee('POTVMS and the chain disagree')->assertDontSee('Sign the revocation on chain');
    }

    public function testAGrantThatIsNotOnChainIsRevokedInPotvmsOnly(): void
    {
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id']);

        $this->actingAs($this->team['supervisor_id'])->post('/zrp/grants/' . $id . '/revoke', ['reason' => 'No longer needed for the case.'])
            ->assertRedirect('/zrp/grants');
        $this->assertSame('revoked', $this->requestRow($id)['status']);
        $this->assertSame([], $this->anchorsOf($id));
        $this->assertSame(0, $this->auditCount('zrp.chain.refused'), 'nothing to revoke on chain is not a refusal');
    }

    public function testAClosedCaseStillActiveOnChainCanBeRevokedThere(): void
    {
        $id = $this->grantOnChain();
        $this->actingAs($this->team['officer_id'])->post('/zrp/cases/' . $id . '/close')->assertRedirect('/zrp/requests/' . $id);

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/requests/' . $id)->assertOk()
            ->assertSee('Revoke on chain')->assertSee('Access has ended in POTVMS, but the grant is still active on chain');
        $this->actingAs($this->team['officer_id'])->post('/zrp/requests/' . $id . '/chain/revoke')->assertForbidden();
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/requests/' . $id . '/chain/revoke')
            ->assertRedirect('/zrp/requests/' . $id)->follow()->assertSee('Sign the revocation on chain');
        $anchor = $this->latestAnchor($id, ChainActions::REVOKE_ACCESS);

        $this->confirmRevocation((string) $anchor['id']);
        $this->sync();
        $row = $this->requestRow($id);
        $this->assertSame('approved', $row['status'], 'a closed case stays closed');
        $this->assertNotNull($row['closed_at']);
        $settled = (array) $this->db->fetchOne('SELECT applied_at, apply_error FROM chain_anchors WHERE id = ?', [$anchor['id']]);
        $this->assertNotNull($settled['applied_at'], 'access had already ended: applied without a change');
        $this->assertNull($settled['apply_error']);
    }

    public function testAnActiveGrantIsRevokedThroughTheGrantNotTheChainRoute(): void
    {
        $id = $this->grantOnChain();

        $this->actingAs($this->team['supervisor_id'])->post('/zrp/requests/' . $id . '/chain/revoke')
            ->assertRedirect('/zrp/requests/' . $id)->follow()->assertSee('Revoke an active grant itself');
        $this->assertSame([], $this->anchorsOf($id, ChainActions::REVOKE_ACCESS));
        $this->assertSame('approved', $this->requestRow($id)['status']);
    }

    public function testTheGrantsPageShowsEachGrantsChainStateAndTheStepsAwaitingSignature(): void
    {
        $onChain = $this->grantOnChain([], 'identity_summary,tenancy_history');
        $offChain = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], ['reference' => 'IA-2026-OFFCHN']);
        $pending = $this->requestOnChain(['reference' => 'IA-2026-SIGNME']);
        $this->actingAs($this->team['supervisor_id'])
            ->post('/zrp/review/' . $pending, ['decision' => 'deny', 'reason' => 'Not enough grounds for this.']);

        $page = $this->actingAs($this->team['supervisor_id'])->get('/zrp/grants')->assertOk();
        $page->assertSee('Awaiting your signature')->assertSee('Decision on IA-2026-SIGNME');
        $grant = $this->requestRow($onChain);
        $page->assertSeeRaw('data-zrp-grant')
            ->assertSeeRaw('data-zrp-key="' . ChainKeys::zrpRequestKey($onChain) . '"')
            ->assertSeeRaw('data-zrp-state="active"')
            ->assertSeeRaw('data-zrp-expires="' . ChainKeys::datetimeToChain((string) $grant['expires_at']) . '"')
            ->assertSeeRaw('data-zrp-scope="5"')
            ->assertSeeRaw('data-zrp-ring')
            ->assertSee('Active on chain')
            ->assertSee('Scope bits 101: identity summary, tenancy history');
        // The grant the chain never held is flagged: POTVMS says active, the chain does not.
        $page->assertSeeRaw('data-zrp-key="' . ChainKeys::zrpRequestKey($offChain) . '"')
            ->assertSee('Not on chain yet')->assertSee('Disagrees with POTVMS');

        $this->actingAs($this->team['supervisor_id'])->get('/zrp/review')->assertOk()
            ->assertSee('IA-2026-SIGNME')->assertSee('Awaiting your signature');

        // Another supervisor has decided it since (here, a POTVMS-only denial): the unsent step is no longer offered.
        $this->db->run(
            "UPDATE investigative_access_requests SET status = 'denied', decided_by = ?, decided_at = NOW() WHERE id = ?",
            [$this->team['supervisor2_id'], $pending],
        );
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/grants')->assertOk()->assertDontSee('Decision on IA-2026-SIGNME');
        $this->actingAs($this->team['supervisor_id'])->get('/zrp/requests/' . $pending)->assertOk()->assertDontSee('Sign your denial on chain');
    }

    public function testTheExpiryAnnouncementExpiresAGrantOnceAndNeverEarly(): void
    {
        $service = fn (): \App\Services\Chain\AnchorService => $this->app()->get(\App\Services\Chain\AnchorService::class);
        $past = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id'], [
            'expires_at' => date('Y-m-d H:i:s', strtotime('-2 hours')),
            'decided_at' => date('Y-m-d H:i:s', strtotime('-3 days')),
        ]);
        $running = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id']);

        $announce = $this->db->transaction(fn () => $service()->prepare(ChainActions::EXPIRE_ACCESS, ['id' => $past], null));
        $this->assertSame('B', $announce->path, 'the permissionless housekeeping call goes through the bridge');
        $this->chain->confirm($announce->id);
        $early = $this->db->transaction(fn () => $service()->prepare(ChainActions::EXPIRE_ACCESS, ['id' => $running], null));
        $this->chain->confirm($early->id);

        $this->assertSame(['applied' => 1, 'unchanged' => 0, 'retrying' => 0, 'failed' => 1], $this->sync());
        $this->assertSame('expired', $this->requestRow($past)['status']);
        $this->assertTrue(json_decode((string) $this->auditEntries('zrp.request.expire')[0]['context'], true)['announced_on_chain']);
        $this->assertSame('approved', $this->requestRow($running)['status'], 'POTVMS\'s own expiry is still ahead: never expired early');
        $this->assertSame('state_conflict', $this->db->fetchValue('SELECT apply_error FROM chain_anchors WHERE id = ?', [$early->id]));

        $again = $this->app()->get(\App\Services\InvestigativeAccessService::class)->applyChainExpiry($past);
        $this->assertSame('unchanged', $again);
        $this->assertSame(1, $this->auditCount('zrp.request.expire'));
    }

    public function testChainModeOffShowsNoChainAnywhere(): void
    {
        $this->onEachContainer(static function (\App\Core\Container $c): void {
            $items = require dirname(__DIR__, 4) . '/config/config.php';
            $items['chain']['enabled'] = false;
            $c->instance(\App\Core\Config::class, new \App\Core\Config($items));
        });
        $id = $this->zrp->approvedRequest($this->team['officer_id'], $this->team['supervisor_id']);
        $this->activeCalls = [];

        foreach (['/zrp/grants', '/zrp/review', '/zrp/requests/' . $id] as $path) {
            $this->actingAs($this->team['supervisor_id'])->get($path)->assertOk()->assertDontSee('data-zrp-')->assertDontSee('On-chain record')
                ->assertDontSee('Awaiting your signature');
        }
        $this->actingAs($this->team['officer_id'])->get('/zrp/cases/' . $id)->assertOk();
        $this->assertSame([], $this->activeCalls, 'no chain is asked');
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/grants/' . $id . '/revoke', ['reason' => 'Ended in POTVMS only.'])
            ->assertRedirect('/zrp/grants');
        $this->assertSame([], $this->anchorsOf($id));
    }
}
