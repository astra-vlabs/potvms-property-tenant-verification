<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use App\Services\Dashboards\LandlordPropertyName;
use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR11 / POTVMS.md §5.12: the record tables under the report charts.
 *
 * - The occupancy report's table is grouped by property: one heading per property (its name as a name,
 *   its address, how many of its spaces are occupied, a link to its history), then its spaces in natural
 *   order, own institution only.
 * - Verification outcomes have one wording on screen, in tables as in charts and filters
 *   (InstitutionCheckLabels::OUTCOMES); the CSV exports keep the recorded codes.
 */
final class ReportRecordTablesTest extends FeatureTestCase
{
    private ReportsFactory $reports;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
    }

    public function testOccupancyTableIsGroupedByPropertyWithSpacesInNaturalOrder(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $multi = $this->factory->property($s['institution_id'], $s['landlord_id'], ['occupancy_type' => 'multi']);
        $this->reports->unit($multi, 'Room 10', $s['landlord_id']);
        $room2 = $this->reports->unit($multi, 'Room 2', $s['landlord_id']);
        $this->reports->unit($multi, 'Room 1', $s['landlord_id']);
        $tenant = $this->factory->tenant();
        $this->factory->tenancy($multi, $tenant['profile_id'], ['unit_id' => $room2, 'start_date' => '2026-01-10']);
        $other = $this->factory->activeTenancyScenario();
        $multiStand = $this->stand($multi);

        $body = $this->actingAs($s['landlord_id'])->get('/landlord/reports/occupancy')->assertOk()
            ->assertSeeRaw('<span class="ws-rpt-occ-name">' . e(LandlordPropertyName::display($multiStand)) . '</span>')
            ->assertSeeRaw('<span class="ws-rpt-occ-name">' . e(LandlordPropertyName::display($this->stand($s['property_id']))) . '</span>')
            ->assertSee('1 of 3 spaces occupied')
            ->assertSee('1 of 1 space occupied')
            ->assertSee('Whole property')
            ->assertSee(e(url('/landlord/reports/tenancy-history', ['property' => $multiStand])))
            ->assertDontSee(LandlordPropertyName::display($this->stand($other['property_id'])))
            ->body();

        // The name is said once per property in the table (the registry capitals not at all), then each space.
        $table = substr($body, (int) strpos($body, '<table class="table table-keep ws-rpt-occ">'));
        $this->assertSame(2, substr_count($table, '<tbody class="ws-rpt-occ-group">'));
        $this->assertSame(1, substr_count($table, '>' . e(LandlordPropertyName::display($multiStand)) . '<'));
        $this->assertStringNotContainsString('>' . e($multiStand) . '<', $table);
        $room1At = (int) strpos($table, '>Room 1<');
        $room2At = (int) strpos($table, '>Room 2<');
        $room10At = (int) strpos($table, '>Room 10<');
        $this->assertTrue($room1At > 0 && $room1At < $room2At && $room2At < $room10At, 'Spaces are in natural order.');
    }

    private function stand(string $propertyId): string
    {
        return (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$propertyId]);
    }

    public function testVerificationOutcomesHaveOneWordingInTheTablesAndCodesInTheCsv(): void
    {
        $verifier = $this->factory->user('institution.verifier');
        $bank = $this->reports->institutionOf($verifier);
        $this->reports->verificationRecord($bank, $verifier, 'verified_current', 'kyc', '2019-06-12 10:00:00');
        $this->reports->verificationRecord($bank, $verifier, 'verified_historical', 'kyc', '2019-06-12 11:00:00', 'consent');
        $this->reports->verificationRecord($bank, $verifier, 'not_verified', 'kyc', '2019-06-13 11:00:00', 'consent');
        $range = ['from' => '2019-06-01', 'to' => '2019-06-30'];

        $viewers = [
            [$this->factory->user('institution.auditor'), '/audit/reports'],
            [$this->factory->user('platform_admin'), '/admin/reports'],
            [$verifier, '/institution/reports'],
        ];
        foreach ($viewers as [$viewer, $path]) {
            $this->actingAs($viewer)->get($path, $range)->assertOk()
                ->assertSeeRaw('>Valid or residence confirmed</span>')
                ->assertSeeRaw('>Past residence only</span>')
                ->assertSeeRaw('>Not verified</span>')
                ->assertDontSee('Verified current')
                ->assertDontSee('Verified historical');
        }

        // The exports stay as recorded: machine codes.
        $csv = $this->actingAs($verifier)->get('/institution/reports/export', $range)->assertOk()->body();
        $this->assertStringContainsString('"By outcome",verified_current,1', $csv);
        $this->assertStringContainsString('"By outcome",not_verified,1', $csv);
    }
}
