<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR11 / POTVMS.md §5.12 "Verification activity report (by date range, outcome) — institution",
 * TC15: a verifier sees only their own institution's verification activity (never another
 * institution's), filtered by outcome and purpose, with an audited CSV export.
 */
final class InstitutionReportTest extends FeatureTestCase
{
    private ReportsFactory $reports;
    private string $verifierA;
    private string $bankA;
    private string $verifierB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
        $this->verifierA = $this->factory->user('institution.verifier');
        $this->bankA = $this->reports->institutionOf($this->verifierA);
        $this->verifierB = $this->factory->user('institution.verifier');
        $bankB = $this->reports->institutionOf($this->verifierB);

        // Yesterday: inside the default range (the last 30 whole days, ending yesterday).
        $yesterday = (new \DateTimeImmutable('yesterday'))->format('Y-m-d 10:00:00');
        $this->reports->verificationRecord($this->bankA, $this->verifierA, 'verified_current', 'kyc', $yesterday);
        $this->reports->verificationRecord($this->bankA, $this->verifierA, 'verified_current', 'kyc', $yesterday);
        $this->reports->verificationRecord($this->bankA, $this->verifierA, 'no_match', 'other', $yesterday, 'consent');
        $this->reports->verificationRecord($this->bankA, $this->verifierA, 'certificate_expired', 'kyc', $yesterday);
        for ($i = 0; $i < 5; $i++) {
            $this->reports->verificationRecord($bankB, $this->verifierB, 'verified_historical', 'tax_compliance', $yesterday);
        }
    }

    public function testVerifierSeesOnlyOwnInstitutionActivity(): void
    {
        $page = $this->actingAs($this->verifierA)->get('/institution/reports')->assertOk()
            ->assertSee('Know your customer (KYC)')
            ->assertSee('4 checks from ');
        // The "Checks" stat tile counts only this institution's 4 checks (bank B's 5 are not added).
        $this->assertMatchesRegularExpression(
            '#<span>Checks</span></div>(<div class="stat-figure">)?<div class="stat-value"><data value="4">4</data>#',
            $page->body(),
        );

        $csv = $this->csvMap($this->get('/institution/reports/export')->assertOk()->body());
        $this->assertSame('4', $csv['Total verifications|total']);
        $this->assertSame('2', $csv['By outcome|verified_current']);
        $this->assertSame('1', $csv['By outcome|no_match']);
        $this->assertSame('1', $csv['By outcome|certificate_expired']);
        $this->assertSame('3', $csv['By purpose|Know your customer (KYC)']);
        $this->assertSame('1', $csv['By lookup type|consent']);
        $this->assertArrayNotHasKey('By outcome|verified_historical', $csv);

        $csvB = $this->csvMap($this->actingAs($this->verifierB)->get('/institution/reports/export')->assertOk()->body());
        $this->assertSame('5', $csvB['Total verifications|total']);
        $this->assertArrayNotHasKey('By outcome|verified_current', $csvB);
    }

    public function testOutcomeAndPurposeFilters(): void
    {
        $this->actingAs($this->verifierA);
        $byOutcome = $this->csvMap($this->get('/institution/reports/export', ['outcome' => 'verified_current'])->body());
        $this->assertSame('2', $byOutcome['Total verifications|total']);
        $byPurpose = $this->csvMap($this->get('/institution/reports/export', ['purpose' => 'other'])->body());
        $this->assertSame('1', $byPurpose['Total verifications|total']);
        // On screen an outcome has one wording (InstitutionCheckLabels::OUTCOMES); the CSV keeps the code.
        $this->get('/institution/reports', ['outcome' => 'verified_current', 'purpose' => 'kyc'])->assertOk()
            ->assertSee('Valid or residence confirmed')
            ->assertDontSee('Verified current');
    }

    public function testDateRangeExcludesOlderActivity(): void
    {
        $this->reports->verificationRecord($this->bankA, $this->verifierA, 'not_verified', 'kyc', '2021-06-01 10:00:00');
        $this->actingAs($this->verifierA);
        $csv = $this->csvMap($this->get('/institution/reports/export', ['from' => '2021-06-01', 'to' => '2021-06-30'])->body());
        $this->assertSame('1', $csv['Total verifications|total']);
        $this->assertSame('1', $csv['By outcome|not_verified']);
        $this->assertSame('1', $csv['Per day|2021-06-01']);
    }

    public function testInvalidFiltersAreRejected(): void
    {
        $this->actingAs($this->verifierA);
        $this->get('/institution/reports', ['purpose' => 'fishing'])
            ->assertRedirect('/institution/reports')->follow()->assertSee('Purpose has an invalid value.');
        $this->get('/institution/reports', ['outcome' => 'everything'])->assertRedirect('/institution/reports');
        $this->get('/institution/reports', ['from' => '2021-01-01', 'to' => '2022-06-01'])
            ->assertRedirect('/institution/reports')->follow()->assertSee('Choose a date range of at most 366 days.');
    }

    public function testViewAndExportAreAuditedAgainstOwnInstitution(): void
    {
        $this->actingAs($this->verifierA);
        $this->get('/institution/reports', ['outcome' => 'no_match'])->assertOk();
        $this->get('/institution/reports/export', ['outcome' => 'no_match'])->assertOk();

        $this->assertAudited('report.view', 'success', $this->bankA);
        $this->assertAudited('report.export', 'success', $this->bankA);
        $view = $this->auditEntries('report.view')[0];
        $export = $this->auditEntries('report.export')[0];
        $this->assertSame('institution', $view['subject_type']);
        $this->assertStringContainsString('"outcome":"no_match"', (string) $view['context']);
        $this->assertSame($view['query_digest'], $export['query_digest']);
        $this->assertSame($this->bankA, $export['actor_institution_id']);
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
