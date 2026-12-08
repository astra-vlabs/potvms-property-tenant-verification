<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Integrity;

use App\Core\AuthUser;
use App\Core\Container;
use App\Core\Crypto;
use App\Jobs\IntegrityCheckJob;
use App\Services\Audit;
use App\Services\Chain\AnchorService;
use App\Services\Chain\AuditBatchService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRecordBuilder;
use App\Services\Chain\IntegrityChecker;
use App\Services\Chain\RecordCanonicaliser;
use App\Services\Chain\ReasonCodes;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\IntegrityFactory;

/**
 * The integrity checker and its nightly job (docs/CHAIN-ARCHITECTURE.md §9, §12, §15 F1; TC30, TC34, TC35).
 * Every commitment is recomputed from the current row and compared with the anchor and with what the chain holds
 * (here, the contracts' views answered from the confirmed anchors' own calldata); statuses, keys, audit batch
 * roots and the chain's unexplained writes are compared too. The report names fields, never values.
 */
final class IntegrityCheckerTest extends FeatureTestCase
{
    private ChainFake $chain;
    private IntegrityFactory $it;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = ChainFake::install($this, $this->db);
        $this->it = new IntegrityFactory($this->factory, $this->chain, fn (): Container => $this->container());
        $this->it->emulate();
    }

    private function checker(): IntegrityChecker
    {
        return $this->it->c()->get(IntegrityChecker::class);
    }

    private function admin(): AuthUser
    {
        return $this->it->actor($this->factory->user('platform_admin'));
    }

    /**
     * @param array<string, mixed> $run
     * @return array<string, mixed> the report's entry for a record
     */
    private function entry(array $run, string $id): array
    {
        foreach ($run['report']['records'] as $record) {
            if ($record['id'] === $id) {
                return $record;
            }
        }
        $this->fail('No report entry for ' . $id);
    }

    public function testACleanRegisterMatchesTheChainAndTheRunIsRecorded(): void
    {
        $t = $this->it->anchoredTenancy();
        $this->it->issuedCertificate($t);
        $this->it->sync();
        $admin = $this->admin();

        $run = $this->checker()->run('manual', $admin);

        $this->assertSame(['clean', 'manual', 2, 0, 0], [
            $run['status'], $run['trigger_source'], (int) $run['records_checked'], (int) $run['mismatches_found'], (int) $run['pending_anchors'],
        ]);
        $this->assertNotNull($run['finished_at']);
        $this->assertSame(['records' => 2, 'match' => 2, 'pending' => 0, 'mismatch' => 0, 'unverified' => 0], array_intersect_key(
            $run['report']['counts'],
            array_flip(['records', 'match', 'pending', 'mismatch', 'unverified']),
        ));
        $this->assertTrue($run['report']['chain']['complete']);
        $this->assertSame([], $run['report']['records'], 'only what does not match is listed');
        $entry = $this->auditEntries('chain.integrity.check')[0];
        $this->assertSame($admin->id, $entry['actor_user_id']);
        $this->assertSame('clean', json_decode((string) $entry['context'], true)['status']);
    }

    public function testTc30ARowEditedDirectlyInSqlIsReportedWithTheChangedFieldNameOnly(): void
    {
        $t = $this->it->anchoredTenancy(['start_date' => '2026-03-01']);
        $c = $this->it->issuedCertificate($t);
        $this->it->sync();

        $this->db->run('UPDATE tenancies SET start_date = ? WHERE id = ?', ['2025-12-01', $t['tenancy_id']]);
        $run = $this->checker()->run('cron');

        $this->assertSame('mismatch', $run['status']);
        $this->assertSame(1, (int) $run['mismatches_found']);
        $entry = $this->entry($run, $t['tenancy_id']);
        $this->assertSame(['tenancy', $t['key'], 'mismatch'], [$entry['type'], $entry['key'], $entry['state']]);
        $this->assertSame([['code' => 'commitment_mismatch', 'fields' => ['start_date']]], $entry['findings']);
        // The chain still holds exactly what was anchored: the edit is provable, not a chain problem.
        $this->assertNotContains('chain_commitment_mismatch', array_column($entry['findings'], 'code'));
        $stored = (string) $this->db->fetchValue('SELECT report_json FROM integrity_checks WHERE id = ?', [$run['id']]);
        $this->assertStringNotContainsString('2026-03-01', $stored, 'never a value');
        $this->assertStringNotContainsString('2025-12-01', $stored);
        $this->assertStringContainsString('start_date', $stored);
        $this->assertStringNotContainsString($c['id'], $stored, 'the certificate on it still matches');

        // The admin view gets the values: committed and current.
        $inspect = $this->checker()->inspect('tenancy', $t['tenancy_id']);
        $this->assertSame([['field' => 'start_date', 'committed' => '2026-03-01', 'current' => '2025-12-01']], $inspect['diff']);
        $this->assertSame('mismatch', $inspect['state']);
        $this->assertTrue($inspect['on_chain']['checked']);
    }

    public function testALegitimateEditAwaitingItsAnchorIsPendingNotTampered(): void
    {
        $t = $this->it->anchoredTenancy(['end_date' => date('Y-m-d', strtotime('+100 days'))]);
        $this->it->sync();
        $this->chain->bindWallet($t['landlord_id'], ChainFactory::WALLETS['landlord'], ReasonCodes::ROLE_LANDLORD);

        // The landlord renews it: the row changes and its recommit waits for the landlord's signature.
        $this->db->run('UPDATE tenancies SET end_date = ? WHERE id = ?', [date('Y-m-d', strtotime('+465 days')), $t['tenancy_id']]);
        $this->it->c()->get(AnchorService::class)
            ->prepare(ChainActions::RENEW_TENANCY, ['id' => $t['tenancy_id']], $this->it->actor($t['landlord_id']));

        $run = $this->checker()->run('manual');

        $this->assertSame('pending', $run['status']);
        $entry = $this->entry($run, $t['tenancy_id']);
        $this->assertSame('pending', $entry['state']);
        $this->assertSame(['code' => 'awaiting_anchor', 'action' => ChainActions::RENEW_TENANCY, 'fields' => ['end_date']], $entry['findings'][0]);
        $this->assertSame(1, (int) $run['pending_anchors']);
    }

    public function testAnAnchorTableRewrittenToMatchAnEditIsCaughtByTheChain(): void
    {
        $t = $this->it->anchoredTenancy();
        $this->it->sync();
        $this->db->run('UPDATE tenancies SET start_date = DATE_SUB(start_date, INTERVAL 90 DAY) WHERE id = ?', [$t['tenancy_id']]);
        // Someone with the database also rewrote the anchor to the edited row's commitment.
        $c = $this->it->c();
        $row = (array) $c->get(\App\Repositories\ChainRecordRepository::class)->tenancy($t['tenancy_id']);
        $salt = RecordCanonicaliser::newSalt();
        $commit = ChainRecordBuilder::commit($c->get(ChainRecordBuilder::class)->tenancy($row, $salt));
        $this->db->run(
            'UPDATE chain_anchors SET content_hash = ?, salt = ?, canonical_encrypted = ? WHERE id = ?',
            [$commit['content_hash'], $salt, $c->get(Crypto::class)->encrypt($commit['canonical']), $t['anchor_id']],
        );

        $run = $this->checker()->run('manual');

        $entry = $this->entry($run, $t['tenancy_id']);
        $this->assertSame('mismatch', $entry['state']);
        $this->assertSame(['chain_commitment_mismatch'], array_column($entry['findings'], 'code'));
    }

    public function testARowThatCannotBeEncodedAnyMoreIsAMismatchNotAnError(): void
    {
        $t = $this->it->anchoredTenancy();
        $this->it->sync();
        $this->db->run('UPDATE tenancies SET property_id = UPPER(property_id) WHERE id = ?', [$t['tenancy_id']]);

        $run = $this->checker()->run('manual');

        $entry = $this->entry($run, $t['tenancy_id']);
        $this->assertSame(['mismatch', 'unencodable'], [$entry['state'], $entry['findings'][0]['code']]);
        $this->assertMatchesRegularExpression('/^[a-z_]+$/', $entry['findings'][0]['reason'], 'the RCS-1 rule it breaks, a fixed code');
    }

    public function testTc34CertificateStatusesAreComparedWithTheChainsDerivedStatus(): void
    {
        $t = $this->it->anchoredTenancy();
        $revoked = $this->it->issuedCertificate($t);
        $expired = $this->it->issuedCertificate($t, [
            'issued_at' => date('Y-m-d H:i:s', strtotime('-40 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
        ]);
        $this->it->sync();

        // Revoked by the admin in POTVMS and REVOKED on chain; expired in both (the chain derives it at view time).
        $this->db->run('UPDATE certificates SET status = ?, revoked_at = NOW() WHERE id = ?', ['revoked', $revoked['id']]);
        $this->it->certificateStatus[$revoked['key']] = 3;
        $run = $this->checker()->run('manual');
        $this->assertSame('clean', $run['status']);

        // Revoked in POTVMS (its tenancy ended) while the chain still reads VALID, with nothing on its way: a mismatch.
        $this->it->certificateStatus[$revoked['key']] = 1;
        $run = $this->checker()->run('manual');
        $entry = $this->entry($run, $revoked['id']);
        $this->assertSame('mismatch', $entry['state']);
        $this->assertSame(['code' => 'status_mismatch', 'db' => 'revoked', 'chain' => 'valid'], $entry['findings'][0]);

        // The tenancy's end is awaiting the landlord's signature: the chain will catch up (C11), so it is pending.
        $this->chain->bindWallet($t['landlord_id'], ChainFactory::WALLETS['landlord'], ReasonCodes::ROLE_LANDLORD);
        $this->it->c()->get(AnchorService::class)->prepare(
            ChainActions::END_TENANCY,
            ['id' => $t['tenancy_id']],
            $this->it->actor($t['landlord_id']),
            ['reason_code' => ReasonCodes::TENANCY_TERMINATED_EARLY],
        );
        $run = $this->checker()->run('manual');
        $entry = $this->entry($run, $revoked['id']);
        $this->assertSame(['pending', 'status_pending'], [$entry['state'], $entry['findings'][0]['code']]);
        $this->assertSame('pending', $run['status']);
        $this->assertNotContains($expired['id'], array_column($run['report']['records'], 'id'), 'expired in both');
    }

    public function testAuditBatchesAreRecomputedFromEveryLeafAndComparedWithTheChain(): void
    {
        $c = $this->it->c();
        for ($i = 0; $i < 5; $i++) {
            $c->get(Audit::class)->record('test.integrity.entry', context: ['n' => $i]);
        }
        $built = $c->get(AuditBatchService::class)->buildNext($this->chain->deployment, 5);
        $this->chain->confirm((string) $built['anchor']['id']);
        $this->it->sync();
        $batch = $built['batch'];

        $run = $this->checker()->run('manual');
        $this->assertSame([1, 0], [$run['report']['counts']['batches'], $run['report']['counts']['batch_problems']]);

        // The chain anchored this root for another count.
        $this->it->batchOverrides[$batch['merkle_root']] = ['count' => 4];
        $run = $this->checker()->run('manual');
        $this->assertSame('mismatch', $run['status']);
        $this->assertSame(['root_range_mismatch'], $run['report']['batches'][0]['problems']);

        // A stored leaf rewritten in POTVMS.
        $this->it->batchOverrides = [];
        $seq = (int) $batch['from_seq'] + 1;
        $this->db->run('UPDATE audit_merkle_leaves SET leaf_hash = ? WHERE seq = ?', ['0x' . str_repeat('ab', 32), $seq]);
        $run = $this->checker()->run('manual');
        $this->assertSame(['leaf_mismatch:' . $seq, 'proof_invalid:' . $seq], $run['report']['batches'][0]['problems']);
    }

    public function testWhatTheChainShowsAndPotvmsCannotAccountForIsFlagged(): void
    {
        $t = $this->it->anchoredTenancy();
        $this->it->sync();
        $stranger = '0x' . str_repeat('5a', 20);
        $event = function (string $contract, string $name, array $args, ?string $key = null, ?string $from = null): string {
            $tx = $this->chain->newTxHash();
            $this->db->insert('chain_events', [
                'chain_id' => 1337, 'contract_name' => $contract, 'contract_address' => $this->chain->deployment->address($contract),
                'event_name' => $name, 'tx_hash' => $tx, 'log_index' => 0, 'block_number' => 500, 'block_hash' => $this->chain->newTxHash(),
                'block_timestamp' => time(), 'tx_from' => $from ?? ChainFake::SYSTEM_SIGNER, 'record_key' => $key,
                'args_json' => (string) json_encode($args), 'gas_used' => 50000,
            ]);

            return $tx;
        };
        // §15 F1: a role on chain for a wallet no POTVMS account is linked to; the deployer's own role is expected.
        $grant = static fn (string $account, string $role): array => [
            'account' => $account, 'role' => $role, 'institutionKey' => IntegrityFactory::ZERO, 'accessLevel' => '0',
        ];
        $event('POTVMSRegistry', 'RoleGranted', $grant($stranger, '5'));
        $event('POTVMSRegistry', 'RoleGranted', $grant(ChainFake::SYSTEM_SIGNER, '1'));
        // A certificate issued on chain by a transaction POTVMS never prepared; a permissionless expiry is fine.
        $rogue = $event('CertificateRegistry', 'CertificateIssued', ['key' => '0x' . str_repeat('77', 32)], '0x' . str_repeat('77', 32));
        $event('InvestigativeAccess', 'AccessExpired', ['key' => '0x' . str_repeat('66', 32)], '0x' . str_repeat('66', 32));
        // The import was sent by another wallet than the one its anchor expected, and names another space.
        $this->db->run('UPDATE chain_anchors SET signer_address = ? WHERE id = ?', [ChainFake::SYSTEM_SIGNER, $t['anchor_id']]);
        $imported = (array) $this->db->fetchOne(
            'SELECT * FROM chain_events WHERE tx_hash = (SELECT tx_hash FROM chain_anchors WHERE id = ?)',
            [$t['anchor_id']],
        );
        $args = (array) json_decode((string) $imported['args_json'], true);
        $args['spaceKey'] = ChainKeys::spaceKey($t['property_id'], '11111111-2222-4333-8444-555555555555');
        $this->db->run('UPDATE chain_events SET tx_from = ?, args_json = ? WHERE id = ?', [$stranger, json_encode($args), $imported['id']]);

        $run = $this->checker()->run('manual');

        $codes = array_column($run['report']['anomalies'], 'code');
        sort($codes);
        $this->assertSame(['sender_mismatch', 'space_key_mismatch', 'unanchored_event', 'unbound_role_grant'], $codes);
        $byCode = array_column($run['report']['anomalies'], null, 'code');
        $this->assertSame([$stranger, 'TENANT'], [$byCode['unbound_role_grant']['account'], $byCode['unbound_role_grant']['role']]);
        $this->assertSame($rogue, $byCode['unanchored_event']['tx_hash']);
        $this->assertSame([ChainFake::SYSTEM_SIGNER, $stranger], [$byCode['sender_mismatch']['expected'], $byCode['sender_mismatch']['sender']]);
        $this->assertSame('mismatch', $run['status']);

        // Once that wallet's role is revoked it is no longer an alert.
        $event('POTVMSRegistry', 'RoleRevoked', ['account' => $stranger]);
        $this->db->run('UPDATE chain_events SET block_number = 501 WHERE event_name = ? AND block_number = 500', ['RoleRevoked']);
        $codes = array_column($this->checker()->run('manual')['report']['anomalies'], 'code');
        $this->assertNotContains('unbound_role_grant', $codes);
    }

    public function testAConfirmedAnchorPotvmsCouldNotApplyIsFlagged(): void
    {
        $t = $this->it->anchoredTenancy();
        $this->db->run('UPDATE chain_anchors SET apply_error = ?, apply_attempts = 5 WHERE id = ?', ['state_conflict', $t['anchor_id']]);

        $anomalies = $this->checker()->run('manual')['report']['anomalies'];

        $this->assertSame(
            ['code' => 'unapplied_anchor', 'record_type' => 'tenancy', 'record_id' => $t['tenancy_id'], 'action' => ChainActions::IMPORT_TENANCY],
            array_intersect_key($anomalies[0], array_flip(['code', 'record_type', 'record_id', 'action'])),
        );
    }

    public function testTc35WithTheChainDownTheDatabaseHalfStillRunsAndSaysSo(): void
    {
        $t = $this->it->anchoredTenancy();
        $other = $this->it->anchoredTenancy();
        $this->it->sync();
        $this->chain->chainDown();

        $run = $this->checker()->run('cron');
        $this->assertSame('error', $run['status'], 'no mismatch, but the chain half did not run');
        $this->assertSame(['complete' => false, 'reachable' => false, 'problem' => 'chain_unreachable'], array_intersect_key(
            $run['report']['chain'],
            array_flip(['complete', 'reachable', 'problem']),
        ));
        $this->assertSame([2, 2], [$run['report']['counts']['records'], $run['report']['counts']['unverified']]);

        // A row edited while the chain is down is still caught by its anchor.
        $this->db->run('UPDATE tenancies SET start_date = DATE_SUB(start_date, INTERVAL 1 DAY) WHERE id = ?', [$other['tenancy_id']]);
        $run = $this->checker()->run('cron');
        $this->assertSame('mismatch', $run['status']);
        $this->assertSame('commitment_mismatch', $this->entry($run, $other['tenancy_id'])['findings'][0]['code']);
        $this->assertNotContains($t['tenancy_id'], array_column($run['report']['records'], 'id'));
    }

    public function testTheNightlyJobRunsOnceADayAndRetriesSoonerAfterAChainOutage(): void
    {
        $this->it->anchoredTenancy();
        $job = fn (): IntegrityCheckJob => $this->it->c()->get(IntegrityCheckJob::class);

        $this->chain->chainDown();
        $this->assertStringStartsWith('error: 1 records', $job()->run());
        $this->assertStringStartsWith('skipped', $job()->run(), 'not due again at once');

        $this->db->run('UPDATE integrity_checks SET run_at = DATE_SUB(run_at, INTERVAL 61 MINUTE) WHERE trigger_source = ?', ['cron']);
        $this->chain->chainUp();
        $summary = $job()->run();
        $this->assertStringStartsWith('clean: 1 records (1 match', $summary, 'retried after the outage');
        $this->assertStringContainsString('chain compared', $summary);

        $this->db->run('UPDATE integrity_checks SET run_at = DATE_SUB(run_at, INTERVAL 2 HOUR) WHERE trigger_source = ?', ['cron']);
        $this->assertStringStartsWith('skipped', $job()->run(), 'a clean run waits a day');
        $this->assertSame(2, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM integrity_checks WHERE trigger_source = ? AND run_at >= ?',
            ['cron', date('Y-m-d H:i:s', strtotime('-1 day'))],
        ));
    }
}
