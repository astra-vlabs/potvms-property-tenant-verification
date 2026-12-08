<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Database;
use App\Core\Uuid;
use App\Repositories\ChainAccountRepository;
use App\Repositories\ChainAnchorRepository;
use App\Repositories\ChainRecordRepository;
use App\Services\Audit;

/**
 * Plans how the demo register goes on a fresh development chain (CHAIN-ARCHITECTURE.md §13 "Demo chain
 * seeding"), used by bin/chain-seed-plan.php; contracts/scripts/seed-demo.js executes the plan.
 *
 * plan() reads the live demo DB and returns the step list (seed-plan.json) while inserting one pending
 * chain_anchors row per step (salt, encrypted canonical JSON, record key, content hash, expected digest,
 * calldata, signing path, expected signer, acting user). The steps follow the contracts' own rules, in
 * this order:
 *
 *   institutions     commitInstitution for every institution a role or a property refers to    (B, admin)
 *   roles            grantRole for each bound demo wallet (the deployer is already PLATFORM_ADMIN) (B, admin)
 *   properties       anchorProperty by the managing landlord's wallet (A); importProperty when no
 *                    landlord of that institution holds a wallet, or no council wallet can endorse (B)
 *   endorsements     endorseProperty by the council wallet, pinning stand hash + commitment      (A)
 *   tenancies        live two-party flows where BOTH parties hold wallets: proposeTenancy by the manager
 *                    and confirmTenancy by the tenant with the proposal digest (active, disputed);
 *                    proposeTenancy only (awaiting confirmation); propose + rejectTenancy (rejected)  (A)
 *   tenancy_imports  importTenancy ACTIVE or ENDED (with its historical end time and reason) for the rest
 *                    of the history, never posing as a two-party attestation                   (B, admin)
 *   certificates     issueCertificate for valid certificates on two-party tenancies; importCertificate
 *                    for every other certificate (expired, revoked, or on an imported tenancy)  (B, admin)
 *   zrp              requestAccess by the officer's wallet, then decide / extend / revoke by the
 *                    supervisor's wallet, mirroring the DB state of each still-open request     (A)
 *   seal             sealImports(): after it no import can ever run again                        (B, admin)
 *
 * Whatever cannot be anchored honestly is left off chain and listed in the plan's "skipped" section with a
 * reason (e.g. ZRP grants that already expired, requests by officers without a wallet, a proposal whose
 * tenant holds no wallet, a lapsed tenancy the DB still shows as active). A small simulation of the
 * contract state (roles, managers, endorsements, per-space occupancy, the time windows) runs alongside, so
 * a planned step does not revert when it runs within MARGIN seconds of planning.
 *
 * Idempotent per chain instance: when chain_anchors already holds rows for the deployment's genesis hash,
 * plan() changes nothing. apply() records the transaction hashes of seed-result.json ('submitted'), or the
 * decoded revert name of a failed step ('failed'); the indexer then confirms them from the mined events.
 *
 * Chain 1337 only: the demo wallets are the published Ganache keys.
 */
final class ChainSeedPlanner
{
    public const PLAN_VERSION = 1;

    /** Seconds the plan must stay valid for after it is built (expiry and lapse checks keep this slack). */
    public const MARGIN = 3600;

    /** InvestigativeAccess.MAX_GRANT_DURATION. */
    public const MAX_GRANT_SECONDS = 30 * 86400;

    /** TenancyAttestation.MAX_OCCUPANCY_PER_SPACE. */
    public const MAX_OCCUPANCY = 16;

    public const PHASES = ['institutions', 'roles', 'properties', 'endorsements', 'tenancies', 'tenancy_imports', 'certificates', 'zrp', 'seal'];

    private const DAY = 86400;
    private const ZERO_ADDRESS = '0x0000000000000000000000000000000000000000';
    private const ZERO_BYTES32 = '0x0000000000000000000000000000000000000000000000000000000000000000';
    private const UINT64_MAX = PHP_INT_MAX; // comparisons only: an open end is "forever"

    private ChainDeployment $deployment;
    private int $now;

    /** @var array<string, list<array<string, mixed>>> phase => steps */
    private array $steps = [];
    /** @var list<array<string, mixed>> */
    private array $anchorRows = [];
    /** @var list<array<string, mixed>> */
    private array $skipped = [];
    /** @var array<string, array{label: string, index: int|null}> address => wallet label */
    private array $labels = [];
    /** @var array<string, array<string, mixed>> address => granted role {role, institution_key, institution_id, user_id, binding_id} */
    private array $roles = [];
    /** @var array<string, string> user id => address holding a role */
    private array $walletOfUser = [];
    /** @var array<string, true> institution ids to commit */
    private array $institutionIds = [];
    /** @var array<string, array<string, mixed>> property id => simulated state */
    private array $properties = [];
    /** @var array<string, true> stand hashes in use */
    private array $stands = [];
    /** @var array<string, array<string, mixed>> tenancy id => simulated state */
    private array $tenancies = [];
    /** @var array<string, list<array{key: string, start: int, end: int}>> space slot => ACTIVE tenancies */
    private array $occupancy = [];
    private string $admin = '';
    private string $adminBindingId = '';
    private ?string $council = null;

    public function __construct(
        private readonly Database $db,
        private readonly ChainRecordRepository $records,
        private readonly ChainAccountRepository $accounts,
        private readonly ChainAnchorRepository $anchors,
        private readonly ChainRecordBuilder $builder,
        private readonly Audit $audit,
        private readonly StandHasher $standHasher,
    ) {
    }

    /**
     * Builds the plan for $deployment and inserts its pending anchors, or does nothing when this chain
     * instance (genesis hash) already has anchors.
     *
     * @param int|null $now unix time to plan for (default: now)
     * @return array{status: string, anchors: int, statuses?: array<string, int>, plan?: array<string, mixed>}
     */
    public function plan(ChainDeployment $deployment, ?int $now = null): array
    {
        if (!$deployment->isDevelopmentChain()) {
            throw new ChainDeploymentException('The demo seed uses the public Ganache keys: it runs on the development chain (1337) only.');
        }
        $existing = $this->anchors->countForGenesis($deployment->genesisHash());
        if ($existing > 0) {
            return [
                'status' => 'already_planned',
                'anchors' => $existing,
                'statuses' => $this->anchors->statusCountsForGenesis($deployment->genesisHash()),
            ];
        }

        $this->reset($deployment, $now ?? time());
        $this->planRoles();
        $this->planProperties();
        $this->planTenancies();
        $this->planCertificates();
        $this->planZrp();
        $this->planInstitutions();
        $this->emit(
            'seal',
            ChainActions::SEAL_IMPORTS,
            ['account', $this->adminBindingId, null],
            'Seal the import functions for good',
            $this->admin,
            [],
            ['record_key' => ChainActions::addressKey($this->admin)],
        );

        $plan = $this->document();
        $this->db->transaction(function () use ($plan): void {
            foreach ($this->anchorRows as $row) {
                $this->anchors->insert($row);
            }
            $this->audit->record(
                'chain.seed_plan',
                context: [
                    'chain_id' => $this->deployment->chainId(),
                    'genesis_hash' => $this->deployment->genesisHash(),
                    'plan_id' => $plan['planId'],
                    'steps' => count($plan['steps']),
                    'skipped' => count($plan['skipped']),
                ],
            );
        });

        return ['status' => 'planned', 'anchors' => count($this->anchorRows), 'plan' => $plan];
    }

    /**
     * Records a seed-demo.js result: each step's tx hash moves its pending anchor to 'submitted' (the
     * indexer confirms it from the mined event); a step that failed before sending moves to 'failed' with
     * the decoded revert name. Steps that did not run stay pending. Safe to run twice, and on an INCOMPLETE
     * result:
     *  - a step recorded as failed or reverted by an earlier --apply whose later attempt (a resumed run of
     *    the same plan) sent a new transaction is 'resubmitted' (review F9): the new hash supersedes the
     *    failure, which stays in the audit trail (chain.anchor.resubmit, with the previous status and code);
     *  - a step seed-demo found 'already_done' comes with the transaction that did it when the chain has one
     *    (the indexer then checks it like any other); without one it is failed 'already_done_untraced',
     *    never left pending with nobody to send or settle it (review F10).
     *
     * @param array<string, mixed> $result the decoded seed-result.json
     * @return array{submitted: int, resubmitted: int, failed: int, unchanged: int, not_run: int, unknown: int}
     */
    public function apply(ChainDeployment $deployment, array $result): array
    {
        $sameChain = (int) ($result['chainId'] ?? 0) === $deployment->chainId()
            && strtolower((string) ($result['genesisHash'] ?? '')) === $deployment->genesisHash();
        if (!$sameChain) {
            throw new ChainDeploymentException('The seed result is for another chain than the current deployment (chain id or genesis hash differ).');
        }
        $entries = $result['results'] ?? null;
        if (!is_array($entries)) {
            throw new \InvalidArgumentException('The seed result has no "results" list.');
        }
        $counts = ['submitted' => 0, 'resubmitted' => 0, 'failed' => 0, 'unchanged' => 0, 'not_run' => 0, 'unknown' => 0];

        $this->db->transaction(function () use ($deployment, $entries, &$counts, $result): void {
            foreach ($entries as $entry) {
                if (!is_array($entry) || !is_string($entry['anchorId'] ?? null)) {
                    continue;
                }
                $anchor = $this->anchors->find($entry['anchorId']);
                if ($anchor === null || $anchor['genesis_hash'] !== $deployment->genesisHash()) {
                    $counts['unknown']++;
                    continue;
                }
                $status = (string) ($entry['status'] ?? '');
                $txHash = is_string($entry['txHash'] ?? null) && Abi::isBytes32($entry['txHash']) ? strtolower($entry['txHash']) : null;
                if ($txHash !== null) {
                    $retry = in_array($anchor['status'], ['failed', 'reverted'], true);
                    if ($anchor['tx_hash'] === $txHash || ($anchor['status'] !== 'pending' && !$retry)) {
                        $counts['unchanged']++;
                        continue;
                    }
                    $this->anchors->releaseTxHashFromOtherChains($txHash, $deployment->genesisHash());
                    $from = is_string($entry['from'] ?? null) && Abi::isAddress($entry['from']) ? $entry['from'] : null;
                    if (!$retry) {
                        $counts[$this->anchors->markSubmitted($anchor['id'], $txHash, $from, $deployment->chainId(), $deployment->genesisHash()) === 1
                            ? 'submitted' : 'unchanged']++;
                        continue;
                    }
                    // A later attempt of this step sent a new transaction: it supersedes the recorded failure.
                    if ($this->anchors->markResubmitted($anchor['id'], $txHash, $from, $deployment->chainId(), $deployment->genesisHash()) !== 1) {
                        $counts['unchanged']++;
                        continue;
                    }
                    $counts['resubmitted']++;
                    $previous = (string) ($anchor['last_error'] ?? '');
                    $this->audit->record('chain.anchor.resubmit', 'chain_anchor', (string) $anchor['id'], context: [
                        'action' => (string) $anchor['action'],
                        'previous_status' => (string) $anchor['status'],
                        'previous_error' => preg_match('/^[A-Za-z_][A-Za-z0-9_()]{0,63}$/D', $previous) === 1 ? $previous : null,
                        'previous_tx_hash' => $anchor['tx_hash'],
                        'tx_hash' => $txHash,
                    ]);
                } elseif ($status === 'already_done' && $anchor['status'] === 'pending') {
                    // The chain already held this state and no transaction of it was found: nothing would ever
                    // send or settle this anchor, so it is closed with a reason instead of waiting forever.
                    $counts['failed'] += $this->anchors->markFailed($anchor['id'], 'already_done_untraced');
                } elseif (in_array($status, ['reverted', 'failed'], true) && $anchor['status'] === 'pending') {
                    $name = is_string($entry['revertName'] ?? null) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $entry['revertName']) === 1
                        ? $entry['revertName'] : 'seed_failed';
                    $counts['failed'] += $this->anchors->markFailed($anchor['id'], $name);
                } elseif ($status === '' || $status === 'not_run') {
                    $counts['not_run']++;
                } else {
                    $counts['unchanged']++;
                }
            }
            $this->audit->record(
                'chain.seed_apply',
                context: [
                    'chain_id' => $deployment->chainId(),
                    'genesis_hash' => $deployment->genesisHash(),
                    'plan_id' => is_string($result['planId'] ?? null) ? $result['planId'] : null,
                ] + $counts,
            );
        });

        return $counts;
    }

    // ------------------------------------------------------------------ phases

    private function reset(ChainDeployment $deployment, int $now): void
    {
        $this->deployment = $deployment;
        $this->now = $now;
        $this->steps = array_fill_keys(self::PHASES, []);
        $this->anchorRows = [];
        $this->skipped = [];
        $this->labels = [];
        $this->roles = [];
        $this->walletOfUser = [];
        $this->institutionIds = [];
        $this->properties = [];
        $this->stands = [];
        $this->tenancies = [];
        $this->occupancy = [];
        $this->admin = '';
        $this->adminBindingId = '';
        $this->council = null;
    }

    private function planRoles(): void
    {
        $index = [];
        foreach ($this->accounts->demoWalletMapping() as $wallet) {
            $index[$wallet['address']] = $wallet;
        }
        $bindings = $this->accounts->bindings();
        usort($bindings, static function (array $a, array $b) use ($index): int {
            $ia = $index[strtolower((string) $a['address'])]['account_index'] ?? PHP_INT_MAX;
            $ib = $index[strtolower((string) $b['address'])]['account_index'] ?? PHP_INT_MAX;

            return [$ia, $a['address']] <=> [$ib, $b['address']];
        });

        $deployer = $this->deployment->deployer();
        foreach ($bindings as $binding) {
            $address = strtolower((string) $binding['address']);
            $wallet = $index[$address] ?? null;
            $this->labels[$address] = [
                'label' => $wallet !== null ? self::shortLabel($wallet['label']) : 'Wallet ' . substr($address, 0, 10),
                'index' => $wallet['account_index'] ?? null,
            ];
            // The deployer is PLATFORM_ADMIN from the registry constructor and signs every Path B step.
            if ($address === $deployer && $binding['role'] === 'platform_admin' && $binding['user_status'] === 'active') {
                $this->admin = $address;
                $this->adminBindingId = (string) $binding['id'];
                $this->grant($address, ReasonCodes::ROLE_PLATFORM_ADMIN, self::ZERO_BYTES32, null, $binding);
            }
        }
        if ($this->admin === '') {
            throw new ChainDeploymentException(
                'The deployer ' . $deployer . ' is not bound to an active platform admin in chain_accounts. '
                . 'Run php database/seed.php (90_chain.php binds the demo wallets) and deploy with Ganache account 0.',
            );
        }

        foreach ($bindings as $binding) {
            $address = strtolower((string) $binding['address']);
            if ($address === $deployer) {
                if ($address !== $this->admin) {
                    $why = 'the deployer wallet is bound to an inactive or non-admin account';
                    $this->skip('account', (string) $binding['id'], $this->who($address), $why);
                }
                continue;
            }
            [$role, $institutionId, $level, $reason] = $this->chainRoleFor($binding);
            if ($reason === null && $binding['chain_role'] !== null && (int) $binding['chain_role'] !== $role) {
                $reason = 'its chain_accounts.chain_role (' . (int) $binding['chain_role'] . ') differs from the role its account holds ('
                    . $role . ')';
            }
            if ($reason !== null) {
                $this->skip('account', (string) $binding['id'], $this->who($address), $reason);
                continue;
            }
            $institutionKey = $institutionId === null ? self::ZERO_BYTES32 : ChainKeys::institutionKey($institutionId);
            $this->grant($address, $role, $institutionKey, $institutionId, $binding);
            if ($institutionId !== null) {
                $this->institutionIds[$institutionId] = true;
            }
            if ($role === ReasonCodes::ROLE_COUNCIL && $this->council === null) {
                $this->council = $address;
            }
            $this->emit(
                'roles',
                ChainActions::GRANT_ROLE,
                ['account', (string) $binding['id'], null],
                'Grant ' . ReasonCodes::ROLES[$role] . ' to ' . $this->who($address),
                null,
                [$address, $role, $institutionKey, $level],
                ['record_key' => ChainActions::addressKey($address)],
            );
        }
    }

    /**
     * @param array<string, mixed> $binding
     */
    private function grant(string $address, int $role, string $institutionKey, ?string $institutionId, array $binding): void
    {
        $this->roles[$address] = [
            'role' => $role,
            'institution_key' => $institutionKey,
            'institution_id' => $institutionId,
            'user_id' => (string) $binding['user_id'],
            'binding_id' => (string) $binding['id'],
        ];
        $this->walletOfUser[(string) $binding['user_id']] = $address;
    }

    /**
     * [role, institution id, access level, reason to skip] for a bound account: ChainRoles::derive, the one
     * mapping wallet binding uses too (the registry's role shapes and InstitutionService::roleFits).
     *
     * @param array<string, mixed> $b
     * @return array{0: int, 1: string|null, 2: int, 3: string|null}
     */
    private function chainRoleFor(array $b): array
    {
        $derived = ChainRoles::derive($b);

        return [$derived['role'], $derived['institution_id'], $derived['access_level'], $derived['reason']];
    }

    private function planProperties(): void
    {
        foreach ($this->records->properties() as $row) {
            $id = (string) $row['id'];
            $reference = (string) $row['stand_number'];
            try {
                $key = ChainKeys::propertyKey($id);
                $stand = $this->standHasher->forRow($row);
                $commit = ChainRecordBuilder::commit($this->builder->property($row, RecordCanonicaliser::newSalt()));
            } catch (ChainEncodingException $e) {
                $this->skip('property', $id, $reference, 'the record cannot be encoded (' . $e->reason . ')');
                continue;
            }
            if (isset($this->stands[$stand])) {
                $this->skip('property', $id, $reference, 'its stand number is already registered on chain');
                continue;
            }
            $manager = $this->landlordWalletOf((string) $row['managed_by_institution_id']);
            $endorsed = $row['endorsement_status'] === 'endorsed';
            $this->stands[$stand] = true;
            $this->institutionIds[(string) $row['managed_by_institution_id']] = true;
            $content = $this->contentFields($commit);

            $record = ['property', $id, $reference];

            if ($manager !== null && (!$endorsed || $this->council !== null)) {
                $this->emit('properties', ChainActions::ANCHOR_PROPERTY, $record, $this->who($manager) . ' anchors ' . $reference, $manager, [
                    $key, $stand, $commit['content_hash'],
                ], ['record_key' => $key] + $content);
                $this->properties[$id] = ['key' => $key, 'manager' => $manager, 'endorsed' => false];
                if ($endorsed) {
                    $this->emit('endorsements', ChainActions::ENDORSE_PROPERTY, $record, 'Council endorses ' . $reference, (string) $this->council, [
                        $key, $stand, $commit['content_hash'],
                    ], ['record_key' => $key, 'content_hash' => $commit['content_hash']]);
                    $this->properties[$id]['endorsed'] = true;
                }
                continue;
            }
            $this->emit('properties', ChainActions::IMPORT_PROPERTY, $record, 'Import ' . $reference . ' (pre-chain)', null, [
                $key, $stand, $commit['content_hash'], $manager ?? self::ZERO_ADDRESS, $endorsed,
            ], ['record_key' => $key] + $content);
            $this->properties[$id] = ['key' => $key, 'manager' => $manager, 'endorsed' => $endorsed];
        }
    }

    private function planTenancies(): void
    {
        foreach ($this->records->tenancies() as $row) {
            $id = (string) $row['id'];
            $reference = (string) $row['reference'];
            $status = (string) $row['status'];
            $property = $this->properties[(string) $row['property_id']] ?? null;
            if ($status === 'draft') {
                $this->skip('tenancy', $id, $reference, 'a draft: never proposed to the tenant');
                continue;
            }
            if ($property === null) {
                $this->skip('tenancy', $id, $reference, 'its property is not on chain');
                continue;
            }
            try {
                $key = ChainKeys::tenancyKey($id);
                $space = ChainRecordBuilder::spaceKey($row);
                [$start, $end] = ChainRecordBuilder::tenancyDates($row);
                $commit = ChainRecordBuilder::commit($this->builder->tenancy($row, RecordCanonicaliser::newSalt()));
            } catch (ChainEncodingException $e) {
                $this->skip('tenancy', $id, $reference, 'the record cannot be encoded (' . $e->reason . ')');
                continue;
            }
            $tenant = $row['tenant_user_id'] === null ? null : $this->walletWithRole((string) $row['tenant_user_id'], ReasonCodes::ROLE_TENANT);
            $manager = $property['manager'];
            $lapsed = $end !== 0 && $this->now + self::MARGIN >= $end + self::DAY;
            $sim = ['key' => $key, 'start' => $start, 'end' => $end, 'ended_at' => 0, 'two_party' => false, 'status' => null];
            $live = $tenant !== null && $manager !== null && $property['endorsed'];
            $record = ['tenancy', $id, $reference];

            switch ($status) {
                case 'awaiting_tenant_confirmation':
                    if (!$live) {
                        $why = $this->whyNotLive($tenant, $manager, $property['endorsed'], 'a proposal names the tenant\'s wallet');
                        $this->skip('tenancy', $id, $reference, $why);
                        break;
                    }
                    $this->propose($row, $commit, $key, $space, (string) $manager, (string) $tenant, $start, $end, $reference);
                    $this->tenancies[$id] = ['status' => 'PROPOSED'] + $sim;
                    break;

                case 'rejected':
                    $by = $row['rejected_by'] === null ? $tenant : ($this->walletOfUser[(string) $row['rejected_by']] ?? null);
                    if (!$live || ($by !== $tenant && $by !== $manager)) {
                        $this->skip('tenancy', $id, $reference, !$live
                            ? $this->whyNotLive($tenant, $manager, $property['endorsed'], 'only ACTIVE and ENDED tenancies can be imported')
                            : 'declined or withdrawn by an account without a demo wallet');
                        break;
                    }
                    $this->propose($row, $commit, $key, $space, (string) $manager, (string) $tenant, $start, $end, $reference);
                    $label = $this->who((string) $by) . ($by === $tenant ? ' declines ' : ' withdraws ') . $reference;
                    $this->emit('tenancies', ChainActions::REJECT_TENANCY, $record, $label, (string) $by, [
                        $key, self::ZERO_BYTES32,
                    ], ['record_key' => $key]);
                    $this->tenancies[$id] = ['status' => 'REJECTED'] + $sim;
                    break;

                case 'active':
                case 'disputed':
                    if ($lapsed) {
                        $this->skip('tenancy', $id, $reference, 'its fixed term has already lapsed (the DB will mark it ended)');
                        break;
                    }
                    if (!$property['endorsed']) {
                        $this->skip('tenancy', $id, $reference, 'its property is not endorsed on chain');
                        break;
                    }
                    $conflict = $this->occupancyConflict($property['key'], $space, $start, $end);
                    if ($conflict !== null) {
                        $this->skip('tenancy', $id, $reference, $conflict);
                        break;
                    }
                    if ($live) {
                        $digest = $this->propose($row, $commit, $key, $space, (string) $manager, (string) $tenant, $start, $end, $reference);
                        $label = $this->who((string) $tenant) . ' confirms ' . $reference;
                        $this->emit('tenancies', ChainActions::CONFIRM_TENANCY, $record, $label, (string) $tenant, [
                            $key, $digest,
                        ], ['record_key' => $key, 'content_hash' => $commit['content_hash'], 'expected_digest' => $digest]);
                        $sim['two_party'] = true;
                    } else {
                        $this->importTenancy($row, $commit, $key, $property['key'], $space, $tenant, $start, $end, 0, 0, $reference);
                    }
                    $this->occupancy[$this->slot($property['key'], $space)][] = ['key' => $key, 'start' => $start, 'end' => $end];
                    $this->tenancies[$id] = ['status' => 'ACTIVE'] + $sim;
                    break;

                case 'ended':
                case 'terminated':
                    $endedAt = $row['ended_at'] === null ? 0 : ChainKeys::datetimeToChain((string) $row['ended_at']);
                    if ($endedAt === 0 || $endedAt > $this->now) {
                        $this->skip('tenancy', $id, $reference, 'no past end time is recorded');
                        break;
                    }
                    $reason = match (true) {
                        $status === 'terminated' => ReasonCodes::TENANCY_TERMINATED_EARLY,
                        (bool) $row['ended_from_dispute'] => ReasonCodes::TENANCY_DISPUTE_ENDED,
                        default => ReasonCodes::TENANCY_LEASE_COMPLETED,
                    };
                    $this->importTenancy($row, $commit, $key, $property['key'], $space, $tenant, $start, $end, $endedAt, $reason, $reference);
                    $this->tenancies[$id] = ['status' => 'ENDED', 'ended_at' => $endedAt] + $sim;
                    break;

                default:
                    $this->skip('tenancy', $id, $reference, 'status ' . $status . ' has no on-chain equivalent');
            }
        }
    }

    /**
     * proposeTenancy by the manager; returns the proposal digest the tenant confirms.
     *
     * @param array<string, mixed> $row
     * @param array{record: array<string, mixed>, canonical: string, content_hash: string} $commit
     */
    private function propose(
        array $row,
        array $commit,
        string $key,
        string $space,
        string $manager,
        string $tenant,
        int $start,
        int $end,
        string $reference,
    ): string {
        $propertyKey = ChainKeys::propertyKey((string) $row['property_id']);
        $digest = ChainRecordBuilder::proposalDigest($propertyKey, $space, $tenant, $commit['content_hash'], $start, $end);
        $label = $this->who($manager) . ' proposes ' . $reference . ' to ' . $this->who($tenant);
        $this->emit('tenancies', ChainActions::PROPOSE_TENANCY, ['tenancy', (string) $row['id'], $reference], $label, $manager, [
            $key, $propertyKey, $space, $tenant, $commit['content_hash'], $start, $end,
        ], ['record_key' => $key, 'expected_digest' => $digest] + $this->contentFields($commit));

        return $digest;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{record: array<string, mixed>, canonical: string, content_hash: string} $commit
     */
    private function importTenancy(
        array $row,
        array $commit,
        string $key,
        string $propertyKey,
        string $space,
        ?string $tenant,
        int $start,
        int $end,
        int $endedAt,
        int $reason,
        string $reference,
    ): void {
        $label = 'Import ' . $reference . ($endedAt === 0 ? ' (active' : ' (ended') . ', pre-chain)';
        $this->emit('tenancy_imports', ChainActions::IMPORT_TENANCY, ['tenancy', (string) $row['id'], $reference], $label, null, [[
            $key, $propertyKey, $space, $tenant ?? self::ZERO_ADDRESS, $commit['content_hash'], $start, $end, $endedAt, $reason,
        ]], ['record_key' => $key] + $this->contentFields($commit));
    }

    private function planCertificates(): void
    {
        foreach ($this->records->certificates() as $row) {
            $id = (string) $row['id'];
            $reference = (string) $row['reference'];
            $tenancy = $this->tenancies[(string) $row['tenancy_id']] ?? null;
            if ($tenancy === null || !in_array($tenancy['status'], ['ACTIVE', 'ENDED'], true)) {
                $this->skip('certificate', $id, $reference, 'its tenancy is not on chain as active or ended');
                continue;
            }
            try {
                $key = $this->builder->certificateKey($row);
                [$issuedAt, $expiresAt] = ChainRecordBuilder::certificateWindow($row);
                $commit = ChainRecordBuilder::commit($this->builder->certificate($row, RecordCanonicaliser::newSalt()));
            } catch (ChainEncodingException $e) {
                $this->skip('certificate', $id, $reference, 'the record cannot be encoded (' . $e->reason . ')');
                continue;
            }
            $termEnd = $tenancy['end'] === 0 ? self::UINT64_MAX : $tenancy['end'] + self::DAY;
            $problem = match (true) {
                $issuedAt === 0 || $issuedAt > $this->now || $expiresAt <= $issuedAt => 'its validity window is not in the past',
                $issuedAt < $tenancy['start'] => 'it was issued before the tenancy\'s first day',
                $expiresAt > $termEnd => 'it would outlive the tenancy\'s agreed term',
                default => null,
            };
            if ($problem !== null) {
                $this->skip('certificate', $id, $reference, $problem);
                continue;
            }
            $content = ['record_key' => $key] + $this->contentFields($commit);
            $record = ['certificate', $id, $reference];
            $tenancyCurrent = $tenancy['status'] === 'ACTIVE' && $tenancy['start'] <= $this->now
                && ($tenancy['end'] === 0 || $this->now + self::MARGIN < $tenancy['end'] + self::DAY);
            if ($tenancy['two_party'] && $row['status'] === 'valid' && $tenancyCurrent && $expiresAt > $this->now + self::MARGIN) {
                $this->emit('certificates', ChainActions::ISSUE_CERTIFICATE, $record, 'POTVMS issues ' . $reference, null, [
                    $key, $tenancy['key'], $commit['content_hash'], $issuedAt, $expiresAt,
                ], $content);
                continue;
            }
            [$revokedAt, $reason] = [0, 0];
            if ($row['status'] === 'revoked' && $row['revoked_at'] !== null) {
                $revokedAt = ChainKeys::datetimeToChain((string) $row['revoked_at']);
                $reason = $this->revokeReason($row);
                if ($revokedAt < $issuedAt || $revokedAt >= $expiresAt || $revokedAt > $this->now) {
                    $this->skip('certificate', $id, $reference, 'its revocation time lies outside its validity window');
                    continue;
                }
            }
            $label = 'Import ' . $reference . ' (' . $row['status'] . ', pre-chain)';
            $this->emit('certificates', ChainActions::IMPORT_CERTIFICATE, $record, $label, null, [
                $key, $tenancy['key'], $commit['content_hash'], $issuedAt, $expiresAt, $revokedAt, $reason,
            ], $content);
        }
    }

    /**
     * The on-chain revocation reason of a revoked certificate (contracts/REASON-CODES.md), from who revoked
     * it and whether its tenancy had ended by then: CertificateService::revokeByAdmin (admin),
     * revokeForTenancy (the tenancy ended), revokeForProperty (a landlord's address edit).
     *
     * @param array<string, mixed> $row
     */
    private function revokeReason(array $row): int
    {
        $tenancyEnded = in_array($row['tenancy_status'], ['ended', 'terminated'], true) && $row['tenancy_ended_at'] !== null
            && ChainKeys::datetimeToChain((string) $row['revoked_at'])
                >= ChainKeys::datetimeToChain((string) $row['tenancy_ended_at']) - 60;

        return match (true) {
            $row['revoked_by_role'] === 'platform_admin' => ReasonCodes::CERTIFICATE_ADMIN_REVOKED,
            $tenancyEnded => ReasonCodes::CERTIFICATE_TENANCY_ENDED,
            $row['revoked_by_role'] === 'landlord' => ReasonCodes::CERTIFICATE_ADDRESS_CHANGED,
            default => ReasonCodes::CERTIFICATE_OTHER,
        };
    }

    private function planZrp(): void
    {
        $extensions = $this->records->approvedExtensions();
        foreach ($this->records->zrpRequests() as $row) {
            $id = (string) $row['id'];
            $reference = (string) $row['reference'];
            $problem = $this->zrpProblem($row, $extensions[$id] ?? null);
            if (is_string($problem)) {
                $this->skip('zrp_request', $id, $reference, $problem);
                continue;
            }
            [$officer, $decider, $extender, $revoker] = $problem;
            try {
                $key = ChainKeys::zrpRequestKey($id);
                $commit = ChainRecordBuilder::commit($this->builder->zrpRequest($row, RecordCanonicaliser::newSalt()));
                $scope = ChainKeys::scopeMask((string) $row['requested_scope']);
                $approved = $row['approved_scope'] === null ? 0 : ChainKeys::scopeMask((string) $row['approved_scope']);
            } catch (ChainEncodingException $e) {
                $this->skip('zrp_request', $id, $reference, 'the record cannot be encoded (' . $e->reason . ')');
                continue;
            }
            if ($scope === 0 || ($decider !== null && $row['status'] !== 'denied' && ($approved === 0 || ($approved & ~$scope) !== 0))) {
                $this->skip('zrp_request', $id, $reference, 'its approved scope is not a non-empty part of the requested scope');
                continue;
            }
            $requestedExpiry = ChainKeys::datetimeToChain((string) $row['requested_expires_at']);
            $docket = $commit['content_hash'];
            $digest = ChainRecordBuilder::requestDigest($officer, $docket, $scope, $requestedExpiry);
            $record = ['zrp_request', $id, $reference];
            $keyed = ['record_key' => $key];
            $this->emit('zrp', ChainActions::REQUEST_ACCESS, $record, $this->who($officer) . ' requests ' . $reference, $officer, [
                $key, $docket, $scope, $requestedExpiry,
            ], $keyed + ['expected_digest' => $digest] + $this->contentFields($commit));
            if ($decider === null) {
                continue;
            }
            if ($row['status'] === 'denied') {
                $this->emit('zrp', ChainActions::DECIDE_ACCESS, $record, $this->who($decider) . ' denies ' . $reference, $decider, [
                    $key, $digest, false, 0, 0,
                ], $keyed + ['expected_digest' => $digest]);
                continue;
            }
            $expiry = ChainKeys::datetimeToChain((string) $row['expires_at']);
            $narrowed = $expiry < $requestedExpiry ? $expiry : 0;
            $this->emit('zrp', ChainActions::DECIDE_ACCESS, $record, $this->who($decider) . ' approves ' . $reference, $decider, [
                $key, $digest, true, $approved, $narrowed,
            ], $keyed + ['expected_digest' => $digest]);
            if ($extender !== null) {
                $label = $this->who($extender) . ' extends ' . $reference;
                $this->emit('zrp', ChainActions::EXTEND_ACCESS, $record, $label, $extender, [$key, $expiry], $keyed);
            }
            if ($revoker !== null) {
                $this->emit('zrp', ChainActions::REVOKE_ACCESS, $record, $this->who($revoker) . ' revokes ' . $reference, $revoker, [$key], $keyed);
            }
        }
    }

    /**
     * Why a ZRP request cannot be replayed on chain honestly (a string), or its signers:
     * [officer, decider|null, extender|null, revoker|null].
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $extension the latest approved extension
     * @return string|array{0: string, 1: string|null, 2: string|null, 3: string|null}
     */
    private function zrpProblem(array $row, ?array $extension): string|array
    {
        $status = (string) $row['status'];
        $officer = $this->walletWithRole((string) $row['officer_user_id'], ReasonCodes::ROLE_ZRP_OFFICER);
        if ($officer === null) {
            return 'the requesting officer holds no demo wallet';
        }
        if ($this->roles[$officer]['institution_id'] !== (string) $row['institution_id']) {
            return 'the officer\'s wallet acts for another institution';
        }
        if ($status === 'expired') {
            return 'the grant has already expired';
        }
        if (!in_array($status, ['pending', 'approved', 'denied', 'revoked'], true)) {
            return 'status ' . $status . ' has no on-chain equivalent';
        }
        $requested = ChainKeys::datetimeToChain((string) $row['requested_expires_at']);
        if ($requested <= $this->now + self::MARGIN) {
            return 'its requested expiry has passed, so it can no longer be requested on chain';
        }
        if ($requested > $this->now + self::MAX_GRANT_SECONDS) {
            return 'its requested expiry is more than 30 days away (the contract cap)';
        }
        if ($status === 'pending') {
            return [$officer, null, null, null];
        }
        $decider = $row['decided_by'] === null ? null : $this->walletWithRole((string) $row['decided_by'], ReasonCodes::ROLE_ZRP_SUPERVISOR);
        if ($decider === null || !$this->sameInstitution($decider, $officer)) {
            return 'it was decided by a supervisor without a demo wallet in the officer\'s institution';
        }
        if ($status === 'denied') {
            return [$officer, $decider, null, null];
        }
        if ($row['approved_scope'] === null || $row['expires_at'] === null) {
            return 'the approval has no scope or expiry';
        }
        $expiry = ChainKeys::datetimeToChain((string) $row['expires_at']);
        if ($expiry <= $this->now + self::MARGIN) {
            return 'the grant has already expired';
        }
        $extender = null;
        if ($expiry > $requested) {
            // A decision can only shorten the expiry, so a later one needs an approved extension.
            if ($extension === null || $extension['decided_by'] === null) {
                return 'its expiry is later than requested but no approved extension is recorded';
            }
            $extender = $this->walletWithRole((string) $extension['decided_by'], ReasonCodes::ROLE_ZRP_SUPERVISOR);
            if ($extender === null || !$this->sameInstitution($extender, $officer)) {
                return 'it was extended by a supervisor without a demo wallet in the officer\'s institution';
            }
            if ($expiry > $this->now + self::MAX_GRANT_SECONDS) {
                return 'its extended expiry is more than 30 days away (the contract cap)';
            }
        }
        $revoker = null;
        if ($status === 'revoked') {
            $revoker = $row['revoked_by'] === null ? null : ($this->walletOfUser[(string) $row['revoked_by']] ?? null);
            $ok = $revoker !== null && ($revoker === $this->admin
                || ($this->roles[$revoker]['role'] === ReasonCodes::ROLE_ZRP_SUPERVISOR && $this->sameInstitution($revoker, $officer)));
            if (!$ok) {
                return 'it was revoked by an account without a demo wallet able to revoke it';
            }
        }

        return [$officer, $decider, $extender, $revoker];
    }

    private function planInstitutions(): void
    {
        foreach ($this->records->institutions(array_keys($this->institutionIds)) as $id => $row) {
            try {
                $commit = ChainRecordBuilder::commit($this->builder->institution($row, RecordCanonicaliser::newSalt()));
            } catch (ChainEncodingException $e) {
                $this->skip('institution', (string) $id, (string) $row['code'], 'the record cannot be encoded (' . $e->reason . ')');
                continue;
            }
            $key = ChainKeys::institutionKey((string) $id);
            $record = ['institution', (string) $id, (string) $row['code']];
            $this->emit('institutions', ChainActions::COMMIT_INSTITUTION, $record, 'Commit institution ' . $row['code'], null, [
                $key, $commit['content_hash'],
            ], ['record_key' => $key] + $this->contentFields($commit));
        }
    }

    // ------------------------------------------------------------------ simulation helpers

    /**
     * The wallet of an active landlord of $institutionId with the LANDLORD role, in account order.
     */
    private function landlordWalletOf(string $institutionId): ?string
    {
        foreach ($this->roles as $address => $role) {
            if ($role['role'] === ReasonCodes::ROLE_LANDLORD && $role['institution_id'] === $institutionId) {
                return $address;
            }
        }

        return null;
    }

    private function walletWithRole(string $userId, int $role): ?string
    {
        $address = $this->walletOfUser[$userId] ?? null;

        return $address !== null && $this->roles[$address]['role'] === $role ? $address : null;
    }

    private function sameInstitution(string $a, string $b): bool
    {
        return $this->roles[$a]['institution_key'] === $this->roles[$b]['institution_key'];
    }

    private function whyNotLive(?string $tenant, ?string $manager, bool $endorsed, string $because): string
    {
        return match (true) {
            $tenant === null => 'the tenant holds no demo wallet (' . $because . ')',
            $manager === null => 'no landlord of the managing institution holds a demo wallet',
            default => $endorsed ? 'it cannot be proposed on chain' : 'its property is not endorsed on chain',
        };
    }

    private function slot(string $propertyKey, string $spaceKey): string
    {
        return $propertyKey . ':' . $spaceKey;
    }

    /**
     * Why confirming or importing [$start, $end] on this space would revert (TC14 overlap, SpaceFull), or null.
     */
    private function occupancyConflict(string $propertyKey, string $spaceKey, int $start, int $end): ?string
    {
        $slot = $this->slot($propertyKey, $spaceKey);
        // Conservative: an entry counts until it has lapsed NOW (on chain it lapses no earlier).
        $current = array_values(array_filter(
            $this->occupancy[$slot] ?? [],
            fn (array $o): bool => $o['end'] === 0 || $this->now < $o['end'] + self::DAY,
        ));
        $this->occupancy[$slot] = $current;
        $end = $end === 0 ? self::UINT64_MAX : $end;
        foreach ($current as $other) {
            $otherEnd = $other['end'] === 0 ? self::UINT64_MAX : $other['end'];
            if ($start <= $otherEnd && $other['start'] <= $end) {
                return 'its dates overlap another active tenancy of the same space (TC14, one tenancy per space on chain)';
            }
        }
        if (count($current) >= self::MAX_OCCUPANCY) {
            return 'its space already holds ' . self::MAX_OCCUPANCY . ' current or upcoming tenancies';
        }

        return null;
    }

    // ------------------------------------------------------------------ steps, anchors, document

    /**
     * @param array{record: array<string, mixed>, canonical: string, content_hash: string} $commit
     * @return array<string, mixed>
     */
    private function contentFields(array $commit): array
    {
        return [
            'content_hash' => $commit['content_hash'],
            'salt' => (string) $commit['record']['salt'],
            'canonical_encrypted' => $this->builder->encryptCanonical($commit['canonical']),
        ];
    }

    /**
     * Adds one step and its pending anchor.
     *
     * @param array{0: string, 1: string, 2: string|null} $record [record type, record id, human reference]
     * @param string|null $from the signing wallet; null = the system (the admin / issuer, Path B)
     * @param array<int, mixed> $args
     * @param array<string, mixed> $anchor extra chain_anchors columns (record_key, content_hash, …)
     */
    private function emit(string $phase, string $action, array $record, string $label, ?string $from, array $args, array $anchor): void
    {
        [$recordType, $recordId, $reference] = $record;
        $spec = ChainActions::describe($action);
        $signer = $from ?? $this->admin;
        $data = $this->deployment->encodeCall($spec['contract'], $spec['function'], $args);
        $id = Uuid::v4();
        $this->anchorRows[] = $anchor + [
            'id' => $id,
            'record_type' => $recordType,
            'record_id' => $recordId,
            'action' => $action,
            'content_hash' => null,
            'salt' => null,
            'canonical_encrypted' => null,
            'schema_version' => RecordCanonicaliser::versionOf($recordType),
            'signing_path' => $spec['signing_path'],
            'contract_name' => $spec['contract'],
            'function_name' => $spec['function'],
            'calldata' => $data,
            'expected_digest' => null,
            'signer_address' => $signer,
            'actor_user_id' => $this->roles[$signer]['user_id'] ?? null,
            'chain_id' => $this->deployment->chainId(),
            'genesis_hash' => $this->deployment->genesisHash(),
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => null,
        ];
        $this->steps[$phase][] = [
            'anchorId' => $id,
            'phase' => $phase,
            'action' => $action,
            'recordType' => $recordType,
            'reference' => $reference,
            'label' => $label,
            'contract' => $spec['contract'],
            'to' => $this->deployment->address($spec['contract']),
            'function' => $spec['function'],
            'from' => $signer,
            'signer' => $this->who($signer),
            'signingPath' => $spec['signing_path'],
            'data' => $data,
            'expectEvent' => $spec['event'],
            'recordKey' => $anchor['record_key'] ?? null,
        ];
    }

    /**
     * The short wallet label ("Landlord A") of a bound address, for the plan and the report.
     */
    private function who(string $address): string
    {
        return $this->labels[$address]['label'] ?? $address;
    }

    private function skip(string $recordType, string $recordId, ?string $reference, string $reason): void
    {
        $this->skipped[] = ['recordType' => $recordType, 'recordId' => $recordId, 'reference' => $reference, 'reason' => $reason];
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        $steps = [];
        foreach (self::PHASES as $phase) {
            foreach ($this->steps[$phase] as $step) {
                $steps[] = ['step' => count($steps) + 1] + $step;
            }
        }
        $byAction = [];
        foreach ($steps as $step) {
            $byAction[$step['action']] = ($byAction[$step['action']] ?? 0) + 1;
        }
        $skippedByType = [];
        foreach ($this->skipped as $skip) {
            $skippedByType[$skip['recordType']] = ($skippedByType[$skip['recordType']] ?? 0) + 1;
        }
        $wallets = [];
        foreach ($this->labels as $address => $label) {
            if (isset($this->roles[$address])) {
                $wallets[] = [
                    'address' => $address,
                    'accountIndex' => $label['index'],
                    'label' => $label['label'],
                    'role' => ReasonCodes::ROLES[$this->roles[$address]['role']],
                ];
            }
        }

        return [
            'version' => self::PLAN_VERSION,
            'description' => 'POTVMS demo chain seed plan (docs/CHAIN-ARCHITECTURE.md §13). Execute with node contracts/scripts/seed-demo.js, '
                . 'then record the result with php bin/chain-seed-plan.php --apply=storage/chain/seed-result.json. '
                . 'Development chain 1337 only; no personal data (keys, salted commitments and codes).',
            'planId' => Uuid::v4(),
            'generatedAt' => gmdate('Y-m-d\TH:i:s\Z', $this->now),
            'plannedFor' => $this->now,
            'staleAfter' => $this->now + self::MARGIN,
            'chainId' => $this->deployment->chainId(),
            'genesisHash' => $this->deployment->genesisHash(),
            'deployBlock' => $this->deployment->deployBlock(),
            'contracts' => $this->deployment->addresses(),
            'wallets' => $wallets,
            'counts' => [
                'steps' => count($steps),
                'byAction' => $byAction,
                'skipped' => count($this->skipped),
                'skippedByType' => $skippedByType,
            ],
            'steps' => $steps,
            'skipped' => $this->skipped,
        ];
    }

    private static function shortLabel(string $label): string
    {
        $cut = strpos($label, ' (');

        return $cut === false ? $label : substr($label, 0, $cut);
    }
}
