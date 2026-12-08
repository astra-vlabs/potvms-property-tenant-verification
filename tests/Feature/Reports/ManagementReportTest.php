<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR11 / POTVMS.md §5.12 "Management summary (volumes, turnaround time, rejection reasons)"
 * for platform administrators, with an audited CSV export (§5.13).
 *
 * Test data is dated April 2021 so committed rows from other runs never skew the counts.
 */
final class ManagementReportTest extends FeatureTestCase
{
    private ReportsFactory $reports;
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
        $this->admin = $this->factory->user('platform_admin');
    }

    private function seedApril2021(): void
    {
        $this->factory->user('tenant', ['created_at' => '2021-04-02 10:00:00']);
        $this->factory->user('tenant', ['created_at' => '2021-04-03 10:00:00']);
        $this->factory->user('landlord', ['created_at' => '2021-04-03 11:00:00']);

        $s = $this->factory->activeTenancyScenario();
        $this->factory->tenancy($s['property_id'], $s['tenant']['profile_id'], [
            'status' => 'ended', 'created_at' => '2021-04-04 09:00:00', 'start_date' => '2021-01-01', 'end_date' => '2021-03-31',
        ]);
        $this->factory->tenancy($s['property_id'], $s['tenant']['profile_id'], [
            'status' => 'awaiting_tenant_confirmation', 'created_at' => '2021-04-05 09:00:00', 'start_date' => '2021-05-01',
        ]);

        [$tenancy, $profile, $requester] = [$s['tenancy_id'], $s['tenant']['profile_id'], $s['tenant']['user_id']];
        $request = fn (string $status, string $created, ?string $decided = null, ?string $reason = null): string => $this->reports
            ->certificateRequest($tenancy, $profile, $requester, $status, $created, $decided, $decided === null ? null : $this->admin, $reason);
        $approved = $request('approved', '2021-04-01 08:00:00', '2021-04-01 20:00:00');                    // 12 h
        $request('rejected', '2021-04-02 08:00:00', '2021-04-03 08:00:00', 'Blurred ID copy');             // 24 h
        $request('rejected', '2021-04-05 08:00:00', '2021-04-05 14:00:00', 'Blurred ID copy');             // 6 h
        $request('rejected', '2021-04-06 08:00:00', '2021-04-06 09:00:00', 'Tenancy not yet active');      // 1 h
        $request('requested', '2021-04-10 08:00:00');
        $this->reports->certificate($approved, $tenancy, $profile, $this->admin, 'valid', '2021-04-01 20:00:00');

        $verifier = $this->factory->user('institution.verifier');
        $this->reports->verificationRecord($this->reports->institutionOf($verifier), $verifier, 'verified_current', 'kyc', '2021-04-07 09:00:00');
    }

    public function testSummaryReportsVolumesTurnaroundAndRejectionReasons(): void
    {
        $this->seedApril2021();
        $this->actingAs($this->admin);

        $this->get('/admin/reports', ['from' => '2021-04-01', 'to' => '2021-04-30'])->assertOk()
            ->assertSee('Certificate request turnaround')
            ->assertSee('10.8 h')   // average of 12, 24, 6 and 1 hours
            ->assertSee('9.0 h')    // median of 1, 6, 12, 24
            ->assertSee('24.0 h')   // longest
            ->assertSee('Blurred ID copy')
            ->assertSee('Tenancy not yet active');

        $csv = $this->csvMap($this->get('/admin/reports/export', ['from' => '2021-04-01', 'to' => '2021-04-30'])->assertOk()->body());
        $this->assertSame('2', $csv['Registrations by role|tenant']);
        $this->assertSame('1', $csv['Registrations by role|landlord']);
        $this->assertSame('1', $csv['Tenancies created by status|ended']);
        $this->assertSame('1', $csv['Tenancies created by status|awaiting_tenant_confirmation']);
        $this->assertSame('1', $csv['Certificate requests by status|approved']);
        $this->assertSame('3', $csv['Certificate requests by status|rejected']);
        $this->assertSame('1', $csv['Certificate requests by status|requested']);
        $this->assertSame('1', $csv['Certificates|issued']);
        $this->assertSame('4', $csv['Turnaround (hours)|decided_requests']);
        $this->assertSame('10.8', $csv['Turnaround (hours)|average_hours']);
        $this->assertSame('9', $csv['Turnaround (hours)|median_hours']);
        $this->assertSame('2', $csv['Rejection reasons|Blurred ID copy']);
        $this->assertSame('1', $csv['Rejection reasons|Tenancy not yet active']);
        $this->assertSame('1', $csv['Verification outcomes|verified_current']);
    }

    public function testEmptyPeriodShowsNoTurnaround(): void
    {
        $this->actingAs($this->admin)->get('/admin/reports', ['from' => '2019-01-01', 'to' => '2019-01-31'])->assertOk()
            ->assertSee('No certificate requests in this period.')
            ->assertSee('No rejected requests in this period.');
    }

    public function testViewAndExportAreAudited(): void
    {
        $this->actingAs($this->admin);
        $this->get('/admin/reports', ['from' => '2021-04-01', 'to' => '2021-04-30'])->assertOk();
        $this->get('/admin/reports/export', ['from' => '2021-04-01', 'to' => '2021-04-30'])->assertOk();

        $view = $this->auditEntries('report.view')[0] ?? null;
        $export = $this->auditEntries('report.export')[0] ?? null;
        $this->assertNotNull($view);
        $this->assertNotNull($export);
        $this->assertStringContainsString('"report":"management"', (string) $view['context']);
        $this->assertStringContainsString('"format":"csv"', (string) $export['context']);
        $this->assertSame($view['query_digest'], $export['query_digest']);
        $this->assertSame($this->admin, $export['actor_user_id']);
    }

    public function testDateRangeRulesAreEnforced(): void
    {
        $this->actingAs($this->admin);
        $this->get('/admin/reports', ['from' => '2021-04-30', 'to' => '2021-04-01'])
            ->assertRedirect('/admin/reports')->follow()->assertSee('End date must not be before from.');
        $this->get('/admin/reports/export', ['from' => '2019-01-01', 'to' => '2021-01-01'])
            ->assertRedirect('/admin/reports')->follow()->assertSee('Choose a date range of at most 366 days.');
        $this->assertSame(0, $this->auditCount('report.export'));
    }

    /**
     * @return array<string, string>
     */
    private function csvMap(string $content): array
    {
        $lines = preg_split('/\r\n/', trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $content))) ?: [];
        $map = [];
        foreach (array_slice($lines, 1) as $line) {
            $row = str_getcsv($line, ',', '"', '');
            $map[$row[0] . '|' . $row[1]] = (string) $row[2];
        }

        return $map;
    }
}
