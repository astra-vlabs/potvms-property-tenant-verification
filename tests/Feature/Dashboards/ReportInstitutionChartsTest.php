<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR11 / POTVMS.md §5.12, TC15: the institution verification report as an analytics page. The
 * headline, KPI tiles and charts above the tables are built from the viewer's OWN institution's
 * checks for the selected range and filters (another institution's checks are never counted), the
 * previous period of the same length is the comparison, and an institution with no checks gets
 * calm empty states instead of empty axes.
 */
final class ReportInstitutionChartsTest extends FeatureTestCase
{
    private ReportsFactory $reports;
    private string $verifier;
    private string $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
        $this->verifier = $this->factory->user('institution.verifier');
        $this->bank = $this->reports->institutionOf($this->verifier);
    }

    public function testChartsCountOnlyTheOwnInstitutionForTheRange(): void
    {
        // March 2021: 3 KYC checks on Monday 1 Mar, a no-match on Wed 3 Mar, an expired certificate (tax, consent) on Wed 10 Mar.
        $this->reports->verificationRecord($this->bank, $this->verifier, 'verified_current', 'kyc', '2021-03-01 09:00:00');
        $this->reports->verificationRecord($this->bank, $this->verifier, 'verified_current', 'kyc', '2021-03-01 10:00:00');
        $this->reports->verificationRecord($this->bank, $this->verifier, 'verified_current', 'kyc', '2021-03-01 11:00:00');
        $this->reports->verificationRecord($this->bank, $this->verifier, 'no_match', 'kyc', '2021-03-03 09:00:00');
        $this->reports->verificationRecord($this->bank, $this->verifier, 'certificate_expired', 'tax_compliance', '2021-03-10 09:00:00', 'consent');
        // Two checks in the previous 31 days (29 Jan - 28 Feb), one outside both periods.
        $this->reports->verificationRecord($this->bank, $this->verifier, 'verified_current', 'kyc', '2021-02-10 09:00:00');
        $this->reports->verificationRecord($this->bank, $this->verifier, 'verified_current', 'kyc', '2021-02-11 09:00:00');
        $this->reports->verificationRecord($this->bank, $this->verifier, 'verified_current', 'kyc', '2021-04-02 09:00:00');
        // Another institution, same days: never counted.
        $rival = $this->factory->user('institution.verifier');
        $rivalBank = $this->reports->institutionOf($rival);
        for ($i = 0; $i < 7; $i++) {
            $this->reports->verificationRecord($rivalBank, $rival, 'certificate_revoked', 'sim_registration', '2021-03-04 09:00:00', 'qr_token');
        }

        $page = $this->actingAs($this->verifier)->get('/institution/reports', ['from' => '2021-03-01', 'to' => '2021-03-31'])->assertOk()
            ->assertSeeRaw('class="focus-panel')
            ->assertSeeRaw('<figure class="chart')
            // Below ten, a change is stated as the previous count, not as a percentage.
            ->assertSee('5 checks from 1 Mar to 31 Mar 2021, up from 2 in the previous 31 days.')
            ->assertSee('60% confirmed a current or past residence; 2 did not verify.')
            // Monday 1 Mar had 3 checks; March 2021 has five Mondays, so Mondays average 0.6 a day.
            ->assertSee('Mondays are busiest: 0.6 checks on average')
            ->assertSee('4 of 5 checks were for Know your customer (KYC)')
            ->assertSee('2 checks did not verify')
            ->assertSee('4 of 5 lookups used a certificate reference')
            ->assertSee('Consent code');
        $body = $page->body();

        // KPI tiles: 5 checks (+3 on the previous 2), 3 verified, 2 did not verify: this institution only.
        $this->assertMatchesRegularExpression(
            '#<span>Checks</span></div>(<div class="stat-figure">)?<div class="stat-value"><data value="5">5</data>#',
            $body,
        );
        $this->assertStringContainsString('<span>Verified</span></div><div class="stat-value"><data value="3">3</data>', $body);
        $this->assertStringContainsString('<span>Did not verify</span></div><div class="stat-value"><data value="2">2</data>', $body);
        $this->assertStringContainsString('+3', $body);
        // Nothing of the rival's 7 revoked checks reaches a chart or table.
        $this->assertStringNotContainsString('<span class="badge badge-danger">Certificate revoked</span>', $body);
        $this->assertStringNotContainsString('QR code scan', $body);
    }

    public function testFiltersScopeTheChartsLikeTheTables(): void
    {
        $this->reports->verificationRecord($this->bank, $this->verifier, 'verified_current', 'kyc', '2021-03-01 09:00:00');
        $this->reports->verificationRecord($this->bank, $this->verifier, 'no_match', 'kyc', '2021-03-02 09:00:00');
        $this->reports->verificationRecord($this->bank, $this->verifier, 'no_match', 'other', '2021-03-02 10:00:00');

        $this->actingAs($this->verifier)
            ->get('/institution/reports', ['from' => '2021-03-01', 'to' => '2021-03-31', 'outcome' => 'no_match', 'purpose' => 'kyc'])
            ->assertOk()
            ->assertSee('1 check matched from 1 Mar to 31 Mar 2021, none in the previous 31 days.')
            ->assertSee('· outcome No match')
            // The preset chips keep the filters.
            ->assertSeeRaw('outcome=no_match&amp;purpose=kyc');
    }

    public function testAnInstitutionWithoutChecksGetsCalmEmptyStates(): void
    {
        $body = $this->actingAs($this->verifier)->get('/institution/reports', ['from' => '2021-03-01', 'to' => '2021-03-31'])->assertOk()
            ->assertSee('Your institution ran no checks in this period.')
            ->assertSee('Verify a certificate')
            ->assertSee('No checks match these filters in this period.')
            ->body();

        $this->assertStringContainsString('<div class="stat is-zero"><div class="stat-label"><span>Checks</span>', $body);
        // Empty charts never draw an axis.
        $this->assertStringNotContainsString('class="chart-grid', $body);
        $this->assertStringNotContainsString('class="chart-hits', $body);
        $this->assertAudited('report.view', 'success', $this->bank);
    }
}
