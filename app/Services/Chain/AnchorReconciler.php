<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Repositories\ChainAnchorRepository;

/**
 * Step 3 of the §15 F2 order for Path B anchors (docs/CHAIN-ARCHITECTURE.md §16): the contract refused a write
 * because it is already on chain, so an earlier attempt may have landed although its answer was lost. The
 * chain is asked what it holds and which transaction put it there, before anything is marked failed:
 *
 *   grant_role          memberOf(account) must be exactly the role, access level and institution granted;
 *                       the latest RoleGranted log of the account names the transaction
 *   revoke_role         roleOf(account) must be NONE; the latest RoleRevoked log of the account
 *   seal_imports        the ImportsSealed log
 *   issue_certificate   recordOf(key) must hold this commitment and tenancy; the CertificateIssued log
 *   revoke_certificate  statusOf(key) must be REVOKED; the CertificateRevoked log
 *
 * The transaction found is recorded as SUBMITTED, never as confirmed: the indexer then checks it like any
 * other (sender, exact calldata, content, event). Audit batches (RootAlreadyAnchored) are reconciled by
 * AuditBatchService::recordBridgeFailure.
 *
 * Outcomes: ['outcome' => 'submitted', 'tx_hash', 'from'] | ['outcome' => 'pending'] (the chain cannot be read
 * now, or contradicts its own revert: ask again later) | ['outcome' => 'failed', 'code'].
 */
final class AnchorReconciler
{
    /** CertificateRegistry.Status.REVOKED */
    private const CERTIFICATE_REVOKED = 3;

    public function __construct(private readonly ChainAnchorRepository $anchors)
    {
    }

    /**
     * @param array<string, mixed> $anchor the pending chain_anchors row
     * @return array{outcome: string, tx_hash?: string, from?: string|null, code?: string}
     */
    public function reconcile(array $anchor, string $revertName, ChainDeployment $deployment, ChainReader $reader): array
    {
        $contract = (string) $anchor['contract_name'];
        $args = Abi::decodeFunctionCall($deployment->function($contract, (string) $anchor['function_name']), (string) $anchor['calldata']);
        try {
            $found = match ((string) $anchor['action']) {
                ChainActions::GRANT_ROLE => $this->grant($args, $deployment, $reader),
                ChainActions::REVOKE_ROLE => $this->revoke($args, $deployment, $reader),
                ChainActions::SEAL_IMPORTS => $this->latestLog($deployment, $reader, 'POTVMSRegistry', 'ImportsSealed', []),
                ChainActions::ISSUE_CERTIFICATE => $this->issue($args, $deployment, $reader),
                ChainActions::REVOKE_CERTIFICATE => $this->revokeCertificate($args, $deployment, $reader),
                default => ['outcome' => 'failed', 'code' => $revertName],
            };
        } catch (ChainUnavailableException | ChainRpcException) {
            return ['outcome' => 'pending'];
        }
        if (is_array($found) && isset($found['outcome'])) {
            return $found;
        }
        if ($found === null) {
            return ['outcome' => 'failed', 'code' => 'already_done_untraced'];
        }
        $holder = $this->anchors->findByTxHash($found);
        // A user's unconfirmed claim on the hash is no reason to fail: recording it as submitted takes it back (§18).
        if (
            $holder !== null && $holder['id'] !== $anchor['id'] && $holder['genesis_hash'] === $deployment->genesisHash()
            && !ChainAnchorRepository::isUnconfirmedUserClaim($holder)
        ) {
            return ['outcome' => 'failed', 'code' => 'already_anchored'];
        }
        try {
            $from = $reader->receipt($found)['from'] ?? null;
        } catch (ChainUnavailableException | ChainRpcException) {
            return ['outcome' => 'pending'];
        }

        return ['outcome' => 'submitted', 'tx_hash' => $found, 'from' => is_string($from) && Abi::isAddress($from) ? strtolower($from) : null];
    }

    /**
     * @param array<array-key, mixed> $args
     * @return string|array<string, string>|null
     */
    private function grant(array $args, ChainDeployment $deployment, ChainReader $reader): string|array|null
    {
        $account = strtolower((string) $args['account']);
        $member = $reader->view($deployment, 'POTVMSRegistry', 'memberOf', [$account])[0];
        $same = (int) $member['role'] === (int) $args['role']
            && (int) $member['accessLevel'] === (int) $args['accessLevel']
            && strtolower((string) $member['institutionKey']) === strtolower((string) $args['institutionKey']);
        if (!$same) {
            return (int) $member['role'] === 0 ? ['outcome' => 'pending'] : ['outcome' => 'failed', 'code' => 'role_mismatch'];
        }

        return $this->latestLog($deployment, $reader, 'POTVMSRegistry', 'RoleGranted', [ChainActions::addressKey($account)]);
    }

    /**
     * @param array<array-key, mixed> $args
     * @return string|array<string, string>|null
     */
    private function revoke(array $args, ChainDeployment $deployment, ChainReader $reader): string|array|null
    {
        $account = strtolower((string) $args['account']);
        if ((int) $reader->view($deployment, 'POTVMSRegistry', 'roleOf', [$account])[0] !== 0) {
            return ['outcome' => 'pending'];
        }

        return $this->latestLog($deployment, $reader, 'POTVMSRegistry', 'RoleRevoked', [ChainActions::addressKey($account)]);
    }

    /**
     * @param array<array-key, mixed> $args
     * @return string|array<string, string>|null
     */
    private function issue(array $args, ChainDeployment $deployment, ChainReader $reader): string|array|null
    {
        $key = strtolower((string) $args['key']);
        $record = $reader->view($deployment, 'CertificateRegistry', 'recordOf', [$key]);
        if (
            strtolower((string) $record['contentHash']) !== strtolower((string) $args['contentHash'])
            || strtolower((string) $record['tenancyKey']) !== strtolower((string) $args['tenancyKey'])
        ) {
            return ['outcome' => 'failed', 'code' => 'record_mismatch'];
        }

        return $this->latestLog($deployment, $reader, 'CertificateRegistry', 'CertificateIssued', [$key]);
    }

    /**
     * @param array<array-key, mixed> $args
     * @return string|array<string, string>|null
     */
    private function revokeCertificate(array $args, ChainDeployment $deployment, ChainReader $reader): string|array|null
    {
        $key = strtolower((string) $args['key']);
        if ((int) $reader->view($deployment, 'CertificateRegistry', 'statusOf', [$key])[0] !== self::CERTIFICATE_REVOKED) {
            return ['outcome' => 'failed', 'code' => 'CertificateNotValid'];
        }

        return $this->latestLog($deployment, $reader, 'CertificateRegistry', 'CertificateRevoked', [$key]);
    }

    /**
     * The transaction hash of the newest log of an event (with the given indexed topics), or null.
     *
     * @param list<string> $topics indexed arguments after topic0, as 32-byte words
     */
    private function latestLog(ChainDeployment $deployment, ChainReader $reader, string $contract, string $event, array $topics): ?string
    {
        $topic0 = Abi::eventTopic(Abi::signature($deployment->event($contract, $event)));
        $logs = $reader->logs($deployment->address($contract), array_merge([$topic0], $topics), $deployment->deployBlock());
        $last = $logs === [] ? null : $logs[count($logs) - 1];
        $hash = is_array($last) ? ($last['transactionHash'] ?? null) : null;

        return is_string($hash) && Abi::isBytes32($hash) ? strtolower($hash) : null;
    }
}
