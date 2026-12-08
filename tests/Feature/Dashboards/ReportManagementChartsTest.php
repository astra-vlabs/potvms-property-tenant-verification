<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR11 / POTVMS.md §5.12 management summary as an analytics page: the headline sentence and hero
 * figures (certificates issued, new accounts, median turnaround with the 90th percentile), the
 * pipeline line, accounts by role, turnaround distribution and rejection reasons, all for the
 * selected range, above the unchanged report tables. Dated April 2021 so nothing else is counted.
 */
final class ReportManagementChartsTest extends FeatureTestCase
{
    public function testHeadlineAndChartsReflectTheRange(): void
    {
        $reports = new ReportsFactory($this->factory);
        $admin = $this->factory->user('platform_admin');
        $this->factory->user('tenant', ['created_at' => '2021-04-02 10:00:00']);
        $this->factory->user('tenant', ['created_at' => '2021-04-03 10:00:00']);
        $this->factory->user('landlord', ['created_at' => '2021-04-03 11:00:00']);

        $s = $this->factory->activeTenancyScenario();
        [$tenancy, $profile, $requester] = [$s['tenancy_id'], $s['tenant']['profile_id'], $s['tenant']['user_id']];
        $request = static fn (string $status, string $created, ?string $decided = null, ?string $reason = null): string => $reports
            ->certificateRequest($tenancy, $profile, $requester, $status, $created, $decided, $decided === null ? null : $admin, $reason);
        $approved = $request('approved', '2021-04-01 08:00:00', '2021-04-01 20:00:00');                // 12 h
        $request('rejected', '2021-04-02 08:00:00', '2021-04-03 08:00:00', 'Blurred ID copy');         // 24 h
        $request('rejected', '2021-04-05 08:00:00', '2021-04-05 14:00:00', 'Blurred ID copy');         // 6 h
        $request('rejected', '2021-04-06 08:00:00', '2021-04-06 09:00:00', 'Tenancy not yet active');  // 1 h
        $request('requested', '2021-04-10 08:00:00');
        $reports->certificate($approved, $tenancy, $profile, $admin, 'valid', '2021-04-01 20:00:00');

        $body = $this->actingAs($admin)->get('/admin/reports', ['from' => '2021-04-01', 'to' => '2021-04-30'])->assertOk()
            ->assertSeeRaw('class="focus-panel')
            ->assertSee('certificate issued from 1 Apr to 30 Apr 2021, none in the previous 30 days.')
            ->assertSee('5 certificate requests were submitted and 4 decided.')
            // Four decisions: no percentile; the median and the slowest instead.
            ->assertSee('The median decision took 9 hours; the slowest took 24 hours.')
            ->assertSee('Slowest 24 hours · 4 decisions')
            ->assertDontSee('90th percentile')
            ->assertSee('Requests outpaced certificates issued, 5 to 1')
            ->assertSee('Tenants opened the most accounts: 2 of 3')
            ->assertSee('3 of 4 decisions came within a day')
            ->assertSee('The most common reason covers 2 of 3 rejections')
            ->assertSee('Why certificate requests were rejected')
            // The tables below the charts are unchanged.
            ->assertSee('Certificate request turnaround')
            ->assertSee('10.8 h')
            ->body();

        // One hero figure (certificates issued); the other figures are stat tiles.
        $this->assertStringContainsString('<p class="focus-figure ws-rpt-figure"><data value="1">1</data></p>', $body);
        $this->assertStringNotContainsString('class="chart-hero', $body);
        $this->assertMatchesRegularExpression(
            '#<span>Median turnaround</span></div><div class="stat-value"><data value="9">9</data><span class="stat-unit">h</span>#',
            $body,
        );
        $this->assertMatchesRegularExpression('#<span>New accounts</span></div><div class="stat-value"><data value="3">3</data>#', $body);
        // The pipeline compares requests and certificates side by side per whole week (grouped columns, one
        // scale): 5 and 6 April fall in 3 – 9 Apr, 10 April in 10 – 16 Apr; 1 and 2 April are before the first
        // whole week, and a week with nothing drawn has no bar.
        $this->assertStringContainsString('id="rpt-pipeline" data-chart="grouped"', $body);
        $pipeline = substr($body, (int) strpos($body, 'id="rpt-pipeline"'));
        $pipeline = substr($pipeline, 0, (int) strpos($pipeline, '</figure>'));
        $this->assertStringContainsString('data-tip="3 – 9 Apr · Requests submitted: 2"', $pipeline);
        $this->assertStringContainsString('data-tip="10 – 16 Apr · Requests submitted: 1"', $pipeline);
        $this->assertStringNotContainsString('· Certificates issued: ', $pipeline);
        $this->assertStringNotContainsString('ws-rpt-multiples', $body);
        // Turnaround distribution: 1 h, 6 h and 12 h are under a day; 24 h is one to two days.
        $this->assertMatchesRegularExpression('#data-label="Under 1 day" data-value="3"#', $body);
        $this->assertMatchesRegularExpression('#data-label="1–2 days" data-value="1"#', $body);
        // Two reasons: a list with the full text, not a chart of two bars.
        $this->assertMatchesRegularExpression(
            '#<span class="ws-rpt-reason-text">Blurred ID copy</span>\s*<span class="ws-rpt-reason-count">2 rejections</span>#',
            $body,
        );
    }

    public function testTiedReasonsAndASingleRoleAreStatedHonestly(): void
    {
        $reports = new ReportsFactory($this->factory);
        $admin = $this->factory->user('platform_admin');
        $this->factory->user('tenant', ['created_at' => '2021-05-02 10:00:00']);
        $this->factory->user('tenant', ['created_at' => '2021-05-03 10:00:00']);
        $s = $this->factory->activeTenancyScenario();
        foreach (['Blurred ID copy', 'Lease not signed', 'Name does not match'] as $i => $reason) {
            $reports->certificateRequest(
                $s['tenancy_id'],
                $s['tenant']['profile_id'],
                $s['tenant']['user_id'],
                'rejected',
                '2021-05-0' . ($i + 4) . ' 08:00:00',
                '2021-05-0' . ($i + 4) . ' 10:00:00',
                $admin,
                $reason,
            );
        }

        $body = $this->actingAs($admin)->get('/admin/reports', ['from' => '2021-05-01', 'to' => '2021-05-31'])->assertOk()
            // Three reasons with one rejection each: no reason is "the most common".
            ->assertSee('3 rejections, spread evenly over 3 reasons')
            ->assertDontSee('The most common reason')
            // Below ten rejections a share is a count, not a percentage.
            ->assertSee('1 of 3 rejections')
            // One role is a sentence and a one-line list, not a one-bar chart.
            ->assertSee('Tenants opened all 2 new accounts')
            ->body();
        $this->assertMatchesRegularExpression(
            '#<span class="ws-rpt-reason-text">Tenants</span>\s*<span class="ws-rpt-reason-count">2 accounts</span>#',
            $body,
        );
        $this->assertStringNotContainsString('id="rpt-roles"', $body);
    }

    public function testAQuietRangeRendersEmptyCharts(): void
    {
        $admin = $this->factory->user('platform_admin');
        $body = $this->actingAs($admin)->get('/admin/reports', ['from' => '1990-01-01', 'to' => '1990-01-31'])->assertOk()
            ->assertSee('certificates issued from 1 Jan to 31 Jan 1990.')
            ->assertSee('No certificate requests were decided in this period.')
            ->assertSee('No certificate requests were rejected in this period.')
            ->body();
        $this->assertStringNotContainsString('class="chart-hits', $body);
    }
}
