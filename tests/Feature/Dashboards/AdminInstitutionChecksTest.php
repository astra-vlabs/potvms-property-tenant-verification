<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * The check activity charts on the administrator's institution page (§5.2 with the §5.12 verification
 * activity figures): only that institution's checks are counted, over the last 12 complete weeks, and
 * institutions that do not check certificates get no chart.
 */
final class AdminInstitutionChecksTest extends FeatureTestCase
{
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->factory->user('platform_admin');
    }

    public function testTheChartsCountOnlyThisInstitutionsChecksInCompleteWeeks(): void
    {
        $reports = new ReportsFactory($this->factory);
        $bank = $this->factory->institution('bank', 'confirmation', ['name' => 'Charted Bank']);
        $bankVerifier = $this->factory->user('institution.verifier', ['institution_id' => $bank]);
        $school = $this->factory->institution('school', 'validity', ['name' => 'Other School']);
        $schoolVerifier = $this->factory->user('institution.verifier', ['institution_id' => $school]);

        $today = (new \DateTimeImmutable($this->db->now()))->setTime(12, 0);
        $lastWeek = $today->modify('-' . ((int) $today->format('N') - 1) . ' days')->modify('-3 days')->format('Y-m-d H:i:s');
        $reports->verificationRecord($bank, $bankVerifier, 'verified_current', 'kyc', $lastWeek);
        $reports->verificationRecord($bank, $bankVerifier, 'verified_current', 'kyc', $lastWeek);
        $reports->verificationRecord($bank, $bankVerifier, 'no_match', 'kyc', $lastWeek);
        $reports->verificationRecord($bank, $bankVerifier, 'certificate_expired', 'kyc', $lastWeek);
        // The running week is not complete yet, and a check long ago is outside the 12 weeks.
        $reports->verificationRecord($bank, $bankVerifier, 'verified_current', 'kyc', $today->format('Y-m-d H:i:s'));
        $reports->verificationRecord($bank, $bankVerifier, 'verified_current', 'kyc', $today->modify('-120 days')->format('Y-m-d H:i:s'));
        // Another institution's checks never reach this page.
        foreach (range(1, 5) as $ignored) {
            $reports->verificationRecord($school, $schoolVerifier, 'no_match', 'school_enrolment', $lastWeek);
        }

        $body = $this->actingAs($this->admin)->get('/admin/institutions/' . $bank)->assertOk()->body();

        $weekly = $this->figure($body, 'institution-checks-weekly');
        $this->assertStringContainsString('<span class="chart-summary-value">4</span>', $weekly);
        $outcomes = $this->figure($body, 'institution-checks-outcomes');
        $this->assertStringContainsString('<span class="chart-summary-value">2</span>', $outcomes, 'the no-match and the expired check');
        $this->assertStringContainsString('50% of checks verified', $outcomes);
        $this->assertAudited('institution.view', 'success', $bank);
    }

    public function testAnInstitutionWithoutChecksShowsTheEmptyState(): void
    {
        $idle = $this->factory->institution('council', 'validity', ['name' => 'Quiet Council']);

        $body = $this->actingAs($this->admin)->get('/admin/institutions/' . $idle)->assertOk()->body();

        $this->assertStringContainsString('This institution has made no checks in the last 12 weeks.', $body);
    }

    public function testInstitutionsThatDoNotCheckCertificatesGetNoChart(): void
    {
        $agency = $this->factory->institution('managing_agency', 'none', ['name' => 'Chartless Agency']);

        $body = $this->actingAs($this->admin)->get('/admin/institutions/' . $agency)->assertOk()->body();

        $this->assertStringNotContainsString('institution-checks-weekly', $body);
        $this->assertStringNotContainsString('institution-checks-outcomes', $body);
    }

    private function figure(string $body, string $id): string
    {
        $from = strpos($body, 'id="' . $id . '"');
        $this->assertNotFalse($from, $id);
        $to = strpos($body, '</figure>', (int) $from);

        return substr($body, (int) $from, ($to === false ? strlen($body) : $to) - (int) $from);
    }
}
