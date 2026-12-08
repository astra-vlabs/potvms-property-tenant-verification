<?php
/**
 * Platform administrator dashboard (§5.14, with the §5.12 management figures): one focal block (the
 * most pressing queue), the platform KPIs, then the platform's pulse (a calendar of checks on every day
 * of 26 weeks), every work queue and recent activity, the certificate pipeline beside turnaround, then
 * check outcomes, checks by institution and accounts. Aggregates only, apart from the activity feed's
 * names and references (as the audit log shows them).
 *
 * @var string $generated_at
 * @var list<array<string, mixed>> $queues  most pressing first (AdminDashboardService::queues)
 * @var array<string, mixed>|null $focus    the first waiting queue, or null when every queue is clear
 * @var array{items: int, queues: int} $waiting
 * @var array<string, array<string, mixed>> $kpis
 * @var array<string, mixed> $pulse         AdminCheckPulse::summarise() plus today
 * @var array<string, mixed> $weekly
 * @var array<string, mixed> $pipeline
 * @var array<string, array<string, mixed>> $service
 * @var list<array<string, mixed>> $roles
 * @var array<string, mixed> $institutions
 * @var list<array<string, mixed>> $activity
 * @var array<string, mixed>|null $chain    ChainHealthService::glance(): the integrity heartbeat and the chain at a
 *                                          glance, or null while the blockchain layer is off (nothing is shown then)
 */

use App\Core\Chart;
use App\Services\Dashboards\AdminDashboardFeed;
use App\Services\Dashboards\AdminDashboardInstitutionChecks;
use App\Services\Dashboards\AdminDashboardService;

$shortDate = static fn (string $date): string => (new DateTimeImmutable($date))->format('j M');
$hours = static fn (?float $h): string => $h === null ? '—' : ($h < 1 ? 'under an hour' : Chart::number(round($h)) . ' h');
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);

// Takeaway titles state what the chart shows, and only what the numbers support.
$pulseFrom = new DateTimeImmutable($pulse['from']);
$pulseTo = new DateTimeImmutable($pulse['to']);
$pulseRange = $pulseFrom->format($pulseFrom->format('Y') === $pulseTo->format('Y') ? 'j M' : 'j M Y') . ' to ' . $pulseTo->format('j M Y');
$pulseSubtitle = 'All institutions, ' . $pulseRange . ($pulse['rhythm'] !== '' ? ' · ' . $pulse['rhythm'] : '');

$requested = (int) $pipeline['requested'];
$issuedTotal = (int) $pipeline['issuedTotal'];
// The same wording as the pipeline on /admin/reports, over the 12 months drawn.
$pipelineTitle = match (true) {
    $requested === 0 && $issuedTotal === 0 => 'Certificate requests and certificates issued',
    $requested > $issuedTotal => 'Requests outpaced certificates issued, ' . Chart::number($requested) . ' to ' . Chart::number($issuedTotal),
    $issuedTotal > $requested => 'Certificates issued outpaced new requests, ' . Chart::number($issuedTotal) . ' to ' . Chart::number($requested),
    default => 'Certificates issued kept pace with requests: ' . Chart::number($issuedTotal) . ' each',
};
$pipelineFrom = new DateTimeImmutable($pipeline['from']);
$pipelineTo = new DateTimeImmutable($pipeline['to']);

$notVerified = $weekly['total'] - $weekly['verified'];
$weeklyTitle = match (true) {
    $weekly['total'] === 0 => 'Checks that did not verify',
    $notVerified === 0 => 'Every check verified',
    default => '1 in ' . max(1, (int) round($weekly['total'] / $notVerified)) . ' checks did not verify',
};
$verifiedShare = $weekly['total'] > 0 ? Chart::number($weekly['verified'] / $weekly['total'] * 100) . '%' : '—';

// Accounts by role: one bar per role (the status split is one colour for almost every account, so
// the few accounts that are not active are named in the caption instead).
$roleRows = array_map(static fn (array $r): array => ['label' => $r['label'], 'value' => $r['total']], $roles);
$accountTotal = array_sum(array_column($roles, 'total'));
$notActive = [];
foreach (['pending' => 'pending', 'suspended' => 'suspended', 'deactivated' => 'deactivated'] as $key => $word) {
    $withStatus = array_values(array_filter($roles, static fn (array $r): bool => $r[$key] > 0));
    $n = array_sum(array_column($withStatus, $key));
    if ($n === 0) {
        continue;
    }
    // Name the role when only one role has accounts in this state: "1 deactivated landlord account".
    $role = count($withStatus) === 1 ? ' ' . strtolower((string) preg_replace('/s$/', '', $withStatus[0]['label'])) : '';
    $notActive[] = $n . ' ' . $word . $role . ($n === 1 ? ' account' : ' accounts');
}
$notActiveText = match (count($notActive)) {
    0 => 'every one of them active',
    1 => 'including ' . $notActive[0],
    default => 'including ' . implode(', ', array_slice($notActive, 0, -1)) . ' and ' . $notActive[count($notActive) - 1],
};
$topRole = $roleRows === [] ? null : array_reduce($roleRows, static fn (?array $c, array $r): array => $c === null || $r['value'] > $c['value'] ? $r : $c);
$rolesTitle = $topRole !== null && $accountTotal > 0
    ? Chart::number($topRole['value'] / $accountTotal * 100) . '% of accounts are ' . strtolower($topRole['label'])
    : 'Accounts by role';

// Turnaround: decided in time, over decided plus still waiting beyond the limit.
$turnaround = static function (array $level, int $limit, string $decidedOne, string $decidedMany) use ($plural, $hours): string {
    $parts = [];
    if ((int) $level['decided'] > 0) {
        $parts[] = $plural((int) $level['decided'], $decidedOne, $decidedMany) . ', median ' . $hours($level['median']);
    } else {
        $parts[] = 'none decided in ' . AdminDashboardService::TURNAROUND_DAYS . ' days';
    }
    if ((int) $level['overdue'] > 0) {
        $parts[] = $level['overdue'] . ' still waiting beyond ' . $limit . ' h, the oldest ' . $level['oldest'];
    }

    return implode(' · ', $parts);
};
$checkers = count($institutions['rows']);
$institutionsTitle = match (true) {
    $institutions['total'] === 0 => 'Checks by institution',
    $institutions['idle'] === 0 => 'Every checking institution made checks',
    default => $plural($institutions['idle'], 'institution', 'institutions') . ' made no checks in 30 days',
};
$certs = $kpis['certificates'];
$checks = $kpis['checks'];
?>
<div class="page-header">
    <div>
        <h1>Administration</h1>
        <p class="muted mb-0">Figures as at <?= e(format_date($generated_at, true)) ?>. Every view of this page is recorded in the audit log.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/institutions/new')) ?>"><?= icon('plus') ?>New institution</a>
        <a class="btn" href="<?= e(url('/admin/users/new')) ?>"><?= icon('plus') ?>New account</a>
    </div>
</div>

<div class="dash">
    <?php if ($focus !== null): ?>
        <section class="focus-panel span-12" aria-labelledby="admin-focus-title">
            <div class="focus-copy">
                <p class="eyebrow">Needs you today</p>
                <h2 class="focus-title" id="admin-focus-title"><?= e($focus['title']) ?></h2>
                <p class="focus-lead">The oldest has waited <?= e($focus['waited']) ?>. <?= e($focus['lead']) ?></p>
                <div class="actions">
                    <a class="btn btn-primary" href="<?= e(url($focus['path'], $focus['query'])) ?>"><?= e($focus['action']) ?> <?= icon('arrow-right') ?></a>
                    <a class="btn" href="#admin-queues">All queues</a>
                </div>
                <?php if ($waiting['queues'] > 1): ?>
                    <p class="kv-inline"><span><strong><?= e($waiting['items']) ?></strong> items are waiting across <strong><?= e($waiting['queues']) ?></strong> queues</span></p>
                <?php endif; ?>
            </div>
            <div class="focus-media"><?= illustration($focus['illustration']) ?></div>
        </section>
    <?php else: ?>
        <section class="focus-panel focus-panel-canvas span-12" aria-labelledby="admin-focus-title">
            <div class="focus-copy">
                <p class="eyebrow">All clear</p>
                <h2 class="focus-title" id="admin-focus-title">Every queue is clear.</h2>
                <p class="focus-lead">Nothing is waiting for a decision. New identity checks, certificate requests and property endorsements appear here the moment they arrive.</p>
                <div class="actions">
                    <a class="btn btn-primary" href="<?= e(url('/audit')) ?>">Open the audit log <?= icon('arrow-right') ?></a>
                </div>
            </div>
            <div class="focus-media"><?= illustration('result-verified') ?></div>
        </section>
    <?php endif; ?>

    <div class="kpi-row span-12">
        <?php // The oversight report's default period and comparison: the same figure and change there. ?>
        <?= Chart::statTile('Checks, last 30 days', $checks['value'], array_filter([
            'delta' => $checks['change'],
            'deltaGood' => $checks['change'] !== null ? $checks['change'] >= 0 : null,
            'hint' => $checks['change'] !== null ? 'on the previous 30 days' : 'whole days to yesterday',
            'href' => url('/admin/reports'),
        ], static fn ($v): bool => $v !== null)) ?>
        <?= Chart::statTile('Certificates in force', $certs['value'], [
            'delta' => $certs['value'] - $certs['previous'],
            'deltaSuffix' => '',
            'deltaGood' => $certs['value'] >= $certs['previous'],
            'hint' => 'vs 30 days ago',
            'href' => url('/admin/certificates', ['status' => 'valid']),
        ]) ?>
        <?php $expiring = $service['expiring']; ?>
        <?= Chart::statTile('Expiring in ' . AdminDashboardService::EXPIRY_DAYS . ' days', (int) $expiring['expiring'], [
            'hint' => (int) $expiring['valid'] > 0 ? 'of ' . $expiring['valid'] . ' certificates in force' : 'no certificate in force',
            'href' => url('/admin/certificates', ['status' => 'valid']),
        ]) ?>
        <?= Chart::statTile('Current tenancies', $kpis['tenancies']['current'], [
            'hint' => $kpis['tenancies']['disputed'] > 0 ? $kpis['tenancies']['disputed'] . ' of them in dispute' : 'active and started',
        ]) ?>
        <?= Chart::statTile('Active institutions', $kpis['institutions']['active'], [
            'hint' => $kpis['institutions']['suspended'] > 0 ? $kpis['institutions']['suspended'] . ' suspended' : 'none suspended',
            'href' => url('/admin/institutions'),
        ]) ?>
    </div>

    <section class="span-12 ws-admin-pulse" aria-label="Checks every day">
        <?= Chart::calendar($pulse['title'], $pulse['daily'], [
            'end' => $pulse['to'],
            'today' => $pulse['today'],
            'weeks' => $pulse['weeks'],
            'unit' => 'checks',
            'valueLabel' => 'Checks',
            'subtitle' => $pulseSubtitle,
            'panel' => true,
            'heading' => 'h2',
            'id' => 'admin-checks-calendar',
            'empty' => 'No institution has checked a certificate in the last ' . $pulse['weeks'] . ' weeks.',
        ]) ?>
    </section>

    <section class="span-8" aria-labelledby="admin-queues">
        <div class="section-head">
            <div>
                <h2 id="admin-queues">Work waiting for you</h2>
                <p class="muted">Most pressing first: people who are blocked, then decisions, then housekeeping.</p>
            </div>
        </div>
        <ul class="queue-list">
            <?php foreach ($queues as $queue): ?>
                <?php
                $count = (int) $queue['count'];
                // Gold and ink only for queues that block a person (tier 1); other waiting queues stay neutral.
                $class = $count === 0 ? 'is-zero' : ($queue['tier'] === 1 ? 'is-attention' : '');
                $hint = $queue['hint'] . ($queue['waited'] !== null ? ' · oldest ' . $queue['waited'] : '');
                ?>
                <li<?= $class !== '' ? ' class="' . e($class) . '"' : '' ?>>
                    <?php if ($queue['path'] !== null): ?>
                        <a href="<?= e(url($queue['path'], $queue['query'])) ?>">
                    <?php else: ?>
                        <div class="queue-row">
                    <?php endif; ?>
                    <span class="queue-icon"><?= icon($queue['icon']) ?></span>
                    <span class="queue-text"><strong><?= e($queue['label']) ?></strong><span class="queue-hint"><?= e($hint) ?></span></span>
                    <span class="queue-count"><?= $count > 0 ? e($count) : 'Clear' ?></span>
                    <?php if ($queue['path'] !== null): ?>
                        </a>
                    <?php else: ?>
                        </div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="card span-4" aria-labelledby="admin-activity">
        <div class="section-head">
            <div>
                <h2 id="admin-activity">Recent activity</h2>
                <p class="muted">Decisions, changes and security events in the last <?= e(AdminDashboardFeed::WINDOW_DAYS) ?> days.</p>
            </div>
            <a class="section-link" href="<?= e(url('/audit')) ?>">Audit log <?= icon('arrow-right') ?></a>
        </div>
        <?php if ($activity === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-inbox') ?></div>
                <p>No decisions, changes or security events in the last <?= e(AdminDashboardFeed::WINDOW_DAYS) ?> days.</p>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/audit')) ?>">Search the audit log</a></div>
            </div>
        <?php else: ?>
            <ol class="activity-feed mb-0">
                <?php foreach ($activity as $event): ?>
                    <li>
                        <span class="feed-icon<?= $event['tone'] !== '' ? ' ' . e($event['tone']) : '' ?>"><?= icon($event['icon']) ?></span>
                        <p class="feed-text">
                            <?php if ($event['who'] !== ''): ?><strong><?= e($event['who']) ?></strong> <?php endif; ?><?= e($event['what']) ?>
                            <?php if ($event['ref'] !== ''): ?><span class="ref"><?= e($event['ref']) ?></span><?php endif; ?>
                            <?php if ($event['times'] > 1): ?><span class="ws-admin-times"><?= e($event['times']) ?> times</span><?php endif; ?>
                            <?php if ($event['more'] > 0): ?><span class="ws-admin-times">and <?= e($event['more']) ?> more</span><?php endif; ?>
                        </p>
                        <time class="feed-time" datetime="<?= e(str_replace(' ', 'T', substr($event['at'], 0, 19))) ?>"><?= e($event['ago']) ?></time>
                    </li>
                <?php endforeach; ?>
            </ol>
            <?php if (count($activity) < 4): ?>
                <p class="ws-admin-feed-end">That is everything recorded in the last <?= e(AdminDashboardFeed::WINDOW_DAYS) ?> days.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php if (($chain ?? null) !== null): ?>
        <?php
        // The blockchain layer (on only): the integrity heartbeat, the register's standing claim that it has not been
        // quietly edited, beside what the indexer last said about the chain and the anchor queue.
        $heartbeat = $chain['heartbeat'];
        $heartbeatId = 'admin-heartbeat';
        $chainIndexer = $chain['indexer'];
        $chainRows = [
            [
                $chain['reachable'] === true ? 'good' : ($chain['reachable'] === false ? 'bad' : 'unknown'),
                'Chain',
                $chain['reachable'] === true ? 'Reachable' : ($chain['reachable'] === false ? 'Unreachable: records wait to be anchored' : 'Unknown: no recent probe'),
            ],
            [
                $chainIndexer['status'] === 'following' ? 'good' : ($chainIndexer['status'] === 'blind' ? 'bad' : 'warning'),
                'Indexer',
                match ($chainIndexer['status']) {
                    'following', 'behind' => 'Block ' . number_format((int) $chainIndexer['cursor']) . ', ' . ((int) $chainIndexer['lag'] === 0 ? 'caught up' : $chainIndexer['lag'] . ' behind'),
                    'blind' => 'Cannot reach the node; lag unknown',
                    'stopped' => 'Stopped; lag unknown',
                    default => 'Never run',
                },
            ],
            [
                $chain['anchors']['failed'] > 0 ? 'warning' : 'good',
                'Anchors waiting',
                $chain['anchors']['waiting'] === 0 ? 'None' : number_format((int) $chain['anchors']['waiting']) . ' in the queue',
            ],
            [
                $chain['anchors']['failed'] > 0 ? 'warning' : 'good',
                'Confirmed',
                number_format((int) $chain['anchors']['confirmed']) . ($chain['anchors']['success_rate'] !== null
                    ? ', ' . Chart::number((float) $chain['anchors']['success_rate'], $chain['anchors']['success_rate'] < 100 ? 1 : 0) . '% of those settled' : ''),
            ],
        ];
        ?>
        <section class="span-8 chain-ops-block" aria-label="Integrity heartbeat">
            <?php require __DIR__ . '/../../chain/_heartbeat.php'; ?>
        </section>
        <section class="card span-4 chain-ops-glance" aria-labelledby="admin-chain-title">
            <div class="section-head">
                <div>
                    <h2 id="admin-chain-title">Blockchain</h2>
                    <p class="muted">What the indexer last reported. Nothing here waits on the chain.</p>
                </div>
            </div>
            <ul class="chain-ops-glance-list">
                <?php foreach ($chainRows as [$rowTone, $rowLabel, $rowValue]): ?>
                    <li class="is-<?= e($rowTone) ?>">
                        <?= icon(['good' => 'check-circle', 'bad' => 'x-circle', 'warning' => 'alert-triangle'][$rowTone] ?? 'clock') ?>
                        <span class="chain-ops-glance-label"><?= e($rowLabel) ?></span>
                        <span class="chain-ops-glance-value"><?= e($rowValue) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="actions">
                <a class="btn btn-primary" href="<?= e(url('/admin/chain')) ?>">Chain health <?= icon('arrow-right') ?></a>
                <a class="btn" href="<?= e(url('/admin/chain/explorer')) ?>">Block explorer</a>
            </div>
        </section>
    <?php endif; ?>

    <section class="span-8" aria-label="Certificate pipeline">
        <?= Chart::grouped($pipelineTitle, $pipeline['labels'], [
            // Fixed slots, as on /admin/reports: requests are always blue, certificates always green.
            ['name' => 'Requests submitted', 'slot' => 2, 'values' => $pipeline['requests']],
            ['name' => 'Certificates issued', 'slot' => 1, 'values' => $pipeline['issued']],
        ], [
            'subtitle' => 'Requests submitted and certificates issued per month, ' . $pipelineFrom->format('M Y') . ' to ' . $pipelineTo->format('M Y'),
            'summary' => ['value' => $issuedTotal, 'label' => 'issued in 12 months'],
            'xLabel' => 'Month',
            'tipLabels' => $pipeline['tips'],
            'partial' => true,
            'height' => 216,
            'panel' => true,
            'heading' => 'h2',
            'id' => 'admin-pipeline',
            'empty' => 'No certificate was requested or issued in the last 12 months.',
        ]) ?>
    </section>

    <section class="card span-4" aria-labelledby="admin-turnaround">
        <div class="section-head">
            <div>
                <h2 id="admin-turnaround">Turnaround</h2>
                <p class="muted">Decisions in the last <?= e(AdminDashboardService::TURNAROUND_DAYS) ?> days, and what is still waiting today.</p>
            </div>
        </div>
        <div class="meter-list mb-0">
            <?php $identity = $service['identity']; ?>
            <?php if ((int) $identity['measured'] > 0): ?>
                <?= Chart::meter('Identity checks within ' . AdminDashboardService::IDENTITY_HOURS . ' hours', (int) $identity['within'], (int) $identity['measured'], [
                    'hint' => $turnaround($identity, AdminDashboardService::IDENTITY_HOURS, 'identity checked', 'identities checked'),
                    'id' => 'admin-meter-identity',
                ]) ?>
            <?php else: ?>
                <p class="ws-admin-meter-empty"><strong>Identity checks</strong> None decided in the last <?= e(AdminDashboardService::TURNAROUND_DAYS) ?> days, and none waiting.</p>
            <?php endif; ?>
            <?php $decisions = $service['certificates']; ?>
            <?php if ((int) $decisions['measured'] > 0): ?>
                <?= Chart::meter('Certificate requests decided within ' . AdminDashboardService::CERTIFICATE_HOURS . ' hours', (int) $decisions['within'], (int) $decisions['measured'], [
                    'hint' => $turnaround($decisions, AdminDashboardService::CERTIFICATE_HOURS, 'request decided', 'requests decided'),
                    'id' => 'admin-meter-certificates',
                ]) ?>
            <?php else: ?>
                <p class="ws-admin-meter-empty"><strong>Certificate requests</strong> None decided in the last <?= e(AdminDashboardService::TURNAROUND_DAYS) ?> days, and none waiting.</p>
            <?php endif; ?>
        </div>
        <p class="ws-admin-card-note">An item still waiting beyond its limit already counts as late, so a growing backlog lowers the share straight away.</p>
    </section>

    <section class="span-4" aria-label="Checks that did not verify">
        <?= Chart::stacked($weeklyTitle, $weekly['labels'], [
            ['name' => AdminDashboardInstitutionChecks::NOT_VERIFIED['certificate_expired'][0],
                'status' => chart_status('outcome', 'certificate_expired'), 'values' => $weekly['series']['expired']],
            ['name' => AdminDashboardInstitutionChecks::NOT_VERIFIED['no_match'][0],
                'status' => chart_status('outcome', 'no_match'), 'values' => $weekly['series']['no_match']],
            ['name' => AdminDashboardInstitutionChecks::NOT_VERIFIED['certificate_revoked'][0],
                'status' => chart_status('outcome', 'certificate_revoked'), 'values' => $weekly['series']['revoked']],
        ], [
            'status' => true,
            'orientation' => 'vertical',
            'subtitle' => 'Checks that did not verify, by week · 12 weeks to ' . $shortDate($weekly['to']),
            'summary' => ['value' => $verifiedShare, 'label' => 'verified'],
            'xLabel' => 'Week starting',
            // Its row partner (checks by institution) is tall: a taller plot, not empty headroom, fills the row.
            'height' => 256,
            'panel' => true,
            'heading' => 'h2',
            'id' => 'admin-checks-weekly',
            'empty' => $weekly['total'] === 0 ? 'No checks in the last 12 complete weeks.' : 'Every check in the last 12 weeks verified.',
        ]) ?>
    </section>

    <section class="span-4" aria-label="Checks by institution">
        <?= Chart::bars($institutionsTitle, $institutions['total'] > 0 ? $institutions['rows'] : [], [
            'subtitle' => 'Checks per institution, ' . $shortDate($institutions['from']) . ' to ' . $shortDate($institutions['to'])
                . ' · ' . $plural($checkers, 'active institution', 'active institutions') . ' with check access',
            'orientation' => 'horizontal',
            'summary' => ['value' => $institutions['total'], 'label' => 'checks'],
            'xLabel' => 'Institution',
            'valueLabel' => 'Checks',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'admin-checks-institutions',
            'empty' => $checkers === 0 ? 'No active institution has check access yet.' : 'No institution has checked a certificate in the last 30 days.',
        ]) ?>
    </section>

    <section class="span-4 ws-admin-row-end" aria-label="Accounts by role">
        <?= Chart::bars($rolesTitle, $roleRows, [
            'orientation' => 'horizontal',
            'subtitle' => 'Accounts by role today, ' . $notActiveText,
            'summary' => ['value' => $accountTotal, 'label' => 'accounts'],
            'xLabel' => 'Role',
            'valueLabel' => 'Accounts',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'admin-accounts',
            'empty' => 'No accounts yet.',
        ]) ?>
    </section>
</div>

<p class="muted small">Separation of duties: administrators manage accounts, institutions and decisions, but cannot create or edit tenancies, and nobody can edit the audit log.</p>
