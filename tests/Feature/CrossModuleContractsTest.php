<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Hasher;
use App\Core\RequestContext;
use App\Core\Uuid;
use App\Services\CertificateService;
use App\Services\RatingService;
use App\Services\TenancyService;
use App\Services\TenantProfileService;
use Tests\Support\FeatureTestCase;

/**
 * The four service methods other modules depend on. Their owners may extend the classes,
 * but these behaviours must not change.
 */
final class CrossModuleContractsTest extends FeatureTestCase
{
    private function service(string $class): object
    {
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('contract-test');

        return $container->get($class);
    }

    public function testLinkInvitesForNewTenantAttachesUnclaimedInvitations(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $nationalId = '11-222333 C 44';
        $hash = $this->factory->hasher()->lookup($nationalId, Hasher::KIND_NATIONAL_ID);
        $inviteId = $this->factory->tenancy($s['property_id'], $s['tenant']['profile_id'], [
            'status' => 'awaiting_tenant_confirmation',
            'tenant_profile_id' => null,
            'invited_national_id_hash' => $hash,
            'invited_national_id_encrypted' => $this->factory->crypto()->encrypt(Hasher::normalise($nationalId, Hasher::KIND_NATIONAL_ID)),
        ]);
        $newTenant = $this->factory->tenant('pending', [], $nationalId);

        $linked = $this->service(TenancyService::class)->linkInvitesForNewTenant($newTenant['profile_id'], $hash);

        $this->assertSame(1, $linked);
        $this->assertSame($newTenant['profile_id'], $this->db->fetchValue('SELECT tenant_profile_id FROM tenancies WHERE id = ?', [$inviteId]));
        $this->assertAudited('tenancy.invite_linked', 'success', $inviteId);
        $this->assertSame(0, $this->service(TenancyService::class)->linkInvitesForNewTenant($newTenant['profile_id'], $hash));
    }

    public function testMarkTenancyConfirmedRaisesOnlyIdentityCheckedProfiles(): void
    {
        $checked = $this->factory->tenant('identity_checked');
        $pending = $this->factory->tenant('pending');
        $biometric = $this->factory->tenant('biometric_verified');
        $service = $this->service(TenantProfileService::class);
        foreach ([$checked, $pending, $biometric] as $t) {
            $service->markTenancyConfirmed($t['profile_id']);
        }
        $tier = fn (array $t) => $this->db->fetchValue('SELECT trust_tier FROM tenant_profiles WHERE id = ?', [$t['profile_id']]);
        $this->assertSame('tenancy_confirmed', $tier($checked));
        $this->assertSame('pending', $tier($pending));
        $this->assertSame('biometric_verified', $tier($biometric));
        $this->assertSame(1, $this->auditCount('tenant.trust_tier_changed'));
    }

    public function testRevokeForTenancyRevokesOnlyValidCertificatesOfThatTenancy(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $other = $this->factory->activeTenancyScenario();
        $valid = $this->certificate($s['tenancy_id'], $s['tenant']['profile_id'], 'valid');
        $expired = $this->certificate($s['tenancy_id'], $s['tenant']['profile_id'], 'expired');
        $otherValid = $this->certificate($other['tenancy_id'], $other['tenant']['profile_id'], 'valid');

        $count = $this->service(CertificateService::class)->revokeForTenancy($s['tenancy_id'], 'Tenancy ended');

        $this->assertSame(1, $count);
        $status = fn (string $id) => $this->db->fetchValue('SELECT status FROM certificates WHERE id = ?', [$id]);
        $this->assertSame('revoked', $status($valid));
        $this->assertSame('expired', $status($expired));
        $this->assertSame('valid', $status($otherValid));
        $this->assertAudited('certificate.revoke', 'success', $valid);
    }

    public function testRatingSummaryExcludesRemovedAndOldAndSeparatesDisputed(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $profile = $s['tenant']['profile_id'];
        $this->rating($s, 5, 'none', 'now');
        $this->rating($this->secondTenancy($s), 1, 'disputed', 'now');
        $this->rating($this->secondTenancy($s), 1, 'removed', 'now');
        $this->rating($this->secondTenancy($s), 1, 'none', '-30 months');

        $summary = $this->service(RatingService::class)->summaryForTenant($profile);

        $this->assertSame(2, $summary['count']);
        $this->assertSame(1, $summary['disputed']);
        $this->assertSame(5.0, $summary['avg_rent_payment']);
    }

    /**
     * @param array{landlord_id: string, institution_id: string, property_id: string, tenant: array{profile_id: string}, tenancy_id: string} $s
     * @return array{landlord_id: string, institution_id: string, property_id: string, tenant: array{profile_id: string}, tenancy_id: string}
     */
    private function secondTenancy(array $s): array
    {
        $institution = $this->factory->institution();
        $landlord = $this->factory->user('landlord', ['institution_id' => $institution]);
        $property = $this->factory->property($institution, $landlord);
        $s['institution_id'] = $institution;
        $s['landlord_id'] = $landlord;
        $s['tenancy_id'] = $this->factory->tenancy($property, $s['tenant']['profile_id'], ['status' => 'ended']);

        return $s;
    }

    /**
     * @param array{landlord_id: string, institution_id: string, tenant: array{profile_id: string}, tenancy_id: string} $s
     */
    private function rating(array $s, int $score, string $dispute, string $when): void
    {
        $this->db->insert('ratings', [
            'id' => Uuid::v4(),
            'tenancy_id' => $s['tenancy_id'],
            'landlord_institution_id' => $s['institution_id'],
            'tenant_profile_id' => $s['tenant']['profile_id'],
            'rated_by' => $s['landlord_id'],
            'rent_payment' => $score,
            'property_care' => $score,
            'lease_compliance' => $score,
            'dispute_status' => $dispute,
            'created_at' => date('Y-m-d H:i:s', (int) strtotime($when)),
        ]);
    }

    private function certificate(string $tenancyId, string $profileId, string $status): string
    {
        $admin = $this->factory->user('platform_admin');
        $requestId = Uuid::v4();
        $this->db->insert('verification_requests', [
            'id' => $requestId,
            'reference' => 'VR-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4),
            'tenancy_id' => $tenancyId,
            'tenant_profile_id' => $profileId,
            'requested_by' => $admin,
            'status' => 'approved',
        ]);
        $id = Uuid::v4();
        $token = Hasher::randomToken();
        $this->db->insert('certificates', [
            'id' => $id,
            'reference' => 'POR-2026-' . Hasher::randomCode(6),
            'verification_request_id' => $requestId,
            'tenancy_id' => $tenancyId,
            'tenant_profile_id' => $profileId,
            'token_encrypted' => $this->factory->crypto()->encrypt($token),
            'token_hash' => $this->factory->hasher()->lookup($token, Hasher::KIND_TOKEN),
            'issued_by' => $admin,
            'issued_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('+89 days')),
            'status' => $status,
        ]);

        return $id;
    }
}
