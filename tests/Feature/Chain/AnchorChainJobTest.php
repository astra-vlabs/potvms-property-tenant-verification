<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Core\AuthUser;
use App\Core\Container;
use App\Core\Uuid;
use App\Jobs\AnchorChainJob;
use App\Repositories\AuditMerkleRepository;
use App\Repositories\UserRepository;
use App\Services\Chain\Abi;
use App\Services\Chain\AnchorQueueService;
use App\Services\Chain\AnchorRequest;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ReasonCodes;
use Tests\Support\CertificateFactory;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;

/**
 * The anchor-chain job (docs/CHAIN-ARCHITECTURE.md §7, §15 F2, §16): queued Path B anchors go out through the
 * bridge with the arguments decoded from their recorded calldata, and a refusal is handled in the F2 order:
 * a hash that may be mined → submitted (never resent); nothing sent → pending with back-off (TC35: the chain
 * down, records still saved and queued); already on chain → the landed transaction found and recorded, or a
 * reasoned failure; anything else → failed. Writes about one record key keep their order; audit batches are
 * built one at a time, where the chain expects them.
 */
final class AnchorChainJobTest extends FeatureTestCase
{
    private const WALLET = ChainFactory::WALLETS['tenant'];

    private ChainFake $chain;
    private Container $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = ChainFake::install($this, $this->db);
        $this->c = $this->container();
    }

    private function queue(): AnchorQueueService
    {
        return $this->c->get(AnchorQueueService::class);
    }

    private function actor(string $id): AuthUser
    {
        return AuthUser::fromRow((array) $this->c->get(UserRepository::class)->findAuthRow($id));
    }

    /**
     * @return array<string, mixed>
     */
    private function anchor(string $id): array
    {
        return (array) $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$id]);
    }

    /**
     * A queued grant_role for a tenant wallet bound by signature.
     *
     * @return array{request: AnchorRequest, user: string, binding: string}
     */
    private function grant(?int $currentRole = null, string $wallet = self::WALLET): array
    {
        $tenant = $this->factory->tenant();
        $binding = $this->chain->bindWallet($tenant['user_id'], $wallet, $currentRole);
        $request = $this->c->get(AnchorService::class)->prepare(
            ChainActions::GRANT_ROLE,
            ['id' => $binding, 'address' => $wallet],
            $this->actor($tenant['user_id']),
            ['role' => ReasonCodes::ROLE_TENANT, 'institution_id' => null, 'access_level' => 0],
        );

        return ['request' => $request, 'user' => $tenant['user_id'], 'binding' => $binding];
    }

    /**
     * A queued issue_certificate.
     *
     * @return array{request: AnchorRequest, token: string, tenancy: string}
     */
    private function issue(): array
    {
        $factory = new CertificateFactory($this->factory);
        $scenario = $factory->scenario();
        $certificate = $factory->certificate($scenario);
        $request = $this->c->get(AnchorService::class)->prepare(
            ChainActions::ISSUE_CERTIFICATE,
            ['id' => $certificate['id']],
            $this->actor($scenario['admin_id']),
        );

        return ['request' => $request, 'token' => $certificate['token'], 'tenancy' => $scenario['tenancy_id']];
    }

    public function testAGrantGoesOutWithTheWalletsOwnBindingAndIsRecordedAsSubmitted(): void
    {
        $g = $this->grant();

        $counts = $this->queue()->submitDue($this->chain->deployment);

        $this->assertSame(1, $counts['submitted']);
        [$sent] = $this->chain->requestsTo('/grant-role');
        $binding = $this->db->fetchOne('SELECT * FROM chain_accounts WHERE id = ?', [$g['binding']]);
        $this->assertSame([
            'address' => self::WALLET,
            'role' => ReasonCodes::ROLE_TENANT,
            'institutionKey' => '0x' . str_repeat('0', 64),
            'accessLevel' => 0,
            'binding' => ['message' => $binding['binding_message'], 'signature' => $binding['signature_proof']],
        ], $sent['body']);
        $anchor = $this->anchor($g['request']->id);
        $this->assertSame(['submitted', ChainFake::SYSTEM_SIGNER, 1], [$anchor['status'], $anchor['signer_address'], (int) $anchor['attempts']]);
        $this->assertMatchesRegularExpression('/^0x[0-9a-f]{64}$/', (string) $anchor['tx_hash']);
        $this->assertAudited('chain.anchor.submit', 'success', $g['request']->id);

        $this->assertSame(0, $this->queue()->submitDue($this->chain->deployment)['submitted'], 'sent once');
        $this->assertCount(1, $this->chain->requestsTo('/grant-role'));
    }

    public function testACertificateIssueSendsExactlyTheAnchoredArguments(): void
    {
        $i = $this->issue();
        $this->queue()->submitDue($this->chain->deployment);

        [$sent] = $this->chain->requestsTo('/anchor/certificate');
        $anchor = $this->anchor($i['request']->id);
        $this->assertSame(ChainKeys::certificateKey($i['token']), $sent['body']['key']);
        $this->assertSame(ChainKeys::tenancyKey($i['tenancy']), $sent['body']['tenancyKey']);
        $this->assertSame($anchor['content_hash'], $sent['body']['contentHash']);
        $this->assertSame(
            $anchor['calldata'],
            $this->chain->deployment->encodeCall('CertificateRegistry', 'issueCertificate', array_values($sent['body'])),
            'the bridge sends the calldata PHP recorded, byte for byte (F5)',
        );
    }

    public function testF2OneAHashThatMayBeMinedIsRecordedAndNeverResent(): void
    {
        $i = $this->issue();
        $tx = $this->chain->newTxHash();
        $this->chain->answerNext('/anchor/certificate', 504, [
            'error' => 'SUBMIT_UNCERTAIN', 'message' => 'The node did not answer after sending', 'txHash' => $tx, 'from' => ChainFake::SYSTEM_SIGNER,
        ]);

        $this->assertSame(1, $this->queue()->submitDue($this->chain->deployment)['submitted']);

        $anchor = $this->anchor($i['request']->id);
        $this->assertSame(['submitted', $tx, ChainFake::SYSTEM_SIGNER], [$anchor['status'], $anchor['tx_hash'], $anchor['signer_address']]);
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertCount(1, $this->chain->requestsTo('/anchor/certificate'));
    }

    /**
     * Review finding (medium, transaction-hash squatting), CHAIN-ARCHITECTURE.md §18: a user-signed anchor that claimed
     * the bridge's transaction hash (a post-back before post-backs were verified) no longer fails the system anchor
     * as 'already_anchored': the claim is released, audited, and the issue is recorded with its own transaction.
     */
    public function testAUserSignedAnchorHoldingTheBridgesHashNeverCostsTheSystemAnchorItsTransaction(): void
    {
        $i = $this->issue();
        $tx = $this->chain->newTxHash();
        // A tenant's own Path A step that was given the bridge's hash by a post-back (as stored before §18).
        $tenant = $this->factory->tenant();
        $this->chain->bindWallet($tenant['user_id'], self::WALLET, ReasonCodes::ROLE_TENANT);
        $squatter = Uuid::v4();
        $this->db->insert('chain_anchors', [
            'id' => $squatter, 'record_type' => 'tenancy', 'record_id' => $i['tenancy'], 'action' => ChainActions::REJECT_TENANCY,
            'record_key' => ChainKeys::tenancyKey($i['tenancy']), 'signing_path' => 'A', 'contract_name' => 'TenancyAttestation',
            'function_name' => 'rejectTenancy', 'calldata' => '0x12345678', 'signer_address' => self::WALLET,
            'actor_user_id' => $tenant['user_id'], 'chain_id' => 1337, 'genesis_hash' => $this->chain->deployment->genesisHash(),
            'status' => 'submitted', 'tx_hash' => $tx, 'attempts' => 1,
        ]);
        $this->chain->answerNext('/anchor/certificate', 202, ['txHash' => $tx, 'from' => ChainFake::SYSTEM_SIGNER, 'status' => 'submitted']);

        $this->queue()->submitDue($this->chain->deployment);

        $issue = $this->anchor($i['request']->id);
        $this->assertSame(['submitted', $tx, null], [$issue['status'], $issue['tx_hash'], $issue['last_error']]);
        $released = $this->anchor($squatter);
        $this->assertSame(['failed', null, 'tx_released'], [$released['status'], $released['tx_hash'], $released['last_error']]);
        $this->assertAudited('chain.anchor.release', 'denied', $squatter);
    }

    /**
     * The same finding on the "already done" path: an issue that already landed is traced to its transaction, and a
     * user's unconfirmed claim on that hash does not fail it as 'already_anchored'; the claim is taken back.
     */
    public function testAnIssueAlreadyOnChainIsTracedEvenWhenAUserClaimedItsTransaction(): void
    {
        $i = $this->issue();
        $anchor = $this->anchor($i['request']->id);
        $key = ChainKeys::certificateKey($i['token']);
        $tenancyKey = ChainKeys::tenancyKey($i['tenancy']);
        $landed = $this->chain->newTxHash();
        $tenant = $this->factory->tenant();
        $this->chain->bindWallet($tenant['user_id'], self::WALLET, ReasonCodes::ROLE_TENANT);
        $squatter = Uuid::v4();
        $this->db->insert('chain_anchors', [
            'id' => $squatter, 'record_type' => 'tenancy', 'record_id' => $i['tenancy'], 'action' => ChainActions::REJECT_TENANCY,
            'record_key' => $tenancyKey, 'signing_path' => 'A', 'contract_name' => 'TenancyAttestation',
            'function_name' => 'rejectTenancy', 'calldata' => '0x12345678', 'signer_address' => self::WALLET,
            'actor_user_id' => $tenant['user_id'], 'chain_id' => 1337, 'genesis_hash' => $this->chain->deployment->genesisHash(),
            'status' => 'failed', 'last_error' => 'sender_mismatch', 'tx_hash' => $landed, 'attempts' => 1,
        ]);
        $this->chain->onView('CertificateRegistry', 'recordOf', static fn (array $args): array => [$anchor['content_hash'], $tenancyKey]);
        $this->chain->addLog('CertificateRegistry', 'CertificateIssued', [
            'key' => $key, 'tenancyKey' => $tenancyKey, 'contentHash' => $anchor['content_hash'], 'issuedAt' => 1, 'expiresAt' => 2,
        ], $landed, 57);
        $this->chain->answerNext(
            '/anchor/certificate',
            409,
            ['error' => 'CONTRACT_REVERT', 'revert' => ['name' => 'CertificateExists'], 'message' => 'reverted'],
        );

        $this->assertSame(1, $this->queue()->submitDue($this->chain->deployment)['reconciled']);

        $settled = $this->anchor($i['request']->id);
        $this->assertSame(['submitted', $landed, null], [$settled['status'], $settled['tx_hash'], $settled['last_error']]);
        $this->assertSame([null, 'tx_released'], [$this->anchor($squatter)['tx_hash'], $this->anchor($squatter)['last_error']]);
        $this->assertAudited('chain.anchor.release', 'denied', $squatter);
    }

    public function testF2TwoNothingSentStaysPendingWithBackOff(): void
    {
        $i = $this->issue();
        $other = $this->issue();
        $this->chain->answerNext('/anchor/certificate', 503, ['error' => 'CHAIN_UNREACHABLE', 'message' => 'The chain is not reachable']);

        $counts = $this->queue()->submitDue($this->chain->deployment);

        $this->assertSame(2, $counts['rescheduled']);
        $this->assertCount(1, $this->chain->requestsTo('/anchor/certificate'), 'the rest of the run waits without calling');
        $this->assertSame('bridge_unavailable', $this->anchor($other['request']->id)['last_error']);
        $anchor = $this->anchor($i['request']->id);
        $this->assertSame(
            ['pending', 1, 'bridge_unavailable', null],
            [$anchor['status'], (int) $anchor['attempts'], $anchor['last_error'], $anchor['tx_hash']],
        );
        $wait = (int) $this->db->fetchValue(
            'SELECT TIMESTAMPDIFF(SECOND, NOW(), next_attempt_at) FROM chain_anchors WHERE id = ?',
            [$i['request']->id],
        );
        $this->assertGreaterThanOrEqual(AnchorQueueService::BACKOFF_SECONDS[0] - 2, $wait);
        $this->assertSame([], $this->c->get(\App\Repositories\ChainAnchorRepository::class)->dueForSubmission(10), 'not due before its back-off');

        // Paused is transient too: the protective pause lifts and the anchor goes out later.
        $this->db->run('UPDATE chain_anchors SET next_attempt_at = NOW() WHERE id = ?', [$i['request']->id]);
        $this->chain->answerNext(
            '/anchor/certificate',
            409,
            ['error' => 'CONTRACT_REVERT', 'revert' => ['name' => 'Paused'], 'message' => 'reverted'],
        );
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertSame(
            ['pending', 2, 'Paused'],
            [
                $this->anchor($i['request']->id)['status'],
                (int) $this->anchor($i['request']->id)['attempts'],
                $this->anchor($i['request']->id)['last_error'],
            ],
        );
        $this->assertSame(60 - 30, AnchorQueueService::backoff(2) - AnchorQueueService::backoff(1), 'back-off grows');
        $this->assertSame(3600, AnchorQueueService::backoff(99));
    }

    public function testTheChainDownKeepsEveryRecordQueuedWithoutHammeringTheBridge(): void
    {
        $first = $this->issue();
        $second = $this->issue();
        $this->chain->chainDown();

        $counts = $this->queue()->submitDue($this->chain->deployment);

        $this->assertSame(2, $counts['rescheduled']);
        $this->assertCount(1, $this->chain->bridgeRequests, 'one refused call; the rest wait without calling (TC35)');
        foreach ([$first, $second] as $i) {
            $this->assertSame(
                ['pending', 'bridge_unavailable'],
                [$this->anchor($i['request']->id)['status'], $this->anchor($i['request']->id)['last_error']],
            );
        }
        $this->assertStringContainsString('audit batch: chain_unreachable', $this->c->get(AnchorChainJob::class)->run());

        $this->chain->chainUp();
        $this->db->run('UPDATE chain_anchors SET next_attempt_at = NOW() WHERE status = ?', ['pending']);
        $this->assertSame(2, $this->queue()->submitDue($this->chain->deployment)['submitted']);
    }

    public function testF2ThreeAnIssueAlreadyOnChainRecordsTheLandedTransaction(): void
    {
        $i = $this->issue();
        $anchor = $this->anchor($i['request']->id);
        $key = ChainKeys::certificateKey($i['token']);
        $tenancyKey = ChainKeys::tenancyKey($i['tenancy']);
        $landed = $this->chain->newTxHash();
        $this->chain->onView('CertificateRegistry', 'recordOf', static fn (array $args): array => [$anchor['content_hash'], $tenancyKey]);
        $this->chain->addLog('CertificateRegistry', 'CertificateIssued', [
            'key' => $key, 'tenancyKey' => $tenancyKey, 'contentHash' => $anchor['content_hash'], 'issuedAt' => 1, 'expiresAt' => 2,
        ], $landed, 57);
        $this->chain->answerNext(
            '/anchor/certificate',
            409,
            ['error' => 'CONTRACT_REVERT', 'revert' => ['name' => 'CertificateExists'], 'message' => 'reverted'],
        );

        $counts = $this->queue()->submitDue($this->chain->deployment);

        $this->assertSame(1, $counts['reconciled']);
        $settled = $this->anchor($i['request']->id);
        $this->assertSame(
            ['submitted', $landed, ChainFake::SYSTEM_SIGNER],
            [$settled['status'], $settled['tx_hash'], $settled['signer_address']],
            'recorded as submitted, never as confirmed: the indexer checks it like any other'
        );
    }

    public function testF2ThreeAnIssueWhoseChainRecordDiffersOrCannotBeTracedFails(): void
    {
        $mismatch = $this->issue();
        $this->chain->onView(
            'CertificateRegistry',
            'recordOf',
            static fn (array $args): array => ['0x' . str_repeat('ab', 32), '0x' . str_repeat('cd', 32)],
        );
        $this->chain->answerNext(
            '/anchor/certificate',
            409,
            ['error' => 'CONTRACT_REVERT', 'revert' => ['name' => 'CertificateExists'], 'message' => 'reverted'],
        );
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertSame(
            ['failed', 'record_mismatch'],
            [$this->anchor($mismatch['request']->id)['status'], $this->anchor($mismatch['request']->id)['last_error']],
        );
        $this->assertAudited('chain.anchor.submit', 'failed', $mismatch['request']->id);

        $untraced = $this->issue();
        $row = $this->anchor($untraced['request']->id);
        $this->chain->onView(
            'CertificateRegistry',
            'recordOf',
            static fn (array $args): array => [$row['content_hash'], ChainKeys::tenancyKey($untraced['tenancy'])],
        );
        $this->chain->answerNext(
            '/anchor/certificate',
            409,
            ['error' => 'CONTRACT_REVERT', 'revert' => ['name' => 'CertificateExists'], 'message' => 'reverted'],
        );
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertSame('already_done_untraced', $this->anchor($untraced['request']->id)['last_error']);
    }

    public function testF2ThreeAGrantAlreadyHeldIsTracedOrFailsOnAnotherRole(): void
    {
        $g = $this->grant();
        $landed = $this->chain->newTxHash();
        $this->chain->onView(
            'POTVMSRegistry',
            'memberOf',
            static fn (array $args): array => [[ReasonCodes::ROLE_TENANT, 0, '0x' . str_repeat('0', 64)]],
        );
        $this->chain->addLog('POTVMSRegistry', 'RoleGranted', [
            'account' => self::WALLET, 'role' => ReasonCodes::ROLE_TENANT, 'institutionKey' => '0x' . str_repeat('0', 64), 'accessLevel' => 0,
        ], $landed, 12);
        $this->chain->answerNext(
            '/grant-role',
            409,
            ['error' => 'CONTRACT_REVERT', 'revert' => ['name' => 'RoleAlreadyAssigned'], 'message' => 'reverted'],
        );
        $this->assertSame(1, $this->queue()->submitDue($this->chain->deployment)['reconciled']);
        $this->assertSame($landed, $this->anchor($g['request']->id)['tx_hash']);

        $other = $this->grant(null, ChainFactory::WALLETS['tenant_b']);
        $this->chain->onView(
            'POTVMSRegistry',
            'memberOf',
            static fn (array $args): array => [[ReasonCodes::ROLE_LANDLORD, 0, '0x' . str_repeat('11', 32)]],
        );
        $this->chain->answerNext(
            '/grant-role',
            409,
            ['error' => 'CONTRACT_REVERT', 'revert' => ['name' => 'RoleAlreadyAssigned'], 'message' => 'reverted'],
        );
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertSame(
            ['failed', 'role_mismatch'],
            [$this->anchor($other['request']->id)['status'], $this->anchor($other['request']->id)['last_error']],
        );
    }

    public function testF2ThreeARevocationAlreadyDoneIsTraced(): void
    {
        $tenant = $this->factory->tenant();
        $binding = $this->chain->bindWallet($tenant['user_id'], self::WALLET, ReasonCodes::ROLE_TENANT);
        $request = $this->c->get(AnchorService::class)->prepare(ChainActions::REVOKE_ROLE, ['id' => $binding, 'address' => self::WALLET], null);
        $landed = $this->chain->newTxHash();
        $this->chain->onView('POTVMSRegistry', 'roleOf', static fn (array $args): array => [0]);
        $this->chain->addLog(
            'POTVMSRegistry',
            'RoleRevoked',
            ['account' => self::WALLET, 'role' => 5, 'institutionKey' => '0x' . str_repeat('0', 64)],
            $landed,
            20,
        );
        $this->chain->answerNext(
            '/revoke-role',
            409,
            ['error' => 'CONTRACT_REVERT', 'revert' => ['name' => 'NoRoleAssigned'], 'message' => 'reverted'],
        );

        $this->assertSame(1, $this->queue()->submitDue($this->chain->deployment)['reconciled']);
        $this->assertSame(['submitted', $landed], [$this->anchor($request->id)['status'], $this->anchor($request->id)['tx_hash']]);
        $this->assertSame([['address' => self::WALLET]], array_column($this->chain->requestsTo('/revoke-role'), 'body'));
    }

    public function testF2FourAnyOtherRefusalIsAPermanentFailure(): void
    {
        $i = $this->issue();
        $this->chain->answerNext(
            '/anchor/certificate',
            409,
            ['error' => 'CONTRACT_REVERT', 'revert' => ['name' => 'TenancyNotActive'], 'message' => 'reverted'],
        );
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertSame(
            ['failed', 'TenancyNotActive'],
            [$this->anchor($i['request']->id)['status'], $this->anchor($i['request']->id)['last_error']],
        );

        $j = $this->issue();
        $this->chain->answerNext('/anchor/certificate', 400, ['error' => 'INVALID_ARGS', 'message' => 'bad <script>']);
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertSame('invalid_args', $this->anchor($j['request']->id)['last_error'], 'a fixed code, never the message');
    }

    public function testAnIssueAheadOfTheChainsClockWaitsInsteadOfFailingForGood(): void
    {
        // End-to-end finding: the bridge preflights on the latest block. On an idle chain, or between a live chain's
        // blocks, that block is older than a certificate issued a moment ago, and the contract answers InvalidValidity
        // (issuedAt later than block.timestamp). That means "not yet": the anchor waits and goes out later.
        $i = $this->issue();
        $args = Abi::decodeFunctionCall(
            $this->chain->deployment->function('CertificateRegistry', 'issueCertificate'),
            (string) $this->anchor($i['request']->id)['calldata'],
        );
        $this->chain->blockTime((int) $args['issuedAt'] - 90);
        $invalid = ['error' => 'CONTRACT_REVERT', 'revert' => ['name' => 'InvalidValidity'], 'message' => 'reverted'];
        $this->chain->answerNext('/anchor/certificate', 409, $invalid);

        $counts = $this->queue()->submitDue($this->chain->deployment);

        $this->assertSame([0, 1, 0], [$counts['failed'], $counts['rescheduled'], $counts['submitted']]);
        $anchor = $this->anchor($i['request']->id);
        $this->assertSame(['pending', 'chain_clock_behind', 1], [$anchor['status'], $anchor['last_error'], (int) $anchor['attempts']]);
        $this->assertNotNull($anchor['next_attempt_at']);

        // Once the chain's clock has passed the issue time, the next attempt goes out.
        $this->chain->blockTime((int) $args['issuedAt'] + 5);
        $this->db->run('UPDATE chain_anchors SET next_attempt_at = NOW() WHERE id = ?', [$i['request']->id]);
        $this->assertSame(1, $this->queue()->submitDue($this->chain->deployment)['submitted']);
        $this->assertSame('submitted', $this->anchor($i['request']->id)['status']);

        // The contract's other InvalidValidity (the chain's clock is NOT behind: e.g. an expiry already past) stays a
        // permanent failure.
        $j = $this->issue();
        $this->chain->blockTime(time() + 3600);
        $this->chain->answerNext('/anchor/certificate', 409, $invalid);
        $this->queue()->submitDue($this->chain->deployment);
        $failed = $this->anchor($j['request']->id);
        $this->assertSame(['failed', 'InvalidValidity'], [$failed['status'], $failed['last_error']]);
    }

    public function testAGrantWithoutASignedBindingOrForAChangedBindingFails(): void
    {
        $tenant = $this->factory->tenant();
        $demo = (new ChainFactory($this->factory))->bind($tenant['user_id'], self::WALLET);
        $request = $this->c->get(AnchorService::class)->prepare(ChainActions::GRANT_ROLE, ['id' => $demo, 'address' => self::WALLET], null, [
            'role' => ReasonCodes::ROLE_TENANT, 'institution_id' => null, 'access_level' => 0,
        ]);
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertSame('binding_missing', $this->anchor($request->id)['last_error']);
        $this->assertSame([], $this->chain->requestsTo('/grant-role'), 'the secret alone never enrols a wallet (F1)');

        $this->db->run('DELETE FROM chain_accounts WHERE id = ?', [$demo]);
        $g = $this->grant();
        $this->db->run('UPDATE chain_accounts SET user_id = ? WHERE id = ?', [$this->factory->tenant()['user_id'], $g['binding']]);
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertSame('binding_changed', $this->anchor($g['request']->id)['last_error']);
    }

    public function testWritesAboutOneRecordKeepTheirOrderAndStaleChainsAreClosed(): void
    {
        $g = $this->grant();
        $revoke = $this->c->get(AnchorService::class)->prepare(ChainActions::REVOKE_ROLE, ['id' => $g['binding'], 'address' => self::WALLET], null);
        $this->db->run('UPDATE chain_anchors SET created_at = DATE_ADD(created_at, INTERVAL 1 SECOND) WHERE id = ?', [$revoke->id]);
        $this->chain->answerNext('/grant-role', 503, ['error' => 'CHAIN_UNREACHABLE', 'message' => 'down']);

        $counts = $this->queue()->submitDue($this->chain->deployment);

        $this->assertSame([1, 1], [$counts['rescheduled'], $counts['deferred']]);
        $this->assertSame([], $this->chain->requestsTo('/revoke-role'), 'the revocation waits for the grant it follows');

        $stale = $this->issue();
        $this->db->run('UPDATE chain_anchors SET genesis_hash = ? WHERE id = ?', ['0x' . str_repeat('7', 64), $stale['request']->id]);
        $this->queue()->submitDue($this->chain->deployment);
        $this->assertSame(
            ['failed', 'stale_chain'],
            [$this->anchor($stale['request']->id)['status'], $this->anchor($stale['request']->id)['last_error']],
        );
    }

    public function testAuditBatchesAreBuiltOneAtATimeWhereTheChainExpectsThem(): void
    {
        $merkle = $this->c->get(AuditMerkleRepository::class);
        // Every committed audit row counts as collected (inside this test's transaction), then two new ones.
        $this->db->run(
            'INSERT INTO audit_merkle_leaves (seq, audit_log_id, leaf_hash)
             SELECT ? + ROW_NUMBER() OVER (ORDER BY a.created_at, a.id), a.id, ?
               FROM audit_logs a WHERE NOT EXISTS (SELECT 1 FROM audit_merkle_leaves l WHERE l.audit_log_id = a.id)',
            [$merkle->lastSeq(), '0x' . str_repeat('0', 64)],
        );
        foreach ([1, 2] as $i) {
            $this->db->insert('audit_logs', [
                'id' => Uuid::v4(), 'actor_role' => 'system', 'action' => 'test.chain.job', 'outcome' => 'success',
                'created_at' => sprintf('2000-01-01 00:00:00.%06d', $i),
            ]);
        }
        $queue = $this->queue();
        $next = $merkle->lastSeq() + 1;

        $this->chain->onView('AuditAnchor', 'nextSeq', static fn (array $args): array => [$next + 5]);
        $this->assertSame(
            'seq_mismatch',
            $queue->scheduleAuditBatch($this->chain->deployment),
            'this chain and the database disagree: nothing built',
        );

        $this->chain->onView('AuditAnchor', 'nextSeq', static fn (array $args): array => [$next]);
        $this->assertSame('built', $queue->scheduleAuditBatch($this->chain->deployment));
        $batch = (array) $merkle->batchStartingAt($next);
        $this->assertSame(2, (int) $batch['leaf_count']);
        $anchor = $this->anchor((string) $batch['anchor_id']);
        $this->assertNotNull($anchor['next_attempt_at'], 'queued for this job');
        $this->assertSame('waiting', $queue->scheduleAuditBatch($this->chain->deployment), 'one unsettled batch at a time');

        $queue->submitDue($this->chain->deployment);
        [$sent] = $this->chain->requestsTo('/anchor/batch');
        $this->assertSame(['root' => $batch['merkle_root'], 'fromSeq' => $next, 'toSeq' => $next + 1, 'count' => 2], $sent['body']);
        $this->chain->confirm((string) $batch['anchor_id']);
        $this->chain->onView('AuditAnchor', 'nextSeq', static fn (array $args): array => [$next + 2]);
        $this->assertSame('interval', $queue->scheduleAuditBatch($this->chain->deployment), 'at most every chain.audit_batch_seconds');

        // A reset chain expects the first seq again: the batches it has not anchored are re-anchored first.
        $this->db->run('UPDATE chain_anchors SET status = ? WHERE id = ?', ['orphaned', $batch['anchor_id']]);
        $this->chain->onView('AuditAnchor', 'nextSeq', static fn (array $args): array => [$next]);
        $this->assertSame('reanchor', $queue->scheduleAuditBatch($this->chain->deployment));
        $this->assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_anchors WHERE record_id = ?', [$batch['id']]));
    }

    public function testTheJobSaysWhatItDidAndNothingWithoutADeployment(): void
    {
        $this->grant();
        $summary = $this->c->get(AnchorChainJob::class)->run();
        $this->assertStringStartsWith('anchors: submitted 1, reconciled 0', $summary);

        $this->onEachContainer(static function (Container $c): void {
            $c->set(ChainDeployment::class, static fn (): ChainDeployment => throw new ChainDeploymentException('No chain deployment'));
        });
        $this->assertSame('no chain deployment; nothing sent', $this->container()->get(AnchorChainJob::class)->run());
    }
}
