<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancies;

use App\Services\TenancyService;
use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * FR6 / §5.5 tenancy lifecycle on the landlord side: send, withdraw, renew, record
 * move-out, terminate early, dispute and resolve. Every allowed transition is recorded in
 * tenancy_status_history and audited (§5.13); every disallowed one is rejected (§5.5
 * diagram). Ending/terminating revokes certificates in the same transaction (§5.5, §6.3).
 */
final class TenancyLifecycleTest extends FeatureTestCase
{
    private TenancyFactory $tenancies;

    /** @var array{landlord_id: string, institution_id: string, property_id: string} */
    private array $l;

    /** @var array{user_id: string, profile_id: string, national_id: string, tvms_reference: string} */
    private array $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenancies = new TenancyFactory($this->factory);
        $this->l = $this->tenancies->landlord();
        $this->tenant = $this->factory->tenant();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function tenancyIn(string $status, array $overrides = []): string
    {
        return $this->tenancies->tenancy($this->l['property_id'], $this->tenant['profile_id'], $overrides + [
            'status' => $status,
            'start_date' => date('Y-m-d', strtotime('-60 days')),
            'end_date' => date('Y-m-d', strtotime('+300 days')),
        ]);
    }

    /**
     * Act as the landlord on the tenancy page, so a rejected action redirects back to it.
     */
    private function onPage(string $tenancyId): void
    {
        $this->actingAs($this->l['landlord_id'])->get('/landlord/tenancies/' . $tenancyId)->assertOk();
    }

    private function statusOf(string $tenancyId): string
    {
        return (string) $this->tenancies->row($tenancyId)['status'];
    }

    public function testTransitionTableMatchesTheBlueprintDiagram(): void
    {
        $allowed = [
            ['draft', 'awaiting_tenant_confirmation'],
            ['awaiting_tenant_confirmation', 'active'],
            ['awaiting_tenant_confirmation', 'rejected'],
            ['active', 'ended'],
            ['active', 'terminated'],
            ['active', 'disputed'],
            ['disputed', 'active'],
            ['disputed', 'ended'],
        ];
        foreach (TenancyService::STATUSES as $from) {
            foreach (TenancyService::STATUSES as $to) {
                $expected = in_array([$from, $to], $allowed, true) || ($from === 'active' && $to === 'active');
                $this->assertSame($expected, TenancyService::canTransition($from, $to), "{$from} → {$to}");
            }
        }
    }

    public function testShowPageDisplaysDetailsHistoryAndIsAudited(): void
    {
        $id = $this->tenancyIn('active');
        $this->db->run(
            'INSERT INTO tenancy_status_history (id, tenancy_id, from_status, to_status, changed_by, reason) VALUES (UUID(), ?, NULL, ?, ?, ?)',
            [$id, 'draft', $this->l['landlord_id'], 'Tenancy created'],
        );
        $reference = (string) $this->tenancies->row($id)['reference'];

        $this->onPage($id);
        $this->get('/landlord/tenancies/' . $id)
            ->assertSee($reference)
            ->assertSee('12 Test Avenue, Avondale')
            ->assertSee($this->tenant['tvms_reference'])
            ->assertSee('Tenancy created')
            ->assertSee('Record move-out')
            ->assertSee('Terminate early')
            ->assertDontSee($id . '<');
        $this->assertAudited('tenancy.view', 'success', $id);
    }

    /**
     * Review finding [GAP] "the landlord tenancy page does not link to the rating page": a
     * tenancy the Ratings module accepts (§5.10: confirmed by the tenant and active, ended or
     * terminated) links to /landlord/ratings/tenancies/{id}; any other tenancy does not.
     */
    public function testShowPageLinksToTheRatingPageOnlyWhenTheTenancyCanBeRated(): void
    {
        $past = ['start_date' => '2019-01-01', 'end_date' => '2019-06-30'];
        $cases = [
            [$this->tenancyIn('active'), true],
            [$this->tenancyIn('ended', $past), true],
            [$this->tenancyIn('terminated', $past), true],
            [$this->tenancyIn('disputed', ['start_date' => '2018-01-01', 'end_date' => '2018-06-30']), false],
            [$this->tenancyIn('awaiting_tenant_confirmation', ['start_date' => '2017-01-01', 'end_date' => '2017-06-30']), false],
            [$this->tenancyIn('draft', ['start_date' => '2016-01-01', 'end_date' => '2016-06-30']), false],
            [$this->tenancyIn('rejected', ['start_date' => '2015-01-01', 'end_date' => '2015-06-30']), false],
            // Ended but never confirmed by the tenant (no two-sided handshake): not rateable.
            [$this->tenancyIn('ended', ['start_date' => '2014-01-01', 'end_date' => '2014-06-30', 'confirmed_at' => null]), false],
        ];
        $this->actingAs($this->l['landlord_id']);

        foreach ($cases as [$id, $rateable]) {
            $body = $this->get('/landlord/tenancies/' . $id)->assertOk()->body();
            $link = '/landlord/ratings/tenancies/' . $id . '">Rate this tenant</a>';
            $rateable
                ? $this->assertStringContainsString($link, $body, $this->statusOf($id))
                : $this->assertStringNotContainsString('/landlord/ratings/tenancies/', $body, $this->statusOf($id));
        }

        // The link leads to the Ratings module's form for that tenancy.
        $this->get('/landlord/ratings/tenancies/' . $cases[0][0])->assertOk();
    }

    public function testSendDraft(): void
    {
        $id = $this->tenancyIn('draft');
        $this->onPage($id);

        $this->post('/landlord/tenancies/' . $id . '/send')->assertRedirect('/landlord/tenancies/' . $id);

        $this->assertSame('awaiting_tenant_confirmation', $this->statusOf($id));
        $history = $this->tenancies->history($id);
        $this->assertSame('draft', end($history)['from_status']);
        $this->assertSame($this->l['landlord_id'], end($history)['changed_by']);
        $this->assertAudited('tenancy.invite', 'success', $id);
    }

    public function testSendingANonDraftIsRejected(): void
    {
        foreach (['awaiting_tenant_confirmation', 'active', 'ended', 'rejected'] as $status) {
            $id = $this->tenancyIn($status, ['start_date' => '2019-01-01', 'end_date' => '2019-06-30']);
            $this->onPage($id);
            $this->post('/landlord/tenancies/' . $id . '/send')->assertRedirect('/landlord/tenancies/' . $id);
            $this->assertSame($status, $this->statusOf($id));
        }
        $this->assertSame(0, $this->auditCount('tenancy.invite'));
    }

    public function testWithdrawInvitation(): void
    {
        $id = $this->tenancyIn('awaiting_tenant_confirmation');
        $this->onPage($id);

        $this->post('/landlord/tenancies/' . $id . '/withdraw', ['withdraw_reason' => ''])->assertRedirect('/landlord/tenancies/' . $id);
        $this->assertSame('awaiting_tenant_confirmation', $this->statusOf($id));

        $this->post('/landlord/tenancies/' . $id . '/withdraw', ['withdraw_reason' => 'Typed the wrong national ID'])
            ->assertRedirect('/landlord/tenancies/' . $id);
        $row = $this->tenancies->row($id);
        $this->assertSame('rejected', $row['status']);
        $this->assertNotNull($row['rejected_at']);
        $this->assertStringStartsWith('Withdrawn by landlord', (string) $row['rejection_reason']);
        $this->assertAudited('tenancy.withdraw', 'success', $id);

        $active = $this->tenancyIn('active', ['start_date' => '2018-01-01', 'end_date' => '2018-12-31']);
        $this->onPage($active);
        $this->post('/landlord/tenancies/' . $active . '/withdraw', ['withdraw_reason' => 'Changed my mind'])->assertRedirect();
        $this->assertSame('active', $this->statusOf($active));
    }

    public function testRenewExtendsTheEndDate(): void
    {
        $id = $this->tenancyIn('active', ['end_date' => '2027-01-31']);
        $this->onPage($id);

        $this->post('/landlord/tenancies/' . $id . '/renew', ['renew_end_date' => '2028-01-31', 'renew_note' => 'Second year'])
            ->assertRedirect('/landlord/tenancies/' . $id)
            ->follow()
            ->assertSee('renewed');

        $this->assertSame('2028-01-31', $this->tenancies->row($id)['end_date']);
        $this->assertSame('active', $this->statusOf($id));
        $last = $this->tenancies->history($id);
        $this->assertSame(['active', 'active'], [end($last)['from_status'], end($last)['to_status']]);
        $this->assertStringContainsString('2027-01-31', (string) end($last)['reason']);
        $this->assertAudited('tenancy.renew', 'success', $id);
    }

    public function testRenewCanMakeTheLeaseOpenEnded(): void
    {
        $id = $this->tenancyIn('active', ['end_date' => '2027-01-31']);
        $this->onPage($id);

        $this->post('/landlord/tenancies/' . $id . '/renew', ['renew_end_date' => ''])->assertRedirect('/landlord/tenancies/' . $id);

        $this->assertNull($this->tenancies->row($id)['end_date']);
    }

    public function testRenewRules(): void
    {
        $id = $this->tenancyIn('active', ['end_date' => '2027-01-31']);
        $this->onPage($id);
        $this->post('/landlord/tenancies/' . $id . '/renew', ['renew_end_date' => '2027-01-30'])
            ->assertRedirect()->follow()->assertSee('must not be before the current end date');
        $this->assertSame('2027-01-31', $this->tenancies->row($id)['end_date']);

        $openEnded = $this->tenancyIn('active', ['end_date' => null, 'start_date' => '2015-01-01']);
        $this->onPage($openEnded);
        $this->post('/landlord/tenancies/' . $openEnded . '/renew', ['renew_end_date' => '2030-01-01'])
            ->assertRedirect()->follow()->assertSee('open-ended');
        $this->assertNull($this->tenancies->row($openEnded)['end_date']);

        foreach (['awaiting_tenant_confirmation', 'disputed', 'ended'] as $status) {
            $other = $this->tenancyIn($status, ['start_date' => '2010-01-01', 'end_date' => '2010-12-31']);
            $this->onPage($other);
            $this->post('/landlord/tenancies/' . $other . '/renew', ['renew_end_date' => '2011-12-31'])->assertRedirect();
            $this->assertSame('2010-12-31', $this->tenancies->row($other)['end_date']);
        }
        $this->assertSame(0, $this->auditCount('tenancy.renew'));
    }

    public function testRecordMoveOutEndsTenancyAndRevokesCertificates(): void
    {
        $id = $this->tenancyIn('active');
        $valid = $this->tenancies->certificate($id, $this->tenant['profile_id'], 'valid');
        $expired = $this->tenancies->certificate($id, $this->tenant['profile_id'], 'expired');
        $movedOut = date('Y-m-d', strtotime('-2 days'));
        $this->onPage($id);

        $this->post('/landlord/tenancies/' . $id . '/end', ['moved_out_on' => $movedOut, 'end_note' => 'Keys returned'])
            ->assertRedirect('/landlord/tenancies/' . $id);

        $row = $this->tenancies->row($id);
        $this->assertSame('ended', $row['status']);
        $this->assertSame($movedOut, $row['moved_out_on']);
        $this->assertSame($this->l['landlord_id'], $row['ended_by']);
        $this->assertSame('Keys returned', $row['end_reason']);
        $this->assertNotNull($row['ended_at']);
        $this->assertSame('revoked', $this->tenancies->certificateStatus($valid));
        $this->assertSame('expired', $this->tenancies->certificateStatus($expired));
        $this->assertAudited('tenancy.end', 'success', $id);
        $this->assertAudited('certificate.revoke', 'success', $valid);
        $last = $this->tenancies->history($id);
        $this->assertSame(['active', 'ended'], [end($last)['from_status'], end($last)['to_status']]);
    }

    public function testMoveOutDateRules(): void
    {
        $id = $this->tenancyIn('active', ['start_date' => date('Y-m-d', strtotime('-10 days'))]);
        $this->onPage($id);

        $this->post('/landlord/tenancies/' . $id . '/end', ['moved_out_on' => date('Y-m-d', strtotime('+1 day'))])
            ->assertRedirect('/landlord/tenancies/' . $id);
        $this->post('/landlord/tenancies/' . $id . '/end', ['moved_out_on' => date('Y-m-d', strtotime('-11 days'))])
            ->assertRedirect()->follow()->assertSee('must not be before the tenancy start date');
        $this->post('/landlord/tenancies/' . $id . '/end', [])->assertRedirect('/landlord/tenancies/' . $id);

        $this->assertSame('active', $this->statusOf($id));
        $this->assertSame(0, $this->auditCount('tenancy.end'));
    }

    public function testMoveOutIsOnlyForActiveOrDisputed(): void
    {
        foreach (['draft', 'awaiting_tenant_confirmation', 'ended', 'terminated', 'rejected'] as $status) {
            $id = $this->tenancyIn($status, ['start_date' => '2012-01-01', 'end_date' => '2012-12-31']);
            $this->onPage($id);
            $this->post('/landlord/tenancies/' . $id . '/end', ['moved_out_on' => '2012-06-30'])->assertRedirect();
            $this->assertSame($status, $this->statusOf($id));
        }
        $this->assertSame(0, $this->auditCount('tenancy.end'));
    }

    public function testTerminateEarlyRevokesCertificates(): void
    {
        $id = $this->tenancyIn('active');
        $cert = $this->tenancies->certificate($id, $this->tenant['profile_id']);
        $this->onPage($id);

        $this->post('/landlord/tenancies/' . $id . '/terminate', ['terminate_reason' => 'x'])->assertRedirect('/landlord/tenancies/' . $id);
        $this->assertSame('active', $this->statusOf($id));

        $this->post('/landlord/tenancies/' . $id . '/terminate', ['terminate_reason' => 'Rent arrears for four months'])
            ->assertRedirect('/landlord/tenancies/' . $id);

        $row = $this->tenancies->row($id);
        $this->assertSame('terminated', $row['status']);
        $this->assertStringContainsString('Rent arrears', (string) $row['end_reason']);
        $this->assertNull($row['moved_out_on']);
        $this->assertSame('revoked', $this->tenancies->certificateStatus($cert));
        $this->assertAudited('tenancy.terminate', 'success', $id);

        $this->post('/landlord/tenancies/' . $id . '/terminate', ['terminate_reason' => 'Again, twice'])->assertRedirect();
        $this->assertSame(1, $this->auditCount('tenancy.terminate'));
    }

    public function testDisputeKeepsCertificatesAndResolveBackToActive(): void
    {
        $id = $this->tenancyIn('active');
        $cert = $this->tenancies->certificate($id, $this->tenant['profile_id']);
        $this->onPage($id);

        $this->post('/landlord/tenancies/' . $id . '/dispute', ['dispute_reason' => 'Tenant disputes the rent increase'])
            ->assertRedirect('/landlord/tenancies/' . $id);
        $this->assertSame('disputed', $this->statusOf($id));
        $this->assertSame('valid', $this->tenancies->certificateStatus($cert));
        $this->assertAudited('tenancy.dispute', 'success', $id);

        $this->get('/landlord/tenancies/' . $id)->assertOk()->assertSee('Resolve the dispute');
        $this->post('/landlord/tenancies/' . $id . '/dispute', ['dispute_reason' => 'Disputing twice'])->assertRedirect();
        $this->assertSame(1, $this->auditCount('tenancy.dispute'));

        $this->post('/landlord/tenancies/' . $id . '/resolve', ['resolve_outcome' => 'active', 'resolve_reason' => 'Agreed a payment plan'])
            ->assertRedirect('/landlord/tenancies/' . $id);
        $this->assertSame('active', $this->statusOf($id));
        $this->assertSame('valid', $this->tenancies->certificateStatus($cert));
        $this->assertAudited('tenancy.dispute_resolved', 'success', $id);
        $last = $this->tenancies->history($id);
        $this->assertSame(['disputed', 'active'], [end($last)['from_status'], end($last)['to_status']]);
    }

    public function testResolveDisputeAsEndedRequiresMoveOutDateAndRevokes(): void
    {
        $id = $this->tenancyIn('disputed');
        $cert = $this->tenancies->certificate($id, $this->tenant['profile_id']);
        $this->onPage($id);

        $this->post('/landlord/tenancies/' . $id . '/resolve', ['resolve_outcome' => 'ended', 'resolve_reason' => 'Tenant left'])
            ->assertRedirect()->follow()->assertSee('Enter the move-out date');
        $this->assertSame('disputed', $this->statusOf($id));

        $this->post('/landlord/tenancies/' . $id . '/resolve', [
            'resolve_outcome' => 'ended',
            'resolve_reason' => 'Tenant left the property',
            'resolve_moved_out_on' => date('Y-m-d'),
        ])->assertRedirect('/landlord/tenancies/' . $id);
        $this->assertSame('ended', $this->statusOf($id));
        $this->assertSame('revoked', $this->tenancies->certificateStatus($cert));
        $this->assertAudited('tenancy.dispute_resolved', 'success', $id);
    }

    public function testDisputedTenancyCanAlsoBeEndedByMoveOut(): void
    {
        $id = $this->tenancyIn('disputed');
        $this->onPage($id);

        $this->post('/landlord/tenancies/' . $id . '/end', ['moved_out_on' => date('Y-m-d')])->assertRedirect('/landlord/tenancies/' . $id);

        $this->assertSame('ended', $this->statusOf($id));
    }

    public function testDisputeAndResolveOnlyFromTheRightStatus(): void
    {
        $awaiting = $this->tenancyIn('awaiting_tenant_confirmation');
        $this->onPage($awaiting);
        $this->post('/landlord/tenancies/' . $awaiting . '/dispute', ['dispute_reason' => 'Not yet confirmed'])->assertRedirect();
        $this->assertSame('awaiting_tenant_confirmation', $this->statusOf($awaiting));

        $active = $this->tenancyIn('ended', ['start_date' => '2014-01-01', 'end_date' => '2014-12-31']);
        $this->onPage($active);
        $this->post('/landlord/tenancies/' . $active . '/resolve', ['resolve_outcome' => 'active', 'resolve_reason' => 'Not disputed'])
            ->assertRedirect()->follow()->assertSee('Only a disputed tenancy can be resolved');
        $this->assertSame('ended', $this->statusOf($active));
        $this->assertSame(0, $this->auditCount('tenancy.dispute') + $this->auditCount('tenancy.dispute_resolved'));
    }

    public function testFinishedTenancyPageOffersNoActions(): void
    {
        $id = $this->tenancyIn('terminated', ['start_date' => '2013-01-01', 'end_date' => '2013-12-31']);
        $this->onPage($id);
        $this->get('/landlord/tenancies/' . $id)->assertOk()->assertDontSee('Record move-out')->assertDontSee('Send invitation');
    }

    public function testUnknownTenancyIs404(): void
    {
        $this->actingAs($this->l['landlord_id']);
        $this->get('/landlord/tenancies/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->get('/landlord/tenancies/not-a-uuid')->assertNotFound();
        $this->post('/landlord/tenancies/00000000-0000-4000-8000-000000000000/send')->assertNotFound();
    }
}
