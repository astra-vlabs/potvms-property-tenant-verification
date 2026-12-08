<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Core\Container;
use App\Core\Crypto;
use App\Repositories\ChainAccountRepository;
use App\Repositories\ChainRecordRepository;
use App\Services\Chain\Abi;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRecordBuilder;
use App\Services\Chain\ChainSeedPlanner;
use App\Services\Chain\RecordCanonicaliser;
use Tests\Support\ChainFactory;
use Tests\Support\ChainTestDeployment;
use Tests\Support\FeatureTestCase;

/**
 * The demo chain seed plan (CHAIN-ARCHITECTURE.md §13, bin/chain-seed-plan.php) built from a factory
 * register, without a chain: which records go on chain and how (live two-party flows, imports), the
 * order the contracts require, the pending anchors it inserts, what it skips and why, idempotency per
 * chain instance, and recording a seed-demo.js result (--apply).
 */
final class ChainSeedPlannerTest extends FeatureTestCase
{
    private Container $c;

    /** @var array<string, mixed> */
    private array $s;

    private ChainDeployment $deployment;

    /** @var array<string, mixed> */
    private array $plan;

    /** @var list<array<string, mixed>> steps with their anchor row under 'anchor' */
    private array $steps;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->container();
        $this->s = (new ChainFactory($this->factory))->demoScenario();
        $this->deployment = ChainTestDeployment::make(['genesisHash' => '0x' . bin2hex(random_bytes(32))]);
    }

    public function testEveryRecordGetsTheStepsItsStateAndItsPartiesAllow(): void
    {
        $this->build();
        $expected = [
            'p_live' => ['anchor_property', 'endorse_property'],
            'p_pending' => ['anchor_property'],
            'p_import' => ['import_property'],
            'p_multi' => ['anchor_property', 'endorse_property'],
            't_live' => ['propose_tenancy', 'confirm_tenancy'],
            't_import' => ['import_tenancy'],
            't_ended' => ['import_tenancy'],
            't_terminated' => ['import_tenancy'],
            't_awaiting' => ['propose_tenancy'],
            't_rejected' => ['propose_tenancy', 'reject_tenancy'],
            'c_live' => ['issue_certificate'],
            'c_expired' => ['import_certificate'],
            'c_admin_revoked' => ['import_certificate'],
            'c_revoked' => ['import_certificate'],
            'c_import' => ['import_certificate'],
            'z_pending' => ['request_access'],
            'z_approved' => ['request_access', 'decide_access'],
            'z_extended' => ['request_access', 'decide_access', 'extend_access'],
            'z_denied' => ['request_access', 'decide_access'],
            'z_revoked' => ['request_access', 'decide_access', 'revoke_access'],
        ];
        foreach ($expected as $name => $actions) {
            $this->assertSame($actions, array_column($this->stepsFor($this->s[$name]), 'action'), $name);
        }
        foreach (['council', 'landlord', 'tenant', 'verifier', 'officer', 'supervisor', 'auditor'] as $wallet) {
            $this->assertSame(['grant_role'], array_column($this->stepsFor($this->s['binding_' . $wallet]), 'action'), $wallet);
        }
        foreach (['council_inst', 'landlord_inst', 'landlord_b_inst', 'bank', 'zrp_inst'] as $institution) {
            $this->assertSame(['commit_institution'], array_column($this->stepsFor($this->s[$institution]), 'action'), $institution);
        }
        $last = $this->steps[count($this->steps) - 1];
        $this->assertSame(ChainActions::SEAL_IMPORTS, $last['action']);
        $this->assertSame(1, count(array_filter($this->steps, static fn (array $s): bool => $s['action'] === ChainActions::SEAL_IMPORTS)));
        // The deployer is PLATFORM_ADMIN from the registry constructor: no grant, and it signs the seal.
        $this->assertSame([ChainActions::SEAL_IMPORTS], array_column($this->stepsFor($this->s['binding_admin']), 'action'));
    }

    public function testWhatCannotBeAnchoredHonestlyIsSkippedWithAReason(): void
    {
        $this->build();
        $skipped = [];
        foreach ($this->plan['skipped'] as $skip) {
            $skipped[$skip['recordId']] = $skip['reason'];
        }
        $reasons = [
            'binding_tenant_b' => 'identity is not checked',
            't_awaiting_c' => 'tenant holds no demo wallet',
            't_draft' => 'draft',
            't_unendorsed' => 'not endorsed on chain',
            't_lapsed' => 'lapsed',
            't_overlap' => 'overlap',
            'c_orphan' => 'tenancy is not on chain',
            'z_expired' => 'already expired',
            'z_officer2' => 'officer holds no demo wallet',
            'z_no_extension' => 'no approved extension',
        ];
        foreach ($reasons as $name => $fragment) {
            $id = $this->s[$name];
            $this->assertArrayHasKey($id, $skipped, $name . ' is skipped');
            $this->assertStringContainsString($fragment, $skipped[$id], $name);
            $this->assertSame([], $this->stepsFor($id), $name . ' has no step');
        }
        $this->assertSame(count($this->plan['skipped']), $this->plan['counts']['skipped']);
    }

    public function testStepsFollowTheContractsOrder(): void
    {
        $this->build();
        $phase = array_flip(ChainSeedPlanner::PHASES);
        $previous = -1;
        $firstBySigner = [];
        $grantAt = [];
        $sealAt = null;
        foreach ($this->steps as $i => $step) {
            $this->assertSame($i + 1, $step['step']);
            $this->assertGreaterThanOrEqual($previous, $phase[$step['phase']], 'phases never go back');
            $previous = $phase[$step['phase']];
            if ($step['action'] === ChainActions::GRANT_ROLE) {
                $granted = Abi::decodeFunctionCall($this->deployment->function('POTVMSRegistry', 'grantRole'), $step['data']);
                $grantAt[strtolower((string) $granted['account'])] = $i;
            }
            if ($step['signingPath'] === 'A') {
                $firstBySigner[$step['from']] ??= $i;
            }
            if ($step['action'] === ChainActions::SEAL_IMPORTS) {
                $sealAt = $i;
            }
        }
        foreach ($firstBySigner as $signer => $first) {
            $this->assertArrayHasKey($signer, $grantAt, 'every Path A signer is granted its role');
            $this->assertLessThan($first, $grantAt[$signer], 'roles before actions');
        }
        foreach ($this->steps as $i => $step) {
            if (str_starts_with($step['action'], 'import_')) {
                $this->assertLessThan($sealAt, $i, 'imports before sealImports');
            }
        }

        $at = fn (string $name, string $action): int => $this->indexOf($this->s[$name], $action);
        // Properties anchored and endorsed before tenancies are proposed or imported ACTIVE on them.
        $this->assertLessThan($at('p_live', 'endorse_property'), $at('p_live', 'anchor_property'));
        $this->assertLessThan($at('t_live', 'propose_tenancy'), $at('p_live', 'endorse_property'));
        $this->assertLessThan($at('t_awaiting', 'propose_tenancy'), $at('p_multi', 'endorse_property'));
        $this->assertLessThan($at('t_import', 'import_tenancy'), $at('p_import', 'import_property'));
        // The tenant confirms after the proposal; certificates follow their tenancy's activation.
        $this->assertLessThan($at('t_live', 'confirm_tenancy'), $at('t_live', 'propose_tenancy'));
        $this->assertLessThan($at('t_rejected', 'reject_tenancy'), $at('t_rejected', 'propose_tenancy'));
        $this->assertLessThan($at('c_live', 'issue_certificate'), $at('t_live', 'confirm_tenancy'));
        $this->assertLessThan($at('c_import', 'import_certificate'), $at('t_import', 'import_tenancy'));
        $this->assertLessThan($at('c_revoked', 'import_certificate'), $at('t_ended', 'import_tenancy'));
        // ZRP: request, then decide, then extend or revoke.
        $this->assertLessThan($at('z_extended', 'decide_access'), $at('z_extended', 'request_access'));
        $this->assertLessThan($at('z_extended', 'extend_access'), $at('z_extended', 'decide_access'));
        $this->assertLessThan($at('z_revoked', 'revoke_access'), $at('z_revoked', 'decide_access'));
    }

    public function testEachStepHasAPendingAnchorWithItsCommitmentKeysCalldataAndSigner(): void
    {
        $this->build();
        $crypto = $this->c->get(Crypto::class);
        $builder = $this->c->get(ChainRecordBuilder::class);
        $records = $this->c->get(ChainRecordRepository::class);
        $users = [];
        foreach ($this->c->get(ChainAccountRepository::class)->bindings() as $binding) {
            $users[$binding['address']] = $binding['user_id'];
        }
        $this->assertCount(count($this->steps), array_filter($this->steps, static fn (array $s): bool => $s['anchor'] !== null));

        foreach ($this->steps as $step) {
            $a = $step['anchor'];
            $spec = ChainActions::describe($step['action']);
            $this->assertSame('pending', $a['status']);
            $this->assertSame(0, (int) $a['attempts']);
            $this->assertNull($a['next_attempt_at'], 'seed anchors are sent by seed-demo.js, never by the anchor job');
            $this->assertNull($a['tx_hash']);
            $this->assertSame($this->deployment->genesisHash(), $a['genesis_hash']);
            $this->assertSame(1337, (int) $a['chain_id']);
            $this->assertSame([$spec['contract'], $spec['function'], $spec['signing_path'], $spec['record_type']], [
                $a['contract_name'], $a['function_name'], $a['signing_path'], $a['record_type'],
            ]);
            $this->assertSame($step['data'], $a['calldata']);
            $this->assertSame($step['from'], $a['signer_address']);
            $this->assertSame($users[$step['from']] ?? null, $a['actor_user_id']);
            $this->assertSame($this->deployment->address($spec['contract']), $step['to']);
            if ($spec['signing_path'] === 'B') {
                $this->assertSame(ChainFactory::WALLETS['admin'], $step['from'], 'the system signs with the deployer');
            }

            // The record key is the one the contracts and the indexer see.
            $expectedKey = match ($a['record_type']) {
                'property' => ChainKeys::propertyKey($a['record_id']),
                'tenancy' => ChainKeys::tenancyKey($a['record_id']),
                'zrp_request' => ChainKeys::zrpRequestKey($a['record_id']),
                'institution' => ChainKeys::institutionKey($a['record_id']),
                'certificate' => $builder->certificateKey((array) $records->certificate($a['record_id'])),
                'account' => ChainActions::addressKey($step['action'] === ChainActions::GRANT_ROLE
                    ? (string) Abi::decodeFunctionCall($this->deployment->function('POTVMSRegistry', 'grantRole'), $a['calldata'])['account']
                    : $step['from']),
            };
            $this->assertSame($expectedKey, $a['record_key'], $step['label']);

            $args = Abi::decodeFunctionCall($this->deployment->function($spec['contract'], $spec['function']), $a['calldata']);
            if (!in_array($step['action'], [ChainActions::GRANT_ROLE, ChainActions::SEAL_IMPORTS, ChainActions::IMPORT_TENANCY], true)) {
                $this->assertSame($a['record_key'], $args[array_key_first($args)], 'the key is the first argument');
            }

            // Content-committing anchors hold the salt and the encrypted canonical JSON that hashes to the commitment.
            if ($a['salt'] !== null) {
                $canonical = $crypto->decrypt((string) $a['canonical_encrypted']);
                $record = json_decode($canonical, true, 512, JSON_THROW_ON_ERROR);
                $this->assertSame($a['content_hash'], RecordCanonicaliser::hashRecord($record));
                $this->assertSame($canonical, RecordCanonicaliser::canonicaliseRecord($record));
                $this->assertSame($a['salt'], $record['salt']);
                $this->assertSame($a['record_type'], $record['t']);
                $this->assertSame($a['record_id'], $record['id']);
                $this->assertContains($a['content_hash'], array_values(self::flatten($args)), 'the commitment is in the calldata');
            }
        }
    }

    public function testAttestationDigestsAndArgumentsMatchTheDatabaseRows(): void
    {
        $this->build();
        $records = $this->c->get(ChainRecordRepository::class);
        $fn = fn (string $contract, string $name, array $anchor): array
            => Abi::decodeFunctionCall($this->deployment->function($contract, $name), $anchor['calldata']);
        $w = ChainFactory::WALLETS;

        // Tenancy: the tenant confirms exactly the proposal digest POTVMS computes from its own row.
        [$propose, $confirm] = array_column($this->stepsFor($this->s['t_live']), 'anchor');
        $proposed = $fn('TenancyAttestation', 'proposeTenancy', $propose);
        $digest = ChainRecordBuilder::tenancyProposalDigest((array) $records->tenancy($this->s['t_live']), $w['tenant'], $propose['content_hash']);
        $this->assertSame($digest, $propose['expected_digest']);
        $this->assertSame($digest, $confirm['expected_digest']);
        $this->assertSame(['key' => $confirm['record_key'], 'expectedDigest' => $digest], $fn('TenancyAttestation', 'confirmTenancy', $confirm));
        $this->assertSame($w['tenant'], $proposed['tenant']);
        $this->assertSame($w['landlord'], $propose['signer_address']);
        $this->assertSame($w['tenant'], $confirm['signer_address']);
        $this->assertSame(0, $proposed['endDate']);
        $this->assertSame(ChainKeys::dateToChain(date('Y-m-d', strtotime('-200 days'))), $proposed['startDate']);
        $this->assertSame(ChainKeys::spaceKey($this->s['p_live'], null), $proposed['spaceKey']);

        // Endorsement pins the stand hash and commitment the landlord anchored.
        [$anchor, $endorse] = array_column($this->stepsFor($this->s['p_multi']), 'anchor');
        $this->assertSame(
            array_values($fn('PropertyAnchor', 'anchorProperty', $anchor)),
            array_values($fn('PropertyAnchor', 'endorseProperty', $endorse)),
        );
        $this->assertSame($w['council'], $endorse['signer_address']);
        $imported = $fn('PropertyAnchor', 'importProperty', $this->stepsFor($this->s['p_import'])[0]['anchor']);
        $this->assertSame(['0x0000000000000000000000000000000000000000', true], [$imported['manager'], $imported['endorsed']]);

        // Imports carry the historical end and its reason code; an active import has no tenant wallet.
        $import = static fn (array $args): array => $args['r'];
        $ended = $import($fn('TenancyAttestation', 'importTenancy', $this->stepsFor($this->s['t_ended'])[0]['anchor']));
        $this->assertSame([ChainKeys::datetimeToChain('2024-12-31 17:30:00'), 1], [$ended['endedAt'], $ended['endReason']]);
        $terminated = $import($fn('TenancyAttestation', 'importTenancy', $this->stepsFor($this->s['t_terminated'])[0]['anchor']));
        $this->assertSame(2, $terminated['endReason']);
        $this->assertSame(ChainKeys::spaceKey($this->s['p_multi'], $this->s['u1']), $terminated['spaceKey']);
        $active = $import($fn('TenancyAttestation', 'importTenancy', $this->stepsFor($this->s['t_import'])[0]['anchor']));
        $this->assertSame([0, 0, '0x0000000000000000000000000000000000000000'], [$active['endedAt'], $active['endReason'], $active['tenant']]);

        // Certificates: issued live on the two-party tenancy; imported history keeps revocations and reasons.
        $issued = $fn('CertificateRegistry', 'issueCertificate', $this->stepsFor($this->s['c_live'])[0]['anchor']);
        $this->assertSame(ChainKeys::tenancyKey($this->s['t_live']), $issued['tenancyKey']);
        $revocations = [];
        foreach (['c_admin_revoked' => 3, 'c_revoked' => 1, 'c_import' => 0, 'c_expired' => 0] as $name => $reason) {
            $args = $fn('CertificateRegistry', 'importCertificate', $this->stepsFor($this->s[$name])[0]['anchor']);
            $revocations[$name] = $args['revokeReason'];
            $this->assertSame($reason === 0, $args['revokedAt'] === 0, $name);
        }
        $this->assertSame(['c_admin_revoked' => 3, 'c_revoked' => 1, 'c_import' => 0, 'c_expired' => 0], $revocations);

        // ZRP: the supervisor decides exactly the request digest of the officer's request.
        [$request, $decide] = array_column($this->stepsFor($this->s['z_approved']), 'anchor');
        $row = (array) $records->zrpRequest($this->s['z_approved']);
        $requestDigest = ChainRecordBuilder::zrpRequestDigest($row, $w['officer'], $request['content_hash']);
        $asked = $fn('InvestigativeAccess', 'requestAccess', $request);
        $this->assertSame([$request['content_hash'], 7, ChainKeys::datetimeToChain((string) $row['requested_expires_at'])], [
            $asked['docketHash'], $asked['scopeMask'], $asked['expiresAt'],
        ]);
        $decided = $fn('InvestigativeAccess', 'decide', $decide);
        $this->assertSame([$requestDigest, true, 3, ChainKeys::datetimeToChain((string) $row['expires_at'])], [
            $decided['expectedRequestDigest'], $decided['approved'], $decided['narrowedScopeMask'], $decided['narrowedExpiresAt'],
        ]);
        $this->assertSame($requestDigest, $decide['expected_digest']);
        $this->assertSame([$w['officer'], $w['supervisor']], [$request['signer_address'], $decide['signer_address']]);

        [, $decideExtended, $extend] = array_column($this->stepsFor($this->s['z_extended']), 'anchor');
        $this->assertSame(0, $fn('InvestigativeAccess', 'decide', $decideExtended)['narrowedExpiresAt']);
        $extendedRow = (array) $records->zrpRequest($this->s['z_extended']);
        $newExpiry = $fn('InvestigativeAccess', 'extend', $extend)['newExpiresAt'];
        $this->assertSame(ChainKeys::datetimeToChain((string) $extendedRow['expires_at']), $newExpiry);
        $denied = $fn('InvestigativeAccess', 'decide', $this->stepsFor($this->s['z_denied'])[1]['anchor']);
        $this->assertSame([false, 0, 0], [$denied['approved'], $denied['narrowedScopeMask'], $denied['narrowedExpiresAt']]);
    }

    public function testNoPersonalDataReachesThePlanOrTheChainFacingColumns(): void
    {
        $this->build();
        $public = json_encode($this->plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        foreach ($this->steps as $step) {
            $a = $step['anchor'];
            $public .= $a['calldata'] . $a['record_key'] . $a['content_hash'] . $a['expected_digest'] . $a['salt'] . $a['canonical_encrypted'];
        }
        $public = strtolower($public);
        foreach ($this->s['secrets'] as $secret) {
            $this->assertStringNotContainsString(strtolower($secret), $public);
            $this->assertStringNotContainsString(bin2hex($secret), $public, 'nor hex-encoded');
            $this->assertStringNotContainsString(substr(ChainKeys::hashText($secret), 2), $public, 'nor as a bare unsalted hash');
        }
    }

    public function testPlanningAgainForTheSameChainChangesNothing(): void
    {
        $this->build();
        $count = (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_anchors WHERE genesis_hash = ?', [$this->deployment->genesisHash()]);
        $this->assertSame(count($this->steps), $count);

        $again = $this->planner()->plan($this->deployment, time());

        $this->assertSame('already_planned', $again['status']);
        $this->assertSame($count, $again['anchors']);
        $this->assertSame(['pending' => $count], $again['statuses']);
        $after = (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_anchors WHERE genesis_hash = ?', [$this->deployment->genesisHash()]);
        $this->assertSame($count, $after);
    }

    public function testApplyRecordsTransactionHashesAndFailuresOnce(): void
    {
        $this->build();
        $hash = static fn (int $i): string => '0x' . str_pad(dechex($i + 1), 64, 'a', STR_PAD_LEFT);
        $results = [];
        foreach ($this->steps as $i => $step) {
            $results[] = match (true) {
                // Mixed-case hex, as some clients print it: stored lowercase.
                $i < 3 => ['step' => $step['step'], 'anchorId' => $step['anchorId'], 'status' => 'success', 'from' => $step['from'],
                    'txHash' => '0x' . strtoupper(substr($hash($i), 2))],
                $i === 3 => ['step' => $step['step'], 'anchorId' => $step['anchorId'], 'txHash' => null, 'status' => 'failed',
                    'revertName' => 'RoleAlreadyAssigned',
                    'revertReason' => 'RoleAlreadyAssigned(account=0x…, current=4)'],
                default => ['step' => $step['step'], 'anchorId' => $step['anchorId'], 'txHash' => null, 'status' => 'not_run'],
            };
        }
        $result = [
            'planId' => $this->plan['planId'],
            'chainId' => 1337,
            'genesisHash' => '0x' . strtoupper(substr($this->deployment->genesisHash(), 2)),
            'results' => $results,
        ];

        $counts = $this->planner()->apply($this->deployment, $result);

        $this->assertSame(
            ['submitted' => 3, 'resubmitted' => 0, 'failed' => 1, 'unchanged' => 0, 'not_run' => count($this->steps) - 4, 'unknown' => 0],
            $counts,
        );
        $first = $this->anchor($this->steps[0]['anchorId']);
        $this->assertSame(['submitted', $hash(0), 1], [$first['status'], $first['tx_hash'], (int) $first['attempts']]);
        $this->assertNotNull($first['submitted_at']);
        $failed = $this->anchor($this->steps[3]['anchorId']);
        $this->assertSame(['failed', 'RoleAlreadyAssigned', null], [$failed['status'], $failed['last_error'], $failed['tx_hash']]);
        $this->assertSame('pending', $this->anchor($this->steps[4]['anchorId'])['status']);
        $this->assertAudited('chain.seed_apply');

        $again = $this->planner()->apply($this->deployment, $result);
        $this->assertSame([0, 0, 4], [$again['submitted'], $again['failed'], $again['unchanged']]);

        $this->expectException(ChainDeploymentException::class);
        $this->planner()->apply($this->deployment, ['genesisHash' => '0x' . str_repeat('9', 64)] + $result);
    }

    public function testALaterSuccessSupersedesARecordedFailureAndNoStepIsLeftPendingForever(): void
    {
        // Review F9: seed-demo stops at a failing step (the registry was paused), --apply records it failed,
        // the run is resumed and the step succeeds: its commitment is on chain, so its anchor must follow.
        // Review F10: a step found "already_done" without a transaction is closed, not left pending forever.
        $this->build();
        $hash = static fn (string $label): string => '0x' . hash('sha256', $label);
        $entry = fn (int $i, array $fields): array => ['step' => $this->steps[$i]['step'], 'anchorId' => $this->steps[$i]['anchorId']] + $fields;
        $result = fn (array $results): array => [
            'planId' => $this->plan['planId'], 'chainId' => 1337, 'genesisHash' => $this->deployment->genesisHash(), 'results' => $results,
        ];
        $first = $result([
            $entry(0, ['status' => 'failed', 'txHash' => null, 'revertName' => 'Paused']),
            $entry(1, ['status' => 'already_done', 'txHash' => null]),
            $entry(2, ['status' => 'success', 'txHash' => $hash('step 2'), 'from' => $this->steps[2]['from']]),
        ]);
        $counts = $this->planner()->apply($this->deployment, $first);
        $this->assertSame([1, 0, 2], [$counts['submitted'], $counts['resubmitted'], $counts['failed']]);
        $paused = $this->anchor($this->steps[0]['anchorId']);
        $this->assertSame(['failed', 'Paused'], [$paused['status'], $paused['last_error']]);
        $untraced = $this->anchor($this->steps[1]['anchorId']);
        $this->assertSame(['failed', 'already_done_untraced'], [$untraced['status'], $untraced['last_error']], 'closed with a reason, not pending');

        // Step 2's transaction was mined but reverted (the indexer's verdict); a later attempt succeeds too.
        $this->db->run('UPDATE chain_anchors SET status = ?, last_error = ? WHERE id = ?', ['reverted', 'Paused', $this->steps[2]['anchorId']]);

        // The resumed run: steps 0 and 2 succeed with new transactions.
        $resumed = $result([
            $entry(0, ['status' => 'success', 'txHash' => $hash('step 0 again'), 'from' => $this->steps[0]['from']]),
            $entry(1, ['status' => 'already_done', 'txHash' => null]),
            $entry(2, ['status' => 'success', 'txHash' => $hash('step 2 again'), 'from' => $this->steps[2]['from']]),
        ]);
        $counts = $this->planner()->apply($this->deployment, $resumed);
        $this->assertSame([0, 2, 0, 1], [$counts['submitted'], $counts['resubmitted'], $counts['failed'], $counts['unchanged']]);
        foreach ([[0, 'step 0 again', 2], [2, 'step 2 again', 2]] as [$i, $label, $attempts]) {
            $row = $this->anchor($this->steps[$i]['anchorId']);
            $this->assertSame(
                ['submitted', $hash($label), null, $attempts],
                [$row['status'], $row['tx_hash'], $row['last_error'], (int) $row['attempts']],
            );
            $this->assertAudited('chain.anchor.resubmit', 'success', $this->steps[$i]['anchorId']);
        }
        $this->assertSame('failed', $this->anchor($this->steps[1]['anchorId'])['status']);

        // Applying either result again changes nothing.
        $again = $this->planner()->apply($this->deployment, $resumed);
        $this->assertSame([0, 0, 0, 3], [$again['submitted'], $again['resubmitted'], $again['failed'], $again['unchanged']]);
        $stale = $this->planner()->apply($this->deployment, $first);
        $this->assertSame([0, 0], [$stale['submitted'], $stale['resubmitted']], 'an older result never replaces a newer submission');
        $this->assertSame($hash('step 2 again'), $this->anchor($this->steps[2]['anchorId'])['tx_hash']);
    }

    public function testRefusesOtherChainsAndAnUnboundDeployer(): void
    {
        try {
            $this->planner()->plan(ChainTestDeployment::make(['chainId' => 1]), time());
            $this->fail('a non-development chain was planned');
        } catch (ChainDeploymentException $e) {
            $this->assertStringContainsString('1337', $e->getMessage());
        }
        $this->expectException(ChainDeploymentException::class);
        $this->expectExceptionMessage('not bound');
        $this->planner()->plan(ChainTestDeployment::make([
            'genesisHash' => '0x' . bin2hex(random_bytes(32)),
            'deployer' => '0x0000000000000000000000000000000000000bad',
        ]), time());
    }

    public function testTheDemoWalletMappingIsTheSection10Table(): void
    {
        $mapping = $this->c->get(ChainAccountRepository::class)->demoWalletMapping();
        $this->assertSame(range(0, 9), array_column($mapping, 'account_index'));
        $this->assertSame(array_values(ChainFactory::WALLETS), array_column($mapping, 'address'));
        $this->assertSame([1, 3, 4, 4, 5, 5, 6, 7, 8, 9], array_column($mapping, 'chain_role'));
        $this->assertSame([
            'admin@potvms.test', 'council@hararecity.test', 'landlord@kopje.test', 'chipo.landlord@potvms.test', 'tendai@potvms.test',
            'farai.mazarura@inbox.test', 'verifier@cbz.test', 'officer@zrp.test', 'supervisor@zrp.test', 'auditor@oversight.test',
        ], array_column($mapping, 'identifier'));
    }

    // ------------------------------------------------------------------ helpers

    private function planner(): ChainSeedPlanner
    {
        return $this->c->get(ChainSeedPlanner::class);
    }

    private function build(): void
    {
        $outcome = $this->planner()->plan($this->deployment, time());
        $this->assertSame('planned', $outcome['status']);
        $this->plan = $outcome['plan'];
        $this->assertSame(count($this->plan['steps']), $outcome['anchors']);
        $this->steps = [];
        foreach ($this->plan['steps'] as $step) {
            $step['anchor'] = $this->anchor((string) $step['anchorId']);
            $this->steps[] = $step;
        }
        $this->assertAudited('chain.seed_plan');
    }

    /**
     * @return array<string, mixed>
     */
    private function anchor(string $id): array
    {
        return (array) $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$id]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stepsFor(string $recordId): array
    {
        return array_values(array_filter($this->steps, static fn (array $s): bool => $s['anchor']['record_id'] === $recordId));
    }

    private function indexOf(string $recordId, string $action): int
    {
        foreach ($this->steps as $i => $step) {
            if ($step['anchor']['record_id'] === $recordId && $step['action'] === $action) {
                return $i;
            }
        }
        $this->fail('No ' . $action . ' step for ' . $recordId);
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<string, mixed>
     */
    private static function flatten(array $values, string $prefix = ''): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $out += self::flatten($value, $prefix . $key . '.');
            } else {
                $out[$prefix . $key] = $value;
            }
        }

        return $out;
    }
}
