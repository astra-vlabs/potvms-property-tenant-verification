<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * The system health page as a status view (§5.14, §8.5): one focal status, the checks list, capacity
 * meters and the database and storage charts. Technical metadata only; the page stays audited as
 * system.health.view and closed to every other role.
 */
final class AdminSystemHealthTest extends FeatureTestCase
{
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->factory->user('platform_admin');
    }

    public function testThePageLeadsWithOneStatusThenChecksMetersAndCharts(): void
    {
        $body = $this->actingAs($this->admin)->get('/admin/system')->assertOk()->body();

        $this->assertSame(1, substr_count($body, 'class="focus-panel'), 'exactly one focal block');
        foreach (['Database migrations', 'Field encryption', 'Database backup', 'Document backup', 'Scheduled jobs'] as $check) {
            $this->assertMatchesRegularExpression('#<strong>' . preg_quote($check, '#') . '</strong><span class="queue-hint">#', $body, $check);
        }
        $this->assertStringContainsString('class="meter-list', $body);
        $this->assertStringContainsString('id="health-jobs-ran"', $body);
        foreach (['health-tables', 'health-storage'] as $id) {
            $this->assertMatchesRegularExpression('#<figure class="chart[^"]*" id="' . $id . '"#', $body, $id);
        }
        // Table names and sizes only: the chart's table lists real tables of this database.
        $this->assertMatchesRegularExpression('#<th scope="row">(audit_logs|verification_records|users|tenancies)</th>#', $body);
        $this->assertAudited('system.health.view', 'success');
    }

    public function testAFailedJobIsCalledOutInTheFocusPanelAndTheChecks(): void
    {
        (new ReportsFactory($this->factory))->auditEntry('cron.run', [
            'subject_type' => 'job',
            'subject_id' => 'expire-certificates',
            'outcome' => 'failed',
            'context' => json_encode(['error' => 'RuntimeException']),
            'created_at' => '2099-01-01 00:00:00.000000',
        ]);

        $body = $this->actingAs($this->admin)->get('/admin/system')->assertOk()->body();

        $this->assertStringContainsString('1 scheduled job failed on its last run.', $body);
        $this->assertMatchesRegularExpression(
            '#<li class="is-attention">\s*<div class="queue-row">\s*<span class="queue-icon">.*?</span>\s*'
                . '<span class="queue-text"><strong>Scheduled jobs</strong>.*?<span class="queue-count">1 failed</span>#s',
            $body,
        );
        $this->assertStringContainsString('RuntimeException', $body, 'the job table shows the recorded error summary');
    }

    public function testEachJobReadsAsItsNameAndPurposeThenItsLastRun(): void
    {
        (new ReportsFactory($this->factory))->auditEntry('cron.run', [
            'subject_type' => 'job',
            'subject_id' => 'verification-statistics',
            'outcome' => 'success',
            'context' => json_encode(['summary' => 'wrote statistics for 3 day(s)']),
            'created_at' => '2099-01-01 00:00:01.000000',
        ]);

        $body = $this->actingAs($this->admin)->get('/admin/system')->assertOk()->body();

        $table = $this->between($body, '<table class="table ws-admin-jobs">', '</table>');
        $this->assertStringContainsString('<tr><th scope="col">Job</th><th scope="col">Last run</th></tr>', $table, 'two columns');
        $row = $this->between($table, '<span class="mono ws-admin-job-name">verification-statistics</span>', '</tr>');
        $this->assertStringContainsString('<span class="ws-admin-cell-sub">Write daily verification statistics', $row, 'the purpose under the name');
        $this->assertStringContainsString('Success', $row);
        $this->assertStringContainsString('<time datetime="2099-01-01T00:00:01"', $row);
        $this->assertStringContainsString('<span class="ws-admin-cell-sub">wrote statistics for 3 day(s)</span>', $row, 'the run summary under it');
    }

    public function testTheDatabaseChartShowsTheSixLargestTablesBesideThePlatform(): void
    {
        $body = $this->actingAs($this->admin)->get('/admin/system')->assertOk()->body();

        $figure = $this->between($body, 'id="health-tables"', '</figure>');
        $rows = preg_match_all('#<tr><th scope="row">([a-z0-9_]+)</th>#', $figure, $m);
        $this->assertGreaterThan(0, $rows);
        $this->assertLessThanOrEqual(6, $rows);
        $this->assertStringContainsString('Data and indexes of the ' . $rows . ' largest tables', $figure);
        // Each chart sits over a card in a stack of its own: tables over the platform, storage over the backups.
        $this->assertMatchesRegularExpression('#<div class="span-6 ws-admin-stack">\s*<section aria-label="Largest tables">.*?'
            . '<section class="card" aria-labelledby="health-platform">#s', $body);
        $this->assertMatchesRegularExpression('#<div class="span-6 ws-admin-stack">\s*<section aria-label="Private storage by area">.*?'
            . '<section class="card" aria-labelledby="health-backups">#s', $body);
    }

    public function testOnlyPlatformAdministratorsSeeSystemHealth(): void
    {
        foreach (['landlord', 'tenant', 'institution.verifier', 'institution.auditor', 'institution.supervisor'] as $role) {
            $this->actingAs($this->factory->user($role))->get('/admin/system')->assertForbidden();
        }
    }

    private function between(string $body, string $start, string $end): string
    {
        $from = strpos($body, $start);
        $this->assertNotFalse($from, 'found ' . $start);
        $to = strpos($body, $end, (int) $from);

        return substr($body, (int) $from, ($to === false ? strlen($body) : $to) - (int) $from);
    }
}
