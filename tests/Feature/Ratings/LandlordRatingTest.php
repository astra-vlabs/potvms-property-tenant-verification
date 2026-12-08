<?php

declare(strict_types=1);

namespace Tests\Feature\Ratings;

use Tests\Support\FeatureTestCase;
use Tests\Support\RatingFactory;

/**
 * §5.10 Tenant conduct ratings — landlord side; §12.3 "Malicious bad rating" (tenancy-linked
 * ratings only); TC15 record-level access (another institution's tenancy → 403, audited).
 */
final class LandlordRatingTest extends FeatureTestCase
{
    private RatingFactory $ratings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ratings = new RatingFactory($this->factory);
    }

    /**
     * @return array<string, int|string>
     */
    private function scores(int $rent = 4, int $care = 4, int $lease = 5, ?string $comment = null): array
    {
        return array_filter([
            'rent_payment' => $rent,
            'property_care' => $care,
            'lease_compliance' => $lease,
            'comment' => $comment,
        ], static fn ($v) => $v !== null);
    }

    private function ratingCount(string $tenancyId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM ratings WHERE tenancy_id = ?', [$tenancyId]);
    }

    private function reference(string $tenancyId): string
    {
        return (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$tenancyId]);
    }

    public function testIndexListsRateableTenanciesAndRatingsGiven(): void
    {
        $s = $this->ratings->scenario('ended');
        $active = $this->ratings->tenancy($s['property_id'], $this->factory->tenant()['profile_id'], 'active');
        $awaiting = $this->ratings->tenancy($s['property_id'], $this->factory->tenant()['profile_id'], 'awaiting_tenant_confirmation', false);
        $rated = $this->ratings->tenancy($s['property_id'], $this->factory->tenant()['profile_id'], 'terminated');
        $profileOfRated = (string) $this->db->fetchValue('SELECT tenant_profile_id FROM tenancies WHERE id = ?', [$rated]);
        $this->ratings->rating(['tenancy_id' => $rated] + $s, [], $profileOfRated);

        $response = $this->actingAs($s['landlord_id'])->get('/landlord/ratings')->assertOk()
            ->assertSee('Tenancies you can rate')
            ->assertSee($this->reference($s['tenancy_id']))
            ->assertSee($this->reference($active))
            ->assertDontSee($this->reference($awaiting));
        $this->assertStringContainsString('/landlord/ratings/tenancies/' . $s['tenancy_id'], $response->body());
        $this->assertStringNotContainsString('/landlord/ratings/tenancies/' . $rated, $response->body());
        $response->assertSee('Ratings given by your institution')->assertSee($this->reference($rated));
        $this->assertAudited('rating.list', 'success', $s['institution_id']);
    }

    public function testRatingFormShowsTheTenancyAndIsAudited(): void
    {
        $s = $this->ratings->scenario('ended');
        $this->actingAs($s['landlord_id'])->get('/landlord/ratings/tenancies/' . $s['tenancy_id'])->assertOk()
            ->assertSee($this->reference($s['tenancy_id']))
            ->assertSee($s['tenant']['tvms_reference'])
            ->assertSee('Rent payment')
            ->assertSeeRaw('name="_token"');
        $this->assertAudited('rating.tenancy_lookup', 'success', $s['tenancy_id']);
    }

    public function testLandlordRatesAnEndedTenancyWithScoresOnly(): void
    {
        $s = $this->ratings->scenario('ended');
        $this->actingAs($s['landlord_id']);

        $response = $this->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $this->scores(3, 4, 5))->assertRedirect();

        $row = $this->db->fetchOne('SELECT * FROM ratings WHERE tenancy_id = ?', [$s['tenancy_id']]);
        $this->assertNotNull($row);
        $this->assertSame('/landlord/ratings/' . $row['id'], $response->redirectPath());
        $this->assertSame([3, 4, 5], [(int) $row['rent_payment'], (int) $row['property_care'], (int) $row['lease_compliance']]);
        $this->assertSame('none', $row['comment_status']);
        $this->assertSame($s['institution_id'], $row['landlord_institution_id']);
        $this->assertSame($s['tenant']['profile_id'], $row['tenant_profile_id']);
        $this->assertSame($s['landlord_id'], $row['rated_by']);
        $this->assertAudited('rating.create', 'success', (string) $row['id']);

        $response->follow()->assertOk()->assertSee('Rating recorded for tenancy ' . $this->reference($s['tenancy_id']))
            ->assertSee('Recorded')->assertSee('No comment');
    }

    public function testActiveAndTerminatedConfirmedTenanciesCanBeRated(): void
    {
        foreach (['active', 'terminated'] as $status) {
            $s = $this->ratings->scenario($status);
            $this->actingAs($s['landlord_id'])->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $this->scores())->assertRedirect();
            $this->assertSame(1, $this->ratingCount($s['tenancy_id']), $status);
        }
    }

    public function testCommentIsHeldForModeration(): void
    {
        $s = $this->ratings->scenario('ended');
        $this->actingAs($s['landlord_id'])
            ->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $this->scores(comment: '  Paid rent late   twice. '))
            ->follow()->assertOk()->assertSee('Pending moderation')->assertSee('Your comment is awaiting moderation');

        $row = $this->db->fetchOne('SELECT comment, comment_status FROM ratings WHERE tenancy_id = ?', [$s['tenancy_id']]);
        $this->assertSame('Paid rent late twice.', $row['comment']);
        $this->assertSame('pending', $row['comment_status']);
    }

    public function testUnconfirmedTenancyCannotBeRated(): void
    {
        $s = $this->ratings->scenario('awaiting_tenant_confirmation', false);
        $this->actingAs($s['landlord_id']);
        $this->get('/landlord/ratings');
        $this->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $this->scores())
            ->assertRedirect('/landlord/ratings')
            ->follow()->assertSee('Only a tenancy the tenant has confirmed can be rated.');
        $this->assertSame(0, $this->ratingCount($s['tenancy_id']));
        $this->assertAudited('rating.create', 'failed', $s['tenancy_id']);
        $this->assertStringContainsString('not_confirmed', (string) $this->auditEntries('rating.create')[0]['context']);
    }

    public function testOnlyActiveEndedOrTerminatedTenanciesCanBeRated(): void
    {
        $cases = ['draft' => false, 'rejected' => false, 'disputed' => true, 'awaiting_tenant_confirmation' => false];
        foreach ($cases as $status => $confirmed) {
            $s = $this->ratings->scenario($status, $confirmed);
            $this->actingAs($s['landlord_id']);
            $this->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $this->scores())->assertRedirect();
            $this->assertSame(0, $this->ratingCount($s['tenancy_id']), "{$status} tenancy was rated");
            $this->get('/landlord/ratings/tenancies/' . $s['tenancy_id'])->assertRedirect();
        }
        $this->assertSame(count($cases), $this->auditCount('rating.create'));
    }

    public function testATenancyCanBeRatedOnlyOnce(): void
    {
        $s = $this->ratings->scenario('ended');
        $this->actingAs($s['landlord_id']);
        $this->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $this->scores(5, 5, 5))->assertRedirect();
        $this->get('/landlord/ratings');

        $this->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $this->scores(1, 1, 1))
            ->assertRedirect('/landlord/ratings')
            ->follow()->assertSee('Your institution has already rated this tenancy.');
        $this->assertSame(1, $this->ratingCount($s['tenancy_id']));
        $this->assertSame(5, (int) $this->db->fetchValue('SELECT rent_payment FROM ratings WHERE tenancy_id = ?', [$s['tenancy_id']]));
        $this->get('/landlord/ratings/tenancies/' . $s['tenancy_id'])->assertRedirect();
    }

    public function testScoresMustBeWholeNumbersFromOneToFive(): void
    {
        $s = $this->ratings->scenario('ended');
        $this->actingAs($s['landlord_id']);
        $invalid = [
            ['rent_payment' => 0, 'property_care' => 3, 'lease_compliance' => 3],
            ['rent_payment' => 3, 'property_care' => 6, 'lease_compliance' => 3],
            ['rent_payment' => 3, 'property_care' => 3, 'lease_compliance' => 'abc'],
            ['rent_payment' => 3, 'property_care' => 3],
            ['rent_payment' => '2.5', 'property_care' => 3, 'lease_compliance' => 3],
        ];
        foreach ($invalid as $input) {
            $this->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $input)->assertRedirect();
        }
        $this->assertSame(0, $this->ratingCount($s['tenancy_id']));
    }

    public function testCommentIsShortAndFreeOfContactDetails(): void
    {
        $s = $this->ratings->scenario('ended');
        $this->actingAs($s['landlord_id']);
        $rejected = [
            str_repeat('a', 281),
            'See https://example.com for details',
            'Email me at someone@example.com',
            'Call 0772 123 456 for a reference',
        ];
        foreach ($rejected as $comment) {
            $this->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $this->scores(comment: $comment))->assertRedirect();
            $this->assertSame(0, $this->ratingCount($s['tenancy_id']), $comment);
        }

        $this->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $this->scores(comment: 'Lease 2024 - 2025 kept well.'))->assertRedirect();
        $this->assertSame(1, $this->ratingCount($s['tenancy_id']));
    }

    public function testAnotherInstitutionsTenancyIsForbiddenAndAudited(): void
    {
        $s = $this->ratings->scenario('ended');
        $intruder = $this->factory->user('landlord');
        $this->actingAs($intruder);

        $this->get('/landlord/ratings/tenancies/' . $s['tenancy_id'])->assertForbidden();
        $this->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $this->scores(1, 1, 1))->assertForbidden();

        $this->assertSame(0, $this->ratingCount($s['tenancy_id']));
        $this->assertSame(2, $this->auditCount('security.access_denied'));
        $this->get('/landlord/ratings')->assertOk()->assertDontSee($this->reference($s['tenancy_id']));
    }

    public function testNewManagerCannotRateATenancyAnotherInstitutionHad(): void
    {
        $s = $this->ratings->scenario('ended');
        $newManager = $this->factory->institution('managing_agency');
        $newLandlord = $this->factory->user('landlord', ['institution_id' => $newManager]);
        $this->db->run('UPDATE properties SET managed_by_institution_id = ? WHERE id = ?', [$newManager, $s['property_id']]);

        $this->actingAs($newLandlord)->post('/landlord/ratings/tenancies/' . $s['tenancy_id'], $this->scores(1, 1, 1))->assertForbidden();
        $this->assertSame(0, $this->ratingCount($s['tenancy_id']));
    }

    public function testShowIsLimitedToTheRatingInstitution(): void
    {
        $s = $this->ratings->scenario('ended');
        $ratingId = $this->ratings->rating($s, ['comment' => 'Kept the garden tidy.', 'comment_status' => 'pending', 'tenant_reply' => 'Thank you.']);
        $colleague = $this->factory->user('landlord', ['institution_id' => $s['institution_id']]);

        $this->actingAs($colleague)->get('/landlord/ratings/' . $ratingId)->assertOk()
            ->assertSee($this->reference($s['tenancy_id']))->assertSee('Kept the garden tidy.')->assertSee('Thank you.');
        $this->assertAudited('rating.view', 'success', $ratingId);

        $this->actingAs($this->factory->user('landlord'))->get('/landlord/ratings/' . $ratingId)->assertForbidden();
        $this->assertAudited('security.access_denied', 'denied');
    }

    public function testUnknownRecordsAreNotFound(): void
    {
        $this->actingAs($this->factory->user('landlord'));
        $this->get('/landlord/ratings/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->get('/landlord/ratings/tenancies/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->post('/landlord/ratings/tenancies/not-a-uuid', $this->scores())->assertNotFound();
    }
}
