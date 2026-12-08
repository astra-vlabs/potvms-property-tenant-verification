<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use App\Core\AuthUser;
use App\Services\Dashboards\AdminCheckPulse;
use App\Services\Dashboards\AdminDashboardService;
use App\Services\Dashboards\AdminSettingsLayout;
use Tests\Support\CertificateFactory;
use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * The administrator's signature visuals and their honest wording (§5.12, §5.14): the pulse calendar
 * (checks on every day of 26 whole weeks ending yesterday) and its takeaway, the certificate pipeline
 * (requests and certificates per month on one scale), the settings history ("never changed" instead of
 * an installation date shown as a change) and system sizes in their own units. The shared test database
 * holds rows committed by other runs, so live figures are checked as the change a test makes.
 */
final class AdminPulsePipelineTest extends FeatureTestCase
{
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->factory->user('platform_admin', ['display_name' => 'Pulse Admin']);
    }

    public function testThePulseIsTwentySixWholeWeeksEndingOnTheGivenDay(): void
    {
        [$from, $to] = AdminCheckPulse::window(new \DateTimeImmutable('2026-09-24 15:30:00'));
        $this->assertSame(['2026-03-30', '2026-09-24'], [$from->format('Y-m-d'), $to->format('Y-m-d')], 'a Thursday: the week so far');

        [$from, $to] = AdminCheckPulse::window(new \DateTimeImmutable('2026-09-27'));
        $this->assertSame(['2026-03-30', '2026-09-27'], [$from->format('Y-m-d'), $to->format('Y-m-d')], 'a Sunday: 26 whole weeks');

        [$from] = AdminCheckPulse::window(new \DateTimeImmutable('2026-09-28'));
        $this->assertSame('2026-04-06', $from->format('Y-m-d'), 'a Monday starts a new week');
        $this->assertSame('Monday', $from->format('l'));
    }

    public function testThePulseTitleSaysOnlyWhatTheDaysShow(): void
    {
        [$from, $to] = AdminCheckPulse::window(new \DateTimeImmutable('2026-09-24'));
        $days = [];
        for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
            $days[$d->format('Y-m-d')] = (int) $d->format('N') >= 6 ? 6 : 17;
        }

        $every = AdminCheckPulse::summarise($days, $from, $to);
        $this->assertSame('A check every day for 26 weeks', $every['title']);
        $this->assertSame(179, $every['days']);
        $this->assertSame(0, $every['none']);
        $this->assertSame('weekdays average 17 checks, weekend days 6', $every['rhythm']);
        $this->assertSame(array_sum($days), $every['total']);

        // Days before the first check are not gaps in the pulse: they come before it started.
        $late = array_map(static fn (string $day): int => $day < '2026-07-03' ? 0 : 4, array_combine(array_keys($days), array_keys($days)));
        $this->assertSame('A check every day since 3 Jul', AdminCheckPulse::summarise($late, $from, $to)['title']);

        // Once checks have started, an empty day is the news.
        $gaps = $days;
        $gaps['2026-08-01'] = 0;
        $gaps['2026-08-02'] = 0;
        $gaps['2026-09-01'] = 0;
        $withGaps = AdminCheckPulse::summarise($gaps, $from, $to);
        $this->assertSame('No checks on 3 of 179 days', $withGaps['title']);
        $this->assertSame(3, $withGaps['none']);

        $sparse = array_map(static fn (int $n): int => 0, $days);
        foreach (['2026-04-01', '2026-06-10', '2026-09-20'] as $day) {
            $sparse[$day] = 1;
        }
        $this->assertSame('Checks on 3 of 179 days', AdminCheckPulse::summarise($sparse, $from, $to)['title']);

        $none = AdminCheckPulse::summarise([], $from, $to);
        $this->assertSame('Checks every day', $none['title']);
        $this->assertSame(0, $none['total']);
        $this->assertSame('', $none['rhythm']);
        $this->assertCount(179, $none['daily'], 'every day of the window is drawn, a missing day as 0');
    }

    public function testThePulseCalendarRendersTheDaysWithTheirTakeaway(): void
    {
        $institution = $this->factory->institution('bank', 'confirmation', ['name' => 'Pulse Test Bank']);
        $verifier = $this->factory->user('institution.verifier', ['institution_id' => $institution]);
        $threeDaysAgo = (new \DateTimeImmutable($this->db->now()))->modify('-3 days')->setTime(10, 0)->format('Y-m-d H:i:s');
        (new ReportsFactory($this->factory))->verificationRecord($institution, $verifier, 'verified_current', 'kyc', $threeDaysAgo);

        $body = $this->actingAs($this->admin)->get('/admin')->assertOk()->body();
        $figure = $this->between($body, 'id="admin-checks-calendar"', '</figure>');

        $this->assertStringContainsString('chart--calendar', $body);
        $titles = [
            'A check every day (for 26 weeks|since \d{1,2} \w{3})',
            'No checks on [\d,]+ of \d+ days',
            'Checks on [\d,]+ of \d+ days',
            'Checks every day',
        ];
        $this->assertMatchesRegularExpression('#<h2 class="chart-title">(' . implode('|', $titles) . ')</h2>#', $figure);
        $this->assertStringContainsString('<span class="chart-sub">All institutions, ', $figure);
        $this->assertStringContainsString('data-grid="7"', $figure, 'Left and Right move by a week');
        // 26 weeks ending yesterday: yesterday is the last cell, today is not drawn.
        $today = new \DateTimeImmutable($this->db->now());
        $this->assertStringContainsString('aria-label="' . $today->modify('-1 day')->format('l j F Y') . ': ', $figure);
        $this->assertStringNotContainsString('aria-label="' . $today->format('l j F Y') . ': ', $figure);
    }

    public function testThePipelineComparesRequestsAndCertificatesMonthByMonth(): void
    {
        $service = $this->container()->get(AdminDashboardService::class);
        $admin = AuthUser::fromRow((array) $this->db->fetchOne('SELECT * FROM users WHERE id = ?', [$this->admin]));
        $before = $service->overview($admin)['pipeline'];

        $certificates = new CertificateFactory($this->factory);
        $scenario = $certificates->scenario();
        $now = $this->db->now();
        // A request counts in the month it was submitted, whatever became of it.
        $certificates->request($scenario, ['status' => 'rejected', 'created_at' => $now]);
        $certificates->request($scenario, ['status' => 'under_review', 'created_at' => $now]);
        // An issued certificate (and the approved request behind it) in this month.
        $issued = $certificates->certificate($scenario, ['issued_at' => $now]);
        $this->db->run('UPDATE verification_requests SET created_at = ? WHERE id = ?', [$now, $issued['request_id']]);
        // Thirteen months ago: outside the 12 months drawn.
        $old = (new \DateTimeImmutable($now))->modify('first day of this month')->modify('-13 months')->format('Y-m-d H:i:s');
        $certificates->request($scenario, ['status' => 'approved', 'created_at' => $old]);

        $after = $service->overview($admin)['pipeline'];
        $this->assertCount(12, $after['labels']);
        $this->assertSame((new \DateTimeImmutable($now))->format('F Y'), $after['tips'][11], 'the last month is the current one');
        $this->assertSame($before['requests'][11] + 3, $after['requests'][11]);
        $this->assertSame($before['issued'][11] + 1, $after['issued'][11]);
        $this->assertSame($before['requested'] + 3, $after['requested']);
        $this->assertSame($before['issuedTotal'] + 1, $after['issuedTotal']);

        $body = $this->actingAs($this->admin)->get('/admin')->assertOk()->body();
        $figure = $this->between($body, 'id="admin-pipeline"', '</figure>');
        $this->assertMatchesRegularExpression('#<figure class="chart chart--grouped[^"]*" id="admin-pipeline"#', $body);
        $this->assertStringContainsString('Requests submitted', $figure);
        $this->assertStringContainsString('Certificates issued', $figure);
        $this->assertStringContainsString('is-partial', $figure, 'the running month is drawn as a period to date');
        $this->assertStringContainsString((new \DateTimeImmutable($now))->format('F Y') . ' (to date)', $figure);
        $titles = [
            'Requests outpaced certificates issued, [\d,]+ to [\d,]+',
            'Certificates issued outpaced new requests, [\d,]+ to [\d,]+',
            'Certificates issued kept pace with requests: [\d,]+ each',
        ];
        $this->assertMatchesRegularExpression('#<h2 class="chart-title">(' . implode('|', $titles) . ')</h2>#', $figure);
    }

    public function testSettingsSayNeverChangedUntilAnAdministratorChangesALimit(): void
    {
        // Rows other runs may have committed a change to are reset inside this test's transaction.
        $this->db->run('UPDATE settings SET updated_by = NULL, updated_at = ?', ['2023-05-15 08:30:00']);

        $body = $this->actingAs($this->admin)->get('/admin/settings')->assertOk()->body();
        $installed = "15\u{00A0}May\u{00A0}2023";
        $this->assertStringContainsString('No limit has been changed since installation on ' . $installed . ': each holds its default.', $body);
        $this->assertStringNotContainsString('ws-admin-set-changed', $body, 'no limit claims a change');
        $this->assertStringContainsString('never changed', $body, 'each field says so to assistive technology');

        $values = [];
        foreach ($this->db->fetchAll('SELECT `key`, value FROM settings') as $row) {
            $values[(string) $row['key']] = (string) $row['value'];
        }
        $values['certificate_validity_days'] = $values['certificate_validity_days'] === '60' ? '61' : '60';
        $page = $this->actingAs($this->admin)->put('/admin/settings', $values)->assertRedirect('/admin/settings')->follow()->body();

        $today = new \DateTimeImmutable($this->db->now());
        $this->assertStringContainsString('Certificate validity was changed last, on ' . $today->format("j\u{00A0}M\u{00A0}Y") . '.', $page);
        $total = count($values);
        $this->assertStringContainsString(($total - 1) . ' of ' . $total . ' limits have never been changed.', $page);
        $this->assertSame(1, substr_count($page, 'class="ws-admin-set-changed"'), 'only the changed limit says when');
        $this->assertStringContainsString('<span class="ws-admin-set-changed">changed ' . $today->format('j M') . '</span>', $page);
    }

    public function testSettingsHistoryNamesTheLatestChange(): void
    {
        $history = AdminSettingsLayout::history([
            ['key' => 'certificate_validity_days', 'updated_by' => 'u1', 'updated_at' => '2026-06-03 10:00:00'],
            ['key' => 'consent_token_hours', 'updated_by' => 'u1', 'updated_at' => '2026-08-19 09:00:00'],
            ['key' => 'zrp_max_access_days', 'updated_by' => null, 'updated_at' => '2023-05-15 08:30:00'],
        ]);
        $this->assertSame(
            "Consent code lifetime was changed last, on 19\u{00A0}Aug\u{00A0}2026. 1 of 3 limits have never been changed.",
            $history['sentence'],
        );
        $this->assertSame(['consent_token_hours', 'certificate_validity_days'], array_column($history['changed'], 'key'));
        $this->assertSame('2023-05-15 08:30:00', $history['installed']);

        $all = AdminSettingsLayout::history([['key' => 'zrp_max_access_days', 'updated_by' => 'u1', 'updated_at' => '2026-01-02 08:00:00']]);
        $this->assertSame("Longest ZRP access grant was changed last, on 2\u{00A0}Jan\u{00A0}2026.", $all['sentence']);
        $this->assertSame('', AdminSettingsLayout::history([])['sentence']);
    }

    public function testSystemHealthSaysEverySizeInItsOwnUnit(): void
    {
        $body = $this->actingAs($this->admin)->get('/admin/system')->assertOk()->body();

        foreach (['health-tables', 'health-storage'] as $id) {
            $figure = $this->between($body, 'id="' . $id . '"', '</figure>');
            if ($id === 'health-storage' && str_contains($figure, 'chart-empty')) {
                continue; // a storage directory with nothing in it yet
            }
            preg_match_all('#<tr><th scope="row">[^<]*</th><td>([^<]*)</td>#', $figure, $m);
            $this->assertNotEmpty($m[1], $id . ' lists its rows');
            foreach ($m[1] as $cell) {
                $this->assertMatchesRegularExpression('#^\d[\d,]*(\.\d)? (B|KB|MB|GB)$#', $cell, $id . ': ' . $cell);
            }
            $this->assertMatchesRegularExpression('#<span class="chart-summary-value">\d[\d,]*(\.\d)? (B|KB|MB|GB)</span>#', $figure);
        }
        $this->assertStringNotContainsString(' bytes<', $body);
    }

    public function testOnlyPlatformAdministratorsOpenTheSettings(): void
    {
        foreach (['landlord', 'tenant', 'institution.verifier', 'institution.auditor', 'institution.supervisor'] as $role) {
            $this->actingAs($this->factory->user($role))->get('/admin/settings')->assertForbidden();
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
