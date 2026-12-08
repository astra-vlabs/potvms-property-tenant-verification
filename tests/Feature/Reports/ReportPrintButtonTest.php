<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use Tests\Support\FeatureTestCase;

/**
 * FR11 / POTVMS.md §5.12 "printable" reports (review finding: the report pages had no print
 * control): every printable report page offers a Print button (`data-print`, wired up in
 * public/assets/js/app.js and hidden from the printout with the rest of `.actions`).
 */
final class ReportPrintButtonTest extends FeatureTestCase
{
    private const PRINT_BUTTON = '<button type="button" class="btn" data-print>Print</button>';

    public function testEveryPrintableReportHasAPrintButton(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $reference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$s['tenancy_id']]);

        $this->actingAs($s['tenant']['user_id'])->get('/tenant/reports/tenancy-history')->assertOk()->assertSeeRaw(self::PRINT_BUTTON);

        $this->actingAs($s['landlord_id']);
        $this->get('/landlord/reports/occupancy')->assertOk()->assertSeeRaw(self::PRINT_BUTTON);
        $this->get('/landlord/reports/tenancy-history', ['tenancy' => $reference])->assertOk()->assertSeeRaw(self::PRINT_BUTTON);
        $this->get('/landlord/reports/tenancy-history')->assertOk()->assertDontSee('data-print');

        $this->actingAs($this->factory->user('platform_admin'))->get('/admin/reports')->assertOk()->assertSeeRaw(self::PRINT_BUTTON);
        $this->actingAs($this->factory->user('institution.verifier'))->get('/institution/reports')->assertOk()->assertSeeRaw(self::PRINT_BUTTON);
        $this->actingAs($this->factory->user('institution.auditor'))->get('/audit/reports')->assertOk()->assertSeeRaw(self::PRINT_BUTTON);
    }
}
