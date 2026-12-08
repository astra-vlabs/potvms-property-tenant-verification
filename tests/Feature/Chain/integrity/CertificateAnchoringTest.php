<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Integrity;

use App\Core\Container;
use App\Core\Crypto;
use App\Repositories\ChainAnchorRepository;
use App\Services\CertificateService;
use App\Services\Chain\Abi;
use App\Services\Chain\AnchorQueueService;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRecordBuilder;
use App\Services\Chain\ReasonCodes;
use Tests\Support\CertificateFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\IntegrityFactory;

/**
 * Certificates on chain (docs/CHAIN-ARCHITECTURE.md §2 C2, C11, §16): an admin approval issues the certificate in
 * MySQL and queues CertificateRegistry.issueCertificate under the verify token's key (Path B); an explicit
 * revocation queues revokeCertificate with its reason code (ADMIN_REVOKED, ADDRESS_CHANGED); a revocation because
 * the tenancy ended queues nothing (the chain derives it, C11). The chain never blocks the register (TC35), and the
 * confirmed issue and revocation are applied through their effects.
 */
final class CertificateAnchoringTest extends FeatureTestCase
{
    private CertificateFactory $certs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->certs = new CertificateFactory($this->factory);
    }

    /**
     * Approves a new request for the scenario's tenancy through the admin routes.
     *
     * @param array<string, mixed> $s
     * @return array<string, mixed> the issued certificate row
     */
    private function approve(array $s): array
    {
        $requestId = $this->certs->request($s);
        $this->actingAs($s['admin_id']);
        $this->post('/admin/verification-requests/' . $requestId . '/review')->assertRedirect();
        $this->post('/admin/verification-requests/' . $requestId . '/approve')->assertRedirect('/admin/verification-requests/' . $requestId);

        return (array) $this->db->fetchOne('SELECT * FROM certificates WHERE verification_request_id = ?', [$requestId]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function anchorsOf(string $certificateId): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM chain_anchors WHERE record_type = ? AND record_id = ? ORDER BY created_at, id',
            ['certificate', $certificateId],
        );
    }

    /**
     * The certificate's anchor of one action (anchors made in the same second have no order of their own).
     *
     * @return array<string, mixed>
     */
    private function anchorOf(string $certificateId, string $action): array
    {
        return (array) $this->db->fetchOne(
            'SELECT * FROM chain_anchors WHERE record_type = ? AND record_id = ? AND action = ? ORDER BY created_at DESC LIMIT 1',
            ['certificate', $certificateId, $action],
        );
    }

    /**
     * @param array<string, mixed> $anchor
     * @return array<array-key, mixed>
     */
    private function args(ChainFake $chain, array $anchor): array
    {
        return Abi::decodeFunctionCall(
            $chain->deployment->function((string) $anchor['contract_name'], (string) $anchor['function_name']),
            (string) $anchor['calldata'],
        );
    }

    public function testWithTheChainLayerOffNothingIsQueued(): void
    {
        $s = $this->certs->scenario();
        $certificate = $this->approve($s);
        $this->assertSame('valid', $certificate['status']);

        $this->post('/admin/certificates/' . $certificate['id'] . '/revoke', ['reason' => 'Issued in error, withdrawn.'])->assertRedirect();

        $this->assertSame([], $this->anchorsOf((string) $certificate['id']));
        $this->assertSame(0, $this->auditCount('chain.anchor.prepare'));
    }

    public function testAnApprovalQueuesTheIssueUnderTheVerifyTokensKey(): void
    {
        $chain = ChainFake::install($this, $this->db);
        $s = $this->certs->scenario();
        $certificate = $this->approve($s);
        $crypto = $this->container()->get(Crypto::class);
        $token = $crypto->decrypt((string) $certificate['token_encrypted']);

        [$anchor] = $this->anchorsOf((string) $certificate['id']);
        $this->assertSame(
            [ChainActions::ISSUE_CERTIFICATE, 'B', 'pending', 'CertificateRegistry', 'issueCertificate', $s['admin_id']],
            [
                $anchor['action'], $anchor['signing_path'], $anchor['status'], $anchor['contract_name'], $anchor['function_name'],
                $anchor['actor_user_id'],
            ],
        );
        $this->assertNotNull($anchor['next_attempt_at'], 'queued for the anchor-chain job');
        $this->assertSame(ChainKeys::certificateKey($token), $anchor['record_key'], 'C2: the key a bank officer computes from the QR code');
        $args = $this->args($chain, $anchor);
        $this->assertSame($anchor['record_key'], $args['key']);
        $this->assertSame(ChainKeys::tenancyKey($s['tenancy_id']), $args['tenancyKey']);
        $this->assertSame($anchor['content_hash'], $args['contentHash']);
        $this->assertSame(ChainRecordBuilder::certificateWindow($certificate), [(int) $args['issuedAt'], (int) $args['expiresAt']]);
        $this->assertNotNull($anchor['salt'], 'a hiding commitment (C3)');
        $this->assertNotNull($anchor['canonical_encrypted']);

        // No personal data on chain, in the calldata or in the audit context.
        $holder = $crypto->decrypt((string) $certificate['holder_name_encrypted']);
        $address = $crypto->decrypt((string) $certificate['certified_address_encrypted']);
        $calldata = strtolower((string) $anchor['calldata']);
        foreach ([$holder, $address, $token] as $secret) {
            $this->assertStringNotContainsString(strtolower(bin2hex($secret)), $calldata);
            foreach ($this->auditEntries('chain.anchor.prepare') as $entry) {
                $this->assertStringNotContainsString($secret, (string) $entry['context']);
            }
        }
        $this->assertAudited('certificate.issue', 'success', (string) $certificate['id']);
    }

    public function testTheAdministratorsRevocationQueuesAdminRevokedOnceTheIssueWasSent(): void
    {
        $chain = ChainFake::install($this, $this->db);
        $s = $this->certs->scenario();
        $certificate = $this->approve($s);
        $c = $this->container();
        $c->get(AnchorQueueService::class)->submitDue($chain->deployment);
        $issue = $this->anchorOf((string) $certificate['id'], ChainActions::ISSUE_CERTIFICATE);
        $this->assertSame('submitted', $issue['status']);
        $chain->confirm((string) $issue['id']);

        $this->post('/admin/certificates/' . $certificate['id'] . '/revoke', ['reason' => 'Suspected forged lease agreement.'])->assertRedirect();

        $revoke = $this->anchorOf((string) $certificate['id'], ChainActions::REVOKE_CERTIFICATE);
        $this->assertSame(['B', 'pending', $issue['record_key']], [$revoke['signing_path'], $revoke['status'], $revoke['record_key']]);
        $this->assertSame(ReasonCodes::CERTIFICATE_ADMIN_REVOKED, (int) $this->args($chain, $revoke)['reasonCode']);
        $this->assertSame($s['admin_id'], $revoke['actor_user_id']);
        $this->assertStringNotContainsString(bin2hex('forged'), (string) $revoke['calldata'], 'the reason text stays off chain');

        // The anchor-chain job sends exactly the anchored revocation.
        $c->get(AnchorQueueService::class)->submitDue($chain->deployment);
        $this->assertCount(1, $chain->requestsTo('/anchor/certificate'), 'the issue went out once');
        [$sent] = $chain->requestsTo('/revoke/certificate');
        $this->assertSame(['key' => $issue['record_key'], 'reasonCode' => ReasonCodes::CERTIFICATE_ADMIN_REVOKED], $sent['body']);
    }

    public function testARevocationBeforeTheIssueLeftTheQueueWithdrawsTheIssue(): void
    {
        $chain = ChainFake::install($this, $this->db);
        $chain->bridgeDown();
        $s = $this->certs->scenario();
        $certificate = $this->approve($s);

        $this->post('/admin/certificates/' . $certificate['id'] . '/revoke', ['reason' => 'Withdrawn while the chain was down.'])->assertRedirect();

        $anchors = $this->anchorsOf((string) $certificate['id']);
        $this->assertCount(1, $anchors, 'no revocation of something the chain never held');
        $this->assertSame(
            [ChainActions::ISSUE_CERTIFICATE, 'failed', 'superseded'],
            [$anchors[0]['action'], $anchors[0]['status'], $anchors[0]['last_error']],
        );
        $this->assertAudited('chain.anchor.supersede', 'success', (string) $certificate['id']);
        $this->assertSame([], $this->container()->get(ChainAnchorRepository::class)->dueForSubmission(10), 'nothing will be sent');
    }

    public function testAnAddressChangeQueuesAddressChanged(): void
    {
        $chain = ChainFake::install($this, $this->db);
        $s = $this->certs->scenario();
        $certificate = $this->approve($s);
        $chain->confirm((string) $this->anchorOf((string) $certificate['id'], ChainActions::ISSUE_CERTIFICATE)['id']);

        $c = $this->container();
        $this->assertSame(1, $c->get(CertificateService::class)->revokeForProperty($s['property_id'], 'Property address changed', $s['landlord_id']));

        $revoke = $this->anchorOf((string) $certificate['id'], ChainActions::REVOKE_CERTIFICATE);
        $this->assertSame(ChainActions::REVOKE_CERTIFICATE, $revoke['action']);
        $this->assertSame(ReasonCodes::CERTIFICATE_ADDRESS_CHANGED, (int) $this->args($chain, $revoke)['reasonCode']);
        $this->assertNull($revoke['actor_user_id'], 'a system revocation');
    }

    public function testATenancyEndQueuesNoRevocationTheChainDerivesIt(): void
    {
        ChainFake::install($this, $this->db);
        $s = $this->certs->scenario();
        $certificate = $this->approve($s);

        $certificates = $this->container()->get(CertificateService::class);
        $this->assertSame(1, $certificates->revokeForTenancy($s['tenancy_id'], 'Tenancy ended', $s['landlord_id']));

        $this->assertSame('revoked', $this->db->fetchValue('SELECT status FROM certificates WHERE id = ?', [$certificate['id']]));
        $this->assertSame([ChainActions::ISSUE_CERTIFICATE], array_column($this->anchorsOf((string) $certificate['id']), 'action'), 'C11');
    }

    public function testACertificateNeverAnchoredGetsNoRevocation(): void
    {
        ChainFake::install($this, $this->db);
        $s = $this->certs->scenario();
        $certificate = $this->certs->certificate($s); // issued before the layer was on: no anchor

        $this->actingAs($s['admin_id'])->post('/admin/certificates/' . $certificate['id'] . '/revoke', ['reason' => 'Withdrawn by the platform.'])
            ->assertRedirect();

        $this->assertSame('revoked', $this->db->fetchValue('SELECT status FROM certificates WHERE id = ?', [$certificate['id']]));
        $this->assertSame([], $this->anchorsOf($certificate['id']));
    }

    public function testTc35ARefusedAnchorNeverUndoesTheCertificate(): void
    {
        ChainFake::install($this, $this->db);
        $this->onEachContainer(static function (Container $c): void {
            $c->set(ChainDeployment::class, static fn (): ChainDeployment => throw new ChainDeploymentException('No chain deployment.'));
        });
        $s = $this->certs->scenario();

        $certificate = $this->approve($s);

        $this->assertSame('valid', $certificate['status'], 'the register saved it');
        $this->assertSame([], $this->anchorsOf((string) $certificate['id']));
        $entry = $this->auditEntries('chain.anchor.refused')[0];
        $this->assertSame(
            ['action' => ChainActions::ISSUE_CERTIFICATE, 'reason' => 'deployment_missing'],
            json_decode((string) $entry['context'], true),
        );
    }

    public function testTheConfirmedIssueAndRevocationAreAppliedOnce(): void
    {
        $chain = ChainFake::install($this, $this->db);
        $it = new IntegrityFactory($this->factory, $chain, fn (): Container => $this->container());
        $t = $it->anchoredTenancy();
        $c = $it->issuedCertificate($t);

        $this->assertSame(2, $it->sync()['applied'], 'the tenancy import and the certificate issue');
        $this->assertNotNull($this->db->fetchValue('SELECT applied_at FROM chain_anchors WHERE id = ?', [$c['anchor_id']]));
        $this->assertSame('valid', $this->db->fetchValue('SELECT status FROM certificates WHERE id = ?', [$c['id']]), 'an issue changes nothing');

        // The chain revoked a certificate the register still holds as valid: the register follows.
        $revoke = $it->c()->get(AnchorService::class)->prepare(
            ChainActions::REVOKE_CERTIFICATE,
            ['id' => $c['id']],
            null,
            ['reason_code' => ReasonCodes::CERTIFICATE_ADMIN_REVOKED],
        );
        $chain->confirm($revoke->id);
        $this->assertSame(1, $it->sync()['applied']);
        $row = $this->db->fetchOne('SELECT status, revoked_reason, revoked_by FROM certificates WHERE id = ?', [$c['id']]);
        $this->assertSame(['revoked', 'Revoked on chain (admin revoked)', null], [$row['status'], $row['revoked_reason'], $row['revoked_by']]);
        $entry = $this->auditEntries('certificate.revoke')[0];
        $this->assertSame('chain_revocation', json_decode((string) $entry['context'], true)['reason']);
        $this->assertSame(['applied' => 0, 'unchanged' => 0, 'retrying' => 0, 'failed' => 0], $it->sync(), 'idempotent');
    }

    public function testAConfirmedIssueUnderAnotherKeyIsAConflictKeptForReview(): void
    {
        $chain = ChainFake::install($this, $this->db);
        $it = new IntegrityFactory($this->factory, $chain, fn (): Container => $this->container());
        $t = $it->anchoredTenancy();
        $certificate = $this->certs->certificate($t);
        $request = $it->c()->get(AnchorService::class)->prepare(ChainActions::ISSUE_CERTIFICATE, ['id' => $certificate['id']], null);
        $chain->confirm($request->id, ['key' => '0x' . str_repeat('ab', 32)]);

        $it->sync();

        $anchor = $it->c()->get(ChainAnchorRepository::class)->find($request->id);
        $this->assertSame(['key_mismatch', null], [$anchor['apply_error'], $anchor['applied_at']]);
    }
}
