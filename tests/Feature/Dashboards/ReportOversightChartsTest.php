<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR10, FR11 / POTVMS.md §5.12, §5.13, §4.3 Oversight: the auditor's activity report and audit log
 * as analytics pages. The report's charts count audit events, checks per institution (including
 * institutions allowed to check that made none) and investigative requests for the selected range
 * only, with counts and no personal record content; the audit log's outcome strip counts exactly
 * what the search matches, and every view stays audited.
 */
final class ReportOversightChartsTest extends FeatureTestCase
{
    private ReportsFactory $reports;
    private string $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
        $this->auditor = $this->factory->user('institution.auditor');
    }

    public function testActivityReportChartsTheSelectedRange(): void
    {
        $when = '2019-06-12 10:00:00';
        foreach (['success', 'success', 'success'] as $outcome) {
            $this->reports->auditEntry('rptchart.view', ['outcome' => $outcome, 'created_at' => $when]);
        }
        $this->reports->auditEntry('security.access_denied', ['outcome' => 'denied', 'created_at' => $when]);
        $this->reports->auditEntry('security.access_denied', ['outcome' => 'denied', 'created_at' => $when]);
        $this->reports->auditEntry('auth.login_failed', ['outcome' => 'failed', 'created_at' => $when]);
        // Outside the range: never counted.
        $this->reports->auditEntry('rptchart.view', ['created_at' => '2019-07-02 10:00:00']);

        $verifier = $this->factory->user('institution.verifier');
        $bank = $this->reports->institutionOf($verifier);
        $bankName = (string) $this->factory->db->fetchValue('SELECT name FROM institutions WHERE id = ?', [$bank]);
        for ($i = 0; $i < 4; $i++) {
            $this->reports->verificationRecord($bank, $verifier, $i === 0 ? 'no_match' : 'verified_current', 'kyc', $when);
        }
        $silent = $this->factory->institution('school', 'validity', ['name' => 'Silent Test School']);
        $officer = $this->factory->user('institution.officer');
        $this->reports->investigativeRequest($officer, $this->reports->institutionOf($officer), 'pending', null, $when);

        $body = $this->actingAs($this->auditor)->get('/audit/reports', ['from' => '2019-06-01', 'to' => '2019-06-30'])->assertOk()
            ->assertSeeRaw('class="focus-panel')
            ->assertSee('Institutions ran 4 checks from 1 Jun to 30 Jun 2019, none in the previous 30 days.')
            ->assertSee('75% confirmed a residence; 1 did not verify. 1 investigative access request was submitted.')
            ->assertSee('3 of 6 audit events did not succeed')
            ->assertSee('Rptchart viewed')
            ->assertSee('Checks per institution')
            ->assertSee($bankName)
            ->assertSee('Silent Test School')
            ->assertSee('1 investigative access request; 1 waits for a decision')
            ->assertSee('Waiting for a decision')
            ->body();

        $this->assertMatchesRegularExpression(
            '#<span>Audit events</span></div>(<div class="stat-figure">)?<div class="stat-value"><data value="6">6</data>#',
            $body,
        );
        $this->assertStringContainsString('<span>Denied or failed</span></div><div class="stat-value"><data value="3">3</data>', $body);
        // 3 of 6 events succeeded: the dominant share is summarised in the caption, not drawn.
        $this->assertStringContainsString('<span class="chart-summary-value">50%</span><span class="chart-summary-label">succeeded</span>', $body);
        // Low counts sit on a scale of at least ten: the one request is a 20px column of the 200px plot, not a
        // block that fills it.
        $zrp = substr($body, (int) strpos($body, 'id="rpt-zrp"'));
        $zrp = substr($zrp, 0, (int) strpos($zrp, '</figure>'));
        $this->assertMatchesRegularExpression(
            '#d="M-?[\d.]+,200V184A4,4 0 0 1 -?[\d.]+,180H[^"]*" data-i="\d+" data-label="Waiting for a decision" data-value="1"#',
            $zrp,
        );
        $this->assertNotNull($silent);
        $this->assertAudited('report.view');
    }

    public function testActivityReportForAQuietRangeRendersEmptyStates(): void
    {
        $body = $this->actingAs($this->auditor)->get('/audit/reports', ['from' => '1990-01-01', 'to' => '1990-01-31'])->assertOk()
            ->assertSee('No institution ran a check from 1 Jan to 31 Jan 1990.')
            // The day-by-day band says the audit trail has nothing in its weeks (so nothing in the range) and that
            // the four audit-derived charts, which would all be empty, are left out; no second notice repeats it.
            ->assertSee('No institution ran a check in these 26 weeks.')
            ->assertSee('Its charts (events by area, the most frequent actions, refused events and sign-ins) are left out of this report.')
            ->assertDontSee('The audit trail has nothing in this period')
            ->assertSee('No investigative access requests were submitted in this period.')
            ->body();
        $this->assertStringNotContainsString('class="chart-hits', $body);
        foreach (['rpt-audit', 'rpt-actions', 'rpt-not-succeeded', 'rpt-auth'] as $chartId) {
            $this->assertStringNotContainsString('id="' . $chartId . '"', $body);
        }
    }

    public function testAuditLogOutcomeStripCountsExactlyTheSearch(): void
    {
        $this->reports->auditEntry('rptstrip.one', ['outcome' => 'success']);
        $this->reports->auditEntry('rptstrip.one', ['outcome' => 'success']);
        $this->reports->auditEntry('rptstrip.two', ['outcome' => 'denied']);
        $this->reports->auditEntry('rptother.one', ['outcome' => 'failed']);

        $body = $this->actingAs($this->auditor)->get('/audit', ['action' => 'rptstrip.', 'match' => 'prefix'])->assertOk()
            ->assertSee('3 matching entries')
            ->assertSee('Rptstrip one')
            ->assertSeeRaw('<details class="ws-audit-filters" open>')
            ->body();
        $strip = substr($body, (int) strpos($body, 'class="ws-audit-outcomes"'));
        $strip = substr($strip, 0, (int) strpos($strip, '</ul>'));
        $this->assertMatchesRegularExpression('#Success</span>\s*<span class="ws-audit-outcome-count">2</span>#', $strip);
        $this->assertMatchesRegularExpression('#Denied</span>\s*<span class="ws-audit-outcome-count">1</span>#', $strip);
        $this->assertMatchesRegularExpression('#Failed</span>\s*<span class="ws-audit-outcome-count">0</span>#', $strip);
        // Each count narrows the same search to its outcome.
        $this->assertStringContainsString('action=rptstrip.&amp;match=prefix&amp;outcome=denied', $strip);
        $this->assertAudited('audit.search', 'success');

        // With an outcome filter the strip counts only what the search shows.
        $filtered = $this->get('/audit', ['action' => 'rptstrip.', 'match' => 'prefix', 'outcome' => 'denied'])->assertOk()
            ->assertSee('1 matching entry')->body();
        $strip = substr($filtered, (int) strpos($filtered, 'class="ws-audit-outcomes"'));
        $this->assertMatchesRegularExpression('#Success</span>\s*<span class="ws-audit-outcome-count">0</span>#', $strip);
        $this->assertStringContainsString('aria-current="true"', $strip);
    }

    public function testAuditLogShowsPurposesAndContextInWordsAndTheCsvAsRecorded(): void
    {
        $this->reports->auditEntry('rptwords.view', [
            'purpose' => 'zrp_investigation',
            'context' => json_encode(['report' => 'institution_verification', 'qr_scans' => 2, 'mfa' => true]),
        ]);

        $body = $this->actingAs($this->auditor)->get('/audit', ['action' => 'rptwords.view'])->assertOk()->body();
        $this->assertStringContainsString('<dt>Purpose</dt><dd>ZRP investigation</dd>', $body);
        $this->assertStringContainsString('<dt>Report</dt><dd>Institution verification</dd>', $body);
        $this->assertStringContainsString('<dt>QR scans</dt><dd>2</dd>', $body);
        $this->assertStringContainsString('<dt>Two-step sign-in</dt><dd>Yes</dd>', $body);
        $this->assertStringNotContainsString('zrp_investigation', substr($body, (int) strpos($body, 'ws-audit-table')));

        // The export keeps exactly what was recorded.
        $csv = $this->get('/audit/export', ['action' => 'rptwords.view'])->assertOk()->body();
        $this->assertStringContainsString('zrp_investigation', $csv);
        $this->assertStringContainsString('report=institution_verification', $csv);
    }

    public function testAuditLogWithoutMatchesShowsACompactEmptyState(): void
    {
        $this->actingAs($this->auditor)->get('/audit', ['action' => 'rptnothing.here'])->assertOk()
            ->assertSee('0 matching entries')
            ->assertSeeRaw('empty-state-compact')
            ->assertSee('Clear filters')
            ->assertDontSee('Matching entries by outcome');
        $this->assertAudited('audit.search', 'no_match');
    }
}
