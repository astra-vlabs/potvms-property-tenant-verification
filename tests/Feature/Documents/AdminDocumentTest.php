<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Core\AuthUser;
use App\Core\RequestContext;
use App\Repositories\UserRepository;
use App\Services\DocumentService;
use Tests\Support\FeatureTestCase;
use Tests\Support\RatingFactory;

/**
 * §5.11 Documents — platform admin read access for identity and certificate review
 * (GET /admin/documents/{id}, linked from other modules), and TC15 role boundaries for every
 * document route (intended role allowed; other roles 403 and audited; guests to /login).
 */
final class AdminDocumentTest extends FeatureTestCase
{
    use UsesTemporaryStorage;

    private const ROLE_KEYS = [
        'tenant', 'landlord', 'platform_admin',
        'institution.verifier', 'institution.officer', 'institution.supervisor', 'institution.auditor',
    ];

    private RatingFactory $builders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->builders = new RatingFactory($this->factory);
    }

    public function testAdminDownloadsAnyDocument(): void
    {
        $s = $this->builders->scenario('active');
        [$profileId, $tenantUserId] = [$s['tenant']['profile_id'], $s['tenant']['user_id']];
        $png = RatingFactory::png();
        $nationalId = $this->builders->document($this->storage(), 'tenant_profile', $profileId, 'national_id', $tenantUserId, $png, 'image/png');
        $lease = $this->builders->document($this->storage(), 'tenancy', $s['tenancy_id'], 'lease_agreement', $s['landlord_id']);
        $admin = $this->factory->user('platform_admin');

        $response = $this->actingAs($admin)->get('/admin/documents/' . $nationalId)->assertOk()
            ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('attachment; filename="national_id.png"', $response->response->header('Content-Disposition'));
        $this->assertSame(RatingFactory::png(), $response->body());
        $this->get('/admin/documents/' . $lease)->assertOk();

        $this->assertAudited('document.download', 'success', $nationalId);
        $this->assertAudited('document.download', 'success', $lease);
        $entry = $this->auditEntries('document.download')[0];
        $this->assertSame($admin, $entry['actor_user_id']);
        $this->assertStringNotContainsString($s['tenant']['national_id'], (string) $entry['context']);
    }

    public function testAdminListFiltersByOwnerType(): void
    {
        $s = $this->builders->scenario('active');
        $this->builders->document($this->storage(), 'tenant_profile', $s['tenant']['profile_id'], 'passport', $s['tenant']['user_id']);
        $this->builders->document($this->storage(), 'property', $s['property_id'], 'council_endorsement', $s['landlord_id']);
        $this->actingAs($this->factory->user('platform_admin'));

        $this->get('/admin/documents')->assertOk()->assertSee('passport.pdf')->assertSee('council_endorsement.pdf')
            ->assertSee($s['tenant']['tvms_reference']);
        $this->get('/admin/documents', ['owner_type' => 'property'])->assertOk()
            ->assertSee('council_endorsement.pdf')->assertDontSee('passport.pdf');
        $this->assertSame(2, $this->auditCount('document.list'));
    }

    public function testListForOwnerGivesOtherModulesOnlyWhatTheUserMaySee(): void
    {
        $s = $this->builders->scenario('active');
        $idCopy = $this->builders->document($this->storage(), 'tenant_profile', $s['tenant']['profile_id'], 'national_id', $s['tenant']['user_id']);
        $container = $this->container();
        $admin = AuthUser::fromRow((array) $container->get(UserRepository::class)->findAuthRow($this->factory->user('platform_admin')));
        $landlord = AuthUser::fromRow((array) $container->get(UserRepository::class)->findAuthRow($s['landlord_id']));
        $container->get(RequestContext::class)->setUser($admin);
        $service = $container->get(DocumentService::class);

        $forAdmin = $service->listForOwner($admin, 'tenant_profile', $s['tenant']['profile_id']);
        $this->assertSame([$idCopy], array_column($forAdmin, 'id'));
        $this->assertArrayNotHasKey('storage_path', $forAdmin[0]);
        $this->assertSame([], $service->listForOwner($landlord, 'tenant_profile', $s['tenant']['profile_id']));
        $this->assertAudited('document.list', 'success', $s['tenant']['profile_id']);
    }

    public function testMissingFileIsNotFoundAndAuditedAsFailed(): void
    {
        $tenant = $this->factory->tenant();
        $documentId = $this->builders->document($this->storage(), 'tenant_profile', $tenant['profile_id'], 'passport', $tenant['user_id']);
        $path = (string) $this->db->fetchValue('SELECT storage_path FROM documents WHERE id = ?', [$documentId]);
        $this->storage()->delete($path);

        $this->actingAs($this->factory->user('platform_admin'))->get('/admin/documents/' . $documentId)->assertNotFound();
        $this->assertAudited('document.download', 'failed', $documentId);
    }

    public function testAdminsCannotUpload(): void
    {
        $tenant = $this->factory->tenant();
        $admin = $this->factory->user('platform_admin');
        $file = $this->fakeFile('x.pdf');
        $this->actingAs($admin);
        $body = ['owner' => 'tenant_profile:' . $tenant['profile_id'], 'document_type' => 'passport'];
        $this->send('POST', '/tenant/documents', [], $body, true, ['file' => $file])->assertForbidden();
        $this->assertSame(0, $this->storedFileCount());
    }

    public function testRoleBoundariesForEveryDocumentRoute(): void
    {
        $s = $this->builders->scenario('active');
        $tenantDoc = $this->builders->document($this->storage(), 'tenant_profile', $s['tenant']['profile_id'], 'passport', $s['tenant']['user_id']);
        $landlordDoc = $this->builders->document($this->storage(), 'property', $s['property_id'], 'council_endorsement', $s['landlord_id']);
        $routes = [
            ['GET', '/tenant/documents', 'tenant'],
            ['POST', '/tenant/documents', 'tenant'],
            ['GET', '/tenant/documents/' . $tenantDoc, 'tenant'],
            ['GET', '/landlord/documents', 'landlord'],
            ['POST', '/landlord/documents', 'landlord'],
            ['GET', '/landlord/documents/' . $landlordDoc, 'landlord'],
            ['GET', '/admin/documents', 'platform_admin'],
            ['GET', '/admin/documents/' . $tenantDoc, 'platform_admin'],
        ];
        $users = [];
        foreach (self::ROLE_KEYS as $roleKey) {
            $users[$roleKey] = $this->factory->user($roleKey);
        }

        $denials = 0;
        foreach ($routes as [$method, $path, $allowed]) {
            foreach ($users as $roleKey => $userId) {
                if ($roleKey === $allowed) {
                    continue;
                }
                $this->actingAs($userId);
                $response = $method === 'GET' ? $this->get($path) : $this->post($path, []);
                $this->assertSame(403, $response->status(), "{$roleKey} reached {$method} {$path}");
                $denials++;
            }
            $this->asGuest();
            ($method === 'GET' ? $this->get($path) : $this->post($path, []))->assertRedirect('/login');
        }
        $this->assertSame($denials, $this->auditCount('security.access_denied'));

        // The intended owners reach their pages and files.
        $this->actingAs($s['tenant']['user_id']);
        $this->get('/tenant/documents')->assertOk();
        $this->get('/tenant/documents/' . $tenantDoc)->assertOk();
        $this->actingAs($s['landlord_id']);
        $this->get('/landlord/documents')->assertOk();
        $this->get('/landlord/documents/' . $landlordDoc)->assertOk();
        $this->actingAs($users['platform_admin']);
        $this->get('/admin/documents')->assertOk();
        $this->get('/admin/documents/' . $tenantDoc)->assertOk();
    }
}
