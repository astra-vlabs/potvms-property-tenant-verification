<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Core\AuthUser;
use App\Core\Container;
use App\Repositories\UserRepository;
use App\Services\Chain\AnchorRefusedException;
use App\Services\Chain\AnchorRequest;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRecordBuilder;
use App\Services\Chain\RecordCanonicaliser;
use App\Services\Chain\ReasonCodes;
use App\Services\Chain\StandHasher;
use Tests\Support\CertificateFactory;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * AnchorService::prepare(), the single entry point for chain writes (docs/CHAIN-ARCHITECTURE.md §12, §15 F5/F6,
 * §16): the pending anchor carries the record key, the salted commitment (salt + encrypted canonical JSON), the
 * attestation digest, the calldata PHP encoded, the signing path and, for Path A, the acting user's wallet as
 * the expected sender; it is audited in the caller's transaction and never touches the domain row; it refuses
 * (typed) without a wallet, a deployment or a matching commitment; and no personal data leaves MySQL.
 */
final class AnchorServiceTest extends FeatureTestCase
{
    private const LANDLORD = ChainFactory::WALLETS['landlord'];
    private const TENANT = ChainFactory::WALLETS['tenant'];
    private const COUNCIL = ChainFactory::WALLETS['council'];

    private ChainFake $chain;
    private Container $c;
    private AnchorService $anchors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = ChainFake::install($this, $this->db);
        $this->c = $this->container();
        $this->anchors = $this->c->get(AnchorService::class);
    }

    private function user(string $id): AuthUser
    {
        return AuthUser::fromRow((array) $this->c->get(UserRepository::class)->findAuthRow($id));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id): array
    {
        return (array) $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$id]);
    }

    /**
     * A landlord and a tenant with wallets holding their roles, a property the landlord anchored and the council
     * endorsed on chain (confirmed), and a tenancy awaiting the tenant's confirmation.
     *
     * @return array<string, mixed>
     */
    private function tenancyScenario(): array
    {
        $institution = $this->factory->institution('managing_agency');
        $landlord = $this->factory->user('landlord', ['institution_id' => $institution]);
        $property = $this->factory->property($institution, $landlord);
        $tenant = $this->factory->tenant('tenancy_confirmed');
        $tenancy = $this->factory->tenancy(
            $property,
            $tenant['profile_id'],
            ['status' => 'awaiting_tenant_confirmation', 'start_date' => date('Y-m-d', strtotime('+5 days'))],
        );
        $this->chain->bindWallet($landlord, self::LANDLORD, ReasonCodes::ROLE_LANDLORD);
        $this->chain->bindWallet($tenant['user_id'], self::TENANT, ReasonCodes::ROLE_TENANT);

        return ['landlord' => $landlord, 'tenant' => $tenant, 'property' => $property, 'tenancy' => $tenancy, 'institution' => $institution];
    }

    public function testAPathBCertificateIssueIsQueuedWithItsCommitmentAndCalldata(): void
    {
        $scenario = (new CertificateFactory($this->factory))->scenario();
        $certificate = (new CertificateFactory($this->factory))->certificate($scenario);
        $admin = $this->user($scenario['admin_id']);

        $request = $this->anchors->prepare(ChainActions::ISSUE_CERTIFICATE, ['id' => $certificate['id']], $admin);

        $this->assertInstanceOf(AnchorRequest::class, $request);
        $this->assertSame(
            ['B', 'CertificateRegistry', 'issueCertificate', 'pending'],
            [$request->path, $request->contract, $request->function, $request->status],
        );
        $this->assertSame($this->chain->deployment->address('CertificateRegistry'), $request->to);
        $anchor = $this->row($request->id);
        $key = ChainKeys::certificateKey($certificate['token']);
        $this->assertSame($key, $anchor['record_key'], 'the key a bank officer computes from the QR token (C2)');
        $builder = $this->c->get(ChainRecordBuilder::class);
        $record = json_decode($builder->decryptCanonical((string) $anchor['canonical_encrypted']), true);
        $this->assertSame($anchor['salt'], $record['salt']);
        $this->assertSame($anchor['content_hash'], RecordCanonicaliser::hashRecord($record));
        $certRow = (array) $this->db->fetchOne('SELECT * FROM certificates WHERE id = ?', [$certificate['id']]);
        [$issuedAt, $expiresAt] = ChainRecordBuilder::certificateWindow($certRow);
        $this->assertSame(
            $this->chain->deployment->encodeCall('CertificateRegistry', 'issueCertificate', [
                $key, ChainKeys::tenancyKey($scenario['tenancy_id']), $anchor['content_hash'], $issuedAt, $expiresAt,
            ]),
            $anchor['calldata'],
        );
        $this->assertSame($request->data, $anchor['calldata']);
        $this->assertNotNull($anchor['next_attempt_at'], 'queued for the anchor-chain job');
        $this->assertNull($anchor['signer_address'], 'Path B: the bridge reports its signer when it sends');
        $this->assertSame(
            [$scenario['admin_id'], 1337, $this->chain->deployment->genesisHash()],
            [$anchor['actor_user_id'], (int) $anchor['chain_id'], $anchor['genesis_hash']],
        );
        $this->assertAudited('chain.anchor.prepare', 'success', $request->id);

        // No personal data in the calldata, the audit context or the stored canonical JSON (it is encrypted).
        $context = (string) $this->auditEntries('chain.anchor.prepare')[0]['context'];
        foreach (['14 King George Road', $certificate['token']] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $anchor['calldata']);
            $this->assertStringNotContainsString($secret, $context);
            $this->assertStringNotContainsString($secret, (string) $anchor['canonical_encrypted']);
        }
        $this->assertSame(
            'valid',
            $this->db->fetchValue('SELECT status FROM certificates WHERE id = ?', [$certificate['id']]),
            'the domain row is untouched',
        );
    }

    public function testAPathAActionNeedsTheActorsWalletAndItsRole(): void
    {
        $s = $this->tenancyScenario();
        $stranger = $this->factory->user('landlord');
        try {
            $this->anchors->prepare(ChainActions::PROPOSE_TENANCY, ['id' => $s['tenancy']], $this->user($stranger));
            $this->fail('no wallet: refused');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('wallet_unbound', $e->reason);
            $this->assertStringContainsString('Link a wallet', $e->userMessage());
        }
        $this->chain->bindWallet($stranger, ChainFactory::WALLETS['landlord_b'], null);
        try {
            $this->anchors->prepare(ChainActions::PROPOSE_TENANCY, ['id' => $s['tenancy']], $this->user($stranger));
            $this->fail('role not granted yet: refused');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('role_pending', $e->reason);
        }
        try {
            $this->anchors->prepare(ChainActions::PROPOSE_TENANCY, ['id' => $s['tenancy']], null);
            $this->fail('Path A needs a person');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('actor_required', $e->reason);
        }
        $this->assertSame(0, $this->auditCount('chain.anchor.prepare'), 'a refusal writes nothing');
    }

    public function testAProposalNamesTheTenantsWalletAndPinsItsDigest(): void
    {
        $s = $this->tenancyScenario();
        $request = $this->anchors->prepare(ChainActions::PROPOSE_TENANCY, ['id' => $s['tenancy']], $this->user($s['landlord']));

        $anchor = $this->row($request->id);
        $this->assertSame(['A', self::LANDLORD, $s['landlord']], [$anchor['signing_path'], $anchor['signer_address'], $anchor['actor_user_id']]);
        $this->assertSame(self::LANDLORD, $request->from);
        $this->assertNull($anchor['next_attempt_at'], 'Path A is sent by the person\'s wallet, never by the job');
        $tenancy = (array) $this->db->fetchOne('SELECT * FROM tenancies WHERE id = ?', [$s['tenancy']]);
        [$start, $end] = ChainRecordBuilder::tenancyDates($tenancy);
        $this->assertSame(
            $this->chain->deployment->encodeCall('TenancyAttestation', 'proposeTenancy', [
                ChainKeys::tenancyKey($s['tenancy']), ChainKeys::propertyKey($s['property']), ChainKeys::spaceKey($s['property'], null),
                self::TENANT, $anchor['content_hash'], $start, $end,
            ]),
            $anchor['calldata'],
        );
        $this->assertSame(
            ChainRecordBuilder::tenancyProposalDigest($tenancy, self::TENANT, (string) $anchor['content_hash']),
            $anchor['expected_digest'],
        );
        $this->assertSame('awaiting_tenant_confirmation', $this->db->fetchValue('SELECT status FROM tenancies WHERE id = ?', [$s['tenancy']]));
    }

    public function testAProposalToATenantWithoutAWalletOrRoleIsRefused(): void
    {
        $s = $this->tenancyScenario();
        $this->db->run('UPDATE chain_accounts SET chain_role = NULL WHERE user_id = ?', [$s['tenant']['user_id']]);
        try {
            $this->anchors->prepare(ChainActions::PROPOSE_TENANCY, ['id' => $s['tenancy']], $this->user($s['landlord']));
            $this->fail('the tenant\'s role is not on chain yet');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('counterparty_role_pending', $e->reason);
        }
        $this->db->run('DELETE FROM chain_accounts WHERE user_id = ?', [$s['tenant']['user_id']]);
        try {
            $this->anchors->prepare(ChainActions::PROPOSE_TENANCY, ['id' => $s['tenancy']], $this->user($s['landlord']));
            $this->fail('the tenant has no wallet');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('counterparty_unbound', $e->reason);
        }
    }

    public function testTheTenantsConfirmationPinsTheConfirmedProposalAsPotvmsHoldsIt(): void
    {
        $s = $this->tenancyScenario();
        $tenant = $this->user($s['tenant']['user_id']);
        $proposal = $this->anchors->prepare(ChainActions::PROPOSE_TENANCY, ['id' => $s['tenancy']], $this->user($s['landlord']));
        try {
            $this->anchors->prepare(ChainActions::CONFIRM_TENANCY, ['id' => $s['tenancy']], $tenant);
            $this->fail('the proposal is not on chain yet');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('not_on_chain', $e->reason);
        }
        $this->chain->confirm($proposal->id);

        $confirm = $this->anchors->prepare(ChainActions::CONFIRM_TENANCY, ['id' => $s['tenancy']], $tenant);

        $proposed = $this->row($proposal->id);
        $anchor = $this->row($confirm->id);
        $this->assertSame($proposed['expected_digest'], $anchor['expected_digest'], 'the tenant signs exactly what was proposed');
        $this->assertSame($proposed['content_hash'], $anchor['content_hash']);
        $this->assertSame(
            $this->chain->deployment->encodeCall(
                'TenancyAttestation',
                'confirmTenancy',
                [ChainKeys::tenancyKey($s['tenancy']), $proposed['expected_digest']],
            ),
            $anchor['calldata'],
        );
        $this->assertSame([self::TENANT, null], [$anchor['signer_address'], $anchor['salt']]);

        // A second prepare replaces the first unsent one.
        $again = $this->anchors->prepare(ChainActions::CONFIRM_TENANCY, ['id' => $s['tenancy']], $tenant);
        $this->assertSame(['failed', 'superseded'], [$this->row($confirm->id)['status'], $this->row($confirm->id)['last_error']]);
        $this->assertSame('pending', $this->row($again->id)['status']);

        // The row changed after it was proposed (tampering, or an edit without a new proposal): refused.
        $this->db->run('UPDATE tenancies SET start_date = DATE_ADD(start_date, INTERVAL 1 DAY) WHERE id = ?', [$s['tenancy']]);
        try {
            $this->anchors->prepare(ChainActions::CONFIRM_TENANCY, ['id' => $s['tenancy']], $tenant);
            $this->fail('the record no longer hashes to the proposal');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('record_changed', $e->reason);
        }
    }

    public function testTheCouncilEndorsementPinsTheAnchoredPropertyCommitment(): void
    {
        $s = $this->tenancyScenario();
        $councilInstitution = $this->factory->institution('council', 'validity');
        $council = $this->factory->user('institution.endorser', ['institution_id' => $councilInstitution]);
        $this->chain->bindWallet($council, self::COUNCIL, ReasonCodes::ROLE_COUNCIL);
        $anchored = $this->anchors->prepare(ChainActions::ANCHOR_PROPERTY, ['id' => $s['property']], $this->user($s['landlord']));
        $this->chain->confirm($anchored->id);

        $endorse = $this->anchors->prepare(ChainActions::ENDORSE_PROPERTY, ['id' => $s['property']], $this->user($council));

        $content = $this->row($anchored->id)['content_hash'];
        $property = (array) $this->db->fetchOne('SELECT * FROM properties WHERE id = ?', [$s['property']]);
        $this->assertSame(
            $this->chain->deployment->encodeCall('PropertyAnchor', 'endorseProperty', [
                ChainKeys::propertyKey($s['property']), $this->c->get(StandHasher::class)->forRow($property), $content,
            ]),
            $this->row($endorse->id)['calldata'],
        );
        $this->assertSame($content, $this->row($endorse->id)['content_hash'], 'the indexer checks expectedContentHash against it (F5)');
    }

    public function testAZrpDecisionPinsTheRequestAndValidatesTheScope(): void
    {
        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $this->chain->bindWallet($team['officer_id'], ChainFactory::WALLETS['officer'], ReasonCodes::ROLE_ZRP_OFFICER);
        $this->chain->bindWallet($team['supervisor_id'], ChainFactory::WALLETS['supervisor'], ReasonCodes::ROLE_ZRP_SUPERVISOR);
        $requestId = $zrp->request($team['officer_id']);
        $made = $this->anchors->prepare(ChainActions::REQUEST_ACCESS, ['id' => $requestId], $this->user($team['officer_id']));
        $this->chain->confirm($made->id);
        $supervisor = $this->user($team['supervisor_id']);

        $decision = $this->anchors->prepare(ChainActions::DECIDE_ACCESS, ['id' => $requestId], $supervisor, [
            'approved' => true, 'approved_scope' => 'current_residence', 'expires_at' => date('Y-m-d H:i:s', strtotime('+3 days')),
        ]);

        $digest = $this->row($made->id)['expected_digest'];
        $args = $this->chain->deployment->function('InvestigativeAccess', 'decide');
        $decoded = \App\Services\Chain\Abi::decodeFunctionCall($args, (string) $this->row($decision->id)['calldata']);
        $this->assertSame([$digest, true, 2], [$decoded['expectedRequestDigest'], $decoded['approved'], $decoded['narrowedScopeMask']]);
        $this->assertGreaterThan(0, $decoded['narrowedExpiresAt'], 'an earlier expiry than requested narrows it');
        $this->assertStringNotContainsString('CR 123', (string) $this->row($made->id)['calldata'], 'the docket number never leaves MySQL');

        foreach ([['approved' => true, 'approved_scope' => ''], ['approved' => 'yes'], []] as $opts) {
            try {
                $this->anchors->prepare(ChainActions::DECIDE_ACCESS, ['id' => $requestId], $supervisor, $opts);
                $this->fail('invalid decision options are refused');
            } catch (AnchorRefusedException $e) {
                $this->assertSame('invalid_option', $e->reason);
            }
        }
    }

    public function testRefusalsForAMissingDeploymentAnUnsupportedActionOrAMissingRecord(): void
    {
        $admin = $this->user($this->factory->user('platform_admin'));
        try {
            $this->anchors->prepare(ChainActions::ANCHOR_AUDIT_BATCH, ['id' => 'x'], $admin);
            $this->fail('audit batches go through AuditBatchService');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('unsupported', $e->reason);
        }
        try {
            $this->anchors->prepare(ChainActions::ISSUE_CERTIFICATE, ['id' => '00000000-0000-4000-8000-000000000000'], $admin);
            $this->fail('no such certificate');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('record_missing', $e->reason);
        }

        $this->onEachContainer(static function (Container $c): void {
            $c->set(ChainDeployment::class, static fn (): ChainDeployment => throw new ChainDeploymentException('No chain deployment'));
        });
        try {
            $this->container()->get(AnchorService::class)->prepare(ChainActions::REVOKE_ROLE, ['id' => 'b', 'address' => self::TENANT], null);
            $this->fail('no deployment');
        } catch (AnchorRefusedException $e) {
            $this->assertSame('deployment_missing', $e->reason);
        }
    }

    public function testTheChainActionPartialRendersTheMarkupContract(): void
    {
        $s = $this->tenancyScenario();
        $request = $this->anchors->prepare(ChainActions::PROPOSE_TENANCY, ['id' => $s['tenancy']], $this->user($s['landlord']));
        $data = $this->anchors->viewData($request, ['title' => 'Propose on chain', 'done_url' => '/landlord/tenancies/' . $s['tenancy']]);

        $html = $this->c->get(\App\Core\View::class)->partial('partials/chain-action', ['chainAction' => $data]);

        foreach (
            [
            'data-chain-action', 'data-chain-anchor="' . $request->id . '"', 'data-chain-to="' . $request->to . '"',
            'data-chain-data="' . $request->data . '"', 'data-chain-id="1337"', 'data-chain-hex="0x539"',
            'data-chain-from="' . self::LANDLORD . '"', 'data-chain-status-url="' . url('/chain/anchors/' . $request->id) . '"',
            'data-chain-post-url="' . url('/chain/anchors/' . $request->id . '/tx') . '"', 'data-chain-stage="signing"',
            'data-chain-done-url="/landlord/tenancies/' . $s['tenancy'] . '"', 'data-chain-send', 'name="_token"', 'Propose on chain',
            ] as $needle
        ) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringNotContainsString('<script', $html);
        $errors = json_decode(html_entity_decode((string) preg_replace('/^.*data-chain-errors="([^"]*)".*$/s', '$1', $html)), true);
        $this->assertSame('NotPropertyManager', $errors[\App\Services\Chain\Abi::selector('NotPropertyManager(bytes32,address)')]['name'] ?? null);
    }
}
