<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use Tests\Support\CertificateFactory;
use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR11 / POTVMS.md §5.12: a report opened with its default range and the dashboard beside it tell
 * the same story. Both count the last 30 WHOLE days (ending yesterday) against the 30 before, so
 * today's still-running checks never turn "up 25%" on the dashboard into "down 2%" in the report.
 * Including today is the reader's explicit choice, and then the previous period is cut at the same
 * clock time.
 */
final class ReportDashboardAgreementTest extends FeatureTestCase
{
    private ReportsFactory $reports;

    /** @var array{user_id: string, institution_id: string} */
    private array $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
        $this->bank = (new CertificateFactory($this->factory))->verifier('confirmation');
        $today = new \DateTimeImmutable('today');
        $at = static fn (int $daysAgo): string => $today->modify('-' . $daysAgo . ' days')->format('Y-m-d 10:00:00');
        // The last 30 whole days: 20 checks. The 30 days before: 16 (so up 25%). Today so far: 9.
        for ($i = 1; $i <= 20; $i++) {
            $this->check($at($i));
        }
        for ($i = 31; $i <= 46; $i++) {
            $this->check($at($i));
        }
        for ($i = 0; $i < 9; $i++) {
            $this->check($today->format('Y-m-d') . ' 00:00:0' . $i);
        }
    }

    public function testInstitutionDashboardAndDefaultReportAgree(): void
    {
        $this->actingAs($this->bank['user_id'])->get('/institution')->assertOk()
            ->assertSee('Checks are up 25% on the previous 30 days');

        $body = $this->get('/institution/reports')->assertOk()
            ->assertSee('20 checks from ')
            ->assertSee(', up 25% on the previous 30 days.')
            ->body();
        $this->assertMatchesRegularExpression(
            '#<span>Checks</span></div>(<div class="stat-figure">)?<div class="stat-value"><data value="20">20</data>#',
            $body,
        );
        // Today's 9 checks are not in the default range.
        $this->assertStringNotContainsString('29 checks', $body);
    }

    public function testAdminDashboardAndOversightReportAgree(): void
    {
        // The administrator's checks tile states the report's period and change (the calendar below it
        // draws the days; its title speaks only about the 26 weeks it draws).
        $admin = $this->actingAs($this->factory->user('platform_admin'))->get('/admin')->assertOk()->body();
        $this->assertMatchesRegularExpression(
            '#>Checks, last 30 days</a></div><div class="stat-value"><data value="20">20</data></div><div class="stat-meta">'
                . '<span class="chart-delta[^"]*">.*?<span>\+25%</span></span><span class="stat-hint">on the previous 30 days</span>#',
            $admin,
        );

        $this->actingAs($this->factory->user('institution.auditor'))->get('/audit/reports')->assertOk()
            ->assertSee('Institutions ran 20 checks from ')
            ->assertSee(', up 25% on the previous 30 days.');
    }

    public function testIncludingTodayComparesAnEquallyElapsedPreviousPeriod(): void
    {
        $today = new \DateTimeImmutable('today');
        // The same 30 days moved on to include today: the 20 checks of days 1-20 ago and today's 9.
        // The previous period runs from 59 days ago to this clock time 30 days ago, which holds the
        // 16 checks of days 31-46 ago: 29 against 16 is up 81%.
        $body = $this->actingAs($this->bank['user_id'])->get('/institution/reports', [
            'from' => $today->modify('-29 days')->format('Y-m-d'),
            'to' => $today->format('Y-m-d'),
        ])->assertOk()
            ->assertSee('29 checks from ')
            ->assertSee(' to today, up 81% on the previous 30 days.')
            // The daily series says its last day is still running.
            ->assertSee('(today so far)')
            ->body();
        $this->assertStringContainsString('Include today so far', $body);
    }

    private function check(string $createdAt): void
    {
        $this->reports->verificationRecord($this->bank['institution_id'], $this->bank['user_id'], 'verified_current', 'kyc', $createdAt);
    }
}
