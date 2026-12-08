<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\tenancy;

use App\Core\Container;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ReasonCodes;
use App\Services\TenancyService;
use Tests\Support\CertificateFactory;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\ChainTenancyScenario;
use Tests\Support\FeatureTestCase;

/**
 * The two-sided tenancy handshake on chain (docs/CHAIN-ARCHITECTURE.md §5.3, §12, §16; TC29, TC14, TC15):
 * the landlord proposes to the tenant's wallet, the tenant confirms with their OWN wallet, and MySQL makes the
 * tenancy active only once the indexer has confirmed that transaction and ChainSyncService applies it: never on a
 * posted hash, never on a reverted transaction, never on a confirmation sent from another wallet. Declining,
 * withdrawing and ending follow the same rule, and their free-text reasons never leave MySQL.
 */
final class TenancyAttestationTest extends FeatureTestCase
{
    private ChainFake $chain;
    private ChainTenancyScenario $scenario;

    /** @var array<string, mixed> */
    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = ChainFake::install($this, $this->db);
        $this->scenario = new ChainTenancyScenario($this->factory, $this->chain, fn () => $this->container());
        $this->s = $this->scenario->build();
    }

    private function tenancyStatus(): string
    {
        return (string) $this->db->fetchValue('SELECT status FROM tenancies WHERE id = ?', [$this->s['tenancy']]);
    }

    /**
     * The newest anchor of an action on the tenancy.
     *
     * @return array<string, mixed>
     */
    private function latest(string $action): array
    {
        return (array) $this->db->fetchOne(
            "SELECT * FROM chain_anchors WHERE record_type = ? AND record_id = ? AND action = ?\n"
                . " ORDER BY created_at DESC, status IN ('failed', 'orphaned') ASC, id DESC LIMIT 1",
            ['tenancy', $this->s['tenancy'], $action],
        );
    }

    private function anchorCount(string $action): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM chain_anchors WHERE record_type = ? AND record_id = ? AND action = ?',
            ['tenancy', $this->s['tenancy'], $action],
        );
    }

    private function tenantPage(): string
    {
        return '/tenant/tenancies/' . $this->s['tenancy'];
    }

    private function landlordPage(): string
    {
        return '/landlord/tenancies/' . $this->s['tenancy'];
    }

    public function testTc29TheTenancyBecomesActiveOnlyWhenTheTenantsOwnWalletConfirmationIsConfirmedOnChain(): void
    {
        $this->scenario->onChain($this->s);
        $tenant = $this->s['tenant']['user_id'];

        // The landlord proposes to the tenant's wallet.
        $this->actingAs($this->s['landlord'])->get($this->landlordPage())->assertOk()->assertSee('Ready to propose');
        $this->post($this->landlordPage() . '/chain/propose')->assertRedirect($this->landlordPage());
        $proposal = $this->latest(ChainActions::PROPOSE_TENANCY);
        $this->assertSame(
            ['pending', 'A', ChainFactory::WALLETS['landlord']],
            [$proposal['status'], $proposal['signing_path'], $proposal['signer_address']],
        );
        $this->get($this->landlordPage())->assertOk()->assertSee('data-chain-action')->assertSee('Propose this tenancy on chain');
        $this->chain->confirm((string) $proposal['id']);
        $this->scenario->sync();
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus(), 'a proposal alone is not a residence record');

        // The tenant sees the moment: what they attest and the pinned digest.
        $this->actingAs($tenant)->get($this->tenantPage())->assertOk()
            ->assertSee('Confirm this tenancy with your own wallet.')
            ->assertSee((string) $proposal['expected_digest'])
            ->assertSee('Confirm on chain');

        // The MySQL confirmation route is closed in chain mode (audited).
        $this->post($this->tenantPage() . '/confirm')->assertRedirect();
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus());
        $this->assertAudited('tenancy.confirm', 'failed', $this->s['tenancy']);

        // The tenant prepares the confirmation: nothing changes in MySQL.
        $this->post($this->tenantPage() . '/chain/confirm')->assertRedirect($this->tenantPage());
        $first = $this->latest(ChainActions::CONFIRM_TENANCY);
        $this->assertSame([$proposal['expected_digest'], 'pending', $tenant], [$first['expected_digest'], $first['status'], $first['actor_user_id']]);
        $this->get($this->tenantPage())->assertOk()->assertSeeRaw('data-chain-anchor="' . $first['id'] . '"')->assertSee('Sign the confirmation');

        // A posted hash alone never activates it.
        $this->withHeaders(['Accept' => 'application/json']);
        $this->post('/chain/anchors/' . $first['id'] . '/tx', ['tx_hash' => $this->chain->sent((string) $first['id'])])->assertOk();
        $this->withHeaders([]);
        $this->scenario->sync();
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus(), 'never active on a hash alone');

        // Sent from another wallet: the indexer fails it (sender mismatch), so it never activates.
        $this->chain->settleFailed((string) $first['id'], 'sender_mismatch');
        $this->scenario->sync();
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus(), 'a confirmation from another wallet never activates');

        // The tenant's own wallet, confirmed by the indexer: now, and only now, the tenancy is active.
        $this->actingAs($tenant)->post($this->tenantPage() . '/chain/confirm')->assertRedirect($this->tenantPage());
        $second = (array) $this->db->fetchOne(
            'SELECT * FROM chain_anchors WHERE record_id = ? AND action = ? AND id <> ?',
            [$this->s['tenancy'], ChainActions::CONFIRM_TENANCY, $first['id']],
        );
        $this->assertSame('pending', $second['status']);
        $this->chain->confirm((string) $second['id']);
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus(), 'confirmed on chain, not applied yet');
        $this->assertSame(1, $this->scenario->sync()['applied']);

        $row = (array) $this->db->fetchOne('SELECT status, confirmed_at FROM tenancies WHERE id = ?', [$this->s['tenancy']]);
        $this->assertSame('active', $row['status']);
        $this->assertNotNull($row['confirmed_at']);
        $tier = $this->db->fetchValue('SELECT trust_tier FROM tenant_profiles WHERE id = ?', [$this->s['tenant']['profile_id']]);
        $this->assertSame('tenancy_confirmed', $tier);
        $this->assertSame('Confirmed by tenant on chain', $this->db->fetchValue(
            'SELECT reason FROM tenancy_status_history WHERE tenancy_id = ? AND to_status = ?',
            [$this->s['tenancy'], 'active'],
        ));
        $context = json_decode((string) $this->auditEntries('tenancy.confirm')[1]['context'], true);
        $this->assertSame(['chain', $second['id']], [$context['via'], $context['anchor_id']]);
        $this->assertSame(0, $this->scenario->sync()['applied'], 'applied exactly once');

        $this->get($this->tenantPage())->assertOk()->assertSee('Attested on chain by your landlord and by you.');
        $this->actingAs($this->s['landlord'])->get($this->landlordPage())->assertOk()->assertSee('Two-party attested');
    }

    public function testARevertedConfirmationNeverActivatesTheTenancy(): void
    {
        $this->scenario->onChain($this->s);
        $this->scenario->step(ChainActions::PROPOSE_TENANCY, $this->s['tenancy'], $this->s['landlord']);
        $confirm = $this->scenario->prepare(ChainActions::CONFIRM_TENANCY, $this->s['tenancy'], $this->s['tenant']['user_id']);

        $this->chain->revert($confirm, 'TenancyOverlap');
        $this->scenario->sync();

        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus());
        $this->actingAs($this->s['tenant']['user_id'])->get($this->tenantPage())->assertOk()
            ->assertSee('Another active tenancy already occupies this space for these dates.');
    }

    public function testAnEventNamingAnotherWalletIsNeverApplied(): void
    {
        $this->scenario->onChain($this->s);
        $this->scenario->step(ChainActions::PROPOSE_TENANCY, $this->s['tenancy'], $this->s['landlord']);
        $confirm = $this->scenario->prepare(ChainActions::CONFIRM_TENANCY, $this->s['tenancy'], $this->s['tenant']['user_id']);

        $this->chain->confirm($confirm, ['tenant' => '0x' . str_repeat('ab', 20)]);
        $this->assertSame(1, $this->scenario->sync()['failed']);

        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus());
        $this->assertSame('sender_mismatch', $this->db->fetchValue('SELECT apply_error FROM chain_anchors WHERE id = ?', [$confirm]));
    }

    public function testTheLandlordWaitsHonestlyForTheTenantsWallet(): void
    {
        $s = $this->s;
        $this->db->run('DELETE FROM chain_accounts WHERE user_id = ?', [$s['tenant']['user_id']]);
        $this->scenario->onChain($s);
        $page = '/landlord/tenancies/' . $s['tenancy'];

        $this->actingAs($s['landlord'])->get($page)->assertOk()->assertSee('Waiting for the tenant to link a wallet');
        $this->post($page . '/chain/propose')->assertRedirect($page);
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_anchors WHERE record_id = ?', [$s['tenancy']]));
        $this->get($page)->assertOk()->assertSee('The other party has not linked a wallet yet');

        // The tenant is told to link one; they may still decline in MySQL (nothing is on chain yet).
        $this->actingAs($s['tenant']['user_id'])->get('/tenant/tenancies/' . $s['tenancy'])->assertOk()
            ->assertSee('Link your wallet so you can confirm this tenancy on chain.')
            ->assertDontSee('Confirm on chain');
        $this->post('/tenant/tenancies/' . $s['tenancy'] . '/reject', ['rejection_reason' => 'Not my tenancy at all'])->assertRedirect();
        $this->assertSame('rejected', $this->db->fetchValue('SELECT status FROM tenancies WHERE id = ?', [$s['tenancy']]));
    }

    public function testAProposalWaitsForTheCouncilsEndorsementOnChain(): void
    {
        $this->scenario->step(ChainActions::ANCHOR_PROPERTY, $this->s['property'], $this->s['landlord']);

        $this->actingAs($this->s['landlord'])->get($this->landlordPage())->assertOk()
            ->assertSee('Waiting for the council to endorse the property on chain.');
        $this->post($this->landlordPage() . '/chain/propose')->assertRedirect($this->landlordPage());
        $this->assertSame(0, $this->anchorCount(ChainActions::PROPOSE_TENANCY));
    }

    public function testTheTenantDeclinesOnChainAndTheReasonNeverLeavesMysql(): void
    {
        $this->scenario->onChain($this->s);
        $this->scenario->step(ChainActions::PROPOSE_TENANCY, $this->s['tenancy'], $this->s['landlord']);
        $tenant = $this->s['tenant']['user_id'];
        $reason = 'I never agreed to rent at Belgravia';

        // Once proposed on chain, the MySQL decline is closed (audited).
        $this->actingAs($tenant)->post($this->tenantPage() . '/reject', ['rejection_reason' => $reason])->assertRedirect();
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus());
        $this->assertAudited('tenancy.reject', 'failed', $this->s['tenancy']);

        $this->post($this->tenantPage() . '/chain/reject', ['rejection_reason' => $reason])->assertRedirect($this->tenantPage());
        $anchor = $this->latest(ChainActions::REJECT_TENANCY);
        $intent = (array) $this->db->fetchOne('SELECT * FROM chain_tenancy_intents WHERE anchor_id = ?', [$anchor['id']]);
        $this->assertSame('reject', $intent['kind']);
        $this->assertStringNotContainsString($reason, (string) $intent['reason_encrypted']);
        $this->assertStringNotContainsString(bin2hex($reason), (string) $anchor['calldata']);
        foreach ($this->auditEntries('chain.anchor.prepare') as $entry) {
            $this->assertStringNotContainsString('Belgravia', (string) $entry['context']);
        }
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus());

        $this->chain->confirm((string) $anchor['id']);
        $this->scenario->sync();

        $row = (array) $this->db->fetchOne('SELECT status, rejection_reason FROM tenancies WHERE id = ?', [$this->s['tenancy']]);
        $this->assertSame(['rejected', $reason], [$row['status'], $row['rejection_reason']]);
        $this->assertAudited('tenancy.reject', 'success', $this->s['tenancy']);
    }

    public function testTheLandlordWithdrawsTheProposalOnChain(): void
    {
        $this->scenario->onChain($this->s);
        $this->scenario->step(ChainActions::PROPOSE_TENANCY, $this->s['tenancy'], $this->s['landlord']);

        $reason = ['withdraw_reason' => 'Unit sold to another buyer'];
        $this->actingAs($this->s['landlord'])->post($this->landlordPage() . '/withdraw', $reason)->assertRedirect();
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus(), 'on chain: withdrawn on chain only');
        $this->post($this->landlordPage() . '/chain/withdraw', $reason)->assertRedirect($this->landlordPage());
        $anchor = $this->latest(ChainActions::REJECT_TENANCY);
        $this->assertSame($this->s['landlord'], $anchor['actor_user_id']);
        $this->chain->confirm((string) $anchor['id']);
        $this->scenario->sync();

        $this->assertSame(
            ['rejected', 'Withdrawn by landlord: Unit sold to another buyer'],
            array_values((array) $this->db->fetchOne('SELECT status, rejection_reason FROM tenancies WHERE id = ?', [$this->s['tenancy']])),
        );
        $this->assertAudited('tenancy.withdraw', 'success', $this->s['tenancy']);
    }

    public function testEndingATenancyActiveOnChainHappensOnChainAndRevokesItsCertificates(): void
    {
        $this->db->run('UPDATE tenancies SET start_date = ?, end_date = ? WHERE id = ?', [
            date('Y-m-d', strtotime('-40 days')), date('Y-m-d', strtotime('+300 days')), $this->s['tenancy'],
        ]);
        $this->scenario->attested($this->s);
        $this->assertSame('active', $this->tenancyStatus());
        $certificate = (new CertificateFactory($this->factory))->certificate([
            'tenancy_id' => $this->s['tenancy'],
            'admin_id' => $this->factory->user('platform_admin'),
            'tenant' => $this->s['tenant'],
        ]);

        // The MySQL termination is closed while the tenancy is active on chain.
        $this->actingAs($this->s['landlord'])->post($this->landlordPage() . '/terminate', ['terminate_reason' => 'Rent unpaid for three months'])
            ->assertRedirect();
        $this->assertSame('active', $this->tenancyStatus());
        $this->assertAudited('tenancy.terminate', 'failed', $this->s['tenancy']);

        // A termination needs its explanation.
        $this->post($this->landlordPage() . '/chain/end', ['end_code' => '2'])->assertRedirect($this->landlordPage());
        $this->assertSame(0, $this->anchorCount(ChainActions::END_TENANCY));

        $this->post($this->landlordPage() . '/chain/end', [
            'end_code' => (string) ReasonCodes::TENANCY_TERMINATED_EARLY,
            'end_reason' => 'Rent unpaid for three months',
        ])->assertRedirect($this->landlordPage());
        $anchor = $this->latest(ChainActions::END_TENANCY);
        $this->assertSame('active', $this->tenancyStatus(), 'prepared, not applied');
        $this->assertSame('valid', $this->db->fetchValue('SELECT status FROM certificates WHERE id = ?', [$certificate['id']]));

        $this->chain->confirm((string) $anchor['id']);
        $this->scenario->sync();

        $row = (array) $this->db->fetchOne('SELECT status, end_reason, ended_by FROM tenancies WHERE id = ?', [$this->s['tenancy']]);
        $this->assertSame(['terminated', 'Terminated early: Rent unpaid for three months', $this->s['landlord']], array_values($row));
        $this->assertSame('revoked', $this->db->fetchValue('SELECT status FROM certificates WHERE id = ?', [$certificate['id']]));
        $this->assertAudited('tenancy.terminate', 'success', $this->s['tenancy']);
    }

    public function testTheTenantRecordsTheirMoveOutOnChain(): void
    {
        $this->db->run('UPDATE tenancies SET start_date = ? WHERE id = ?', [date('Y-m-d', strtotime('-60 days')), $this->s['tenancy']]);
        $this->scenario->attested($this->s);
        $yesterday = date('Y-m-d', strtotime('-1 day'));

        $this->actingAs($this->s['tenant']['user_id'])->get($this->tenantPage())->assertOk()->assertSee('End on chain');
        $this->post($this->tenantPage() . '/chain/end', ['end_code' => '1', 'moved_out_on' => $yesterday, 'move_out_note' => 'Moved to Bulawayo'])
            ->assertRedirect($this->tenantPage());
        $anchor = $this->latest(ChainActions::END_TENANCY);
        $this->chain->confirm((string) $anchor['id']);
        $this->scenario->sync();

        $row = (array) $this->db->fetchOne('SELECT status, moved_out_on, end_reason FROM tenancies WHERE id = ?', [$this->s['tenancy']]);
        $this->assertSame(
            ['ended', $yesterday, 'Moved to Bulawayo'],
            [$row['status'], substr((string) $row['moved_out_on'], 0, 10), $row['end_reason']],
        );
    }

    public function testARenewalSavesFirstAndIsThenRecommittedByTheManager(): void
    {
        $this->db->run('UPDATE tenancies SET start_date = ? WHERE id = ?', [date('Y-m-d', strtotime('-60 days')), $this->s['tenancy']]);
        $this->scenario->attested($this->s);
        $newEnd = date('Y-m-d', strtotime('+500 days'));

        $this->actingAs($this->s['landlord'])->post($this->landlordPage() . '/renew', ['renew_end_date' => $newEnd])->assertRedirect();
        $stored = (string) $this->db->fetchValue('SELECT end_date FROM tenancies WHERE id = ?', [$this->s['tenancy']]);
        $this->assertSame($newEnd, substr($stored, 0, 10));
        $this->get($this->landlordPage())->assertOk()->assertSee('Re-commit the renewal');

        $this->post($this->landlordPage() . '/chain/renew')->assertRedirect($this->landlordPage());
        $anchor = $this->latest(ChainActions::RENEW_TENANCY);
        $this->assertSame(['A', $this->s['landlord']], [$anchor['signing_path'], $anchor['actor_user_id']]);
        $this->assertNotNull($anchor['content_hash']);
        $this->chain->confirm((string) $anchor['id']);
        $this->scenario->sync();
        $this->get($this->landlordPage())->assertOk()->assertDontSee('Re-commit the renewal');
    }

    public function testNobodyElseCanSignTheTenancysSteps(): void
    {
        $this->scenario->onChain($this->s);
        $this->scenario->step(ChainActions::PROPOSE_TENANCY, $this->s['tenancy'], $this->s['landlord']);
        $otherTenant = $this->factory->tenant('identity_checked');
        $otherLandlord = $this->factory->user('landlord');

        $this->actingAs($otherTenant['user_id'])->post($this->tenantPage() . '/chain/confirm')->assertForbidden();
        $this->actingAs($otherLandlord)->post($this->landlordPage() . '/chain/propose')->assertForbidden();
        $this->actingAs($otherLandlord)->post($this->landlordPage() . '/chain/end', ['end_code' => '2'])->assertForbidden();
        $this->actingAs($this->s['landlord'])->post($this->tenantPage() . '/chain/confirm')->assertForbidden();
        $this->actingAs($this->s['tenant']['user_id'])->post($this->landlordPage() . '/chain/end', ['end_code' => '1'])->assertForbidden();
        $this->actingAs($this->s['council'])->post($this->tenantPage() . '/chain/reject', ['rejection_reason' => 'Not mine at all'])
            ->assertForbidden();
        $this->assertSame(0, $this->anchorCount(ChainActions::CONFIRM_TENANCY));
    }

    public function testWithTheChainDownPagesStillRenderAndSayWhatTheyWaitFor(): void
    {
        $this->scenario->onChain($this->s);
        $this->chain->chainDown();

        $this->actingAs($this->s['landlord'])->get($this->landlordPage())->assertOk()->assertSee('Propose on chain');
        $this->post($this->landlordPage() . '/chain/propose')->assertRedirect($this->landlordPage());
        $this->get($this->landlordPage())->assertOk()->assertSeeRaw('data-chain-stage="signing"');
        $this->actingAs($this->s['tenant']['user_id'])->get($this->tenantPage())->assertOk()
            ->assertSee('has not proposed this tenancy on chain yet');
        $this->assertSame('awaiting_tenant_confirmation', $this->tenancyStatus());
    }

    public function testWithoutADeploymentNothingIsPreparedAndMysqlKeepsWorking(): void
    {
        $this->onEachContainer(static function (Container $c): void {
            $c->set(ChainDeployment::class, static fn () => throw new ChainDeploymentException('No chain deployment'));
        });

        $this->actingAs($this->s['landlord'])->post($this->landlordPage() . '/chain/propose')->assertRedirect($this->landlordPage());
        $this->assertSame(0, $this->anchorCount(ChainActions::PROPOSE_TENANCY));
        $this->get($this->landlordPage())->assertOk();
        $this->post($this->landlordPage() . '/withdraw', ['withdraw_reason' => 'Chain is not deployed'])->assertRedirect();
        $this->assertSame('rejected', $this->tenancyStatus(), 'not on chain: MySQL withdraws as always');
    }

    public function testTheConfirmationMessageNamesTheChainStep(): void
    {
        $this->assertStringContainsString('Confirm on chain', TenancyService::CHAIN_REQUIRED_MESSAGES['confirm']);
    }
}
