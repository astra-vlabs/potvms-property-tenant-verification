<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\AuthUser;
use App\Core\Config;
use App\Core\Container;
use App\Repositories\UserRepository;
use App\Services\Chain\Abi;
use App\Services\Chain\AnchorCalls;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainSyncService;
use App\Services\Chain\MerkleTree;

/**
 * Test builders for the chain-integrity module (tests/Feature/Chain/integrity): records anchored and confirmed
 * on a fake chain (ChainFake), and a small emulation of the contracts' view functions that answers from what the
 * indexer confirmed (the anchors' own calldata), so the IntegrityChecker and the public proof read the same
 * commitments a real chain would hold.
 *
 *   $chain = ChainFake::install($this, $this->db);
 *   $it = new IntegrityFactory($this->factory, $chain, fn () => $this->container());
 *   $it->emulate();                                        // recordOf, verify, tenancyOf, batchOf, verifyEntry, …
 *   $t = $it->anchoredTenancy();                           // an active tenancy imported on chain and confirmed
 *   $c = $it->issuedCertificate($t);                        // its certificate issued on chain and confirmed
 *   $it->certificateStatus[$c['key']] = 3;                  // the chain now reads it REVOKED
 *   IntegrityFactory::demoMode($this);                       // APP_ENV=local + CHAIN_DEMO_MODE for this test
 */
final class IntegrityFactory
{
    public const ZERO = AnchorCalls::ZERO_BYTES32;
    public const ZERO_ADDRESS = AnchorCalls::ZERO_ADDRESS;

    /** certificate key => CertificateRegistry.Status the fake chain reports (default: derived). */
    public array $certificateStatus = [];

    /** tenancy key => TenancyAttestation.Status the fake chain reports (default: derived). */
    public array $tenancyStatus = [];

    /** root => overrides of AuditAnchor.batchOf (fromSeq, toSeq, count, voided). */
    public array $batchOverrides = [];

    /** @var \Closure(): Container */
    private readonly \Closure $container;

    private ?Container $kept = null;

    /**
     * @param callable(): Container $container the test's container() (services are built from it)
     */
    public function __construct(
        private readonly Factory $factory,
        public readonly ChainFake $chain,
        callable $container,
    ) {
        $this->container = \Closure::fromCallable($container);
    }

    /**
     * APP_ENV=local and CHAIN_DEMO_MODE=1 for every container of this test (ChainMode::demoMode), on top of ChainFake.
     */
    public static function demoMode(FeatureTestCase $test): void
    {
        $test->onEachContainer(static function (Container $c): void {
            /** @var array<string, mixed> $items */
            $items = require dirname(__DIR__, 2) . '/config/config.php';
            $items['app']['env'] = 'local';
            $items['chain'] = array_replace($items['chain'], [
                'enabled' => true,
                'chain_id' => ChainDeployment::DEV_CHAIN_ID,
                'allow_production_chain' => false,
                'demo_mode' => true,
                'rpc_url' => 'http://127.0.0.1:8545',
                'wallet_rpc_url' => 'http://127.0.0.1:8545',
                'bridge_url' => 'http://127.0.0.1:3001',
                'bridge_secret' => ChainFake::SECRET,
                'audit_batch_seconds' => 300,
            ]);
            $c->instance(Config::class, new Config($items));
        });
    }

    public function actor(string $userId): AuthUser
    {
        return AuthUser::fromRow((array) $this->c()->get(UserRepository::class)->findAuthRow($userId));
    }

    /**
     * One container for this factory's own calls, kept alive: services reach the chain clients through a weak
     * reference to the container that built them.
     */
    public function c(): Container
    {
        return $this->kept ??= ($this->container)();
    }

    /**
     * An active tenancy (CertificateFactory::scenario) imported on chain by the admin (Path B) and confirmed.
     *
     * @param array<string, mixed> $tenancyOverrides
     * @return array<string, mixed> the scenario plus anchor_id and key
     */
    public function anchoredTenancy(array $tenancyOverrides = []): array
    {
        $scenario = (new CertificateFactory($this->factory))->scenario('tenancy_confirmed', [], $tenancyOverrides + [
            'start_date' => date('Y-m-d', strtotime('-60 days')),
            'status' => 'active',
        ]);
        $request = $this->c()->get(AnchorService::class)->prepare(
            ChainActions::IMPORT_TENANCY,
            ['id' => $scenario['tenancy_id']],
            $this->actor($scenario['admin_id']),
        );
        $this->chain->confirm($request->id);

        return $scenario + ['anchor_id' => $request->id, 'key' => $request->recordKey];
    }

    /**
     * A certificate on the scenario's tenancy, issued on chain (Path B) and confirmed.
     *
     * @param array<string, mixed> $scenario from anchoredTenancy()
     * @param array<string, mixed> $overrides certificate columns
     * @return array{id: string, token: string, reference: string, request_id: string, anchor_id: string, key: string}
     */
    public function issuedCertificate(array $scenario, array $overrides = []): array
    {
        $certificate = (new CertificateFactory($this->factory))->certificate($scenario, $overrides);
        $request = $this->c()->get(AnchorService::class)->prepare(
            ChainActions::ISSUE_CERTIFICATE,
            ['id' => $certificate['id']],
            $this->actor($scenario['admin_id']),
        );
        $this->chain->confirm($request->id);

        return $certificate + ['anchor_id' => $request->id, 'key' => $request->recordKey];
    }

    /**
     * Applies every confirmed anchor (ChainSyncService), as the worker would.
     *
     * @return array{applied: int, unchanged: int, retrying: int, failed: int}
     */
    public function sync(): array
    {
        return $this->c()->get(ChainSyncService::class)->run();
    }

    /**
     * The contracts' view functions, answered from the confirmed anchors' own calldata (what the chain holds).
     */
    public function emulate(): void
    {
        $this->chain->onView('CertificateRegistry', 'recordOf', function (array $args): array {
            $call = $this->confirmedCall((string) $args['key'], [ChainActions::ISSUE_CERTIFICATE, ChainActions::IMPORT_CERTIFICATE]);

            return $call === null ? [self::ZERO, self::ZERO] : [$call['args']['contentHash'], $call['args']['tenancyKey']];
        });
        $this->chain->onView('CertificateRegistry', 'verify', function (array $args): array {
            $key = strtolower((string) $args['key']);
            $call = $this->confirmedCall($key, [ChainActions::ISSUE_CERTIFICATE, ChainActions::IMPORT_CERTIFICATE]);
            if ($call === null) {
                return [0, 0, 0, 0];
            }
            $expires = (int) $call['args']['expiresAt'];
            $status = $this->certificateStatus[$key]
                ?? ($this->confirmedCall($key, [ChainActions::REVOKE_CERTIFICATE]) !== null ? 3 : ($expires <= time() ? 2 : 1));

            return [$status, (int) $call['args']['issuedAt'], $expires, (int) $call['anchor']['block_number']];
        });
        $this->chain->onView('CertificateRegistry', 'provenanceOf', function (array $args): array {
            $call = $this->confirmedCall((string) $args['key'], [ChainActions::ISSUE_CERTIFICATE, ChainActions::IMPORT_CERTIFICATE]);

            return [$call === null ? 0 : ($call['anchor']['action'] === ChainActions::IMPORT_CERTIFICATE ? 2 : 1)];
        });
        $this->chain->onView('TenancyAttestation', 'tenancyOf', function (array $args): array {
            $key = strtolower((string) $args['key']);
            $call = $this->confirmedCall($key, [ChainActions::PROPOSE_TENANCY, ChainActions::IMPORT_TENANCY]);
            if ($call === null) {
                return [[self::ZERO, self::ZERO, self::ZERO, self::ZERO_ADDRESS, 0, self::ZERO_ADDRESS, 0, 0, 0, 0, 0, 0, false]];
            }
            $imported = $call['anchor']['action'] === ChainActions::IMPORT_TENANCY;
            $t = $imported ? $call['args']['r'] : $call['args'];
            $content = $t['contentHash'];
            $end = (int) $t['endDate'];
            $renewal = $this->confirmedCall($key, [ChainActions::RENEW_TENANCY]);
            if ($renewal !== null) {
                $content = $renewal['args']['contentHash'];
                $end = (int) $renewal['args']['endDate'];
            }
            $endedAt = $imported ? (int) $t['endedAt'] : 0;
            $status = $this->tenancyStatus[$key] ?? match (true) {
                $this->confirmedCall($key, [ChainActions::END_TENANCY]) !== null || $endedAt !== 0 => 4,
                $imported || $this->confirmedCall($key, [ChainActions::CONFIRM_TENANCY]) !== null => 2,
                default => 1,
            };

            return [[
                $t['propertyKey'], $t['spaceKey'], $content, self::ZERO_ADDRESS, (int) $t['startDate'],
                $t['tenant'] ?? self::ZERO_ADDRESS, $end, 1, $imported ? 0 : 1, $endedAt, $status, 0, $imported,
            ]];
        });
        $this->chain->onView('PropertyAnchor', 'propertyOf', function (array $args): array {
            $commits = [ChainActions::ANCHOR_PROPERTY, ChainActions::IMPORT_PROPERTY, ChainActions::RECOMMIT_PROPERTY];
            $call = $this->confirmedCall((string) $args['key'], $commits);
            if ($call === null) {
                return [[self::ZERO, self::ZERO, self::ZERO_ADDRESS, 0, false, self::ZERO_ADDRESS, 0]];
            }
            $endorsed = ($call['args']['endorsed'] ?? false) === true
                || $this->confirmedCall((string) $args['key'], [ChainActions::ENDORSE_PROPERTY]) !== null;

            return [[$call['args']['standHash'], $call['args']['contentHash'], self::ZERO_ADDRESS, 1, false, self::ZERO_ADDRESS, $endorsed ? 1 : 0]];
        });
        $this->chain->onView('AuditAnchor', 'batchOf', function (array $args): array {
            $root = strtolower((string) $args['root']);
            $call = $this->confirmedCall($root, [ChainActions::ANCHOR_AUDIT_BATCH]);
            if ($call === null) {
                return [[0, 0, 0, 0, 0, 0, self::ZERO_ADDRESS, false]];
            }
            $o = $this->batchOverrides[$root] ?? [];

            return [[
                $o['fromSeq'] ?? (int) $call['args']['fromSeq'], $o['toSeq'] ?? (int) $call['args']['toSeq'],
                $o['count'] ?? (int) $call['args']['count'], 0, 1, (int) $call['anchor']['block_number'], ChainFake::SYSTEM_SIGNER,
                $o['voided'] ?? false,
            ]];
        });
        $this->chain->onView('AuditAnchor', 'verifyEntry', function (array $args): array {
            $root = strtolower((string) $args['root']);
            $anchored = $this->confirmedCall($root, [ChainActions::ANCHOR_AUDIT_BATCH]) !== null
                && !($this->batchOverrides[$root]['voided'] ?? false);

            return [$anchored && MerkleTree::verify((string) $args['leaf'], array_values((array) $args['proof']), $root)];
        });
    }

    /**
     * The newest confirmed anchor of $actions under a record key, with its calldata decoded.
     *
     * @param list<string> $actions
     * @return array{anchor: array<string, mixed>, args: array<array-key, mixed>}|null
     */
    public function confirmedCall(string $key, array $actions): ?array
    {
        $anchor = $this->factory->db->fetchOne(
            'SELECT * FROM chain_anchors WHERE record_key = ? AND status = ? AND action IN (' . implode(',', array_fill(0, count($actions), '?')) . ')
              ORDER BY block_number DESC, event_id DESC LIMIT 1',
            array_merge([strtolower($key), 'confirmed'], $actions),
        );
        if ($anchor === null) {
            return null;
        }
        $function = $this->chain->deployment->function((string) $anchor['contract_name'], (string) $anchor['function_name']);

        return ['anchor' => $anchor, 'args' => Abi::decodeFunctionCall($function, (string) $anchor['calldata'])];
    }
}
