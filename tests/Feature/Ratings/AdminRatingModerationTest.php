<?php

declare(strict_types=1);

namespace Tests\Feature\Ratings;

use App\Core\RequestContext;
use App\Services\RatingService;
use Tests\Support\FeatureTestCase;
use Tests\Support\RatingFactory;

/**
 * §5.10 Tenant conduct ratings — platform admin moderation of short comments and resolution
 * of disputes (upheld / amended / removed); §12.3 "Malicious bad rating" (dispute process);
 * §5.14 (admin decisions are audited). Structured scores are never editable.
 */
final class AdminRatingModerationTest extends FeatureTestCase
{
    private RatingFactory $ratings;
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ratings = new RatingFactory($this->factory);
        $this->admin = $this->factory->user('platform_admin');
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

    public function testQueuesListPendingCommentsAndOpenDisputes(): void
    {
        $s = $this->ratings->scenario('ended');
        $this->ratings->rating($s, ['comment' => 'Needs moderation please.', 'comment_status' => 'pending']);
        $d = $this->ratings->scenario('ended');
        $now = date('Y-m-d H:i:s');
        $this->ratings->rating($d, ['dispute_status' => 'disputed', 'dispute_reason' => 'Tenant says this is wrong.', 'disputed_at' => $now]);
        $done = $this->ratings->scenario('ended');
        $this->ratings->rating($done, [
            'comment' => 'Already approved text.', 'comment_status' => 'approved', 'moderated_by' => $this->admin, 'moderated_at' => $now,
        ]);

        $this->actingAs($this->admin)->get('/admin/ratings')->assertOk()
            ->assertSee('Comments awaiting moderation')
            ->assertSee('Needs moderation please.')
            ->assertSee('Tenant says this is wrong.')
            ->assertSee('Recent decisions')
            ->assertSee($s['tenant']['tvms_reference']);
        $this->assertAudited('rating.list', 'success');
    }

    public function testAdminApprovesAPendingComment(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, ['comment' => 'Tidy and punctual.', 'comment_status' => 'pending']);
        $this->actingAs($this->admin);
        $this->get('/admin/ratings/' . $ratingId)->assertOk()->assertSee('Moderate the comment')->assertSee('Tidy and punctual.');
        $this->assertAudited('rating.view', 'success', $ratingId);

        $this->post('/admin/ratings/' . $ratingId . '/moderate', ['decision' => 'approve'])
            ->assertRedirect('/admin/ratings/' . $ratingId)
            ->follow()->assertSee('Comment approved')->assertDontSee('Moderate the comment');

        $this->assertSame('approved', $this->ratings->ratingValue($ratingId, 'comment_status'));
        $this->assertSame($this->admin, $this->ratings->ratingValue($ratingId, 'moderated_by'));
        $this->assertAudited('rating.moderate', 'success', $ratingId);
    }

    public function testAdminRemovesAPendingCommentButScoresStay(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, ['comment' => 'Defamatory remark.', 'comment_status' => 'pending', 'rent_payment' => 2]);
        $this->actingAs($this->admin)->post('/admin/ratings/' . $ratingId . '/moderate', ['decision' => 'remove'])->assertRedirect();

        $this->assertSame('removed', $this->ratings->ratingValue($ratingId, 'comment_status'));
        $this->assertSame(2, (int) $this->ratings->ratingValue($ratingId, 'rent_payment'));
        $this->assertSame(1, $this->summary($s['tenant']['profile_id'])['count']);
        $this->assertStringContainsString('"to":"removed"', (string) $this->auditEntries('rating.moderate')[0]['context']);
    }

    public function testOnlyPendingCommentsCanBeModerated(): void
    {
        $s = $this->ratings->scenario('ended');
        $none = $this->ratings->rating($s);
        $approved = $this->ratings->rating($this->ratings->scenario('ended'), ['comment' => 'Fine.', 'comment_status' => 'approved']);
        $this->actingAs($this->admin);
        $this->get('/admin/ratings');

        $this->post('/admin/ratings/' . $none . '/moderate', ['decision' => 'approve'])
            ->assertRedirect()->follow()->assertSee('This comment is not awaiting moderation.');
        $this->post('/admin/ratings/' . $approved . '/moderate', ['decision' => 'remove'])->assertRedirect();
        $this->post('/admin/ratings/' . $approved . '/moderate', ['decision' => 'edit'])->assertRedirect();

        $this->assertSame('none', $this->ratings->ratingValue($none, 'comment_status'));
        $this->assertSame('approved', $this->ratings->ratingValue($approved, 'comment_status'));
        $this->assertSame(0, $this->auditCount('rating.moderate'));
    }

    public function testDisputeUpheldRestoresTheRatingToAverages(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, ['rent_payment' => 2, 'dispute_status' => 'disputed', 'dispute_reason' => 'Not fair at all.']);
        $this->assertNull($this->summary($s['tenant']['profile_id'])['avg_rent_payment']);

        $this->actingAs($this->admin)
            ->post('/admin/ratings/' . $ratingId . '/resolve', ['outcome' => 'upheld', 'note' => 'Rent ledger confirms late payments.'])
            ->assertRedirect('/admin/ratings/' . $ratingId)
            ->follow()->assertSee('Dispute resolved as upheld')->assertSee('Rent ledger confirms late payments.');

        $this->assertSame('upheld', $this->ratings->ratingValue($ratingId, 'dispute_status'));
        $this->assertSame($this->admin, $this->ratings->ratingValue($ratingId, 'dispute_resolved_by'));
        $this->assertSame(2.0, $this->summary($s['tenant']['profile_id'])['avg_rent_payment']);
        $this->assertAudited('rating.dispute_resolved', 'success', $ratingId);

        // The tenant sees the outcome and the note, and cannot dispute again.
        $this->actingAs($s['tenant']['user_id'])->get('/tenant/ratings/' . $ratingId)->assertOk()
            ->assertSee('Rent ledger confirms late payments.')->assertDontSee('Dispute this rating');
    }

    public function testDisputeAmendedWithdrawsTheCommentAndKeepsScores(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, [
            'rent_payment' => 3, 'comment' => 'Harsh words.', 'comment_status' => 'approved',
            'dispute_status' => 'disputed', 'dispute_reason' => 'The comment is untrue.',
        ]);
        $this->actingAs($this->admin)
            ->post('/admin/ratings/' . $ratingId . '/resolve', ['outcome' => 'amended', 'note' => 'Landlord agreed to withdraw the comment.'])
            ->assertRedirect();

        $this->assertSame('amended', $this->ratings->ratingValue($ratingId, 'dispute_status'));
        $this->assertSame('removed', $this->ratings->ratingValue($ratingId, 'comment_status'));
        $this->assertSame(3, (int) $this->ratings->ratingValue($ratingId, 'rent_payment'));
        $this->assertSame(3.0, $this->summary($s['tenant']['profile_id'])['avg_rent_payment']);
        $this->assertStringContainsString('"comment_removed":true', (string) $this->auditEntries('rating.dispute_resolved')[0]['context']);
    }

    public function testAmendedNeedsACommentToWithdraw(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, ['dispute_status' => 'disputed', 'dispute_reason' => 'Scores are wrong.']);
        $this->actingAs($this->admin);
        $this->get('/admin/ratings/' . $ratingId);
        $this->post('/admin/ratings/' . $ratingId . '/resolve', ['outcome' => 'amended', 'note' => 'Trying to amend scores.'])
            ->assertRedirect('/admin/ratings/' . $ratingId)->follow()->assertSee('Nothing to amend');
        $this->assertSame('disputed', $this->ratings->ratingValue($ratingId, 'dispute_status'));
    }

    public function testDisputeRemovedExcludesTheRatingFromSummaries(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, [
            'rent_payment' => 1, 'comment' => 'Malicious.', 'comment_status' => 'pending',
            'dispute_status' => 'disputed', 'dispute_reason' => 'Revenge rating after a deposit dispute.',
        ]);
        $this->assertSame(1, $this->summary($s['tenant']['profile_id'])['count']);

        $this->actingAs($this->admin)
            ->post('/admin/ratings/' . $ratingId . '/resolve', ['outcome' => 'removed', 'note' => 'Evidence shows a retaliatory rating.'])
            ->assertRedirect();

        $this->assertSame('removed', $this->ratings->ratingValue($ratingId, 'dispute_status'));
        $this->assertSame('removed', $this->ratings->ratingValue($ratingId, 'comment_status'));
        $this->assertSame(1, (int) $this->ratings->ratingValue($ratingId, 'rent_payment'), 'history is kept');
        $this->assertSame(0, $this->summary($s['tenant']['profile_id'])['count']);
        $this->actingAs($s['landlord_id'])->get('/landlord/ratings/' . $ratingId)->assertOk()->assertSee('Removed after dispute');
    }

    public function testResolutionNeedsAnOpenDisputeAValidOutcomeAndANote(): void
    {
        $s = $this->ratings->scenario('ended');
        $open = $this->ratings->rating($s, ['dispute_status' => 'disputed', 'dispute_reason' => 'Please review.']);
        $notDisputed = $this->ratings->rating($this->ratings->scenario('ended'));
        $this->actingAs($this->admin);
        $this->get('/admin/ratings');

        $this->post('/admin/ratings/' . $open . '/resolve', ['outcome' => 'upheld', 'note' => ''])->assertRedirect();
        $this->post('/admin/ratings/' . $open . '/resolve', ['outcome' => 'rewritten', 'note' => 'Change the scores.'])->assertRedirect();
        $this->assertSame('disputed', $this->ratings->ratingValue($open, 'dispute_status'));

        $this->post('/admin/ratings/' . $notDisputed . '/resolve', ['outcome' => 'removed', 'note' => 'No dispute here.'])
            ->assertRedirect()->follow()->assertSee('This rating has no open dispute.');
        $this->assertSame('none', $this->ratings->ratingValue($notDisputed, 'dispute_status'));
        $this->assertSame(0, $this->auditCount('rating.dispute_resolved'));
    }

    public function testThereIsNoRouteToEditScores(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, ['rent_payment' => 2]);
        $this->actingAs($this->admin);
        $this->assertContains($this->put('/admin/ratings/' . $ratingId, ['rent_payment' => 5])->status(), [404, 405]);
        $this->assertContains($this->post('/admin/ratings/' . $ratingId, ['rent_payment' => 5])->status(), [404, 405]);
        $this->actingAs($s['landlord_id']);
        $this->assertContains($this->put('/landlord/ratings/' . $ratingId, ['rent_payment' => 5])->status(), [404, 405]);
        $this->assertContains($this->delete('/landlord/ratings/' . $ratingId)->status(), [404, 405]);
        $this->assertSame(2, (int) $this->ratings->ratingValue($ratingId, 'rent_payment'));
    }
}
