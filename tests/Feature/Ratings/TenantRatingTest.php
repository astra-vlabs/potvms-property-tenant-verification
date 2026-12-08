<?php

declare(strict_types=1);

namespace Tests\Feature\Ratings;

use App\Core\RequestContext;
use App\Services\RatingService;
use Tests\Support\FeatureTestCase;
use Tests\Support\RatingFactory;

/**
 * §5.10 Tenant conduct ratings — tenant side: the tenant sees every rating about them, has a
 * right of reply and can dispute a rating (disputed ratings are marked until resolved);
 * §12.3 "Malicious bad rating" (right of reply, dispute process); TC15 record-level access.
 */
final class TenantRatingTest extends FeatureTestCase
{
    private RatingFactory $ratings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ratings = new RatingFactory($this->factory);
    }

    /**
     * @return array{count: int, disputed: int, avg_rent_payment: float|null, avg_property_care: float|null, avg_lease_compliance: float|null}
     */
    private function summary(string $profileId): array
    {
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('test');

        return $container->get(RatingService::class)->summaryForTenant($profileId);
    }

    public function testTenantSeesEveryRatingAboutThemWithModerationStatus(): void
    {
        $s = $this->ratings->scenario('ended');
        $first = $this->ratings->rating($s, ['comment' => 'Always paid on the first.', 'comment_status' => 'pending']);
        $other = $this->ratings->otherLandlordTenancy($s['tenant']['profile_id']);
        $this->ratings->rating($other + ['tenant' => $s['tenant']], ['comment' => 'Left rubbish behind.', 'comment_status' => 'removed']);
        $stranger = $this->ratings->scenario('ended');
        $this->ratings->rating($stranger, ['comment' => 'Someone else entirely.', 'comment_status' => 'approved']);
        $institutionName = (string) $this->db->fetchValue('SELECT name FROM institutions WHERE id = ?', [$s['institution_id']]);

        $this->actingAs($s['tenant']['user_id'])->get('/tenant/ratings')->assertOk()
            ->assertSee($institutionName)
            ->assertSee('Always paid on the first.')->assertSee('Pending moderation')
            ->assertSee('Left rubbish behind.')->assertSee('Removed by moderator')
            ->assertDontSee('Someone else entirely.')
            ->assertSeeRaw('/tenant/ratings/' . $first);
        $this->assertAudited('rating.list', 'success', $s['tenant']['user_id']);
    }

    public function testTenantViewsOwnRatingButNotAnotherTenants(): void
    {
        $s = $this->ratings->scenario('ended');
        $mine = $this->ratings->rating($s);
        $theirs = $this->ratings->rating($this->ratings->scenario('ended'));

        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/ratings/' . $mine)->assertOk()->assertSee('Add your reply')->assertSee('Dispute this rating');
        $this->assertAudited('rating.view', 'success', $mine);

        $this->get('/tenant/ratings/' . $theirs)->assertForbidden();
        $this->assertAudited('security.access_denied', 'denied');
    }

    public function testRightOfReplyIsRecordedOnce(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, ['rent_payment' => 1]);
        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/ratings/' . $ratingId);

        $this->post('/tenant/ratings/' . $ratingId . '/reply', ['reply' => 'Rent was paid late once because of a bank strike.'])
            ->assertRedirect('/tenant/ratings/' . $ratingId)
            ->follow()->assertSee('Your reply has been recorded')->assertSee('Rent was paid late once because of a bank strike.')
            ->assertDontSee('Add your reply');
        $this->assertSame('Rent was paid late once because of a bank strike.', $this->ratings->ratingValue($ratingId, 'tenant_reply'));
        $this->assertAudited('rating.reply', 'success', $ratingId);

        $this->post('/tenant/ratings/' . $ratingId . '/reply', ['reply' => 'A second attempt.'])
            ->assertRedirect()->follow()->assertSee('You have already replied to this rating.');
        $this->assertSame('Rent was paid late once because of a bank strike.', $this->ratings->ratingValue($ratingId, 'tenant_reply'));
        $this->assertSame(1, $this->auditCount('rating.reply'));
    }

    public function testReplyLengthIsEnforced(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s);
        $this->actingAs($s['tenant']['user_id']);
        $this->post('/tenant/ratings/' . $ratingId . '/reply', ['reply' => str_repeat('x', 501)])->assertRedirect();
        $this->post('/tenant/ratings/' . $ratingId . '/reply', ['reply' => '   '])->assertRedirect();
        $this->assertNull($this->ratings->ratingValue($ratingId, 'tenant_reply'));
    }

    public function testTenantCannotReplyToOrDisputeAnotherTenantsRating(): void
    {
        $victim = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($victim);
        $this->actingAs($this->factory->tenant()['user_id']);

        $this->post('/tenant/ratings/' . $ratingId . '/reply', ['reply' => 'Not my rating to answer.'])->assertForbidden();
        $this->post('/tenant/ratings/' . $ratingId . '/dispute', ['reason' => 'Trying to dispute a stranger\'s rating.'])->assertForbidden();

        $this->assertNull($this->ratings->ratingValue($ratingId, 'tenant_reply'));
        $this->assertSame('none', $this->ratings->ratingValue($ratingId, 'dispute_status'));
        $this->assertSame(2, $this->auditCount('security.access_denied'));
        $this->assertSame(0, $this->auditCount('rating.reply'));
    }

    public function testDisputedRatingIsMarkedAndLeftOutOfAveragesUntilResolved(): void
    {
        $s = $this->ratings->scenario('ended');
        $good = $this->ratings->otherLandlordTenancy($s['tenant']['profile_id']);
        $this->ratings->rating($good + ['tenant' => $s['tenant']], ['rent_payment' => 5, 'property_care' => 5, 'lease_compliance' => 5]);
        $bad = $this->ratings->rating($s, ['rent_payment' => 1, 'property_care' => 1, 'lease_compliance' => 1]);
        $this->assertSame(3.0, $this->summary($s['tenant']['profile_id'])['avg_rent_payment']);

        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/ratings/' . $bad);
        $this->post('/tenant/ratings/' . $bad . '/dispute', ['reason' => 'I never rented from this landlord for that long.'])
            ->assertRedirect('/tenant/ratings/' . $bad)
            ->follow()->assertSee('marked as disputed')->assertSee('Disputed')->assertDontSee('Dispute this rating');

        $this->assertSame('disputed', $this->ratings->ratingValue($bad, 'dispute_status'));
        $this->assertNotNull($this->ratings->ratingValue($bad, 'disputed_at'));
        $this->assertAudited('rating.dispute', 'success', $bad);
        $summary = $this->summary($s['tenant']['profile_id']);
        $this->assertSame(2, $summary['count']);
        $this->assertSame(1, $summary['disputed']);
        $this->assertSame(5.0, $summary['avg_rent_payment']);

        // The rating institution sees that its rating is disputed.
        $this->actingAs($s['landlord_id'])->get('/landlord/ratings/' . $bad)->assertOk()
            ->assertSee('I never rented from this landlord for that long.');
    }

    public function testDisputeNeedsAReasonAndCanBeRaisedOnce(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s);
        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/ratings/' . $ratingId);

        $this->post('/tenant/ratings/' . $ratingId . '/dispute', ['reason' => 'Unfair'])->assertRedirect();
        $this->post('/tenant/ratings/' . $ratingId . '/dispute', ['reason' => ''])->assertRedirect();
        $this->assertSame('none', $this->ratings->ratingValue($ratingId, 'dispute_status'));

        $this->post('/tenant/ratings/' . $ratingId . '/dispute', ['reason' => 'The scores do not reflect my tenancy.'])->assertRedirect();
        $this->post('/tenant/ratings/' . $ratingId . '/dispute', ['reason' => 'Disputing a second time.'])
            ->assertRedirect()->follow()->assertSee('already disputed');
        $this->assertSame('The scores do not reflect my tenancy.', $this->ratings->ratingValue($ratingId, 'dispute_reason'));
        $this->assertSame(1, $this->auditCount('rating.dispute'));
    }

    public function testResolvedDisputeCannotBeReopened(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, ['dispute_status' => 'upheld', 'dispute_reason' => 'Earlier dispute.']);
        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/ratings/' . $ratingId)->assertOk()->assertDontSee('Dispute this rating');
        $this->post('/tenant/ratings/' . $ratingId . '/dispute', ['reason' => 'Trying again after the decision.'])
            ->assertRedirect()->follow()->assertSee('the decision is final');
        $this->assertSame('upheld', $this->ratings->ratingValue($ratingId, 'dispute_status'));
    }

    public function testTenantPageDoesNotShowTheRatersStaffName(): void
    {
        $s = $this->ratings->scenario('ended');
        $this->db->run('UPDATE users SET display_name = ? WHERE id = ?', ['Staff Member Xavier', $s['landlord_id']]);
        $ratingId = $this->ratings->rating($s);
        $this->actingAs($s['tenant']['user_id'])->get('/tenant/ratings/' . $ratingId)->assertOk()->assertDontSee('Staff Member Xavier');
        $this->actingAs($s['landlord_id'])->get('/landlord/ratings/' . $ratingId)->assertOk()->assertSee('Staff Member Xavier');
    }
}
