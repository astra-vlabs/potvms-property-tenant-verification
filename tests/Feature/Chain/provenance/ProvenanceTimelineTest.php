<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\provenance;

use App\Core\Container;
use App\Core\Crypto;
use App\Core\HttpException;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ProvenanceService;
use Tests\Support\CertificateFactory;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\ChainTenancyScenario;
use Tests\Support\FeatureTestCase;
use Tests\Support\IntegrityFactory;

/**
 * The Certificate Provenance Timeline and the public "Verify independently" panel (prompt "Visual and interactive
 * features" 1 and 8; docs/CHAIN-ARCHITECTURE.md §15, §18.3; TC31):
 *
 *   - the chain of custody in chain order, from the indexed events, with every actor named by ROLE and institution:
 *     property anchored → council endorsed → tenancy proposed → tenancy confirmed (both parties) → certificate
 *     issued → integrity verified;
 *   - a step on its way is a pending node, and it settles in place (the live status JSON);
 *   - imported history reads "Imported record (pre-chain)", a demo key's signature "Demo re-enactment" (§15 F1), a
 *     certificate past its expiry an "Expired on chain" step with no transaction, a system write that failed "not
 *     anchored";
 *   - only who may see the record sees its provenance (TC15), and nobody sees a tenant's name or wallet through it;
 *   - the public panel carries no personal data beyond the §18.3 linkage it discloses;
 *   - with the chain layer off, nothing renders and the endpoint is 404.
 */
final class ProvenanceTimelineTest extends FeatureTestCase
{
    private ChainFake $chain;
    private ChainTenancyScenario $scenario;

    /** @var array<string, mixed> */
    private array $s;

    private function chainOn(): void
    {
        $this->chain = ChainFake::install($this, $this->db);
        $this->scenario = new ChainTenancyScenario($this->factory, $this->chain, fn () => $this->container());
        $this->s = $this->scenario->build();
    }

    /**
     * The two-party attested tenancy of the scenario and a certificate on it, issued on chain (confirmed and applied)
     * unless $confirm is false (then its issue is still queued).
     *
     * @return array{id: string, token: string, reference: string, request_id: string, admin: string, anchor: string}
     */
    private function certificate(bool $confirm = true): array
    {
        $this->scenario->attested($this->s);
        $admin = $this->factory->user('platform_admin');
        $certificate = (new CertificateFactory($this->factory))->certificate([
            'tenancy_id' => $this->s['tenancy'],
            'admin_id' => $admin,
            'tenant' => $this->s['tenant'],
        ]);
        $anchor = $this->scenario->prepare(ChainActions::ISSUE_CERTIFICATE, $certificate['id'], $admin);
        if ($confirm) {
            $this->chain->confirm($anchor);
            $this->scenario->sync();
        }

        return $certificate + ['admin' => $admin, 'anchor' => $anchor];
    }

    /**
     * @return array<string, mixed>
     */
    private function timeline(string $userId, string $type, string $id): array
    {
        $c = $this->container();

        return (array) $c->get(ProvenanceService::class)->forRecord($this->scenario->user($userId, $c), $type, $id);
    }

    /**
     * The provenance panel of a page (the <section class="pv…"> … the panel's own closing tag).
     */
    private static function panel(string $html): string
    {
        $start = strpos($html, '<section class="pv');
        self::assertNotFalse($start, 'the page shows a provenance timeline');
        $end = strpos($html, 'data-pv-announce', (int) $start);

        return substr($html, (int) $start, ($end === false ? strlen($html) : $end) - (int) $start);
    }

    private function institutionName(string $id): string
    {
        return (string) $this->db->fetchValue('SELECT name FROM institutions WHERE id = ?', [$id]);
    }

    private function tenantName(): string
    {
        return $this->container()->get(Crypto::class)->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$this->s['tenant']['profile_id']],
        ));
    }

    public function testTheChainOfCustodyIsInChainOrderWithEveryActorByRole(): void
    {
        $this->chainOn();
        $certificate = $this->certificate();
        $tenant = $this->s['tenant']['user_id'];

        $p = $this->timeline($tenant, 'certificate', $certificate['id']);

        $this->assertSame(
            ['Property anchored', 'Council endorsed', 'Tenancy proposed', 'Tenancy confirmed', 'Certificate issued', 'Integrity verified'],
            array_column($p['nodes'], 'title'),
        );
        $blocks = array_slice(array_column($p['nodes'], 'block_number'), 0, 5);
        $sorted = $blocks;
        sort($sorted);
        $this->assertSame($sorted, $blocks, 'in the order the chain recorded them');
        $this->assertSame([
            'Landlord · ' . $this->institutionName($this->s['institution']),
            $this->institutionName($this->s['council_institution']),
            'Landlord · ' . $this->institutionName($this->s['institution']),
            'Tenant (you)',
            'POTVMS',
            'POTVMS integrity check',
        ], array_map(static fn (array $n): string => $n['actor']['label'], $p['nodes']));
        $this->assertSame([false, false, false, true, false, false], array_column($p['nodes'], 'both_parties'));
        $this->assertSame(
            ['confirmed', 'confirmed', 'confirmed', 'confirmed', 'confirmed', 'verified'],
            array_column($p['nodes'], 'state'),
        );
        $issue = (array) $this->db->fetchOne('SELECT tx_hash, content_hash, block_number FROM chain_anchors WHERE id = ?', [$certificate['anchor']]);
        $this->assertSame(
            [strtolower((string) $issue['tx_hash']), strtolower((string) $issue['content_hash']), (int) $issue['block_number']],
            [$p['nodes'][4]['tx_hash'], $p['nodes'][4]['committed'], $p['nodes'][4]['block_number']],
            'each step names its transaction, its block and the exact hash committed',
        );
        $this->assertSame(
            ['steps' => 5, 'pending' => 0, 'attestation' => 'two_party', 'reenactment' => false, 'integrity' => 'verified'],
            array_intersect_key($p['summary'], array_flip(['steps', 'pending', 'attestation', 'reenactment', 'integrity'])),
        );
        $this->assertFalse($p['pending']);

        $page = $this->actingAs($tenant)->get('/tenant/certificates/' . $certificate['id'])->assertOk()
            ->assertSee('Provenance on the blockchain')
            ->assertSee('Two-party attested')
            ->assertSee('Both parties signed')
            ->assertSee('Tenant (you)')
            ->assertSee('Integrity verified')
            ->assertSee((string) $issue['tx_hash'])
            ->assertSeeRaw('data-pv-status="')
            ->assertSeeRaw('js/chain/provenance.js')
            ->assertDontSee('Demo re-enactment');
        // The tenant sees their own wallet in the details; it is their own step.
        $this->assertStringContainsString(ChainFactory::WALLETS['tenant'], self::panel($page->body()));
    }

    public function testTheTimelineIsOnEveryPageThatShowsTheRecord(): void
    {
        $this->chainOn();
        $certificate = $this->certificate();

        $this->actingAs($certificate['admin'])->get('/admin/verification-requests/' . $certificate['request_id'])->assertOk()
            ->assertSee('Provenance on the blockchain')->assertSee('Certificate issued')->assertSee('Against the chain');
        $this->actingAs($this->s['landlord'])->get('/landlord/tenancies/' . $this->s['tenancy'])->assertOk()
            ->assertSee('This tenancy on the blockchain')->assertSee('Tenancy confirmed')->assertDontSee('Certificate issued');
        $this->actingAs($this->s['council'])->get('/council/properties/' . $this->s['property'])->assertOk()
            ->assertSee('This property on the blockchain')->assertSee('Council endorsed')->assertDontSee('Tenancy proposed');
        // The tenant's dashboard: the compact rail on the certificate hero, and the way to the full timeline.
        $this->actingAs($this->s['tenant']['user_id'])->get('/tenant')->assertOk()
            ->assertSee('On the blockchain')
            ->assertSee('5 steps on chain · two-party attested · integrity verified')
            ->assertSeeRaw('/tenant/certificates/' . $certificate['id'] . '#provenance');
    }

    public function testAStepOnItsWayPulsesAndSettlesInPlace(): void
    {
        $this->chainOn();
        $certificate = $this->certificate(false);
        $tenant = $this->s['tenant']['user_id'];
        $status = '/chain/provenance/certificate/' . $certificate['id'];

        $p = $this->timeline($tenant, 'certificate', $certificate['id']);
        $pending = $p['nodes'][4];
        $this->assertSame(['a-' . $certificate['anchor'], 'pending', 'queued', 'Certificate issue queued'], [
            $pending['id'], $pending['state'], $pending['stage'], $pending['title'],
        ]);
        $this->assertTrue($p['pending']);
        $this->assertSame('faint', $p['nodes'][3]['line'], 'the segment towards a step on its way is faint');

        $this->actingAs($tenant)->get('/tenant/certificates/' . $certificate['id'])->assertOk()
            ->assertSeeRaw('data-pv-pending="1"')
            ->assertSeeRaw('pv-node is-pending')
            ->assertSee('Certificate issue queued');

        $this->withHeaders(['Accept' => 'application/json']);
        $before = $this->get($status)->assertOk()->json();
        $this->assertTrue($before['pending']);
        $this->assertStringContainsString('data-pv-node="a-' . $certificate['anchor'] . '"', $before['html']);
        $this->assertStringContainsString('Certificate issue queued', $before['html']);

        // The indexer confirms it: same node, now settled, and the page is told nothing is on its way.
        $this->chain->confirm($certificate['anchor']);
        $after = $this->get($status)->assertOk()->json();
        $this->assertFalse($after['pending']);
        $this->assertNotSame($before['signature'], $after['signature']);
        $this->assertStringContainsString('data-pv-node="a-' . $certificate['anchor'] . '" data-pv-state="confirmed"', $after['html']);
        $this->assertStringContainsString('Certificate issued', $after['html']);
        $this->assertStringContainsString('data-pv-pending="0"', $after['html']);
        $this->assertSame($after['signature'], $this->get($status)->json()['signature'], 'the signature is stable while nothing moves');
    }

    public function testImportedHistoryAndDemoReenactmentsAreLabelled(): void
    {
        $this->chainOn();
        // Imported: a pre-chain tenancy brought on chain by the platform, then a certificate issued on it.
        $integrity = new IntegrityFactory($this->factory, $this->chain, fn () => $this->container());
        $imported = $integrity->anchoredTenancy();
        $certificate = $integrity->issuedCertificate($imported);
        $integrity->sync();

        $p = $this->timeline($imported['tenant']['user_id'], 'certificate', $certificate['id']);
        $this->assertSame(['Imported record (pre-chain)', 'Certificate issued', 'Integrity verified'], array_column($p['nodes'], 'title'));
        $this->assertSame(['imported', 'confirmed', 'verified'], array_column($p['nodes'], 'state'));
        $this->assertSame(['POTVMS', 'POTVMS'], array_map(static fn (array $n): string => $n['actor']['label'], array_slice($p['nodes'], 0, 2)));
        $this->assertSame('imported', $p['summary']['attestation']);
        $this->actingAs($imported['tenant']['user_id'])->get('/tenant/certificates/' . $certificate['id'])->assertOk()
            ->assertSee('Imported record (pre-chain)')
            ->assertSee('Pre-chain history');

        // Demo re-enactment: the parties' wallets are bound from the published demo keys (the demo seed's bindings).
        $this->db->run(
            'UPDATE chain_accounts SET source = ? WHERE user_id IN (?, ?, ?)',
            ['demo_seed', $this->s['landlord'], $this->s['council'], $this->s['tenant']['user_id']],
        );
        $demo = $this->certificate();
        $p = $this->timeline($this->s['tenant']['user_id'], 'certificate', $demo['id']);
        $this->assertSame(
            [true, true, true, true, false, false],
            array_column($p['nodes'], 'reenactment'),
            'every attestation signed with a demo key is a re-enactment; the system issue is not an attestation',
        );
        $this->assertTrue($p['summary']['reenactment']);
        $this->actingAs($this->s['tenant']['user_id'])->get('/tenant/certificates/' . $demo['id'])->assertOk()
            ->assertSee('Demo re-enactment')
            ->assertSee('They show the mechanism, not a real person');
    }

    public function testTheContractsOwnAnswersAndFailedAnchorsAreShownHonestly(): void
    {
        $this->chainOn();
        // A certificate whose expiry on chain has passed: EXPIRED with no transaction (§2 C11).
        $expired = $this->certificate(false);
        $this->chain->confirm($expired['anchor'], ['expiresAt' => (string) (time() - 3600)]);
        $p = $this->timeline($this->s['tenant']['user_id'], 'certificate', $expired['id']);
        $derived = array_values(array_filter($p['nodes'], static fn (array $n): bool => $n['kind'] === 'derived'));
        $this->assertCount(1, $derived);
        $this->assertSame(['Expired on chain', 'derived', null], [$derived[0]['title'], $derived[0]['state'], $derived[0]['tx_hash']]);

        // A system write refused for good: "not anchored", with the reason in plain words.
        $admin = $this->factory->user('platform_admin');
        $second = (new CertificateFactory($this->factory))->certificate([
            'tenancy_id' => $this->s['tenancy'], 'admin_id' => $admin, 'tenant' => $this->s['tenant'],
        ]);
        $anchor = $this->scenario->prepare(ChainActions::ISSUE_CERTIFICATE, $second['id'], $admin);
        $this->chain->settleFailed($anchor, 'CertificateOutlivesTenancy');
        $p = $this->timeline($this->s['tenant']['user_id'], 'certificate', $second['id']);
        $failed = array_values(array_filter($p['nodes'], static fn (array $n): bool => $n['state'] === 'failed'));
        $this->assertCount(1, $failed);
        $this->assertSame('Certificate issue not anchored', $failed[0]['title']);
        $this->assertSame(1, $p['summary']['failed']);
        $this->assertNotContains('Certificate issued', array_column($p['nodes'], 'title'));
    }

    public function testTc15OnlyWhoMaySeeTheRecordSeesItsProvenance(): void
    {
        $this->chainOn();
        $certificate = $this->certificate();
        $s = $this->s;
        $otherTenant = $this->factory->tenant()['user_id'];
        $otherLandlord = $this->factory->user('landlord');
        $auditor = $this->factory->user('institution.auditor');
        $this->withHeaders(['Accept' => 'application/json']);
        $cases = [
            ['certificate', $certificate['id'], $s['tenant']['user_id'], 200],
            ['certificate', $certificate['id'], $certificate['admin'], 200],
            ['certificate', $certificate['id'], $otherTenant, 403],
            ['certificate', $certificate['id'], $s['landlord'], 403],
            ['certificate', $certificate['id'], $s['council'], 403],
            ['certificate', $certificate['id'], $auditor, 403],
            ['tenancy', $s['tenancy'], $s['landlord'], 200],
            ['tenancy', $s['tenancy'], $s['tenant']['user_id'], 200],
            ['tenancy', $s['tenancy'], $otherLandlord, 403],
            ['tenancy', $s['tenancy'], $otherTenant, 403],
            ['tenancy', $s['tenancy'], $s['council'], 403],
            ['property', $s['property'], $s['council'], 200],
            ['property', $s['property'], $s['landlord'], 200],
            ['property', $s['property'], $certificate['admin'], 200],
            ['property', $s['property'], $otherLandlord, 403],
            ['property', $s['property'], $s['tenant']['user_id'], 403],
        ];
        foreach ($cases as [$type, $id, $user, $expected]) {
            $status = $this->actingAs($user)->get('/chain/provenance/' . $type . '/' . $id)->status();
            $this->assertSame($expected, $status, $type . ' as ' . $user);
        }
        $this->actingAs($s['landlord'])->get('/chain/provenance/audit_batch/' . $s['tenancy'])->assertNotFound();
        $this->get('/chain/provenance/tenancy/not-a-uuid')->assertNotFound();
        $this->asGuest()->get('/chain/provenance/certificate/' . $certificate['id'])->assertRedirect('/login');

        // The service itself refuses as the endpoint does.
        $this->expectException(HttpException::class);
        $this->timeline($otherTenant, 'certificate', $certificate['id']);
    }

    public function testTheTimelineNamesRolesAndNeverTheTenant(): void
    {
        $this->chainOn();
        $this->certificate();
        $name = $this->tenantName();

        $landlordView = self::panel($this->actingAs($this->s['landlord'])->get('/landlord/tenancies/' . $this->s['tenancy'])->assertOk()->body());
        $this->assertStringContainsString('Tenancy confirmed', $landlordView);
        $this->assertStringContainsString('>Tenant<', $landlordView);
        $this->assertStringNotContainsString($name, $landlordView);
        $this->assertStringNotContainsString(ChainFactory::WALLETS['tenant'], $landlordView, 'the tenant wallet links their tenancies (§18.3)');
        $this->assertStringContainsString('shown to the tenant only', $landlordView);
        $this->assertStringContainsString(ChainFactory::WALLETS['landlord'], $landlordView, 'the landlord sees their own wallet');

        $this->withHeaders(['Accept' => 'application/json']);
        $json = $this->get('/chain/provenance/tenancy/' . $this->s['tenancy'])->assertOk()->json();
        $this->assertStringNotContainsString($name, $json['html']);
        $this->assertStringNotContainsString(ChainFactory::WALLETS['tenant'], $json['html']);
        $this->withHeaders([]);

        $councilView = self::panel($this->actingAs($this->s['council'])->get('/council/properties/' . $this->s['property'])->assertOk()->body());
        $this->assertStringNotContainsString($name, $councilView);
        $this->assertStringNotContainsString('Tenant', $councilView);

        // The platform admin is told which tenant, by the TV- reference the cards use (review P3-18); the landlord is not.
        $reference = (string) $this->db->fetchValue('SELECT tvms_reference FROM tenant_profiles WHERE id = ?', [$this->s['tenant']['profile_id']]);
        $admin = $this->factory->user('platform_admin');
        $p = $this->timeline($admin, 'tenancy', $this->s['tenancy']);
        $this->assertContains('Tenant (' . $reference . ')', array_map(static fn (array $n): string => $n['actor']['label'], $p['nodes']));
        $this->assertStringNotContainsString($reference, $landlordView);
    }

    public function testThePublicPanelDisclosesTheLinkageAndNothingPersonal(): void
    {
        $this->chainOn();
        $certificate = $this->certificate();
        (new IntegrityFactory($this->factory, $this->chain, fn () => $this->container()))->emulate();
        $issue = (array) $this->db->fetchOne('SELECT tx_hash FROM chain_anchors WHERE id = ?', [$certificate['anchor']]);
        $row = (array) $this->db->fetchOne('SELECT * FROM certificates WHERE id = ?', [$certificate['id']]);
        $crypto = $this->container()->get(Crypto::class);

        $html = $this->asGuest()->get('/verify/' . $certificate['token'])->assertOk()
            ->assertSee('Verify independently')
            ->assertSee('Chain: Valid')
            ->assertSee('The chain agrees with the register.')
            ->assertSee('Two-party attested')
            ->assertSee((string) $issue['tx_hash'])
            ->assertSee(ChainKeys::certificateKey($certificate['token']))
            ->assertSee('verify(bytes32)')
            ->assertSee('"method":"eth_call"')
            ->assertSee('What the public chain still shows about this code')
            ->assertSee('the two pseudonymous wallet addresses that signed it')
            ->body();
        $private = [
            $this->tenantName(),
            $crypto->decrypt((string) $row['holder_name_encrypted']),
            $crypto->decrypt((string) $row['certified_address_encrypted']),
            ChainFactory::WALLETS['tenant'],
            ChainFactory::WALLETS['landlord'],
            ChainFactory::WALLETS['council'],
            ChainKeys::tenancyKey($this->s['tenancy']),
            ChainKeys::propertyKey($this->s['property']),
            $this->institutionName($this->s['institution']),
        ];
        foreach ($private as $value) {
            $this->assertStringNotContainsString($value, $html);
        }
    }

    public function testWithTheChainLayerOffNothingRendersAndTheEndpointIs404(): void
    {
        $certs = new CertificateFactory($this->factory);
        $scenario = $certs->scenario('tenancy_confirmed', [], ['status' => 'active', 'start_date' => date('Y-m-d', strtotime('-30 days'))]);
        $certificate = $certs->certificate($scenario);

        $this->actingAs($scenario['tenant']['user_id'])->get('/tenant/certificates/' . $certificate['id'])->assertOk()
            ->assertDontSee('Chain of custody')->assertDontSee('provenance.js');
        $this->get('/tenant')->assertOk()->assertDontSee('On the blockchain');
        $this->get('/chain/provenance/certificate/' . $certificate['id'])->assertNotFound();
        $this->actingAs($scenario['admin_id'])->get('/admin/verification-requests/' . $certificate['request_id'])->assertOk()
            ->assertDontSee('Chain of custody');
        $this->actingAs($scenario['landlord_id'])->get('/landlord/tenancies/' . $scenario['tenancy_id'])->assertOk()
            ->assertDontSee('Chain of custody');
        $this->asGuest()->get('/verify/' . $certificate['token'])->assertOk()->assertDontSee('Verify independently');

        $c = $this->container();
        $this->assertNull($c->get(ProvenanceService::class)->certificate(
            $this->userOf($c, $scenario['tenant']['user_id']),
            $certificate['id'],
        ));
    }

    private function userOf(Container $c, string $userId): \App\Core\AuthUser
    {
        return \App\Core\AuthUser::fromRow((array) $c->get(\App\Repositories\UserRepository::class)->findAuthRow($userId));
    }
}
