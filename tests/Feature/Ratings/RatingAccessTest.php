<?php

declare(strict_types=1);

namespace Tests\Feature\Ratings;

use App\Core\RequestContext;
use App\Services\RatingService;
use Tests\Support\FeatureTestCase;
use Tests\Support\RatingFactory;

/**
 * TC15 role boundaries for every rating route (intended role allowed; every other role class
 * 403 and audited; guests sent to /login); §5.10 retention ("ratings older than a set retention
 * period are excluded from summaries") and comment privacy in the landlord lookup summary.
 */
final class RatingAccessTest extends FeatureTestCase
{
    private const ROLE_KEYS = [
        'tenant', 'landlord', 'platform_admin',
        'institution.verifier', 'institution.officer', 'institution.supervisor', 'institution.auditor',
    ];

    private RatingFactory $ratings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ratings = new RatingFactory($this->factory);
    }

    /**
     * Every rating route with the only role key allowed through it.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function routes(string $ratingId, string $tenancyId): array
    {
        return [
            ['GET', '/landlord/ratings', 'landlord'],
            ['GET', '/landlord/ratings/tenancies/' . $tenancyId, 'landlord'],
            ['POST', '/landlord/ratings/tenancies/' . $tenancyId, 'landlord'],
            ['GET', '/landlord/ratings/' . $ratingId, 'landlord'],
            ['GET', '/tenant/ratings', 'tenant'],
            ['GET', '/tenant/ratings/' . $ratingId, 'tenant'],
            ['POST', '/tenant/ratings/' . $ratingId . '/reply', 'tenant'],
            ['POST', '/tenant/ratings/' . $ratingId . '/dispute', 'tenant'],
            ['GET', '/admin/ratings', 'platform_admin'],
            ['GET', '/admin/ratings/' . $ratingId, 'platform_admin'],
            ['POST', '/admin/ratings/' . $ratingId . '/moderate', 'platform_admin'],
            ['POST', '/admin/ratings/' . $ratingId . '/resolve', 'platform_admin'],
        ];
    }

    public function testEveryOtherRoleIsForbiddenOnEveryRatingRoute(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s);
        $users = [];
        foreach (self::ROLE_KEYS as $roleKey) {
            $users[$roleKey] = $this->factory->user($roleKey);
        }

        $expectedDenials = 0;
        foreach ($this->routes($ratingId, $s['tenancy_id']) as [$method, $path, $allowed]) {
            foreach ($users as $roleKey => $userId) {
                if ($roleKey === $allowed) {
                    continue;
                }
                $this->actingAs($userId);
                $response = $method === 'GET' ? $this->get($path) : $this->post($path, []);
                $this->assertSame(403, $response->status(), "{$roleKey} reached {$method} {$path}");
                $expectedDenials++;
            }
        }
        $this->assertSame($expectedDenials, $this->auditCount('security.access_denied'));
    }

    public function testIntendedRolesReachTheirRoutes(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, [
            'comment' => 'Pending comment.', 'comment_status' => 'pending', 'dispute_status' => 'disputed', 'dispute_reason' => 'Review please.',
        ]);
        $unrated = $this->ratings->tenancy($s['property_id'], $this->factory->tenant()['profile_id'], 'ended');
        $admin = $this->factory->user('platform_admin');

        $this->actingAs($s['landlord_id']);
        $this->get('/landlord/ratings')->assertOk();
        $this->get('/landlord/ratings/tenancies/' . $unrated)->assertOk();
        $this->get('/landlord/ratings/' . $ratingId)->assertOk();

        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/ratings')->assertOk();
        $this->get('/tenant/ratings/' . $ratingId)->assertOk();

        $this->actingAs($admin);
        $this->get('/admin/ratings')->assertOk();
        $this->get('/admin/ratings/' . $ratingId)->assertOk()->assertSee('Resolve the dispute');
    }

    public function testGuestsAreSentToLogin(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s);
        foreach ($this->routes($ratingId, $s['tenancy_id']) as [$method, $path]) {
            $this->asGuest();
            $response = $method === 'GET' ? $this->get($path) : $this->post($path, []);
            $response->assertRedirect('/login');
        }
        $this->assertSame(0, $this->auditCount('security.access_denied'));
    }

    public function testRatingsOutsideRetentionAreBadgedAndLeftOutOfTheSummary(): void
    {
        $s = $this->ratings->scenario('ended');
        $old = $this->ratings->rating($s, ['rent_payment' => 1, 'created_at' => date('Y-m-d H:i:s', (int) strtotime('-30 months'))]);
        $recent = $this->ratings->otherLandlordTenancy($s['tenant']['profile_id']);
        $this->ratings->rating($recent + ['tenant' => $s['tenant']], ['rent_payment' => 5]);

        $container = $this->container();
        $container->get(RequestContext::class)->setCli('test');
        $summary = $container->get(RatingService::class)->summaryForTenant($s['tenant']['profile_id']);
        $this->assertSame(1, $summary['count']);
        $this->assertSame(5.0, $summary['avg_rent_payment']);

        $this->actingAs($s['landlord_id'])->get('/landlord/ratings')->assertOk()->assertSee('Outside retention');
        $this->actingAs($s['tenant']['user_id'])->get('/tenant/ratings')->assertOk()->assertSee('Outside retention');
        $this->get('/tenant/ratings/' . $old)->assertOk()->assertSee('no longer counted in landlord lookups');
    }

    public function testLookupSummaryCarriesNoCommentsAndOtherLandlordsCannotReadThem(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, ['comment' => 'Unmoderated remark about the tenant.', 'comment_status' => 'pending']);
        $otherLandlord = $this->factory->user('landlord');

        $container = $this->container();
        $container->get(RequestContext::class)->setCli('test');
        $summary = $container->get(RatingService::class)->summaryForTenant($s['tenant']['profile_id']);
        $this->assertSame(['count', 'disputed', 'avg_rent_payment', 'avg_property_care', 'avg_lease_compliance'], array_keys($summary));
        $this->assertStringNotContainsString('Unmoderated remark', (string) json_encode($summary));

        $this->actingAs($otherLandlord);
        $this->get('/landlord/ratings')->assertOk()->assertDontSee('Unmoderated remark about the tenant.');
        $this->get('/landlord/ratings/' . $ratingId)->assertForbidden();
    }
}
