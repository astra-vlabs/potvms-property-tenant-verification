<?php
/**
 * Chain health (/admin/chain; /audit/chain for an oversight auditor, read-only): prompt "Chain Health Dashboard" and
 * "Integrity Heartbeat". One focal answer on an ink panel (is the fourth tier healthy, and if not, what is wrong
 * first) with the four parts of the tier beside it (node, indexer, bridge, anchor queue); the figures worth a glance;
 * transactions per hour; the anchor queue by action; the integrity heartbeat; gas per anchor type and the register's
 * INDICATIVE cost at stated assumptions; the live per-call gas table. Aggregates, statuses and codes only.
 *
 * @var bool $enabled
 * @var bool $configured
 * @var string|null $guard_problem
 * @var bool $can_manage
 * @var string $generated_at
 * @var array<string, mixed> $heartbeat
 * @var array{gwei: float, eth_usd: float, scenarios: list<float>} $cost
 * @var array<string, mixed> $network      (enabled only; and every key below)
 * @var bool $dev_chain
 * @var array<string, mixed>|null $deployment
 * @var string|null $deployment_problem
 * @var array<string, mixed> $node
 * @var array<string, mixed> $indexer
 * @var array<string, mixed> $bridge
 * @var array<string, mixed> $anchors
 * @var array{anchors: int, instances: int} $earlier
 * @var array<string, mixed> $hourly
 * @var array<string, mixed> $gas
 * @var int $unapplied
 * @var array{key: string, tone: string, title: string, lead: string} $state
 */

use App\Core\Chart;
use App\Services\Chain\ChainHealthService;

$nowTs = (new DateTimeImmutable($generated_at))->getTimestamp();
$ago = static function (?int $seconds): string {
    return match (true) {
        $seconds === null => 'unknown',
        $seconds < 5 => 'just now',
        $seconds < 60 => $seconds . ' s ago',
        $seconds < 3600 => intdiv($seconds, 60) . ' min ago',
        $seconds < 86400 => intdiv($seconds, 3600) . ' h ago',
        default => intdiv($seconds, 86400) . (intdiv($seconds, 86400) === 1 ? ' day ago' : ' days ago'),
    };
};
$during = static fn (?int $seconds): string => $seconds === null ? '' : ($seconds < 60 ? $seconds . ' s'
    : ($seconds < 3600 ? intdiv($seconds, 60) . ' min' : ($seconds < 86400 ? intdiv($seconds, 3600) . ' h' : intdiv($seconds, 86400) . ' days')));
$usd = static fn (float $v): string => '$' . ($v > 0 && $v < 10 ? number_format($v, 2) : number_format($v));
$gwei = static fn (float $v): string => Chart::number($v, abs($v - round($v)) < 1e-9 ? 0 : 2) . ' gwei';
$assumption = 'indicative, at ' . $gwei($cost['gwei']) . ' and ' . $usd($cost['eth_usd']) . ' per ETH';
$glyph = static fn (string $tone): string => icon(match ($tone) {
    'good' => 'check-circle',
    'bad' => 'x-circle',
    'warning' => 'alert-triangle',
    default => 'clock',
});
$heartbeatId = 'chain-heartbeat';
?>
<div class="page-header">
    <div>
        <h1>Chain health</h1>
        <p class="muted mb-0">The development chain, the indexer that mirrors it into POTVMS, and everything anchored on it, as at <?= e(format_date($generated_at, true)) ?>.</p>
    </div>
    <?php if ($can_manage && $enabled): ?>
        <div class="actions">
            <a class="btn" href="<?= e(url('/admin/chain/integrity')) ?>"><?= icon('shield') ?>Integrity</a>
            <a class="btn btn-primary" href="<?= e(url('/admin/chain/explorer')) ?>"><?= icon('cube') ?>Block explorer</a>
        </div>
    <?php endif; ?>
</div>

<!--flash-->

<?php if (!$enabled): ?>
    <section class="focus-panel focus-panel-canvas" aria-labelledby="chain-health-off">
        <div class="focus-copy">
            <p class="eyebrow eyebrow-plain">Blockchain layer</p>
            <h2 class="focus-title" id="chain-health-off">The blockchain layer is switched off.</h2>
            <p class="focus-lead">POTVMS is not talking to any chain, so there is no block height, indexer or anchor queue to report, and nothing here is read from one. Records save in MySQL exactly as before.</p>
            <?php if ($guard_problem !== null): ?>
                <p class="chain-message is-bad mt-3"><?= icon('alert-triangle') ?><span><?= e($guard_problem) ?></span></p>
            <?php elseif ($can_manage): ?>
                <p class="kv-inline"><span>Switch it on with <code>CHAIN_ENABLED</code> in the environment (docs/CHAIN-E2E.md §3).</span></p>
            <?php endif; ?>
        </div>
        <div class="focus-media"><?= illustration('ledger-audit') ?></div>
    </section>
    <?php if ((int) $heartbeat['days_checked'] > 0): ?>
        <section class="chain-ops-block" aria-label="Integrity heartbeat">
            <?php require __DIR__ . '/../_heartbeat.php'; ?>
        </section>
    <?php endif; ?>
    <?php return; ?>
<?php endif; ?>

<?php
$tone = $state['tone'];
$clockAhead = (int) $node['clock_ahead'] > ChainHealthService::CLOCK_AHEAD_SECONDS;
$tiers = [];
// The node, asked just now.
$tiers[] = [
    'name' => 'Chain node',
    'tone' => match (true) {
        $node['reachable'] === false => 'bad',
        $node['instance_matches'] === false => 'bad',
        $clockAhead => 'warning',
        $node['reachable'] === true => 'good',
        default => 'unknown',
    },
    'state' => match (true) {
        $node['reachable'] === false => 'Unreachable',
        $node['reachable'] === true && $node['instance_matches'] === false => 'Another chain instance',
        $node['reachable'] === true => 'Reachable · block ' . number_format((int) $node['head']),
        default => 'Not answering as expected',
    },
    'meta' => ($dev_chain ? 'Development chain ' : 'Chain ') . (int) $network['chain_id']
        . ($clockAhead ? ' · its clock runs ' . ChainHealthService::span((int) $node['clock_ahead']) . ' ahead'
            : ($node['latest_at'] !== null ? ' · latest block ' . $ago(max(0, $nowTs - (int) $node['latest_at'])) : '')),
];
// The indexer, as it last reported itself (§15 F3: no lag while it cannot see the node).
$tiers[] = [
    'name' => 'Indexer',
    'tone' => match ($indexer['status']) {
        'following' => 'good',
        'behind', 'stopped', 'never' => 'warning',
        default => 'bad',
    },
    'state' => match ($indexer['status']) {
        'following' => (int) $indexer['lag'] === 0 ? 'Following · caught up' : 'Following · ' . $indexer['lag'] . ' behind',
        'behind' => number_format((int) $indexer['lag']) . ' blocks behind',
        'blind' => 'Cannot reach the node · lag unknown',
        'stopped' => 'Stopped · lag unknown',
        default => 'Never run',
    },
    'meta' => $indexer['cursor'] !== null
        ? 'Indexed to block ' . number_format((int) $indexer['cursor']) . ' · heartbeat ' . $ago($indexer['heartbeat_age'])
            . ($indexer['status'] === 'blind' && $indexer['down_seconds'] !== null ? ' · node down for ' . $during((int) $indexer['down_seconds']) : '')
        : 'No cursor yet',
];
// The Path B signer.
$tiers[] = [
    'name' => 'Signing bridge',
    'tone' => match (true) {
        $bridge['reachable'] === false => 'warning',
        $bridge['reachable'] === true && ($bridge['ok'] === false || $bridge['paused'] === true) => 'warning',
        $bridge['reachable'] === true => 'good',
        default => 'unknown',
    },
    'state' => match (true) {
        $bridge['reachable'] === false => 'Not answering',
        $bridge['paused'] === true => 'Answering · registry paused',
        $bridge['reachable'] === true && $bridge['ok'] === false => 'Answering · ' . strtolower(str_replace('_', ' ', (string) ($bridge['problems'][0] ?? 'not ready'))),
        $bridge['reachable'] === true => 'Answering',
        default => 'Unknown',
    },
    'meta' => $bridge['reachable'] === true
        ? implode(' · ', array_filter([
            $bridge['issuer'] === true ? 'signer holds ISSUER' : ($bridge['issuer'] === false ? 'signer is not an issuer' : null),
            $bridge['paused'] === false ? 'registry not paused' : null,
            $bridge['sealed'] === true ? 'imports sealed' : ($bridge['sealed'] === false ? 'imports open' : null),
        ]))
        : 'System anchors wait in the queue meanwhile',
];
// The anchor queue of this chain instance.
$tiers[] = [
    'name' => 'Anchor queue',
    'tone' => $anchors['failed'] > 0 ? 'warning' : 'good',
    'state' => $anchors['waiting'] === 0 ? 'Nothing waiting' : number_format((int) $anchors['waiting']) . ' waiting',
    'meta' => number_format((int) $anchors['totals']['confirmed']) . ' confirmed'
        . ($anchors['failed'] > 0 ? ' · ' . number_format((int) $anchors['failed']) . ' failed' : '')
        . ($anchors['success_rate'] !== null ? ' · ' . Chart::number($anchors['success_rate'], $anchors['success_rate'] < 100 ? 1 : 0) . '% success' : ''),
];
$stateWord = ['good' => 'Healthy', 'warning' => 'Needs attention', 'bad' => 'Degraded'][$tone] ?? 'Unknown';
$peakText = $hourly['peak'] > 0 ? 'peak ' . Chart::number((int) $hourly['peak']) . ', ' . $hourly['peak_at'] : 'none in 48 hours';
$lag = $indexer['lag'];
?>

<div class="dash">
    <section class="focus-panel focus-panel-ink span-12 chain-ops-focus is-<?= e($tone) ?>" aria-labelledby="chain-health-title">
        <div class="focus-copy">
            <p class="eyebrow"><?= e($network['name']) ?> · chain <?= e((int) $network['chain_id']) ?></p>
            <p class="chain-ops-verdict is-<?= e($tone) ?>"><span class="chain-ops-pulse" aria-hidden="true"></span><?= e($stateWord) ?></p>
            <h2 class="focus-title" id="chain-health-title"><?= e($state['title']) ?></h2>
            <p class="focus-lead"><?= e($state['lead']) ?></p>
            <p class="kv-inline">
                <?php if ($deployment !== null): ?>
                    <?php if ($deployment['deployed_at'] !== null): ?>
                        <?php $deployedAt = (new DateTimeImmutable((string) $deployment['deployed_at']))->setTimezone(new DateTimeZone(date_default_timezone_get())); ?>
                        <span>Contracts deployed <strong><?= e($deployedAt->format('j M Y, H:i')) ?></strong></span>
                    <?php endif; ?>
                    <span>Instance <strong class="chain-hash" title="<?= e($deployment['genesis']) ?>"><?= e(substr($deployment['genesis'], 0, 10)) ?>…</strong></span>
                <?php endif; ?>
                <?php if ($indexer['resets'] > 0): ?>
                    <span>Chain resets seen <strong><?= e(number_format((int) $indexer['resets'])) ?></strong></span>
                <?php endif; ?>
            </p>
        </div>
        <div class="focus-media">
            <ol class="chain-ops-tiers" aria-label="The fourth tier, part by part">
                <?php foreach ($tiers as $tier): ?>
                    <li class="chain-ops-tier is-<?= e($tier['tone']) ?>">
                        <span class="chain-ops-tier-mark"><?= $glyph($tier['tone']) ?></span>
                        <span class="chain-ops-tier-copy">
                            <span class="chain-ops-tier-name"><?= e($tier['name']) ?></span>
                            <span class="chain-ops-tier-state"><?= e($tier['state']) ?></span>
                            <span class="chain-ops-tier-meta"><?= e($tier['meta']) ?></span>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ol>
        </div>
    </section>

    <div class="kpi-row span-12">
        <?= Chart::statTile('Block height', $node['head'] ?? ($indexer['head'] ?? '—'), [
            'hint' => $node['reachable'] === true
                ? ($clockAhead ? 'its clock runs ' . ChainHealthService::span((int) $node['clock_ahead']) . ' ahead'
                    : ($node['latest_at'] !== null ? 'latest block ' . $ago(max(0, $nowTs - (int) $node['latest_at'])) : 'asked just now'))
                : 'last seen by the indexer',
            'zero' => false,
        ]) ?>
        <?= Chart::statTile('Indexer lag', $lag ?? 'Unknown', [
            'suffix' => $lag === null ? '' : ((int) $lag === 1 ? 'block' : 'blocks'),
            'hint' => match ($indexer['status']) {
                'following' => (int) $lag === 0 ? 'caught up with the head' : 'catching up',
                'behind' => 'behind the head',
                'blind' => 'the indexer cannot reach the node',
                'stopped' => 'the indexer stopped ' . $ago($indexer['heartbeat_age']),
                default => 'the indexer has never run',
            },
        ]) ?>
        <?= Chart::statTile('Anchors waiting', (int) $anchors['waiting'], [
            'hint' => $anchors['waiting'] === 0 ? 'queue clear' : ((int) $anchors['waiting_people'] > 0
                ? $anchors['waiting_people'] . ' for a person to sign'
                : 'queued for the system signer'),
        ]) ?>
        <?= Chart::statTile('Anchor success rate', $anchors['success_rate'] !== null ? round((float) $anchors['success_rate'], 1) : '—', [
            'format' => 'percent',
            'hint' => $anchors['settled'] > 0
                ? Chart::number((int) $anchors['totals']['confirmed']) . ' of ' . Chart::number((int) $anchors['settled']) . ' settled'
                : 'nothing settled yet',
            'zero' => false,
        ]) ?>
        <?= Chart::statTile('Transactions, 48 hours', (int) $hourly['total'], ['hint' => $peakText]) ?>
    </div>

    <section class="span-8" aria-label="Transactions per hour">
        <?= Chart::bars(
            $hourly['total'] > 0 ? Chart::number((int) $hourly['total']) . ' transactions in the last 48 hours' : 'No transactions in the last 48 hours',
            // One bar per hour (counts of discrete transactions, so bars, not a line: review P2-14), the axis naming days.
            array_map(static fn (string $tip, int $n): array => ['label' => $tip, 'value' => $n], $hourly['tips'], $hourly['values']),
            [
                'subtitle' => 'POTVMS transactions per hour, by block time' . ($hourly['peak'] > 0 ? '; the busiest hour ' . $hourly['peak_at'] : '')
                    . '. The hour now running is to date.',
                'orientation' => 'vertical',
                'tickLabels' => $hourly['ticks'],
                'partial' => true,
                'valueLabel' => 'Transactions',
                'xLabel' => 'Hour',
                'height' => 200,
                'panel' => true,
                'heading' => 'h2',
                'id' => 'chain-tx-hourly',
                'empty' => 'No POTVMS transaction was mined in the last 48 hours.',
            ],
        ) ?>
        <?php if ((int) $hourly['ahead'] > 0): ?>
            <p class="chain-ops-note"><?= icon('info') ?><span><?= e(Chart::number((int) $hourly['ahead'])) ?> more are stamped after now: the development chain's clock was moved ahead (evm_increaseTime), and a chart of the past cannot place them.</span></p>
        <?php endif; ?>
    </section>

    <section class="card span-4 chain-ops-queue" aria-labelledby="chain-queue-title">
        <div class="section-head">
            <div>
                <h2 id="chain-queue-title">Anchor queue</h2>
                <p class="muted">This chain instance, by action.</p>
            </div>
        </div>
        <?php
        $busy = array_values(array_filter($anchors['rows'], static fn (array $r): bool => $r['pending'] + $r['submitted'] + $r['failed'] + $r['reverted'] > 0));
        ?>
        <?php if ($anchors['success_rate'] !== null): ?>
            <div class="meter-list">
                <?= Chart::meter('Anchors confirmed', (int) $anchors['totals']['confirmed'], (int) $anchors['settled'], [
                    'unit' => 'settled',
                    'decimals' => $anchors['success_rate'] < 100 ? 1 : 0,
                    'hint' => Chart::number((int) $anchors['totals']['confirmed']) . ' of ' . Chart::number((int) $anchors['settled']) . ' the chain settled'
                        . ($anchors['withdrawn'] > 0 ? ' · ' . $anchors['withdrawn'] . ' withdrawn before sending' : ''),
                    'id' => 'chain-meter-success',
                ]) ?>
            </div>
        <?php endif; ?>
        <?php if ($busy === []): ?>
            <p class="chain-ops-clear"><?= icon('check-circle') ?><span><strong>Clear.</strong> Nothing is pending, submitted or failed: every anchor of this instance is on chain.</span></p>
        <?php else: ?>
            <ul class="chain-ops-actions">
                <?php foreach ($busy as $row): ?>
                    <?php $waiting = $row['pending'] + $row['submitted']; $failed = $row['failed'] + $row['reverted']; ?>
                    <li>
                        <span class="chain-ops-action-name"><?= e($row['label']) ?><span><?= $row['path'] === 'A' ? 'signed by a person' : 'signed by the system' ?></span></span>
                        <span class="chain-ops-action-counts">
                            <?php if ($row['pending'] > 0): ?><span class="badge badge-muted"><?= e($row['pending']) ?> pending</span><?php endif; ?>
                            <?php if ($row['submitted'] > 0): ?><span class="badge badge-info"><?= e($row['submitted']) ?> submitted</span><?php endif; ?>
                            <?php if ($failed > 0): ?><span class="badge badge-danger"><?= e($failed) ?> failed</span><?php endif; ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($anchors['codes'] !== []): ?>
                <p class="chain-ops-codes">Why: <?php foreach ($anchors['codes'] as $i => $code): ?><?= $i > 0 ? ', ' : '' ?><span class="chain-code"><?= e($code['code']) ?></span> <?= e($code['n']) ?><?php endforeach; ?></p>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($unapplied > 0): ?>
            <p class="chain-message is-bad"><?= icon('alert-triangle') ?><span><?= e($unapplied) ?> confirmed on chain but not applied in POTVMS. <?php if ($can_manage): ?><a href="<?= e(url('/admin/chain/integrity')) ?>">See integrity</a><?php endif; ?></span></p>
        <?php endif; ?>
        <details class="details-flush chain-ops-all">
            <summary>Every action (<?= e(count($anchors['rows'])) ?>)</summary>
            <div class="table-wrap">
                <table class="table table-keep chain-ops-table">
                    <thead><tr><th scope="col">Action</th><th scope="col" class="text-right">Waiting</th><th scope="col" class="text-right">Confirmed</th><th scope="col" class="text-right">Failed</th></tr></thead>
                    <tbody>
                    <?php foreach ($anchors['rows'] as $row): ?>
                        <tr>
                            <th scope="row"><?= e($row['label']) ?></th>
                            <td class="text-right"><?= e(number_format($row['pending'] + $row['submitted'])) ?></td>
                            <td class="text-right"><?= e(number_format($row['confirmed'])) ?></td>
                            <td class="text-right"><?= e(number_format($row['failed'] + $row['reverted'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
    </section>

    <section class="span-12 chain-ops-block" aria-label="Integrity heartbeat">
        <?php require __DIR__ . '/../_heartbeat.php'; ?>
        <?php if ($can_manage): ?>
            <p class="chain-ops-note"><?= icon('clock') ?><span>The nightly <span class="chain-code">integrity-check</span> job re-verifies every anchored record and audit batch (<code>php bin/cron.php all</code>, every 15 minutes, runs it once a day). <a href="<?= e(url('/admin/chain/integrity')) ?>">Run the full check now</a> from the integrity page.</span></p>
        <?php endif; ?>
    </section>

    <?php
    $gasRows = $gas['rows'];
    usort($gasRows, static fn (array $a, array $b): int => $b['avg'] <=> $a['avg']);
    $top = $gasRows[0] ?? null;
    ?>
    <section class="span-8" aria-label="Gas per anchor type">
        <?= Chart::bars(
            $top !== null ? $top['label'] . ' costs the most gas: ' . Chart::number((int) round($top['avg'])) . ' on average' : 'Average gas per anchor type',
            array_map(static fn (array $r): array => ['label' => $r['label'], 'value' => (int) round($r['avg'])], $gasRows),
            [
                'subtitle' => 'Average gas per confirmed anchor of this chain instance, from its receipts. Imports are the one-off cost of bringing pre-chain history on chain.',
                'orientation' => 'horizontal',
                'summary' => ['value' => Chart::compact((int) $gas['total']), 'label' => 'gas in total'],
                'xLabel' => 'Anchor type',
                'valueLabel' => 'Average gas',
                'panel' => true,
                'heading' => 'h2',
                'id' => 'chain-gas-average',
                'empty' => 'No anchor of this chain instance is confirmed yet, so no gas has been charged.',
            ],
        ) ?>
    </section>

    <section class="card span-4 chain-ops-cost" aria-labelledby="chain-cost-title">
        <div class="section-head">
            <div>
                <h2 id="chain-cost-title">What the register cost in gas</h2>
                <p class="muted">Every confirmed anchor of this instance, <?= e($assumption) ?>.</p>
            </div>
        </div>
        <?= Chart::hero('Indicative cost', $usd((float) $gas['usd']), Chart::number((int) $gas['total']) . ' gas · ' . Chart::number((float) $gas['eth'], 3) . ' ETH') ?>
        <dl class="chain-ops-cost-facts">
            <div><dt>Anchors</dt><dd><?= e(Chart::number((int) $gas['calls'])) ?></dd></div>
            <div><dt>Per anchor</dt><dd><?= $gas['average'] !== null ? e(Chart::number((int) round($gas['average']))) . ' gas' : '—' ?><?php if ($gas['average'] !== null): ?><span><?= e($usd(App\Services\Chain\ChainHealthService::usd($gas['average'], $cost['gwei'], $cost['eth_usd']))) ?></span><?php endif; ?></dd></div>
        </dl>
        <?php if ($gas['scenarios'] !== [] && $gas['total'] > 0): ?>
            <div class="table-wrap">
                <table class="table table-keep chain-ops-table chain-ops-scenarios">
                    <caption class="sr-only">The same gas at other gas prices, at <?= e($usd($cost['eth_usd'])) ?> per ETH</caption>
                    <thead><tr><th scope="col">At</th><th scope="col" class="text-right">ETH</th><th scope="col" class="text-right">US dollars</th></tr></thead>
                    <tbody>
                    <?php foreach ($gas['scenarios'] as $s): ?>
                        <tr<?= abs($s['gwei'] - $cost['gwei']) < 1e-9 ? ' class="is-current"' : '' ?>>
                            <th scope="row"><?= e($gwei($s['gwei'])) ?></th>
                            <td class="text-right"><?= e(Chart::number((float) $s['eth'], 4)) ?></td>
                            <td class="text-right"><?= e($usd((float) $s['usd'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <p class="chain-ops-fine">Development chain: its gas costs nothing real. The figure is an assumption, not a quote, and leaves out the one-off contract deployment. A permissioned consortium chain would price gas by agreement instead.</p>
    </section>

    <section class="card span-12 chain-ops-gas" aria-labelledby="chain-gas-title">
        <div class="section-head">
            <div>
                <h2 id="chain-gas-title">Gas by contract call</h2>
                <p class="muted">Live from this chain instance's receipts, in the form of the contracts' gas report (docs/evidence/contract-gas.txt). Cost is <?= e($assumption) ?>.</p>
            </div>
        </div>
        <?php if ($gas['rows'] === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-chart') ?></div>
                <p>No confirmed anchor on this chain instance yet.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table table-scroll chain-ops-table">
                    <thead>
                    <tr>
                        <th scope="col">Contract</th>
                        <th scope="col">Method</th>
                        <th scope="col">Anchor</th>
                        <th scope="col" class="text-right">Calls</th>
                        <th scope="col" class="text-right">Min</th>
                        <th scope="col" class="text-right">Max</th>
                        <th scope="col" class="text-right">Average</th>
                        <th scope="col" class="text-right">Total gas</th>
                        <th scope="col" class="text-right">Cost</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($gas['rows'] as $r): ?>
                        <tr>
                            <th scope="row"><?= e($r['contract_name']) ?></th>
                            <td><span class="chain-code"><?= e($r['function_name']) ?></span></td>
                            <td><?= e($r['label']) ?></td>
                            <td class="text-right"><?= e(number_format($r['calls'])) ?></td>
                            <td class="text-right"><?= e(number_format($r['min'])) ?></td>
                            <td class="text-right"><?= e(number_format($r['max'])) ?></td>
                            <td class="text-right"><?= e(number_format((int) round($r['avg']))) ?></td>
                            <td class="text-right"><?= e(number_format($r['total'])) ?></td>
                            <td class="text-right"><?= e($usd((float) $r['usd'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                    <tr>
                        <th scope="row" colspan="3">All anchors</th>
                        <td class="text-right"><?= e(number_format((int) $gas['calls'])) ?></td>
                        <td></td>
                        <td></td>
                        <td class="text-right"><?= $gas['average'] !== null ? e(number_format((int) round($gas['average']))) : '—' ?></td>
                        <td class="text-right"><?= e(number_format((int) $gas['total'])) ?></td>
                        <td class="text-right"><?= e($usd((float) $gas['usd'])) ?></td>
                    </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php if ($earlier['anchors'] > 0): ?>
    <p class="muted small"><?= e(number_format($earlier['anchors'])) ?> anchors belong to <?= e(number_format($earlier['instances'])) ?> earlier chain <?= $earlier['instances'] === 1 ? 'instance' : 'instances' ?>, left behind by development-chain resets. They are history: never confirmed again, and not counted above.</p>
<?php endif; ?>
