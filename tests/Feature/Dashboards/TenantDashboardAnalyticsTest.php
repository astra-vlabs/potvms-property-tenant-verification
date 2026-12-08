<?php

declare(strict_types=1);

namespace Tests\Feature\Dashboards;

use App\Core\AuthUser;
use App\Core\RequestContext;
use App\Repositories\UserRepository;
use App\Services\Dashboards\TenantDashboardService;
use Tests\Support\CertificateFactory;
use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;
use Tests\Support\ZrpFactory;

/**
 * The tenant's home and certificate pages (POTVMS.md §5.4, §5.6, §5.9, §7; TC15). The focal
 * point is the tenant's OWN proof of residence: the valid certificate drawn as the PDF shows it
 * (the certificate stage, with its real QR code) and its validity left, or else the path to one
 * with the tenant's real stage (identity → tenancy → certificate). Then where the tenant has lived (past, current, upcoming), invitations,
 * notices that have been SENT (scheduled ones do not exist for the tenant yet) and the trust
 * tier. Nothing from another tenant's record is ever read or shown.
 */
final class TenantDashboardAnalyticsTest extends FeatureTestCase
{
    private CertificateFactory $certs;

    private TenancyFactory $tenancies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->certs = new CertificateFactory($this->factory);
        $this->tenancies = new TenancyFactory($this->factory);
    }

    public function testTheValidCertificateIsTheFocalRecordWithItsValidityLeft(): void
    {
        $s = $this->certs->scenario();
        $valid = $this->certs->certificate($s);
        $revoked = $this->certs->certificate($s, ['status' => 'revoked']);
        // Someone else's valid certificate never appears.
        $other = $this->certs->scenario();
        $theirs = $this->certs->certificate($other);

        $data = $this->build($s['tenant']['user_id']);
        $this->assertSame($valid['id'], $data['certificate']['id']);
        $this->assertSame(90, $data['certificate']['days_total']);
        $this->assertSame(88, $data['certificate']['days_left']);
        $this->assertFalse($data['certificate']['renew_soon']);
        $this->assertSame(['valid' => 1, 'expired' => 0, 'revoked' => 1], $data['certificateCounts']);
        $this->assertNull($data['journey']);

        $this->actingAs($s['tenant']['user_id'])->get('/tenant')->assertOk()
            ->assertSeeRaw('class="focus-panel focus-panel-ink span-12 ws-tn-stage"')
            ->assertSeeRaw('class="cert-scene is-valid"')
            ->assertSee($valid['reference'])
            ->assertSee('14 King George Road, Avondale')
            ->assertSeeRaw('<span class="chart-meter-value">88 days</span>')
            ->assertSee('of 90, until')
            ->assertSeeRaw('role="meter"')
            ->assertSeeRaw('/tenant/certificates/' . $valid['id'] . '/download')
            ->assertDontSee($revoked['reference'])
            ->assertDontSee($theirs['reference']);
        $this->assertAudited('tenancy.dashboard', 'success', $s['tenant']['profile_id']);
    }

    public function testAPendingTenantIsAskedToUploadTheirIdAndSeesTheWaitingInvitation(): void
    {
        $l = $this->tenancies->landlord(['stand_number' => 'STAND 50 INVITE']);
        $tenant = $this->factory->tenant('pending');
        $this->tenancies->tenancy($l['property_id'], $tenant['profile_id'], ['status' => 'awaiting_tenant_confirmation']);

        $data = $this->build($tenant['user_id']);
        $this->assertNull($data['certificate']);
        $this->assertSame('upload_id', $data['journey']['stage']);
        $this->assertSame(['identity' => 'current', 'tenancy' => 'todo', 'certificate' => 'todo'], $data['journey']['steps']);

        $this->actingAs($tenant['user_id'])->get('/tenant')->assertOk()
            ->assertSeeRaw('class="focus-panel')
            ->assertSee('Start by uploading your ID.')
            ->assertSee('is waiting for you to confirm your tenancy at Stand 50, Invite')
            ->assertSee('Invitation waiting for you')
            ->assertSee('Your identity must be checked by an administrator before you can confirm a tenancy');
    }

    public function testTheJourneyFollowsTheTenantsRealStage(): void
    {
        // Identity checked, an invitation to confirm.
        $l = $this->tenancies->landlord();
        $checked = $this->factory->tenant('identity_checked');
        $this->tenancies->tenancy($l['property_id'], $checked['profile_id'], ['status' => 'awaiting_tenant_confirmation']);
        $name = (string) $this->db->fetchValue('SELECT name FROM institutions WHERE id = ?', [$l['institution_id']]);
        $this->actingAs($checked['user_id'])->get('/tenant')->assertOk()
            ->assertSee($name . ' has recorded you as its tenant.')
            ->assertSeeRaw('/tenant/tenancies/');

        // Confirmed tenancy on an endorsed property, no certificate: request one.
        $s = $this->certs->scenario();
        $this->asGuest()->actingAs($s['tenant']['user_id'])->get('/tenant')->assertOk()
            ->assertSee('You can request your certificate.')
            ->assertSeeRaw('href="' . url('/tenant/certificates/new') . '"');

        // With an open request: nothing to do but wait.
        $this->certs->request($s);
        $this->asGuest()->actingAs($s['tenant']['user_id'])->get('/tenant')->assertOk()
            ->assertSee('Your certificate request is being reviewed.');

        // A home not yet endorsed by the council.
        $pending = $this->certs->scenario('tenancy_confirmed', ['endorsement_status' => 'pending']);
        $this->assertSame('await_endorsement', $this->build($pending['tenant']['user_id'])['journey']['stage']);
    }

    public function testWhereYouHaveLivedShowsOnlyTheTenantsOwnPastCurrentAndUpcomingHomes(): void
    {
        $l = $this->tenancies->landlord(['stand_number' => 'STAND 60 PAST']);
        $now = $this->factory->property($l['institution_id'], $l['landlord_id'], ['stand_number' => 'STAND 61 NOW']);
        $next = $this->factory->property($l['institution_id'], $l['landlord_id'], ['stand_number' => 'STAND 62 NEXT']);
        $tenant = $this->factory->tenant('tenancy_confirmed');
        $this->tenancies->tenancy($l['property_id'], $tenant['profile_id'], [
            'status' => 'ended',
            'start_date' => '2022-01-01',
            'end_date' => '2022-12-31',
            'moved_out_on' => '2022-12-31',
        ]);
        $this->tenancies->tenancy($now, $tenant['profile_id'], ['start_date' => '2023-01-01']);
        $this->tenancies->tenancy($next, $tenant['profile_id'], ['start_date' => date('Y-m-d', strtotime('+20 days'))]);
        // Not places lived: a declined invitation, and another tenant's home.
        $this->tenancies->tenancy($l['property_id'], $tenant['profile_id'], ['status' => 'rejected', 'start_date' => '2021-01-01']);
        $stranger = $this->factory->property($l['institution_id'], $l['landlord_id'], ['stand_number' => 'STAND 63 STRANGER']);
        $this->tenancies->tenancy($stranger, $this->factory->tenant()['profile_id']);

        $data = $this->build($tenant['user_id']);
        $this->assertSame(['STAND 60 PAST', 'STAND 61 NOW', 'STAND 62 NEXT'], array_column($data['places'], 'stand_number'));
        $this->assertSame(['past', 'current', 'upcoming'], array_column($data['places'], 'state'));
        $this->assertSame('2022-12-31', $data['places'][0]['until']);
        $this->assertSame(1, $data['pastCount']);

        $this->actingAs($tenant['user_id'])->get('/tenant')->assertOk()
            ->assertSeeRaw('class="timeline-rail ws-tn-rail"')
            ->assertSeeRaw('<span><strong>1</strong> past</span>')
            ->assertSee('Jan 2022 – Dec 2022')
            ->assertSee('Stand 61, Now')
            ->assertDontSee('Stand 63, Stranger')
            ->assertDontSee('STAND 63 STRANGER');
    }

    public function testOnlyNoticesThatHaveBeenSentReachTheTenant(): void
    {
        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $tenant = $this->factory->tenant('tenancy_confirmed');
        $request = $zrp->approvedRequest($team['officer_id'], $team['supervisor_id']);
        $spec = ['profile_id' => $tenant['profile_id'], 'status' => 'approved'];
        $sentSubject = $zrp->subject($request, $team['officer_id'], $spec + ['national_id' => $tenant['national_id']]);
        $laterSubject = $zrp->subject($request, $team['officer_id'], $spec + ['national_id' => '11-111111 A 11']);
        $zrp->notice($request, $sentSubject, $tenant['profile_id'], ['status' => 'sent', 'sent_at' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
        $zrp->notice($request, $laterSubject, $tenant['profile_id']);

        $notices = $this->build($tenant['user_id'])['notices'];
        $this->assertSame(1, $notices['sent']);
        $this->assertSame(1, $notices['unread']);
        $this->assertFalse($notices['latest']['read']);

        $this->actingAs($tenant['user_id'])->get('/tenant')->assertOk()
            ->assertSee('viewed information from your record')
            ->assertSee('Read the notice')
            ->assertSeeRaw('<span><strong>1</strong> notice</span>');

        $quiet = $this->factory->tenant('tenancy_confirmed');
        $this->asGuest()->actingAs($quiet['user_id'])->get('/tenant')->assertOk()
            ->assertSee('No invitations to confirm.');
    }

    public function testCertificatePagesDrawRecordCardsAndTheQrOnlyWhileValid(): void
    {
        $s = $this->certs->scenario();
        $valid = $this->certs->certificate($s);
        $revoked = $this->certs->certificate($s, ['status' => 'revoked']);

        $this->actingAs($s['tenant']['user_id'])->get('/tenant/certificates')->assertOk()
            // The valid certificate leads as the page's record; the revoked one is an earlier compact record.
            ->assertSeeRaw('class="record-hero is-valid ws-tn-cert-card"')
            ->assertSeeRaw('class="record-hero record-hero-compact is-revoked"')
            ->assertSee($revoked['reference'])
            ->assertSeeRaw('<span><strong>1</strong> revoked</span>');

        $this->get('/tenant/certificates/' . $valid['id'])->assertOk()
            ->assertSeeRaw('class="cert-scene is-valid"')
            ->assertSeeRaw('<path class="cert-doc-qr-code" d="M')
            ->assertSeeRaw('<span class="chart-meter-value">88 days</span>')
            ->assertSee('of 90, until');
        // Revoked: the paper is drawn intact, the phone answers Revoked, and no QR code is drawn.
        $body = $this->get('/tenant/certificates/' . $revoked['id'])->assertOk()
            ->assertSeeRaw('class="cert-scene is-revoked"')
            ->assertSeeRaw('<p class="cert-phone-word">Revoked</p>')
            ->assertSee('Request a new certificate')
            ->body();
        $this->assertStringNotContainsString('cert-doc-qr-code', $body);
        $this->assertSame(2, $this->auditCount('certificate.view'));

        // Another tenant cannot open either page.
        $other = $this->factory->tenant('tenancy_confirmed');
        $this->asGuest()->actingAs($other['user_id'])->get('/tenant/certificates/' . $valid['id'])->assertForbidden();
    }

    /**
     * The dashboard data as the service builds it for this tenant.
     *
     * @return array<string, mixed>
     */
    private function build(string $userId): array
    {
        $user = AuthUser::fromRow((array) $this->container()->get(UserRepository::class)->findAuthRow($userId));
        $container = $this->container();
        $container->get(RequestContext::class)->setUser($user);

        return $container->get(TenantDashboardService::class)->build($user);
    }
}
