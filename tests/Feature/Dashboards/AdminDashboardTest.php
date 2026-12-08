<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use App\Core\Uuid;
use App\Core\View;
use App\Services\Dashboards\AdminCheckPulse;
use App\Services\Dashboards\AdminDashboardService;
use App\Core\AuthUser;
use Tests\Support\CertificateFactory;
use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * The platform administrator's command centre (§5.14 with the §5.12 management figures): one focal
 * block, KPI tiles, the work queues, the activity feed and the analytics charts, all from live
 * aggregates. The shared test database holds rows committed by other runs, so figures are checked as
 * the change a test makes, never as absolute totals.
 */
final class AdminDashboardTest extends FeatureTestCase
{
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->factory->user('platform_admin', ['display_name' => 'Dashboard Admin']);
    }

    public function testDashboardRendersFocusKpisQueuesAndCharts(): void
    {
        $page = $this->actingAs($this->admin)->get('/admin')->assertOk();
        $body = $page->body();

        $this->assertSame(1, substr_count($body, 'class="focus-panel'), 'exactly one focal block');
        $this->assertStringContainsString('class="kpi-row', $body);
        $this->assertStringContainsString('class="queue-list"', $body);
        foreach (['admin-checks-calendar', 'admin-checks-weekly', 'admin-pipeline', 'admin-checks-institutions', 'admin-accounts'] as $id) {
            $this->assertMatchesRegularExpression('#<figure class="chart[^"]*" id="' . $id . '"#', $body, $id);
        }
        // The pulse is the band right under the KPI row, above the queues.
        $kpis = (int) strpos($body, 'class="kpi-row');
        $pulse = (int) strpos($body, 'id="admin-checks-calendar"');
        $this->assertGreaterThan($kpis, $pulse);
        $this->assertLessThan((int) strpos($body, 'id="admin-queues"'), $pulse);
        $this->assertMatchesRegularExpression(
            '#<section class="span-12 ws-admin-pulse" aria-label="Checks every day">\s*<figure class="chart chart--calendar#',
            $body,
        );
        $this->assertLessThanOrEqual(1, substr_count($body, 'stat is-attention'), 'at most one attention tile');
        $this->assertAudited('admin.dashboard.view', 'success');
    }

    public function testTheFocusPanelLeadsWithTheMostPressingQueue(): void
    {
        // A tenant waiting for an identity check blocks a person (tier 1), so it outranks housekeeping.
        $this->factory->tenant('pending');

        $body = $this->actingAs($this->admin)->get('/admin')->assertOk()->body();

        $this->assertMatchesRegularExpression(
            '#<h2 class="focus-title" id="admin-focus-title">(1 tenant is|\d+ tenants are) waiting for an identity check\.</h2>#',
            $body,
        );
        $this->assertStringContainsString('Review identity checks', $body);
    }

    public function testQueueCountsFollowTheDatabase(): void
    {
        $before = $this->queueCount($this->actingAs($this->admin)->get('/admin')->body(), 'Certificate requests');

        $certificates = new CertificateFactory($this->factory);
        $scenario = $certificates->scenario();
        $certificates->request($scenario);
        $certificates->request($scenario, ['status' => 'under_review']);
        // Waiting for the tenant, not for the administrator: not in the queue.
        $certificates->request($scenario, ['status' => 'more_info_requested']);

        $after = $this->queueCount($this->actingAs($this->admin)->get('/admin')->body(), 'Certificate requests');
        $this->assertSame($before + 2, $after);
    }

    public function testChecksAreChartedPerDayAndPerInstitution(): void
    {
        $reports = new ReportsFactory($this->factory);
        $institution = $this->factory->institution('bank', 'confirmation', ['name' => 'Chartable Test Bank']);
        $verifier = $this->factory->user('institution.verifier', ['institution_id' => $institution]);
        $suspended = $this->factory->institution('bank', 'confirmation', ['name' => 'Suspended Test Bank', 'status' => 'suspended']);
        $idle = $this->factory->institution('school', 'validity', ['name' => 'Idle Test School']);
        $landlordAgency = $this->factory->institution('managing_agency', 'none', ['name' => 'Agency Without Checks']);

        $before = $this->actingAs($this->admin)->get('/admin')->body();
        $calendarBefore = $this->summary($before, 'admin-checks-calendar');
        $now = new \DateTimeImmutable($this->db->now());
        $yesterday = $now->modify('-1 day')->setTime(12, 0);
        $yesterdayBefore = $this->dayCount($before, $yesterday);

        $reports->verificationRecord($institution, $verifier, 'verified_current', 'kyc', $yesterday->format('Y-m-d H:i:s'));
        $reports->verificationRecord($institution, $verifier, 'no_match', 'kyc', $yesterday->format('Y-m-d H:i:s'));
        // Inside the calendar's 26 weeks but outside the institutions' 30 days.
        $reports->verificationRecord($institution, $verifier, 'verified_current', 'kyc', $now->modify('-45 days')->format('Y-m-d H:i:s'));
        // Outside both: 27 weeks ago, and today (still running; the calendar ends yesterday).
        $reports->verificationRecord($institution, $verifier, 'verified_current', 'kyc', $now->modify('-189 days')->format('Y-m-d H:i:s'));
        $reports->verificationRecord($institution, $verifier, 'verified_current', 'kyc', $now->format('Y-m-d H:i:s'));

        $after = $this->actingAs($this->admin)->get('/admin')->body();
        $this->assertSame($calendarBefore + 3, $this->summary($after, 'admin-checks-calendar'));
        $this->assertSame($yesterdayBefore + 2, $this->dayCount($after, $yesterday), 'yesterday\'s cell counts its checks');

        $table = $this->chartTable($after, 'admin-checks-institutions');
        $this->assertSame('2', $table['Chartable Test Bank'] ?? null, 'only that institution\'s checks in the window');
        $this->assertSame('0', $table['Idle Test School'] ?? null, 'an institution with no checks is still listed');
        $this->assertArrayNotHasKey('Suspended Test Bank', $table, 'suspended institutions are not charted');
        $this->assertArrayNotHasKey('Agency Without Checks', $table, 'institutions without check access are not charted');
        unset($suspended, $idle, $landlordAgency);
    }

    public function testActivityFeedNamesStaffButNeverTheTenant(): void
    {
        $certificates = new CertificateFactory($this->factory);
        $scenario = $certificates->scenario();
        $this->db->run('UPDATE users SET display_name = ? WHERE id = ?', ['Private Tenant Name', $scenario['tenant']['user_id']]);
        $requestId = $certificates->request($scenario, ['created_at' => $this->db->now()]);
        $reference = (string) $this->db->fetchValue('SELECT reference FROM verification_requests WHERE id = ?', [$requestId]);
        $issued = $certificates->certificate($scenario, ['issued_at' => $this->db->now()]);
        // The issued certificate's own request was made days earlier (it would otherwise share a line).
        $this->db->run('UPDATE verification_requests SET created_at = ? WHERE id = ?', [
            (new \DateTimeImmutable($this->db->now()))->modify('-3 days')->format('Y-m-d H:i:s'),
            $issued['request_id'],
        ]);
        $this->db->run('UPDATE users SET display_name = ? WHERE id = ?', ['Issuing Admin', $scenario['admin_id']]);
        // Investigative activity never reaches this feed.
        $this->db->insert('audit_logs', [
            'id' => Uuid::v4(),
            'actor_user_id' => $this->admin,
            'actor_role' => 'institution.officer',
            'action' => 'zrp.request.submit',
            'subject_type' => 'investigative_access_request',
            'subject_id' => Uuid::v4(),
            'outcome' => 'success',
            'ip_address' => '127.0.0.1',
        ]);

        $body = $this->actingAs($this->admin)->get('/admin')->assertOk()->body();
        $feed = $this->between($body, '<ol class="activity-feed mb-0">', '</ol>');

        $this->assertStringContainsString('A tenant</strong> requested a certificate:', $feed);
        $this->assertStringContainsString($reference, $feed);
        $this->assertStringContainsString('Issuing Admin</strong> issued certificate', $feed);
        $this->assertStringContainsString($issued['reference'], $feed);
        $this->assertStringNotContainsString('Private Tenant Name', $feed);
        $this->assertStringNotContainsString('zrp', strtolower($feed));
    }

    /**
     * "Current" residence is active or disputed AND already started (docs/architecture-and-domain-rules.md domain rules): an
     * upcoming tenancy and an ended one are not counted in the Current tenancies tile.
     */
    public function testCurrentTenanciesCountOnlyStartedActiveOrDisputedTenancies(): void
    {
        $before = $this->tileValue($this->actingAs($this->admin)->get('/admin')->body(), 'Current tenancies');

        $scenario = $this->factory->activeTenancyScenario();
        $other = $this->factory->tenant('tenancy_confirmed');
        $this->factory->tenancy($scenario['property_id'], $other['profile_id'], ['status' => 'disputed']);
        $upcoming = $this->factory->tenant('tenancy_confirmed');
        $this->factory->tenancy($scenario['property_id'], $upcoming['profile_id'], ['start_date' => date('Y-m-d', strtotime('+10 days'))]);
        $former = $this->factory->tenant('tenancy_confirmed');
        $this->factory->tenancy($scenario['property_id'], $former['profile_id'], [
            'status' => 'ended',
            'start_date' => date('Y-m-d', strtotime('-400 days')),
            'end_date' => date('Y-m-d', strtotime('-40 days')),
        ]);

        $after = $this->tileValue($this->actingAs($this->admin)->get('/admin')->body(), 'Current tenancies');
        $this->assertSame($before + 2, $after, 'the active and the disputed tenancy count; upcoming and ended do not');
    }

    /**
     * Turnaround (§5.14): an identity check still waiting beyond the 48-hour measure already counts
     * as late, so a backlog lowers the share at once instead of hiding behind "100% of the decided
     * ones". A check waiting less than the measure is not counted either way yet. The renewal horizon
     * (certificates expiring) is a stat tile, not a turnaround measure.
     */
    public function testTurnaroundCountsChecksStillWaitingBeyondTheirLimitAsLate(): void
    {
        $service = $this->container()->get(AdminDashboardService::class);
        $admin = AuthUser::fromRow((array) $this->db->fetchOne('SELECT * FROM users WHERE id = ?', [$this->admin]));
        $before = $service->overview($admin)['service']['identity'];

        $this->factory->tenant('pending', ['created_at' => date('Y-m-d H:i:s', strtotime('-3 days'))]);
        $this->factory->tenant('pending');

        $after = $service->overview($admin)['service']['identity'];
        $this->assertSame($before['overdue'] + 1, $after['overdue'], 'the three-day wait is late');
        $this->assertSame($before['measured'] + 1, $after['measured'], 'and counts against the share');
        $this->assertSame($before['within'], $after['within']);
        $this->assertSame($before['decided'], $after['decided']);

        $card = $this->between($this->actingAs($this->admin)->get('/admin')->assertOk()->body(), 'id="admin-turnaround"', '</section>');
        $this->assertMatchesRegularExpression('#\d+ still waiting beyond 48 h, the oldest \d+ days?#', $card);
        $this->assertStringNotContainsString('xpiring', $card, 'the renewal horizon is a tile, not a turnaround');
    }

    /**
     * Accounts by role is one bar per role, with the accounts that are not active named in the
     * subtitle, and no blueprint section numbers in the page copy.
     */
    public function testAccountsChartIsOneBarPerRoleAndCopyHasNoSectionNumbers(): void
    {
        $this->factory->user('landlord', ['status' => 'deactivated']);

        $body = $this->actingAs($this->admin)->get('/admin')->assertOk()->body();
        $figure = $this->between($body, 'id="admin-accounts"', '</figure>');

        $this->assertMatchesRegularExpression('#<figure class="chart chart--bars[^"]*" id="admin-accounts"#', $body);
        $this->assertMatchesRegularExpression('#including [^<]*\d+ deactivated (landlord )?accounts?#', $figure);
        $main = $this->between($body, '<main', '</main>');
        $this->assertStringNotContainsString('§', strip_tags($main));
    }

    public function testTenantsAreNeverNamedInSecurityEvents(): void
    {
        $tenant = $this->factory->tenant('tenancy_confirmed');
        $this->db->run('UPDATE users SET display_name = ? WHERE id = ?', ['Secret Tenant Person', $tenant['user_id']]);
        (new ReportsFactory($this->factory))->auditEntry('security.access_denied', [
            'actor_user_id' => $tenant['user_id'],
            'actor_role' => 'tenant',
            'outcome' => 'denied',
            'created_at' => $this->db->now(),
        ]);

        $feed = $this->between($this->actingAs($this->admin)->get('/admin')->assertOk()->body(), '<ol class="activity-feed mb-0">', '</ol>');

        $this->assertStringContainsString('A tenant</strong> was refused a page outside their role', $feed);
        $this->assertStringNotContainsString('Secret Tenant Person', $feed);
    }

    public function testNonAdministratorsCannotOpenTheCommandCentre(): void
    {
        foreach (['landlord', 'tenant', 'institution.verifier', 'institution.auditor', 'institution.supervisor'] as $role) {
            $this->actingAs($this->factory->user($role))->get('/admin')->assertForbidden();
        }
    }

    public function testClearQueuesAndEmptyChartsRenderCalmStates(): void
    {
        $service = $this->container()->get(AdminDashboardService::class);
        $data = $service->overview(AuthUser::fromRow((array) $this->db->fetchOne('SELECT * FROM users WHERE id = ?', [$this->admin])));
        $data['queues'] = array_map(static fn (array $q): array => ['count' => 0, 'oldest' => null, 'waited' => null] + $q, $data['queues']);
        $data['focus'] = null;
        $data['waiting'] = ['items' => 0, 'queues' => 0];
        $data['activity'] = [];
        $data['pulse'] = AdminCheckPulse::summarise([], new \DateTimeImmutable($data['pulse']['from']), new \DateTimeImmutable($data['pulse']['to']))
            + ['today' => $data['pulse']['today']];
        $data['weekly']['series'] = array_map(static fn (array $s): array => array_fill(0, count($s), 0), $data['weekly']['series']);
        $data['weekly']['total'] = 0;
        $data['weekly']['verified'] = 0;
        $data['pipeline']['requests'] = array_fill(0, 12, 0);
        $data['pipeline']['issued'] = array_fill(0, 12, 0);
        $data['pipeline']['requested'] = 0;
        $data['pipeline']['issuedTotal'] = 0;
        $data['institutions'] = ['rows' => [], 'idle' => 0, 'total' => 0] + $data['institutions'];

        $html = $this->container()->get(View::class)->partial('admin/dashboard/index', $data);

        $this->assertStringContainsString('Every queue is clear.', $html);
        $this->assertStringContainsString('focus-panel-canvas', $html);
        $this->assertSame(8, substr_count($html, '<span class="queue-count">Clear</span>'));
        $this->assertStringContainsString('empty-state-compact', $html);
        $this->assertStringContainsString('No institution has checked a certificate in the last 26 weeks.', $html);
        $this->assertStringContainsString('No certificate was requested or issued in the last 12 months.', $html);
        $this->assertStringContainsString('No checks in the last 12 complete weeks.', $html);
        $this->assertStringContainsString('No active institution has check access yet.', $html);
        // Empty charts never draw an axis or a grid of blank days.
        $this->assertStringNotContainsString('chart-cal-svg', $html);
    }

    private function queueCount(string $body, string $label): int
    {
        $pattern = '#<strong>' . preg_quote($label, '#')
            . '</strong><span class="queue-hint">[^<]*</span></span>\s*<span class="queue-count">(\d+|Clear)</span>#';
        $this->assertMatchesRegularExpression($pattern, $body);
        preg_match($pattern, $body, $m);

        return $m[1] === 'Clear' ? 0 : (int) $m[1];
    }

    private function tileValue(string $body, string $label): int
    {
        $pattern = '#<span>' . preg_quote($label, '#') . '</span></div>(?:<div class="stat-figure">)?<div class="stat-value"><data value="(\d+)">#';
        $this->assertMatchesRegularExpression($pattern, $body, $label . ' tile');
        preg_match($pattern, $body, $m);

        return (int) $m[1];
    }

    /**
     * One day's count as the calendar reads it to assistive technology ("Thursday 24 September 2026: 21 checks").
     */
    private function dayCount(string $body, \DateTimeImmutable $day): int
    {
        $figure = $this->between($body, 'id="admin-checks-calendar"', '</figure>');
        if (str_contains($figure, 'chart-empty')) {
            return 0; // no check in 26 weeks (a fresh test database): the empty state, no cells
        }
        $pattern = '#aria-label="' . preg_quote($day->format('l j F Y'), '#') . ': (No checks|([\d,]+) checks?)"#';
        $this->assertMatchesRegularExpression($pattern, $figure, 'a cell for ' . $day->format('Y-m-d'));
        preg_match($pattern, $figure, $m);

        return isset($m[2]) ? (int) str_replace(',', '', $m[2]) : 0;
    }

    private function summary(string $body, string $chartId): int
    {
        $figure = $this->between($body, 'id="' . $chartId . '"', '</figure>');
        if (str_contains($figure, 'chart-empty')) {
            return 0; // an empty chart has no summary
        }
        $this->assertMatchesRegularExpression('#<span class="chart-summary-value">([\d,]+)</span>#', $figure);
        preg_match('#<span class="chart-summary-value">([\d,]+)</span>#', $figure, $m);

        return (int) str_replace(',', '', $m[1]);
    }

    /**
     * @return array<string, string> row header => first value
     */
    private function chartTable(string $body, string $chartId): array
    {
        $figure = $this->between($body, 'id="' . $chartId . '"', '</figure>');
        preg_match_all('#<tr><th scope="row">([^<]*)</th><td>([^<]*)</td>#', $figure, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $row) {
            $out[html_entity_decode($row[1], ENT_QUOTES)] = $row[2];
        }

        return $out;
    }

    private function between(string $body, string $start, string $end): string
    {
        $from = strpos($body, $start);
        $this->assertNotFalse($from, 'found ' . $start);
        $to = strpos($body, $end, (int) $from);

        return substr($body, (int) $from, ($to === false ? strlen($body) : $to) - (int) $from);
    }
}
