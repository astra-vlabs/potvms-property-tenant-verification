<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use App\Core\AuthUser;
use App\Core\RequestContext;
use App\Repositories\UserRepository;
use App\Services\Dashboards\LandlordDashboardService;
use App\Services\Dashboards\LandlordPropertyName;
use App\Services\Dashboards\TenantCertificatePageService;
use App\Services\Dashboards\TenantDashboardService;
use Tests\Support\CertificateFactory;
use Tests\Support\FeatureTestCase;
use Tests\Support\RatingFactory;
use Tests\Support\TenancyFactory;

/**
 * The landlord and tenant signature visuals (POTVMS.md §7; TC15) and the shared primitives their
 * pages adopted (docs/design-system.md §7, §8):
 *  - the landlord's unit matrix, "Every space in your portfolio": one square per lettable space,
 *    grouped by property, in the headline's occupancy terms (occupied + disputed = the spaces with
 *    a tenant living there), for the landlord's OWN institution only;
 *  - the tenant's certificate stage: the tenant's own valid certificate drawn as the PDF shows it,
 *    with its real QR code (the verify link as module geometry; the token itself never printed),
 *    and the certificate page answering honestly for expired and revoked certificates;
 *  - compact certificate records, the folded ratings list, the shared file picker and toolbar.
 */
final class LltnSignatureTest extends FeatureTestCase
{
    private TenancyFactory $tenancies;

    private CertificateFactory $certs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenancies = new TenancyFactory($this->factory);
        $this->certs = new CertificateFactory($this->factory);
    }

    public function testTheUnitMatrixPutsEverySpaceInOneStateInTheHeadlinesTerms(): void
    {
        // A single-occupancy home with a tenant living there.
        $l = $this->tenancies->landlord(['stand_number' => 'STAND 60 SINGLE']);
        $this->tenancies->tenancy($l['property_id'], $this->factory->tenant()['profile_id']);
        // A block of five active units (and one taken out of letting) in every state.
        $block = $this->factory->property($l['institution_id'], $l['landlord_id'], ['occupancy_type' => 'multi', 'stand_number' => 'STAND 61 BLOCK']);
        $flat1 = $this->tenancies->unit($block, $l['landlord_id'], 'Flat 1');
        $flat2 = $this->tenancies->unit($block, $l['landlord_id'], 'Flat 2', 'shared');
        $flat3 = $this->tenancies->unit($block, $l['landlord_id'], 'Flat 3');
        $flat4 = $this->tenancies->unit($block, $l['landlord_id'], 'Flat 4');
        $this->tenancies->unit($block, $l['landlord_id'], 'Flat 5');
        $retired = $this->tenancies->unit($block, $l['landlord_id'], 'Flat 6', 'single', 'inactive');
        // Disputed, and an invitation for the next tenant on top: still a disputed, lived-in space.
        $this->tenancies->tenancy($block, $this->factory->tenant()['profile_id'], ['unit_id' => $flat1, 'status' => 'disputed']);
        $this->tenancies->tenancy($block, null, ['unit_id' => $flat1, 'status' => 'awaiting_tenant_confirmation']);
        // Two sharers: one occupied space.
        $this->tenancies->tenancy($block, $this->factory->tenant()['profile_id'], ['unit_id' => $flat2]);
        $this->tenancies->tenancy($block, $this->factory->tenant()['profile_id'], ['unit_id' => $flat2]);
        // Confirmed but starting in ten days (and an invitation too): starts later, not occupied.
        $later = date('Y-m-d', strtotime('+10 days'));
        $this->tenancies->tenancy($block, $this->factory->tenant()['profile_id'], ['unit_id' => $flat3, 'start_date' => $later]);
        $this->tenancies->tenancy($block, null, ['unit_id' => $flat3, 'status' => 'awaiting_tenant_confirmation']);
        // Only an invitation waiting for the tenant.
        $this->tenancies->tenancy($block, null, ['unit_id' => $flat4, 'status' => 'awaiting_tenant_confirmation']);
        // A tenancy left on a retired unit fills no lettable space; a draft and an ended tenancy fill none either.
        $this->tenancies->tenancy($block, $this->factory->tenant()['profile_id'], ['unit_id' => $retired]);
        $this->tenancies->tenancy($block, null, ['unit_id' => $flat4, 'status' => 'draft']);

        // Another landlord's full portfolio never reaches ours.
        $other = $this->tenancies->landlord(['stand_number' => 'STAND 69 THEIRS']);
        $this->tenancies->tenancy($other['property_id'], $this->factory->tenant()['profile_id']);

        $data = $this->build($l['landlord_id']);
        $spaces = $data['spaces'];

        $this->assertSame(['STAND 61 BLOCK', 'STAND 60 SINGLE'], array_column($spaces['groups'], 'stand_number'));
        $this->assertSame([$block, $l['property_id']], array_column($spaces['groups'], 'property_id'));
        $this->assertSame(['occupied', 'disputed', 'upcoming', 'invited', 'vacant'], $spaces['groups'][0]['cells']);
        $this->assertSame(['occupied'], $spaces['groups'][1]['cells']);
        $this->assertSame(['occupied' => 2, 'disputed' => 1, 'upcoming' => 1, 'invited' => 1, 'vacant' => 1], $spaces['counts']);
        // The matrix and the headline are one definition: 3 of 6 spaces have a tenant living there.
        $this->assertSame($data['occupancy']['spaces'], $spaces['spaces']);
        $this->assertSame($data['occupancy']['occupied'], $spaces['counts']['occupied'] + $spaces['counts']['disputed']);
        $this->assertSame(3, $data['occupancy']['occupied']);

        $body = $this->actingAs($l['landlord_id'])->get('/landlord')->assertOk()
            ->assertSeeRaw('class="focus-media ws-ll-matrix"')
            ->assertSeeRaw('<figure class="chart chart--waffle"')
            ->assertSee('Every space in your portfolio')
            ->assertSee('Occupied, disputed')
            ->assertSee('Starts later')
            ->assertSee('Invitation open')
            ->assertSee(LandlordPropertyName::display('STAND 61 BLOCK') . ': 5 spaces.')
            // The headline's sentence names the empty spaces in the matrix's own states.
            ->assertSee('3 spaces across 1 property have no tenant living there yet: 1 with a confirmed tenant moving in later, '
                . '1 with an invitation open and 1 vacant.')
            ->assertSeeRaw('href="' . url('/landlord/properties/' . $block) . '"')
            ->assertDontSee('STAND 69 THEIRS')
            ->assertDontSee(LandlordPropertyName::display('STAND 69 THEIRS'))
            ->body();
        // One state, one colour: the matrix wears the tenancy pills' colours and a glyph per state.
        $this->assertStringContainsString('class="chart-unit st-critical"', $body);
        $this->assertStringContainsString('class="chart-unit is-hollow s-other"', $body);
        $this->assertAudited('landlord.dashboard', 'success', $l['institution_id']);
    }

    public function testAFullPortfolioSaysEverySpaceIsLivedIn(): void
    {
        $l = $this->tenancies->landlord();
        $this->tenancies->tenancy($l['property_id'], $this->factory->tenant()['profile_id']);
        // An invitation for the next tenant of a lived-in space leaves no space empty.
        $this->tenancies->tenancy($l['property_id'], null, ['status' => 'awaiting_tenant_confirmation']);

        $spaces = $this->build($l['landlord_id'])['spaces'];
        $this->assertSame(['occupied'], $spaces['groups'][0]['cells']);

        $this->actingAs($l['landlord_id'])->get('/landlord')->assertOk()
            ->assertSee('Every lettable space has a tenant living there.')
            ->assertDontSee('no tenant living there yet')
            // The invitation is still waiting: the primary action and the tile say so.
            ->assertSee('Review open invitations');
    }

    public function testTheMatrixCapsAPropertysSpacesAndPadsTheRestAsVacant(): void
    {
        $portfolio = [
            ['id' => 'a', 'stand_number' => 'STAND 1', 'spaces' => 2],
            ['id' => 'b', 'stand_number' => 'STAND 2', 'spaces' => 3],
            ['id' => 'c', 'stand_number' => 'STAND 3', 'spaces' => 0],
        ];
        $states = [
            // More spaces holding tenancies than the property has: the lived-in ones are kept first.
            'a' => [
                'u1' => ['current' => 0, 'disputed' => 0, 'upcoming' => 0, 'awaiting' => 1],
                'u2' => ['current' => 1, 'disputed' => 0, 'upcoming' => 0, 'awaiting' => 0],
                '' => ['current' => 1, 'disputed' => 0, 'upcoming' => 0, 'awaiting' => 0],
            ],
            'b' => ['u3' => ['current' => 0, 'disputed' => 0, 'upcoming' => 2, 'awaiting' => 0]],
        ];

        $matrix = LandlordDashboardService::spaceMatrix($portfolio, $states);

        $this->assertSame(['STAND 2', 'STAND 1'], array_column($matrix['groups'], 'stand_number'));
        $this->assertSame(['upcoming', 'vacant', 'vacant'], $matrix['groups'][0]['cells']);
        $this->assertSame(['occupied', 'occupied'], $matrix['groups'][1]['cells']);
        $this->assertSame(5, $matrix['spaces']);
        $this->assertSame(['occupied' => 2, 'disputed' => 0, 'upcoming' => 1, 'invited' => 0, 'vacant' => 2], $matrix['counts']);
    }

    public function testAPortfolioWithoutLettableSpacesShowsTheMatrixEmptyState(): void
    {
        $institutionId = $this->factory->institution('managing_agency');
        $landlordId = $this->factory->user('landlord', ['institution_id' => $institutionId]);
        $this->factory->property($institutionId, $landlordId, ['occupancy_type' => 'multi', 'stand_number' => 'STAND 62 NO UNITS']);

        $none = ['groups' => [], 'counts' => array_fill_keys(LandlordDashboardService::SPACE_STATES, 0), 'spaces' => 0];
        $this->assertSame($none, $this->build($landlordId)['spaces']);

        $body = $this->actingAs($landlordId)->get('/landlord')->assertOk()
            ->assertSee('No lettable spaces yet. Add units to your multi-occupancy properties.')
            ->body();
        $this->assertStringNotContainsString('chart-waffle-svg', $body);
    }

    public function testALargePortfolioGetsTheMatrixAsAFullWidthBand(): void
    {
        $l = $this->tenancies->landlord();
        for ($i = 1; $i <= 12; $i++) {
            $this->factory->property($l['institution_id'], $l['landlord_id']);
        }

        $body = $this->actingAs($l['landlord_id'])->get('/landlord')->assertOk()
            ->assertSeeRaw('class="span-12 ws-ll-matrix-band"')
            ->assertSeeRaw('id="ll-occupancy"')
            ->assertSee('13 spaces')
            ->body();
        $this->assertStringNotContainsString('class="focus-media ws-ll-matrix"', $body);
    }

    public function testTheTenantsHomeDrawsTheirOwnCertificateWithItsRealQrCode(): void
    {
        $s = $this->certs->scenario();
        $valid = $this->certs->certificate($s);
        $other = $this->certs->scenario();
        $theirs = $this->certs->certificate($other);

        $certificate = $this->buildTenant($s['tenant']['user_id'])['certificate'];
        $qr = TenantCertificatePageService::qr(url('/verify/' . $valid['token']));
        $this->assertSame($qr, $certificate['qr']);
        $this->assertArrayNotHasKey('token_encrypted', $certificate);
        $this->assertArrayNotHasKey('token', $certificate);

        $body = $this->actingAs($s['tenant']['user_id'])->get('/tenant')->assertOk()
            ->assertSeeRaw('class="focus-panel focus-panel-ink span-12 ws-tn-stage"')
            ->assertSeeRaw('<div class="cert-stage cert-stage-fluid">')
            ->assertSeeRaw('<p class="cert-phone-word">Valid</p>')
            ->assertSeeRaw('d="' . $qr['path'] . '"')
            ->assertSee('Your certificate is valid.')
            ->assertSee('It proves you live at 14 King George Road, Avondale, Harare.')
            ->assertSeeRaw('/tenant/certificates/' . $valid['id'] . '/download')
            ->assertDontSee($theirs['reference'])
            ->body();
        // The QR is geometry only: the verify token itself is never printed on the page.
        $this->assertStringNotContainsString($valid['token'], $body);
        $this->assertStringNotContainsString($theirs['token'], $body);
        $this->assertSame(1, preg_match_all('/class="(?:focus-panel|record-hero)[ "]/', $body), 'one focal block');
        // Beside a certificate the trust rail shows the tiers reached: a checked identity with no recorded
        // check date reads "Checked", never "Next step".
        $this->assertMatchesRegularExpression('#Identity checked</span>\s*<span class="rail-date">Checked</span>#', $body);
    }

    public function testACertificateAboutToExpireAsksForRenewalAndAWithheldAddressStaysOff(): void
    {
        $s = $this->certs->scenario();
        $this->certs->certificate($s, [
            'expires_at' => date('Y-m-d H:i:s', strtotime('+5 days')),
            'disclose_address' => 0,
        ]);

        $this->actingAs($s['tenant']['user_id'])->get('/tenant')->assertOk()
            ->assertSee('Your certificate expires in 5 days.')
            ->assertSee('Renew soon')
            ->assertSeeRaw('<a class="btn btn-primary" href="' . url('/tenant/certificates/new') . '">Request a new certificate')
            ->assertSee('Address withheld at holder’s request')
            ->assertDontSee('14 King George Road');
    }

    public function testTheCertificatePageAnswersHonestlyForAnExpiredCertificate(): void
    {
        $s = $this->certs->scenario();
        $expired = $this->certs->certificate($s, [
            'status' => 'expired',
            'issued_at' => date('Y-m-d H:i:s', strtotime('-100 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-10 days')),
        ]);

        $body = $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates/' . $expired['id'])->assertOk()
            ->assertSeeRaw('class="cert-scene is-expired"')
            ->assertSeeRaw('<p class="cert-phone-word">Expired</p>')
            ->assertSeeRaw('Expired on <span class="nowrap">' . format_date(date('Y-m-d', strtotime('-10 days'))) . '</span>.')
            ->assertSee('Consent codes can only be created while the certificate is valid.')
            ->body();
        $this->assertStringNotContainsString('cert-doc-qr-code', $body);
        $this->assertStringNotContainsString('role="meter"', $body);
        $this->assertAudited('certificate.view', 'success', $expired['id']);
    }

    public function testEarlierCertificatesAreCompactRecordsAndALongHistoryFolds(): void
    {
        $s = $this->certs->scenario();
        $this->certs->certificate($s);
        $older = [];
        for ($i = 1; $i <= 6; $i++) {
            $older[] = $this->certs->certificate($s, [
                'status' => 'expired',
                'issued_at' => date('Y-m-d H:i:s', strtotime('-' . (100 * $i + 90) . ' days')),
                'expires_at' => date('Y-m-d H:i:s', strtotime('-' . (100 * $i) . ' days')),
            ]);
        }

        $body = $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates')->assertOk()
            ->assertSeeRaw('class="record-hero is-valid ws-tn-cert-card"')
            ->assertSeeRaw('<details class="details-flush ws-tn-cert-older">')
            ->assertSee('Show 2 older certificates')
            ->body();
        $this->assertSame(4, substr_count($body, 'class="record-hero record-hero-compact is-expired"'));
        // Each record carries the drawing of its state: the valid one and the four earlier ones.
        $this->assertSame(5, substr_count($body, '<div class="record-media"><svg class="il il-spot'));
        // Newest first: the two oldest are the folded ones.
        $fold = (int) strpos($body, 'ws-tn-cert-older');
        $this->assertLessThan($fold, strpos($body, $older[3]['reference']));
        $this->assertGreaterThan($fold, strpos($body, $older[4]['reference']));
        $this->assertGreaterThan($fold, strpos($body, $older[5]['reference']));
    }

    public function testRatingsGivenFoldAfterTheNewestEight(): void
    {
        $ratings = new RatingFactory($this->factory);
        $s = $ratings->scenario('ended');
        $references = [];
        for ($i = 0; $i < 9; $i++) {
            $property = $this->factory->property($s['institution_id'], $s['landlord_id']);
            $tenant = $this->factory->tenant('tenancy_confirmed');
            $tenancy = $ratings->tenancy($property, $tenant['profile_id'], 'ended');
            $ratings->rating(
                ['tenancy_id' => $tenancy, 'institution_id' => $s['institution_id'], 'landlord_id' => $s['landlord_id']],
                ['created_at' => date('Y-m-d H:i:s', strtotime('-' . ($i + 1) . ' days'))],
                $tenant['profile_id'],
            );
            $references[] = (string) $this->tenancies->row($tenancy)['reference'];
        }

        $body = $this->actingAs($s['landlord_id'])->get('/landlord/ratings')->assertOk()
            ->assertSee('Show 1 older rating')
            ->assertSeeRaw('<details class="details-flush ws-rate-fold">')
            ->body();
        $fold = (int) strrpos($body, '<details class="details-flush ws-rate-fold">');
        $this->assertLessThan($fold, strpos($body, $references[7]));
        $this->assertGreaterThan($fold, strpos($body, $references[8]));
    }

    public function testUploadFormsUseTheSharedFilePickerAndListsTheSharedToolbar(): void
    {
        $l = $this->tenancies->landlord();
        $this->tenancies->tenancy($l['property_id'], $this->factory->tenant()['profile_id']);
        $this->actingAs($l['landlord_id']);
        foreach (['/landlord/properties', '/landlord/tenancies'] as $path) {
            $body = $this->get($path)->assertOk()
                ->assertSeeRaw('<div class="toolbar">')
                ->assertSeeRaw('class="toolbar-search" role="search"')
                ->body();
            $this->assertStringNotContainsString('ws-ll-toolbar', $body);
        }
        $this->get('/landlord/documents')->assertOk()
            ->assertSeeRaw('<label class="file-drop" for="file">')
            ->assertSeeRaw('<span class="file-drop-name" hidden></span>')
            ->assertDontSee('ws-doc-drop');

        $tenant = $this->factory->tenant('pending');
        $this->asGuest()->actingAs($tenant['user_id'])->get('/tenant/documents')->assertOk()
            ->assertSeeRaw('<label class="file-drop" for="file">');
    }

    /**
     * @return array<string, mixed>
     */
    private function build(string $userId): array
    {
        $user = AuthUser::fromRow((array) $this->container()->get(UserRepository::class)->findAuthRow($userId));
        $container = $this->container();
        $container->get(RequestContext::class)->setUser($user);

        return $container->get(LandlordDashboardService::class)->build($user);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTenant(string $userId): array
    {
        $user = AuthUser::fromRow((array) $this->container()->get(UserRepository::class)->findAuthRow($userId));
        $container = $this->container();
        $container->get(RequestContext::class)->setUser($user);

        return $container->get(TenantDashboardService::class)->build($user);
    }
}
