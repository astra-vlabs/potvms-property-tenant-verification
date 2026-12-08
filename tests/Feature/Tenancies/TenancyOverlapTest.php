<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancies;

use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * TC14 / §5.5 / §10 data integrity — a single-occupancy property (or 'single' unit) cannot
 * have two overlapping tenancies in awaiting_tenant_confirmation / active / disputed; an
 * open-ended lease overlaps everything after its start. Checked when the landlord sends an
 * invite, when the tenant confirms, and when a tenancy is renewed. Drafts and finished
 * tenancies never block; 'shared' units allow several tenants.
 */
final class TenancyOverlapTest extends FeatureTestCase
{
    private TenancyFactory $tenancies;

    /** @var array{landlord_id: string, institution_id: string, property_id: string} */
    private array $l;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenancies = new TenancyFactory($this->factory);
        $this->l = $this->tenancies->landlord();
    }

    /**
     * Try to create-and-send a tenancy for a new tenant; return whether it was stored.
     */
    private function invite(string $propertyId, string $start, ?string $end, ?string $unitId = null, ?string $reference = null): bool
    {
        $reference ??= $this->factory->tenant()['tvms_reference'];
        $before = (int) $this->db->fetchValue('SELECT COUNT(*) FROM tenancies WHERE property_id = ?', [$propertyId]);
        $this->actingAs($this->l['landlord_id'])->get('/landlord/tenancies/new');
        $this->post('/landlord/tenancies', [
            'property_id' => $propertyId,
            'unit_id' => $unitId ?? '',
            'identify_by' => 'reference',
            'tenant_identifier' => $reference,
            'start_date' => $start,
            'end_date' => $end ?? '',
            'intent' => 'send',
        ])->assertRedirect();

        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM tenancies WHERE property_id = ?', [$propertyId]) === $before + 1;
    }

    private function existing(string $status, string $start, ?string $end, ?string $unitId = null, ?string $propertyId = null): string
    {
        return $this->tenancies->tenancy($propertyId ?? $this->l['property_id'], $this->factory->tenant()['profile_id'], [
            'status' => $status,
            'start_date' => $start,
            'end_date' => $end,
            'unit_id' => $unitId,
        ]);
    }

    public function testOverlappingInviteOnSingleOccupancyPropertyIsRejected(): void
    {
        $this->existing('active', '2026-01-01', '2026-12-31');

        $this->assertFalse($this->invite($this->l['property_id'], '2026-06-01', '2027-05-31'));
        $this->get('/landlord/tenancies/new')->assertSee('single-occupancy property');
        $this->assertFalse($this->invite($this->l['property_id'], '2025-06-01', '2026-01-01'), 'Same-day boundary overlaps (inclusive dates).');
        $this->assertFalse($this->invite($this->l['property_id'], '2025-01-01', null), 'An open-ended new lease overlaps a later one.');
        $this->assertTrue($this->invite($this->l['property_id'], '2027-01-01', null), 'Adjacent dates do not overlap.');
        $this->assertSame(1, $this->auditCount('tenancy.create'));
    }

    public function testOpenEndedExistingTenancyBlocksEverythingAfterItsStart(): void
    {
        $this->existing('active', '2025-06-01', null);

        $this->assertFalse($this->invite($this->l['property_id'], '2040-01-01', '2040-12-31'));
        $this->assertTrue($this->invite($this->l['property_id'], '2024-01-01', '2025-05-31'));
    }

    public function testAwaitingAndDisputedTenanciesBlockButDraftsAndFinishedOnesDoNot(): void
    {
        foreach (['awaiting_tenant_confirmation', 'disputed'] as $status) {
            $l = $this->tenancies->landlord();
            $this->l = $l;
            $this->existing($status, '2026-01-01', '2026-12-31');
            $this->assertFalse($this->invite($l['property_id'], '2026-03-01', '2026-04-30'), $status . ' must block');
        }
        foreach (['draft', 'ended', 'terminated', 'rejected'] as $status) {
            $l = $this->tenancies->landlord();
            $this->l = $l;
            $this->existing($status, '2026-01-01', '2026-12-31');
            $this->assertTrue($this->invite($l['property_id'], '2026-03-01', '2026-04-30'), $status . ' must not block');
        }
    }

    public function testDraftsMayOverlapButSendingIsChecked(): void
    {
        $this->existing('active', '2026-01-01', null);
        $tenant = $this->factory->tenant();
        $this->actingAs($this->l['landlord_id'])->get('/landlord/tenancies/new');
        $this->post('/landlord/tenancies', [
            'property_id' => $this->l['property_id'],
            'identify_by' => 'reference',
            'tenant_identifier' => $tenant['tvms_reference'],
            'start_date' => '2026-10-01',
            'intent' => 'draft',
        ])->assertRedirect();
        $draft = $this->tenancies->latestOn($this->l['property_id']);
        $this->assertSame('draft', $draft['status']);

        $this->get('/landlord/tenancies/' . $draft['id']);
        $this->post('/landlord/tenancies/' . $draft['id'] . '/send')->assertRedirect('/landlord/tenancies/' . $draft['id']);
        $this->assertSame('draft', $this->tenancies->row((string) $draft['id'])['status']);
        $this->assertSame(0, $this->auditCount('tenancy.invite'));
    }

    public function testSingleUnitsAreCheckedPerUnitAndSharedUnitsAllowSeveralTenants(): void
    {
        $multi = $this->tenancies->multiProperty($this->l['institution_id'], $this->l['landlord_id']);
        $flat1 = $this->tenancies->unit($multi, $this->l['landlord_id'], 'Flat 1');
        $flat2 = $this->tenancies->unit($multi, $this->l['landlord_id'], 'Flat 2');
        $shared = $this->tenancies->unit($multi, $this->l['landlord_id'], 'Room A', 'shared');
        $this->existing('active', '2026-01-01', null, $flat1, $multi);
        $sharer = $this->factory->tenant();
        $this->tenancies->tenancy($multi, $sharer['profile_id'], ['unit_id' => $shared, 'start_date' => '2026-01-01', 'end_date' => null]);

        $this->assertFalse($this->invite($multi, '2026-05-01', null, $flat1), 'single unit blocks');
        $this->assertTrue($this->invite($multi, '2026-05-01', null, $flat2), 'another unit is independent');
        $this->assertTrue($this->invite($multi, '2026-05-01', null, $shared), 'shared unit takes a second tenant');
        $this->assertFalse($this->invite($multi, '2026-05-01', null, $shared, $sharer['tvms_reference']), 'but not the same tenant twice');
    }

    public function testTenantConfirmationIsRejectedWhenItWouldOverlap(): void
    {
        $tenant = $this->factory->tenant();
        $invite = $this->tenancies->tenancy($this->l['property_id'], $tenant['profile_id'], [
            'status' => 'awaiting_tenant_confirmation',
            'start_date' => '2026-10-01',
            'end_date' => null,
        ]);
        // e.g. another path let an active tenancy in after the invitation was sent
        $this->existing('active', '2026-09-01', '2027-08-31');

        $this->actingAs($tenant['user_id'])->get('/tenant/tenancies/' . $invite)->assertOk();
        $this->post('/tenant/tenancies/' . $invite . '/confirm')
            ->assertRedirect('/tenant/tenancies/' . $invite)
            ->follow()
            ->assertSee('overlap another tenancy');

        $this->assertSame('awaiting_tenant_confirmation', $this->tenancies->row($invite)['status']);
        $this->assertSame(0, $this->auditCount('tenancy.confirm'));
    }

    public function testRenewalIntoAnotherTenancyIsRejected(): void
    {
        $current = $this->existing('active', '2026-01-01', '2026-12-31');
        $this->existing('awaiting_tenant_confirmation', '2027-02-01', null);
        $this->actingAs($this->l['landlord_id'])->get('/landlord/tenancies/' . $current);

        $this->post('/landlord/tenancies/' . $current . '/renew', ['renew_end_date' => '2027-06-30'])
            ->assertRedirect()->follow()->assertSee('single-occupancy');
        $this->assertSame('2026-12-31', $this->tenancies->row($current)['end_date']);

        $this->post('/landlord/tenancies/' . $current . '/renew', ['renew_end_date' => '2027-01-31'])
            ->assertRedirect('/landlord/tenancies/' . $current);
        $this->assertSame('2027-01-31', $this->tenancies->row($current)['end_date']);
    }
}
