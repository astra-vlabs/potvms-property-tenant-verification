<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use App\Core\Uuid;
use DateTimeImmutable;
use Tests\Support\CertificateFactory;
use Tests\Support\FeatureTestCase;

/**
 * The institution verifier's dashboard (FR9, O4; TC15): one focal block (the inline check,
 * which posts exactly like /institution/verify), a KPI row, every check day by day (a 26-week
 * calendar) beside the last 30 days against the 30 before, the checks per complete Monday week
 * with the ones that did not verify on the same scale, checks by purpose and the recent checks.
 * Every figure is an aggregate of the viewer's OWN institution's verification records: another
 * institution's checks are never counted, and an institution without checks
 * gets calm empty states instead of empty axes.
 */
final class InstitutionDashboardTest extends FeatureTestCase
{
    private CertificateFactory $certs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->certs = new CertificateFactory($this->factory);
    }

    public function testChartsAndKpisCountOnlyTheOwnInstitution(): void
    {
        $bank = $this->certs->verifier('confirmation');
        $rival = $this->certs->verifier('confirmation');
        $now = new DateTimeImmutable();
        $today = $now->setTime(0, 0);

        // Own institution: 3 today, 4 two days ago (2 by QR), 1 expired three days ago, 1 no match five days ago.
        $at = static fn (int $daysAgo, string $time = '10:00:00'): string => $today->modify("-{$daysAgo} days")->format('Y-m-d') . ' ' . $time;
        $nowSql = $now->format('Y-m-d H:i:s');
        $todays = [];
        foreach ([$nowSql, $nowSql, $nowSql] as $when) {
            $todays[] = $this->record($bank, $when, 'verified_current', 'certificate_reference', 'kyc')['reference'];
        }
        $this->record($bank, $at(2), 'verified_current', 'qr_token', 'kyc');
        $this->record($bank, $at(2), 'verified_current', 'qr_token', 'kyc');
        $this->record($bank, $at(2), 'verified_current', 'certificate_reference', 'kyc');
        $this->record($bank, $at(2), 'verified_current', 'certificate_reference', 'school_enrolment');
        $this->record($bank, $at(3), 'certificate_expired', 'certificate_reference', 'kyc');
        $this->record($bank, $at(5), 'no_match', 'certificate_reference', 'kyc');
        // Another institution: many checks, a purpose the bank never uses, and outcomes of every kind.
        for ($i = 0; $i < 12; $i++) {
            $this->record($rival, $at(1), $i % 2 === 0 ? 'certificate_revoked' : 'verified_current', 'qr_token', 'sim_registration');
            $this->record($rival, $nowSql, 'verified_current', 'qr_token', 'sim_registration');
        }

        $body = $this->actingAs($bank['user_id'])->get('/institution')->assertOk()
            ->assertSeeRaw('class="focus-panel')
            ->assertSeeRaw('<figure class="chart')
            ->assertSee('Know your customer (KYC)')
            ->assertSee('School enrolment')
            ->assertSee($todays[0])
            ->assertSee($todays[2])
            ->body();

        // KPI row: today's checks (own only), and the shares over the last 30 whole days (6 checks).
        $this->assertTile($body, 'Checks today', '3');
        $monthStart = $today->modify('first day of this month');
        $expectedMonth = 3 + count(array_filter([2, 2, 2, 2, 3, 5], static fn (int $d): bool => $today->modify("-{$d} days") >= $monthStart));
        $this->assertTile($body, 'Checks this month', (string) $expectedMonth);
        $this->assertTile($body, 'Verified, last 30 days', '67%');   // 4 of 6
        $this->assertTile($body, 'Checked by QR scan', '33%');       // 2 of 6
        $this->assertStringContainsString('of 6 checks', $body);

        // The last 30 whole days against the 30 before, drawn as the two periods (none of the rival's 24):
        // 6 checks, and none before, so the title names the comparison instead of a change. The weekly
        // charts count complete weeks. The purposes: 5 KYC and 1 school enrolment.
        $this->assertStringContainsString('Per week, Monday to Sunday', $body);
        $this->assertMatchesRegularExpression('#<th scope="row">Last 30 days, [^<]+</th><td>6</td>#', $body);
        $this->assertMatchesRegularExpression('#<th scope="row">Previous 30 days, [^<]+</th><td>0</td>#', $body);
        $this->assertStringContainsString('Checks in the last 30 days and the 30 before', $body);
        $this->assertStringContainsString('<th scope="row">Know your customer (KYC)</th><td>5</td>', $body);
        $this->assertStringContainsString('<th scope="row">School enrolment</th><td>1</td>', $body);
        $this->assertStringNotContainsString('<th scope="row">SIM registration</th>', $body);
        // How the certificate was found, in the reports' words: 4 by reference, 2 by QR; no consent bar without consent checks.
        $this->assertStringContainsString('<th scope="row">Certificate reference</th><td>4</td>', $body);
        $this->assertStringContainsString('<th scope="row">QR code scan</th><td>2</td>', $body);
        $this->assertStringNotContainsString('<th scope="row">Consent code</th>', $body);

        // The dashboard view is still audited once, with the institution as its subject.
        $this->assertAudited('verification_record.list', 'success', $bank['institution_id']);
        $this->assertSame(1, $this->auditCount('verification_record.list'));
    }

    public function testVerifiedShareChangeIsTakenBeforeRounding(): void
    {
        // 113 of 129 verified in the last 30 whole days (87.6%) against 114 of 125 before (91.2%): a
        // change of -3.6 points, shown as -4 (rounding the shares first, 88 - 91, would say -3).
        $bank = $this->certs->verifier('confirmation');
        $today = (new DateTimeImmutable())->setTime(0, 0);
        $recent = $today->modify('-3 days')->format('Y-m-d') . ' 10:00:00';
        $before = $today->modify('-40 days')->format('Y-m-d') . ' 10:00:00';
        $this->bulk($bank, $recent, 'verified_current', 113);
        $this->bulk($bank, $recent, 'no_match', 16);
        $this->bulk($bank, $before, 'verified_current', 114);
        $this->bulk($bank, $before, 'certificate_expired', 11);

        $body = $this->actingAs($bank['user_id'])->get('/institution')->assertOk()->body();
        $this->assertTile($body, 'Verified, last 30 days', '88%');
        $this->assertMatchesRegularExpression(
            '#Verified, last 30 days</span></div><div class="stat-value">.*?<span>\x{2212}4 pts</span>#u',
            $body,
        );

        // Past residence (verified_historical) counts as verified, as in the reports: 129 of 145.
        $this->bulk($bank, $recent, 'verified_historical', 16);
        $body = $this->actingAs($bank['user_id'])->get('/institution')->assertOk()->body();
        $this->assertTile($body, 'Verified, last 30 days', '89%');
    }

    public function testLowVolumeChartsCountCompleteMondayWeeks(): void
    {
        $bank = $this->certs->verifier('confirmation');
        $rival = $this->certs->verifier('confirmation');
        $today = (new DateTimeImmutable())->setTime(0, 0);
        $monday = $today->modify('-' . ((int) $today->format('N') - 1) . ' days');
        $lastWeek = $monday->modify('-7 days');
        $weekBefore = $monday->modify('-14 days');
        $at = static fn (DateTimeImmutable $day): string => $day->format('Y-m-d') . ' 10:00:00';

        // Last complete week: 2 verified and 1 expired on its Monday. The week before: 1 no match on its Sunday.
        $this->record($bank, $at($lastWeek), 'verified_current', 'qr_token', 'kyc');
        $this->record($bank, $at($lastWeek), 'verified_current', 'qr_token', 'kyc');
        $this->record($bank, $at($lastWeek), 'certificate_expired', 'certificate_reference', 'kyc');
        $this->record($bank, $at($lastWeek->modify('-1 day')), 'no_match', 'certificate_reference', 'kyc');
        // This week is not complete yet, and the rival's checks are not the bank's.
        $this->record($bank, date('Y-m-d H:i:s'), 'certificate_revoked', 'certificate_reference', 'kyc');
        $this->bulk($rival, $at($lastWeek), 'certificate_revoked', 9);

        $body = $this->actingAs($bank['user_id'])->get('/institution')->assertOk()->body();
        $week = static fn (DateTimeImmutable $d): string => '<th scope="row">Week of ' . e($d->format('j M')) . '</th>';
        // Checks per week (bars): 3 last week, 1 the week before; the current week is not a bucket.
        $this->assertStringContainsString('Per week, Monday to Sunday', $body);
        $this->assertStringContainsString($week($lastWeek) . '<td>3</td>', $body);
        $this->assertStringContainsString($week($weekBefore) . '<td>1</td>', $body);
        $this->assertStringNotContainsString($week($monday), $body);
        // Checks that did not verify, per week: expired | no match (or not confirmed) | revoked | total.
        $this->assertStringContainsString($week($lastWeek) . '<td>1</td><td>0</td><td>0</td><td>1</td>', $body);
        $this->assertStringContainsString($week($weekBefore) . '<td>0</td><td>1</td><td>0</td><td>1</td>', $body);
        $this->assertStringContainsString('No match or not confirmed', $body);
        $this->assertStringNotContainsString('Expired certificate', $body);
    }

    public function testBusyInstitutionSeesEachDayInTheCalendar(): void
    {
        // A busy day is one calendar cell with its own count: the day-by-day view is the calendar at every
        // volume (there is no separate 30-day daily line).
        $bank = $this->certs->verifier('confirmation');
        $rival = $this->certs->verifier('confirmation');
        $today = (new DateTimeImmutable())->setTime(0, 0);
        $twoDaysAgo = $today->modify('-2 days');
        $this->bulk($bank, $twoDaysAgo->format('Y-m-d') . ' 10:00:00', 'verified_current', 150);
        $this->bulk($rival, $today->modify('-1 day')->format('Y-m-d') . ' 10:00:00', 'verified_current', 20);

        $body = $this->actingAs($bank['user_id'])->get('/institution')->assertOk()->body();
        $this->assertStringNotContainsString('Per day,', $body);
        $this->assertStringContainsString('data-tip="' . e($twoDaysAgo->format('D j M')) . ' · 150 checks"', $body);
        // Nothing of the rival's checks reaches the calendar: yesterday was the rival's busy day, not the bank's.
        $this->assertStringContainsString('data-tip="' . e($today->modify('-1 day')->format('D j M')) . ' · No checks"', $body);
    }

    public function testInlineCheckPostsExactlyLikeTheVerifyForm(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s);
        $bank = $this->certs->verifier('confirmation');
        $school = $this->certs->verifier('validity', 'school');

        $body = $this->actingAs($bank['user_id'])->get('/institution')->assertOk()->body();
        $this->assertStringContainsString('action="' . e(url('/institution/verify')) . '"', $body);
        $this->assertStringContainsString('name="_token"', $body);
        foreach (['certificate', 'purpose_code', 'purpose_text', 'national_id', 'consent_code'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $body);
        }
        // Level 1: the same form without the residence fields.
        $schoolBody = $this->actingAs($school['user_id'])->get('/institution')->assertOk()->body();
        $this->assertStringContainsString('name="certificate"', $schoolBody);
        $this->assertStringNotContainsString('name="consent_code"', $schoolBody);
        $this->assertStringNotContainsString('name="national_id"', $schoolBody);

        // Submitting the dashboard's fields runs the real check.
        $this->actingAs($bank['user_id'])->post('/institution/verify', [
            'certificate' => $certificate['reference'],
            'purpose_code' => 'kyc',
            'purpose_text' => '',
            'national_id' => '',
            'consent_code' => '',
        ])->assertOk()->assertSee('Certificate valid')->assertSee($certificate['reference']);
        $this->assertAudited('verification.lookup');
    }

    public function testInstitutionWithoutChecksGetsCalmEmptyStates(): void
    {
        $fresh = $this->certs->verifier('validity', 'school');
        // Checks of other institutions exist, but none of this one's.
        $other = $this->certs->verifier('validity', 'school');
        $this->record($other, date('Y-m-d H:i:s'), 'verified_current', 'qr_token', 'school_enrolment');

        $body = $this->actingAs($fresh['user_id'])->get('/institution')->assertOk()
            ->assertSeeRaw('class="focus-panel')
            ->assertSee('No checks yet')
            ->assertSeeRaw('empty-state-compact')
            ->assertDontSee('Checks today')
            ->body();
        $this->assertStringNotContainsString('<figure class="chart', $body);
    }

    public function testOnlyVerifiersOfVerifyingInstitutionsReachTheDashboard(): void
    {
        $zrp = $this->factory->institution('zrp', 'investigative');
        $officer = $this->factory->user('institution.officer', ['institution_id' => $zrp]);
        $agency = $this->factory->institution('managing_agency', 'none');
        $noLevel = $this->factory->user('institution.verifier', ['institution_id' => $agency]);

        $this->actingAs($officer)->get('/institution')->assertForbidden();
        $this->actingAs($noLevel)->get('/institution')->assertForbidden();
        $this->actingAs($this->factory->user('tenant'))->get('/institution')->assertForbidden();
    }

    public function testSuspendedInstitutionEndsTheSessionBeforeTheDashboard(): void
    {
        $bank = $this->certs->verifier('confirmation');
        $this->record($bank, date('Y-m-d H:i:s'), 'verified_current', 'qr_token', 'kyc');
        $this->actingAs($bank['user_id']);
        $this->db->run('UPDATE institutions SET status = ? WHERE id = ?', ['suspended', $bank['institution_id']]);

        $response = $this->get('/institution')->assertRedirect();
        $this->assertStringNotContainsString('Checks today', $response->body());
    }

    /**
     * Insert one verification record directly (the check itself is covered elsewhere).
     *
     * @param array{user_id: string, institution_id: string} $verifier
     * @return array{id: string, reference: string}
     */
    private function record(array $verifier, string $createdAt, string $outcome, string $lookup, string $purpose): array
    {
        $id = Uuid::v4();
        $reference = 'VF-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 4)) . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 4));
        $this->db->insert('verification_records', [
            'id' => $id,
            'reference' => $reference,
            'certificate_id' => null,
            'tenant_profile_id' => null,
            'requester_user_id' => $verifier['user_id'],
            'institution_id' => $verifier['institution_id'],
            'purpose_code' => $purpose,
            'purpose_text' => null,
            'lookup_type' => $lookup,
            'query_digest' => hash('sha256', $id),
            'outcome' => $outcome,
            'created_at' => $createdAt,
        ]);

        return ['id' => $id, 'reference' => $reference];
    }

    /**
     * Insert $count verification records with one outcome at one time, in a single statement.
     *
     * @param array{user_id: string, institution_id: string} $verifier
     */
    private function bulk(array $verifier, string $createdAt, string $outcome, int $count): void
    {
        $rows = [];
        $params = [];
        for ($i = 0; $i < $count; $i++) {
            $id = Uuid::v4();
            $rows[] = '(?, ?, NULL, NULL, ?, ?, ?, NULL, ?, ?, ?, ?)';
            array_push(
                $params,
                $id,
                'VF-' . strtoupper(bin2hex(random_bytes(2))) . '-' . strtoupper(bin2hex(random_bytes(2))),
                $verifier['user_id'],
                $verifier['institution_id'],
                'kyc',
                'certificate_reference',
                hash('sha256', $id),
                $outcome,
                $createdAt,
            );
        }
        $this->db->run(
            'INSERT INTO verification_records (id, reference, certificate_id, tenant_profile_id, requester_user_id, institution_id,'
                . ' purpose_code, purpose_text, lookup_type, query_digest, outcome, created_at) VALUES ' . implode(', ', $rows),
            $params,
        );
    }

    private function assertTile(string $body, string $label, string $value): void
    {
        $this->assertMatchesRegularExpression(
            '#<span>' . preg_quote(e($label), '#') . '</span></div>(<div class="stat-figure">)?<div class="stat-value"><data value="[^"]*">'
                . preg_quote($value, '#') . '</data>#',
            $body,
            "Tile '{$label}' should show {$value}.",
        );
    }
}
