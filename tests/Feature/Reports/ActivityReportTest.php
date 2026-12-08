<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR11 / POTVMS.md §5.12, §4.3 (Oversight level): aggregate activity reports for auditors and
 * administrators — verification outcomes, sign-ins per day, ZRP requests by status,
 * certificate issuance — counts only, audited as report.view / report.export.
 *
 * Test data is dated March 2021 so rows committed by other test runs never skew the counts.
 */
final class ActivityReportTest extends FeatureTestCase
{
    private ReportsFactory $reports;
    private string $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
        $this->auditor = $this->factory->user('institution.auditor');
    }

    private function seedMarch2021(): void
    {
        $bankVerifier = $this->factory->user('institution.verifier');
        $bank = $this->reports->institutionOf($bankVerifier);
        $school = $this->factory->institution('school', 'validity');
        $schoolVerifier = $this->factory->user('institution.verifier', ['institution_id' => $school]);
        $this->reports->verificationRecord($bank, $bankVerifier, 'verified_current', 'kyc', '2021-03-05 09:00:00');
        $this->reports->verificationRecord($bank, $bankVerifier, 'verified_current', 'kyc', '2021-03-05 10:00:00');
        $this->reports->verificationRecord($bank, $bankVerifier, 'no_match', 'kyc', '2021-03-06 10:00:00');
        $this->reports->verificationRecord($school, $schoolVerifier, 'certificate_revoked', 'school_enrolment', '2021-03-06 11:00:00');
        $this->reports->verificationRecord($bank, $bankVerifier, 'verified_current', 'kyc', '2021-04-01 09:00:00'); // outside

        foreach (['auth.login', 'auth.login', 'auth.login', 'auth.login_failed', 'auth.login_failed'] as $action) {
            $this->reports->auditEntry($action, ['created_at' => '2021-03-05 08:00:00']);
        }
        $this->reports->auditEntry('auth.lockout', ['outcome' => 'denied', 'created_at' => '2021-03-06 08:00:00']);
        $this->reports->auditEntry('public_verify.lookup', ['created_at' => '2021-03-07 08:00:00']);
        $this->reports->auditEntry('public_verify.lookup', ['outcome' => 'no_match', 'created_at' => '2021-03-07 08:05:00']);

        $officer = $this->factory->user('institution.officer');
        $zrp = $this->reports->institutionOf($officer);
        $supervisor = $this->factory->user('institution.supervisor', ['institution_id' => $zrp]);
        $this->reports->investigativeRequest($officer, $zrp, 'pending', null, '2021-03-08 09:00:00');
        $this->reports->investigativeRequest($officer, $zrp, 'denied', $supervisor, '2021-03-09 09:00:00');

        $s = $this->factory->activeTenancyScenario();
        $admin = $this->factory->user('platform_admin');
        $request = $this->reports->certificateRequest($s['tenancy_id'], $s['tenant']['profile_id'], $s['tenant']['user_id'], 'approved');
        $this->reports->certificate($request, $s['tenancy_id'], $s['tenant']['profile_id'], $admin, 'valid', '2021-03-10 12:00:00');
        $old = $this->reports->certificateRequest($s['tenancy_id'], $s['tenant']['profile_id'], $s['tenant']['user_id'], 'approved');
        $this->reports->certificate($old, $s['tenancy_id'], $s['tenant']['profile_id'], $admin, 'expired', '2020-12-10 12:00:00');
    }

    public function testReportCountsActivityInTheRangeOnly(): void
    {
        $this->seedMarch2021();
        $this->actingAs($this->auditor);

        $page = $this->get('/audit/reports', ['from' => '2021-03-01', 'to' => '2021-03-31'])->assertOk();
        $page->assertSee('1 Mar 2021 to 31 Mar 2021 (31 days)')->assertSee('Institutional verifications');

        $csv = $this->csvMap($this->get('/audit/reports/export', ['from' => '2021-03-01', 'to' => '2021-03-31'])->assertOk()->body());
        $this->assertSame('2', $csv['Verification outcome|verified_current']);
        $this->assertSame('1', $csv['Verification outcome|no_match']);
        $this->assertSame('1', $csv['Verification outcome|certificate_revoked']);
        $this->assertSame('3', $csv['Verification by institution type|bank']);
        $this->assertSame('1', $csv['Verification by institution type|school']);
        $this->assertSame('2', $csv['Verifications per day|2021-03-05']);
        $this->assertSame('3', $csv['Sign-in activity|logins']);
        $this->assertSame('2', $csv['Sign-in activity|failed_logins']);
        $this->assertSame('1', $csv['Sign-in activity|lockouts']);
        $this->assertSame('1', $csv['Public verify lookups|success']);
        $this->assertSame('1', $csv['Public verify lookups|no_match']);
        $this->assertSame('1', $csv['ZRP requests by status|pending']);
        $this->assertSame('1', $csv['ZRP requests by status|denied']);
        $this->assertSame('1', $csv['Certificates|issued']);
        $this->assertSame('1', $csv['Certificates|expired']);
        $this->assertSame('0', $csv['Certificates|revoked']);
    }

    public function testReportContainsNoPersonalRecordContent(): void
    {
        $this->seedMarch2021();
        $s = $this->factory->activeTenancyScenario();
        $name = $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$s['tenant']['profile_id']],
        ));
        $this->actingAs($this->auditor);
        foreach (['/audit/reports', '/audit/reports/export'] as $path) {
            $body = $this->get($path, ['from' => '2021-03-01', 'to' => '2021-03-31'])->assertOk()->body();
            $this->assertStringNotContainsString($name, $body);
            $this->assertStringNotContainsString($s['tenant']['national_id'], $body);
            $this->assertStringNotContainsString('12 Test Avenue', $body);
        }
    }

    public function testViewAndExportAreAuditedWithAReportReference(): void
    {
        $this->actingAs($this->auditor);
        $page = $this->get('/audit/reports', ['from' => '2021-03-01', 'to' => '2021-03-31'])->assertOk();
        $view = $this->auditEntries('report.view')[0] ?? null;
        $this->assertNotNull($view);
        $context = json_decode((string) $view['context'], true);
        $this->assertSame('oversight', $context['report']);
        $this->assertSame('2021-03-01', $context['from']);
        $page->assertSee($context['reference']);
        $this->assertSame(64, strlen((string) $view['query_digest']));

        $export = $this->get('/audit/reports/export', ['from' => '2021-03-01', 'to' => '2021-03-31'])->assertOk();
        $entry = $this->auditEntries('report.export')[0] ?? null;
        $this->assertNotNull($entry);
        $exportContext = json_decode((string) $entry['context'], true);
        $this->assertSame('csv', $exportContext['format']);
        $this->assertStringContainsString($exportContext['reference'], (string) $export->response->header('Content-Disposition'));
        $this->assertSame($view['query_digest'], $entry['query_digest'], 'same report parameters, same digest');
    }

    public function testDefaultRangeIsTheLastThirtyDays(): void
    {
        // Thirty whole days ending yesterday: the window every dashboard uses (today is still running).
        $to = new \DateTimeImmutable('yesterday');
        $from = $to->modify('-29 days');
        $this->actingAs($this->auditor)->get('/audit/reports')->assertOk()
            ->assertSee(format_date($from->format('Y-m-d')) . ' to ' . format_date($to->format('Y-m-d')) . ' (30 days)')
            // Including today is the reader's choice: the same 30 days moved on by one.
            ->assertSee('Include today so far')
            ->assertSeeRaw('from=' . $from->modify('+1 day')->format('Y-m-d') . '&amp;to=' . date('Y-m-d'));
    }

    public function testDateRangeRulesAreEnforced(): void
    {
        $this->actingAs($this->auditor);
        $this->get('/audit/reports', ['from' => '2021-03-31', 'to' => '2021-03-01'])
            ->assertRedirect('/audit/reports')->follow()->assertSee('End date must not be before from.');
        $this->get('/audit/reports', ['from' => '2020-01-01', 'to' => '2021-03-01'])
            ->assertRedirect('/audit/reports')->follow()->assertSee('Choose a date range of at most 366 days.');
        $this->get('/audit/reports/export', ['from' => '2020-01-01', 'to' => '2021-03-01'])->assertRedirect('/audit/reports');
        $this->get('/audit/reports', ['from' => 'yesterday'])->assertRedirect('/audit/reports');
        $this->assertSame(0, $this->auditCount('report.export'));
    }

    public function testPlatformAdministratorCanUseTheOversightReport(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->get('/audit/reports')->assertOk();
        $this->assertAudited('report.view', 'success');
    }

    /**
     * Parse a Section,Item,Value CSV into "Section|Item" => value.
     *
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
