<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\network;

use App\Core\Container;
use App\Core\Crypto;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\Network\AttestationNetworkService;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\IntegrityFactory;

/**
 * The attestation network (prompt feature 6): /admin/chain/network for the platform admin (names, links) and
 * /audit/network for an oversight auditor (role labels only). Honest states with the chain layer off, the privacy
 * boundary between the two viewers, the filters, the audit entry, and who may open it at all (TC15).
 */
final class AttestationNetworkPageTest extends FeatureTestCase
{
    private ?IntegrityFactory $it = null;

    /**
     * The chain layer on (fake chain) with a property imported on chain (endorsed), its tenancy imported and a
     * certificate issued on it.
     *
     * @return array<string, mixed> the scenario plus tenant_name, certificate
     */
    private function network(): array
    {
        $chain = ChainFake::install($this, $this->db);
        $this->it = new IntegrityFactory($this->factory, $chain, fn (): Container => $this->container());
        $this->it->emulate();
        $scenario = $this->it->anchoredTenancy();
        $property = $this->it->c()->get(AnchorService::class)->prepare(
            ChainActions::IMPORT_PROPERTY,
            ['id' => $scenario['property_id']],
            $this->it->actor($scenario['admin_id']),
            ['manager' => null, 'endorsed' => true],
        );
        $chain->confirm($property->id);
        $scenario['certificate'] = $this->it->issuedCertificate($scenario);
        $scenario['tenant_name'] = $this->container()->get(Crypto::class)->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$scenario['tenant']['profile_id']],
        ));
        $stand = (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$scenario['property_id']]);
        $scenario['stand'] = ucwords(strtolower($stand));

        return $scenario;
    }

    public function testWithTheChainLayerOffBothPagesSaySoHonestly(): void
    {
        $this->actingAs($this->factory->user('platform_admin'))->get('/admin/chain/network')->assertOk()
            ->assertSee('The blockchain layer is switched off, so there is no network to draw.')
            ->assertDontSee('data-net-stage');
        $this->actingAs($this->factory->user('institution.auditor'))->get('/audit/network')->assertOk()
            ->assertSee('The blockchain layer is switched off');
        $this->assertSame(0, $this->auditCount(AttestationNetworkService::AUDIT_VIEW), 'nothing was read, nothing to audit');
    }

    public function testTc15OnlyTheAdminAndAnOversightAuditorOpenIt(): void
    {
        $this->network();
        $admin = $this->factory->user('platform_admin');
        $auditor = $this->factory->user('institution.auditor');
        $this->actingAs($admin)->get('/admin/chain/network')->assertOk();
        $this->actingAs($admin)->get('/audit/network')->assertOk();
        $this->actingAs($auditor)->get('/audit/network')->assertOk();
        $this->actingAs($auditor)->get('/admin/chain/network')->assertForbidden();

        // An auditor of an institution without the oversight level: the role fits, the guard refuses.
        $bank = $this->factory->institution('bank', 'confirmation');
        $this->actingAs($this->factory->user('institution.auditor', ['institution_id' => $bank]))->get('/audit/network')->assertForbidden();

        foreach (['tenant', 'landlord', 'institution.verifier', 'institution.officer', 'institution.supervisor', 'institution.endorser'] as $role) {
            $user = $role === 'tenant' ? $this->factory->tenant()['user_id'] : $this->factory->user($role);
            $this->actingAs($user)->get('/admin/chain/network')->assertForbidden();
            $this->actingAs($user)->get('/audit/network')->assertForbidden();
        }
    }

    public function testTheAdminSeesTheRegistersNamesAndEveryNodeOpensItsRecord(): void
    {
        $s = $this->network();
        $page = $this->actingAs($this->factory->user('platform_admin'))->get('/admin/chain/network')->assertOk();

        $page->assertSee($s['tenant_name'])
            ->assertSee($s['stand'])
            ->assertSee('POTVMS platform')
            ->assertSeeRaw('href="' . url('/admin/properties/' . $s['property_id']) . '"')
            // The tenant opens the provenance timeline of their certificate (its request page).
            ->assertSeeRaw('href="' . url('/admin/verification-requests/' . $s['certificate']['request_id']) . '#provenance"')
            ->assertSeeRaw('class="net-edge s2 is-imported"')     // the imported tenancy, dashed
            ->assertSeeRaw('class="net-edge s3"')                 // the certificate the system issued
            ->assertSeeRaw('class="net-edge s4 is-imported"')     // the imported property and its endorsement
            ->assertSee($s['certificate']['reference'])
            ->assertSeeRaw('data-net-replay hidden');
        // Geometry is SVG attributes only: no style attribute anywhere on the page (CSP).
        $this->assertDoesNotMatchRegularExpression('/<[^>]+\sstyle=/i', $page->body());

        $entry = $this->auditEntries(AttestationNetworkService::AUDIT_VIEW)[0];
        $context = json_decode((string) $entry['context'], true);
        $this->assertSame('names', $context['mode']);
        $this->assertSame(4, $context['edges'], 'managed and endorsed (the property), the tenancy and the certificate');
        $this->assertStringNotContainsString($s['tenant_name'], (string) $entry['context']);
    }

    public function testAnAuditorSeesTheSameWebWithRoleLabelsOnly(): void
    {
        $s = $this->network();
        $page = $this->actingAs($this->factory->user('institution.auditor'))->get('/audit/network')->assertOk();

        $page->assertSee('Tenant 1')->assertSee('Property 1')->assertSee('Role labels only')
            ->assertDontSee($s['tenant_name'])
            ->assertDontSee($s['stand'])
            ->assertDontSee($s['certificate']['reference'])
            ->assertDontSee($s['tenancy_id'])
            ->assertDontSee($s['property_id']);
        $this->assertStringNotContainsString('href="' . url('/admin/'), $page->body(), 'no node links anywhere');
        $context = json_decode((string) $this->auditEntries(AttestationNetworkService::AUDIT_VIEW)[0]['context'], true);
        $this->assertSame('roles', $context['mode']);
    }

    public function testTheFiltersNarrowWhatIsDrawnWithoutMovingANode(): void
    {
        $this->network();
        $admin = $this->factory->user('platform_admin');
        $all = $this->actingAs($admin)->get('/admin/chain/network')->assertOk()->body();
        preg_match('/data-n="n1" transform="translate\(([^)]+)\)"/', $all, $before);

        $certificates = $this->get('/admin/chain/network', ['types' => ['certificate']])->assertOk()
            ->assertSeeRaw('class="net-edge s3"')
            ->assertSee('Show everything');
        $this->assertStringNotContainsString('class="net-edge s2', $certificates->body());
        preg_match('/data-n="n1" transform="translate\(([^)]+)\)"/', $certificates->body(), $after);
        $this->assertNotEmpty($before);
        $this->assertSame($before[1], $after[1] ?? null, 'the platform stands where it always stands');

        $this->get('/admin/chain/network', ['from' => '2099-01-01'])->assertOk()->assertSee('No attestations match this filter.');
        $this->get('/admin/chain/network', ['from' => 'not-a-date'])->assertRedirect('/admin/chain/network');
    }
}
