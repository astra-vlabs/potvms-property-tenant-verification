<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Config;
use App\Core\Database;
use App\Repositories\ChainHealthRepository;
use App\Repositories\ChainStateRepository;
use App\Repositories\IntegrityRepository;
use App\Services\Audit;
use App\Services\Guards\ChainOpsGuard;

/**
 * The chain health dashboard (/admin/chain; prompt "Chain Health Dashboard"): the fourth tier at a glance.
 *
 *  - the node, asked live (block height, its latest block's time, whether it is the deployed chain instance);
 *  - the indexer, as it last reported itself (ChainStateRepository::current()): its cursor and lag, which are
 *    UNKNOWN while it cannot reach the node or has stopped (§15 F3: a stale head would read as "caught up");
 *  - the signing bridge's own health (Path B), and the anchor queue of this chain instance by action and status,
 *    with the success rate over the anchors the chain settled;
 *  - transactions per hour over 48 hours, from the indexed events;
 *  - the gas each kind of anchor cost, from the receipts the indexer recorded, and the whole register's gas as an
 *    INDICATIVE fiat figure at an assumed gas price and ETH price (config chain.cost_*: the dissertation's cost
 *    feasibility number, Chapter 1.8). The development chain itself charges nothing real;
 *  - the integrity heartbeat (IntegrityHeartbeat).
 *
 * Read-only apart from its audit entry (chain.health.view: reachability, lag and queue sizes, never a record).
 * With the layer off it reads no chain and says so; the heartbeat still shows the runs the register kept.
 */
final class ChainHealthService
{
    /** The heartbeat's span on this page: half a year (the dashboard shows a quarter, IntegrityHeartbeat::WEEKS). */
    public const HEARTBEAT_WEEKS = 26;

    /** Hours of the transactions chart, ending with the hour now running. */
    public const HOURS = 48;

    /** The indexer beats every poll (about a second apart): a heartbeat older than this means it has stopped. */
    public const INDEXER_STALE_SECONDS = 60;

    /** A lag of more blocks than this is "behind" (the indexer confirms blocks within a pass). */
    public const LAG_BEHIND = 5;

    /** Failures of anchors the chain never saw (closed before sending): not counted against the success rate. */
    /** A chain clock further ahead of real time than this is reported (a block may be stamped a few seconds early). */
    public const CLOCK_AHEAD_SECONDS = 3600;

    public const WITHDRAWN = ['superseded', 'stale_chain', 'tx_released', 'chain_reset'];

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly ChainStateRepository $state,
        private readonly ChainHealthRepository $repo,
        private readonly IntegrityRepository $integrity,
        private readonly IntegrityHeartbeat $heartbeat,
        private readonly ChainOpsGuard $guard,
        private readonly Audit $audit,
    ) {
    }

    /**
     * Everything the dashboard shows.
     *
     * @return array<string, mixed>
     */
    public function overview(AuthUser $viewer): array
    {
        $this->guard->authorize($viewer, 'health.view', []);
        $now = $this->db->now();
        $manage = $this->guard->can($viewer, 'health.manage', []);
        $data = [
            'enabled' => $this->mode->enabled(),
            'configured' => $this->mode->configured(),
            // Why the §7 guard refuses the configured chain: the administrator's business only (as the banner).
            'guard_problem' => $manage && $this->mode->configured() ? $this->mode->guardProblem() : null,
            'can_manage' => $manage,
            'generated_at' => $now,
            'cost' => $this->costAssumptions(),
        ];
        if (!$data['enabled']) {
            // Off: no deployment is read; the instance the indexer last followed stands in for it.
            $data['heartbeat'] = $this->heartbeat->build($now, self::HEARTBEAT_WEEKS, $this->state->current()['genesis_hash'] ?? null);
            $this->db->transaction(function (): void {
                $this->audit->record('chain.health.view', context: ['enabled' => false]);
            });

            return $data;
        }

        [$deployment, $deploymentProblem] = $this->deployment();
        $indexer = $this->indexer();
        $node = $this->node($deployment, $deploymentProblem, (new \DateTimeImmutable($now))->getTimestamp());
        $genesis = $deployment?->genesisHash() ?? $indexer['genesis'];
        $anchors = $this->anchors($genesis);
        $data['heartbeat'] = $this->heartbeat->build($now, self::HEARTBEAT_WEEKS, $genesis, $deployment?->deployedAt());
        $data += [
            'network' => $this->mode->walletNetwork(),
            'dev_chain' => $this->mode->devChain(),
            'deployment' => $deployment === null ? null : [
                'genesis' => $deployment->genesisHash(),
                'deploy_block' => $deployment->deployBlock(),
                'deployed_at' => $deployment->deployedAt(),
            ],
            'deployment_problem' => $deploymentProblem,
            'node' => $node,
            'indexer' => $indexer,
            'bridge' => $this->bridge(),
            'anchors' => $anchors,
            'earlier' => $this->repo->earlierInstances($genesis),
            'hourly' => $this->hourly($now),
            'gas' => $this->gas($genesis),
            'unapplied' => count($this->integrity->unapplied(100)),
        ];
        $data['state'] = self::overall($data);

        $this->db->transaction(function () use ($data): void {
            $this->audit->record('chain.health.view', context: [
                'enabled' => true,
                'state' => $data['state']['key'],
                'reachable' => $data['node']['reachable'],
                'head' => $data['node']['head'],
                'lag' => $data['indexer']['lag'],
                'waiting' => $data['anchors']['waiting'],
                'failed' => $data['anchors']['failed'],
            ]);
        });

        return $data;
    }

    /**
     * The admin dashboard's view of the chain (/admin): null while the layer is off (then nothing changes there,
     * §7); otherwise the integrity heartbeat, the indexer's last word on the node and the anchor queue. No live call:
     * the dashboard never waits on a node (as the banner, ChainMode::bannerData()). Audited with the dashboard.
     *
     * @return array<string, mixed>|null
     */
    public function glance(AuthUser $admin, string $now): ?array
    {
        $this->guard->authorize($admin, 'health.view', []);
        if (!$this->mode->enabled()) {
            return null;
        }
        $indexer = $this->indexer();
        [$deployment] = $this->deployment();
        $genesis = $deployment?->genesisHash() ?? $indexer['genesis'];
        $anchors = $this->anchors($genesis);
        $state = $this->state->current();

        return [
            'heartbeat' => $this->heartbeat->build($now, IntegrityHeartbeat::WEEKS, $genesis, $deployment?->deployedAt()),
            'indexer' => $indexer,
            'reachable' => $state['chain_reachable'] ?? null,
            'deployed' => $deployment !== null,
            'anchors' => [
                'waiting' => $anchors['waiting'],
                'failed' => $anchors['failed'],
                'confirmed' => $anchors['totals']['confirmed'],
                'success_rate' => $anchors['success_rate'],
            ],
        ];
    }

    /**
     * The one answer the page leads with: the most pressing problem of the tier, or that it is healthy.
     *
     * @param array<string, mixed> $d overview() so far
     * @return array{key: string, tone: string, title: string, lead: string}
     */
    public static function overall(array $d): array
    {
        $node = $d['node'];
        $indexer = $d['indexer'];
        $anchors = $d['anchors'];
        $queued = (int) $anchors['waiting'];
        $queuedText = $queued === 0 ? 'Nothing is waiting to be anchored.' : ($queued === 1
            ? '1 anchor is waiting and goes out when the chain answers again.'
            : $queued . ' anchors are waiting and go out when the chain answers again.');

        return match (true) {
            $d['deployment'] === null => [
                'key' => 'undeployed',
                'tone' => 'warning',
                'title' => 'No contracts are deployed on this chain yet.',
                'lead' => 'POTVMS keeps working and queues what it will anchor. Deploy and seed the development chain with '
                    . 'php bin/chain-demo.php fresh.',
            ],
            $node['reachable'] === false => [
                'key' => 'down',
                'tone' => 'bad',
                'title' => 'The chain is unreachable.',
                'lead' => 'Records still save in POTVMS and wait to be anchored (TC35); nothing is lost. ' . $queuedText,
            ],
            $node['instance_matches'] === false => [
                'key' => 'instance',
                'tone' => 'bad',
                'title' => 'The node is not the chain the contracts were deployed on.',
                'lead' => 'The chain was reset since the deployment. The indexer orphans the old anchors; redeploy and seed the new '
                    . 'instance (php bin/chain-demo.php deploy seed).',
            ],
            $indexer['status'] === 'stopped' || $indexer['status'] === 'never' => [
                'key' => 'indexer',
                'tone' => 'warning',
                'title' => $indexer['status'] === 'never' ? 'The indexer has never run.' : 'The indexer has stopped.',
                'lead' => 'Blocks are still mined, but nothing mirrors them into POTVMS, so no attestation is confirmed and its lag '
                    . 'is unknown. Start it with php bin/chain-demo.php indexer-up.',
            ],
            $indexer['lag'] !== null && $indexer['lag'] > self::LAG_BEHIND => [
                'key' => 'behind',
                'tone' => 'warning',
                'title' => 'The indexer is ' . number_format((int) $indexer['lag']) . ' blocks behind the chain.',
                'lead' => 'It catches up on its own; attestations in the blocks it has not read yet wait for it.',
            ],
            (int) ($node['clock_ahead'] ?? 0) > self::CLOCK_AHEAD_SECONDS => [
                'key' => 'clock',
                'tone' => 'warning',
                'title' => "The chain's clock is " . self::span((int) $node['clock_ahead']) . ' ahead of real time.',
                'lead' => 'Its clock was moved forward (evm_increaseTime, from the command line). The contracts derive expiry from '
                    . 'the block time, so certificates and ZRP grants read as expired on chain before POTVMS expires them, and the '
                    . 'integrity check reports each as a status mismatch. A fresh chain resets the clock (php bin/chain-demo.php fresh).',
            ],
            $d['bridge']['reachable'] === false => [
                'key' => 'bridge',
                'tone' => 'warning',
                'title' => 'The signing bridge is not answering.',
                'lead' => 'System anchors (certificates, audit batches, role grants) wait in the queue; people can still sign their own '
                    . 'steps. ' . $queuedText,
            ],
            default => [
                'key' => 'healthy',
                'tone' => 'good',
                'title' => 'The chain is live and the index is caught up.',
                'lead' => ($node['head'] !== null ? 'Block ' . number_format((int) $node['head']) . ' is the head, and ' : '')
                    . 'every block up to it is mirrored into POTVMS. ' . $queuedText,
            ],
        };
    }

    /**
     * The indicative-cost assumptions: gas price, ETH price and the gas prices of the sensitivity rows.
     *
     * @return array{gwei: float, eth_usd: float, scenarios: list<float>}
     */
    public function costAssumptions(): array
    {
        $gwei = max(0.0, (float) $this->config->get('chain.cost_gas_price_gwei', 10));
        $scenarios = [];
        foreach ((array) $this->config->get('chain.cost_scenarios_gwei', [1, 10, 50]) as $value) {
            if (is_numeric($value) && (float) $value > 0) {
                $scenarios[] = (float) $value;
            }
        }
        sort($scenarios);

        return [
            'gwei' => $gwei,
            'eth_usd' => max(0.0, (float) $this->config->get('chain.cost_eth_usd', 2500)),
            'scenarios' => array_values(array_unique($scenarios, SORT_REGULAR)),
        ];
    }

    /**
     * Gas in US dollars at a gas price (gwei) and an ETH price.
     */
    public static function usd(int|float $gas, float $gwei, float $ethUsd): float
    {
        return $gas * $gwei * 1e-9 * $ethUsd;
    }

    /**
     * A span in words: "90 days", "5 hours", "12 minutes".
     */
    public static function span(int $seconds): string
    {
        $unit = match (true) {
            $seconds >= 86400 => [86400, 'day'],
            $seconds >= 3600 => [3600, 'hour'],
            default => [60, 'minute'],
        };
        $n = max(1, intdiv($seconds, $unit[0]));

        return $n . ' ' . $unit[1] . ($n === 1 ? '' : 's');
    }

    /**
     * @return array{0: ChainDeployment|null, 1: string|null}
     */
    private function deployment(): array
    {
        try {
            return [$this->clients->deployment(), null];
        } catch (ChainDeploymentException $e) {
            return [null, $e->getMessage()];
        }
    }

    /**
     * The node, asked now: never throws, and one failed call answers for the rest.
     *
     * @return array{reachable: bool|null, head: int|null, latest_at: int|null, clock_ahead: int, instance_matches: bool|null,
     *     problem: string|null}
     */
    private function node(?ChainDeployment $deployment, ?string $deploymentProblem, int $now): array
    {
        $out = ['reachable' => null, 'head' => null, 'latest_at' => null, 'clock_ahead' => 0, 'instance_matches' => null,
            'problem' => null];
        try {
            $reader = $this->clients->reader();
            $out['head'] = $reader->blockNumber();
            $out['reachable'] = true;
            $latest = $reader->block('latest');
            if (is_array($latest) && isset($latest['timestamp'])) {
                $out['latest_at'] = ChainReader::quantity($latest['timestamp'], 'timestamp');
                // A development chain's clock moved ahead with evm_increaseTime (the e2e 'expired' step, §17.3):
                // every expiry the contracts derive then runs early, so the page says so.
                $out['clock_ahead'] = max(0, $out['latest_at'] - $now);
            }
            if ($deployment !== null) {
                $out['instance_matches'] = $reader->genesisHash() === strtolower($deployment->genesisHash());
            }
        } catch (ChainUnavailableException) {
            $out['reachable'] = false;
            $out['problem'] = 'unreachable';
        } catch (ChainRpcException) {
            $out['problem'] = 'rpc_error';
        } catch (\InvalidArgumentException) {
            $out['reachable'] = false;
            $out['problem'] = 'misconfigured';
        }
        if ($deploymentProblem !== null && $out['problem'] === null) {
            $out['problem'] = 'deployment_missing';
        }

        return $out;
    }

    /**
     * The indexer as it last reported itself, with an honest status: following, behind, blind (it runs but cannot
     * reach the node: lag unknown), stopped (no heartbeat for a minute: lag unknown) or never.
     *
     * @return array<string, mixed>
     */
    private function indexer(): array
    {
        $s = $this->state->current();
        if ($s === null) {
            return ['status' => 'never', 'lag' => null, 'cursor' => null, 'head' => null, 'genesis' => null, 'heartbeat_age' => null,
                'down_seconds' => null, 'resets' => 0];
        }
        $age = $s['heartbeat_age_seconds'];
        $status = match (true) {
            $age === null => 'never',
            $age > self::INDEXER_STALE_SECONDS => 'stopped',
            $s['chain_reachable'] === false => 'blind',
            $s['lag'] !== null && $s['lag'] > self::LAG_BEHIND => 'behind',
            $s['chain_reachable'] === true => 'following',
            default => 'blind',
        };

        return [
            'status' => $status,
            // Only a running indexer that reaches the node knows its lag (§15 F3).
            'lag' => in_array($status, ['following', 'behind'], true) ? $s['lag'] : null,
            'cursor' => $s['last_indexed_block'],
            'head' => $s['head_block'],
            'genesis' => $s['genesis_hash'],
            'heartbeat_age' => $age,
            'down_seconds' => $s['rpc_down_seconds'],
            'resets' => $s['reset_count'],
        ];
    }

    /**
     * The bridge's own report (GET /health): whether it answers, and what it says about the registry.
     *
     * @return array{reachable: bool|null, ok: bool|null, paused: bool|null, sealed: bool|null, issuer: bool|null, problems: list<string>}
     */
    private function bridge(): array
    {
        $out = ['reachable' => null, 'ok' => null, 'paused' => null, 'sealed' => null, 'issuer' => null, 'problems' => []];
        try {
            $health = $this->clients->bridge()->health();
            $out['reachable'] = true;
            $out['ok'] = isset($health['ok']) ? (bool) $health['ok'] : null;
            $out['paused'] = isset($health['paused']) ? (bool) $health['paused'] : null;
            $out['sealed'] = isset($health['importsSealed']) ? (bool) $health['importsSealed'] : null;
            $out['issuer'] = isset($health['signerIsIssuer']) ? (bool) $health['signerIsIssuer'] : null;
            foreach ((array) ($health['problems'] ?? []) as $problem) {
                if (is_string($problem) && preg_match('/^[A-Z_]{1,40}$/', $problem) === 1) {
                    $out['problems'][] = $problem;
                }
            }
        } catch (ChainUnavailableException | ChainBridgeException) {
            $out['reachable'] = false;
        }

        return $out;
    }

    /**
     * The anchors of this chain instance per action and status, the queue and the success rate.
     *
     * @return array<string, mixed>
     */
    private function anchors(?string $genesis): array
    {
        $statuses = ['pending', 'submitted', 'confirmed', 'failed', 'reverted'];
        $rows = [];
        foreach ($this->repo->anchorsByActionAndStatus($genesis) as $r) {
            if (!in_array($r['status'], $statuses, true)) {
                continue;
            }
            $rows[$r['action']] ??= [
                'action' => $r['action'],
                'label' => ChainEventDescriber::actionLabel($r['action']),
                'contract' => $r['contract_name'],
                'function' => $r['function_name'],
                'path' => $r['signing_path'],
            ] + array_fill_keys($statuses, 0);
            $rows[$r['action']][$r['status']] += $r['n'];
        }
        $totals = array_fill_keys($statuses, 0);
        foreach ($rows as $row) {
            foreach ($statuses as $status) {
                $totals[$status] += $row[$status];
            }
        }
        $withdrawn = 0;
        $codes = [];
        if ($genesis !== null) {
            foreach ($this->repo->failureCodes($genesis) as $f) {
                if ($f['status'] === 'failed' && in_array($f['code'], self::WITHDRAWN, true)) {
                    $withdrawn += $f['n'];
                    continue;
                }
                $codes[] = $f;
            }
        }
        $settled = $totals['confirmed'] + $totals['failed'] + $totals['reverted'] - $withdrawn;
        uasort($rows, static fn (array $a, array $b): int => [$b['pending'] + $b['submitted'], $b['failed'] + $b['reverted'], $a['label']]
            <=> [$a['pending'] + $a['submitted'], $a['failed'] + $a['reverted'], $b['label']]);

        return [
            'rows' => array_values($rows),
            'totals' => $totals,
            'waiting' => $totals['pending'] + $totals['submitted'],
            'waiting_people' => array_sum(array_map(
                static fn (array $r): int => $r['path'] === 'A' ? $r['pending'] + $r['submitted'] : 0,
                $rows,
            )),
            'failed' => $totals['failed'] + $totals['reverted'] - $withdrawn,
            'withdrawn' => $withdrawn,
            'codes' => array_slice($codes, 0, 6),
            'settled' => max(0, $settled),
            'success_rate' => $settled > 0 ? $totals['confirmed'] / $settled * 100 : null,
        ];
    }

    /**
     * Transactions per hour over the last HOURS hours (the last one still running), by block time.
     *
     * @return array{labels: list<string>, tips: list<string>, values: list<int>, total: int, peak: int, peak_at: string|null,
     *     from: int, to: int, ahead: int}
     */
    private function hourly(string $now): array
    {
        $at = (new \DateTimeImmutable($now))->getTimestamp();
        $to = intdiv($at, 3600) * 3600 + 3600;
        $from = $to - self::HOURS * 3600;
        $counts = $this->repo->transactionsPerHour($from, $to);
        $labels = [];
        $ticks = [];
        $tips = [];
        $values = [];
        $peak = 0;
        $peakAt = null;
        $zone = new \DateTimeZone(date_default_timezone_get());
        for ($h = $from; $h < $to; $h += 3600) {
            $start = (new \DateTimeImmutable('@' . $h))->setTimezone($zone);
            $labels[] = $start->format('H:00');
            // The axis names each day at its midnight, and noon between (the bars carry the hours: review P2-14).
            $ticks[] = match ($start->format('H')) {
                '00' => $start->format('D j M'),
                '12' => '12:00',
                default => '',
            };
            $tips[] = $start->format('D j M, H:00') . "\u{2013}" . $start->modify('+1 hour')->format('H:00');
            $n = $counts[$h] ?? 0;
            $values[] = $n;
            if ($n > $peak) {
                $peak = $n;
                $peakAt = $start->format('D j M, H:00');
            }
        }

        return [
            'labels' => $labels,
            'ticks' => $ticks,
            'tips' => $tips,
            'values' => $values,
            'total' => array_sum($values),
            'peak' => $peak,
            'peak_at' => $peakAt,
            'from' => $from,
            'to' => $to,
            // A clock moved ahead with evm_increaseTime stamps blocks after now: counted apart, never hidden.
            'ahead' => $this->repo->transactionsStampedAfter($to),
        ];
    }

    /**
     * Gas per action (live, from the receipts of this chain instance) and the register's indicative cost.
     *
     * @return array<string, mixed>
     */
    private function gas(?string $genesis): array
    {
        $cost = $this->costAssumptions();
        $rows = [];
        foreach ($genesis === null ? [] : $this->repo->gasByAction($genesis) as $r) {
            $rows[] = $r + [
                'label' => ChainEventDescriber::actionLabel($r['action']),
                'usd' => self::usd($r['total'], $cost['gwei'], $cost['eth_usd']),
                'usd_each' => self::usd($r['avg'], $cost['gwei'], $cost['eth_usd']),
            ];
        }
        $total = array_sum(array_column($rows, 'total'));
        $calls = array_sum(array_column($rows, 'calls'));
        $scenarios = [];
        foreach ($cost['scenarios'] as $gwei) {
            $scenarios[] = ['gwei' => $gwei, 'usd' => self::usd($total, $gwei, $cost['eth_usd']), 'eth' => $total * $gwei * 1e-9];
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'calls' => $calls,
            'average' => $calls > 0 ? $total / $calls : null,
            'eth' => $total * $cost['gwei'] * 1e-9,
            'usd' => self::usd($total, $cost['gwei'], $cost['eth_usd']),
            'scenarios' => $scenarios,
        ];
    }
}
