<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use Tests\Support\AnalyticsFactory;
use Tests\Support\FeatureTestCase;

/**
 * TC48 (role scoping) and TC15 (allowed and denied roles per route) for the insight dashboards: a landlord sees
 * only their own portfolio, a council only its city, ZIMRA no tenant or household data, and every other role is
 * refused. Other institution types (a school) get no verifier dashboard at all.
 */
final class InsightsAccessTest extends FeatureTestCase
{
    private AnalyticsFactory $analytics;

    protected function setUp(): void
    {
        parent::setUp();
        $this->analytics = new AnalyticsFactory($this->factory);
    }

    public function testTc15EveryInsightRouteAdmitsItsRolesAndRefusesTheOthers(): void
    {
        $this->analytics->area(5, 'Routeville');
        $this->analytics->refresh();
        $allowed = [
            '/landlord/insights' => $this->factory->user('landlord'),
            '/institution/insights' => $this->analytics->institutionUser('institution.verifier', 'bank'),
            '/council/insights' => $this->analytics->institutionUser('institution.endorser', 'council', 'validity', 'Routeville'),
            '/zrp/insights' => $this->factory->user('institution.supervisor'),
            '/admin/analytics' => $this->factory->user('platform_admin'),
        ];
        foreach ($allowed as $path => $user) {
            $this->actingAs($user)->get($path)->assertOk();
            $this->actingAs($user)->get($path . '/export')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        }
        $auditor = $this->factory->user('institution.auditor');
        $this->actingAs($auditor)->get('/admin/analytics')->assertOk();
        $this->actingAs($auditor)->get('/audit/analytics')->assertOk()->assertSeeRaw('/audit/analytics/export');
        $this->actingAs($auditor)->get('/audit/analytics/export')->assertOk();
        $this->actingAs($this->factory->user('landlord'))->get('/audit/analytics')->assertForbidden();

        $denied = [
            '/landlord/insights' => ['tenant', 'institution.verifier', 'platform_admin'],
            '/institution/insights' => ['tenant', 'landlord', 'institution.officer', 'institution.supervisor', 'platform_admin'],
            '/council/insights' => ['tenant', 'landlord', 'institution.verifier', 'platform_admin'],
            '/zrp/insights' => ['tenant', 'landlord', 'institution.officer', 'institution.verifier', 'platform_admin'],
            '/admin/analytics' => ['tenant', 'landlord', 'institution.verifier', 'institution.supervisor'],
        ];
        foreach ($denied as $path => $roles) {
            foreach ($roles as $role) {
                $user = $role === 'tenant' ? $this->factory->tenant()['user_id'] : $this->factory->user($role);
                $this->actingAs($user)->get($path)->assertForbidden();
                $this->actingAs($user)->get($path . '/export')->assertForbidden();
            }
        }
    }

    public function testTc48OtherInstitutionTypesGetNoVerifierDashboardAndNoMenuEntry(): void
    {
        $school = $this->analytics->institutionUser('institution.verifier', 'school', 'validity');
        $this->actingAs($school)->get('/institution/insights')->assertForbidden();
        $this->actingAs($school)->get('/institution/insights/export')->assertForbidden();
        $this->actingAs($school)->get('/institution')->assertOk()->assertDontSee('/institution/insights');

        $bank = $this->analytics->institutionUser('institution.verifier', 'bank');
        $this->actingAs($bank)->get('/institution')->assertOk()->assertSeeRaw('/institution/insights"><svg');

        // A council endorser's entry needs a council; an endorser of another type is refused.
        $notCouncil = $this->analytics->institutionUser('institution.endorser', 'government', 'none', 'Routeville');
        $this->actingAs($notCouncil)->get('/council/insights')->assertForbidden();
        // An auditor without the oversight level sees no platform analytics.
        $bankAuditor = $this->analytics->institutionUser('institution.auditor', 'bank');
        $this->actingAs($bankAuditor)->get('/admin/analytics')->assertForbidden();
    }

    public function testTc48ALandlordSeesOnlyTheirOwnPortfolio(): void
    {
        $mine = $this->analytics->area(5, 'Ownville');
        $theirs = $this->analytics->area(6, 'Otherville');
        $this->analytics->refresh();

        $page = $this->actingAs($mine['landlord_id'])->get('/landlord/insights')->assertOk()->body();
        $this->assertStringContainsString(
            '<th scope="row">All of Ownville</th>',
            $page,
            'the By location section compares the own city of the landlord',
        );
        $this->assertStringNotContainsString('Otherville', $page, 'another landlord\'s city never appears');
        $this->assertStringContainsString('5 of 5 spaces have a tenant living there', $page);

        $csv = $this->actingAs($mine['landlord_id'])->get('/landlord/insights/export')->assertOk()->body();
        $this->assertStringContainsString('Ownville', $csv);
        $this->assertStringNotContainsString('Otherville', $csv);
        unset($theirs);
    }

    public function testTc48ACouncilSeesOnlyItsJurisdictionAndNothingWithoutOne(): void
    {
        $this->analytics->area(6, 'Councilville', [['child', '2016-01-01']], ['locality' => 'Eastlea']);
        $this->analytics->area(7, 'Elsewhere', [], ['locality' => 'Westgate']);
        $this->analytics->refresh();

        $council = $this->analytics->institutionUser('institution.endorser', 'council', 'validity', 'Councilville');
        $page = $this->actingAs($council)->get('/council/insights')->assertOk()->body();
        $this->assertStringContainsString('Councilville', $page);
        $this->assertStringContainsString('Eastlea', $page);
        $this->assertStringNotContainsString('Elsewhere', $page);
        $this->assertStringNotContainsString('Westgate', $page);
        $csv = $this->actingAs($council)->get('/council/insights/export')->assertOk()->body();
        $this->assertStringNotContainsString('Elsewhere', $csv);

        $unset = $this->analytics->institutionUser('institution.endorser', 'council', 'validity');
        $this->actingAs($unset)->get('/council/insights')->assertOk()->assertSee('no jurisdiction city on record');
    }

    public function testTc48ZimraSeesNoTenantOrHouseholdData(): void
    {
        $this->analytics->area(8, 'Taxville', [['spouse', '1980-01-01'], ['child', '2012-06-01']]);
        $this->analytics->refresh();
        $zimra = $this->analytics->institutionUser('institution.verifier', 'zimra');

        $page = $this->actingAs($zimra)->get('/institution/insights')->assertOk()->body();
        $this->assertStringContainsString('Rental market insights', $page);
        $this->assertStringContainsString('Taxville', $page);
        $csv = $this->actingAs($zimra)->get('/institution/insights/export')->assertOk()->body();
        $this->assertNotSame('', $csv);
        foreach (str_getcsv(str_replace("\xEF\xBB\xBF", '', $csv), "\n") as $line) {
            [$section, , $measure] = array_pad(str_getcsv($line), 4, '');
            $this->assertDoesNotMatchRegularExpression(
                '/\b(households?|residents?|tenure|age|members?|dependants?|proof|stability)\b/i',
                $section . ' ' . $measure,
                'ZIMRA export carries ' . $line,
            );
        }
        foreach (['Households on record', 'Registered residents', 'Household composition', 'Age bands'] as $text) {
            $this->assertStringNotContainsString($text, $page);
        }
    }

    public function testRefreshIsForAdministratorsOnly(): void
    {
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->post('/admin/analytics/refresh')->assertRedirect('/admin/analytics');
        $this->assertAudited('analytics.refresh', 'success');

        $this->actingAs($this->factory->user('institution.auditor'))->post('/admin/analytics/refresh')->assertForbidden();
        $this->actingAs($this->factory->user('landlord'))->post('/admin/analytics/refresh')->assertForbidden();
    }
}
