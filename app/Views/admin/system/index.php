<?php
/**
 * System health (§5.14): one focal status, the checks (migrations, encryption, backups, scheduled
 * jobs), capacity meters, the database (with the platform details) and private storage (with the
 * backups) by size, then the job runs and every migration. Technical metadata only: no personal data.
 *
 * @var array<string, mixed> $health
 */

use App\Core\Chart;
use App\Services\SystemHealthService;

$migrations = $health['migrations'];
/** @var array{file: string, created_at: string, age_hours: float, bytes: int, verified: bool, tables: int|null, rows: int|null, files: int|null}|null $backup */
$backup = $health['backup'];
/** @var array{file: string, created_at: string, age_hours: float, bytes: int, verified: bool, tables: int|null, rows: int|null, files: int|null}|null $filesBackup */
$filesBackup = $health['files_backup'];
/** @var list<array{key: string, label: string, icon: string, ok: bool, state: string, hint: string, title: string, why: string}> $checks */
$checks = $health['checks'];
$failing = array_values(array_filter($checks, static fn (array $c): bool => !$c['ok']));
$applied = count(array_filter($migrations['files'], static fn (string $s): bool => $s === 'applied'));
$pending = count($migrations['files']) - $applied;
$storage = $health['storage'];
$database = $health['database'];

// Every size on the page is said one way (Chart::bytes, the charts' 'bytes' format): each in its own
// unit, one decimal below 10 of it: 512 B, 2.3 KB, 15 MB, 1.8 GB. The charts draw the raw bytes on one
// length scale, so 3.3 MB and 192 KB compare truthfully while each reads in the unit a person would use.
$size = static fn (int|float $bytes): string => Chart::bytes($bytes);
// A stat tile's figure and unit, split from the same wording, so a tile never says "15.3 MB" beside a
// chart summary of "15 MB".
$sizeFigure = static function (int|float $bytes): array {
    [$figure, $unit] = explode(' ', Chart::bytes($bytes), 2);

    return [(float) str_replace(',', '', $figure), $unit];
};

$fileBytes = 0;
$fileCount = 0;
foreach ($storage['areas'] as $area) {
    if (in_array($area['key'], ['documents', 'certificates'], true)) {
        $fileBytes += $area['bytes'];
        $fileCount += $area['files'];
    }
}
$capacity = $health['capacity'];
[$dbFigure, $dbUnit] = $sizeFigure($database['bytes']);
[$fileFigure, $fileUnit] = $sizeFigure($fileBytes);

$tableRows = array_map(static fn (array $t): array => ['label' => $t['name'], 'value' => (int) $t['bytes']], $database['largest']);
$largest = $database['largest'][0] ?? null;
$tablesTitle = $largest !== null && $database['bytes'] > 0
    ? $largest['name'] . ' holds ' . Chart::number($largest['bytes'] / $database['bytes'] * 100) . '% of the database'
    : 'Largest tables';

// Storage areas, largest first; the title says what the chart shows.
$areas = $storage['areas'];
usort($areas, static fn (array $a, array $b): int => [$b['bytes'], $a['label']] <=> [$a['bytes'], $b['label']]);
$areaRows = array_map(static fn (array $a): array => ['label' => $a['label'], 'value' => (int) $a['bytes']], $areas);
$storageTotal = array_sum(array_column($areas, 'bytes'));
$storageTitle = $storageTotal > 0
    ? $areas[0]['label'] . ' take ' . Chart::number($areas[0]['bytes'] / $storageTotal * 100) . '% of private storage'
    : 'Private storage by area';

$jobState = static fn (array $job): string => match ($job['state']) {
    'ok' => status_badge('audit', 'success', 'Success'),
    'failed' => status_badge('audit', 'failed', label((string) $job['last']['outcome'])),
    'stale' => '<span class="badge badge-warning">Stale</span>',
    default => '<span class="badge badge-muted">Never run</span>',
};
// One backup as facts: its file, size, age and verification. The age uses the same figure and unit as
// the stat tile (never "25.6 hours" beside "26 h").
$backupFacts = static function (?array $b, string $none) use ($size): string {
    if ($b === null) {
        return '<p class="ws-admin-quiet">' . e($none) . '</p>';
    }
    $age = SystemHealthService::backupAge((float) $b['age_hours']);
    $verified = match (true) {
        !$b['verified'] => 'Not verified: the manifest is missing or records no successful check',
        $b['tables'] !== null => 'Verified after writing: ' . $b['tables'] . ' tables, ' . Chart::number((int) $b['rows']) . ' rows',
        $b['files'] !== null => 'Verified after writing: ' . Chart::number((int) $b['files']) . ' files',
        default => 'Verified after writing',
    };

    return '<div class="ws-admin-backup">'
        . '<p class="ws-admin-backup-file ws-admin-break">' . e($b['file']) . '</p>'
        . '<p class="ws-admin-backup-meta">' . e($size($b['bytes'])) . ' · taken ' . e(format_date($b['created_at'], true))
        . ', ' . e($age['value'] . ' ' . $age['unit']) . ' ago</p>'
        . '<p class="ws-admin-backup-check' . ($b['verified'] ? '' : ' is-bad') . '">' . icon($b['verified'] ? 'check-circle' : 'alert-triangle')
        . '<span>' . e($verified) . '</span></p>'
        . '</div>';
};
?>
<div class="page-header">
    <div>
        <h1>System health</h1>
        <p class="muted mb-0">Checked <?= e(format_date((string) $health['checked_at'], true)) ?>. Technical metadata only: nothing on this page reads personal data.</p>
    </div>
</div>

<div class="dash">
    <?php if ($failing === []): ?>
        <section class="focus-panel focus-panel-canvas span-12" aria-labelledby="health-focus-title">
            <div class="focus-copy">
                <p class="eyebrow">System health</p>
                <h2 class="focus-title" id="health-focus-title">Every check passes.</h2>
                <p class="focus-lead">Migrations are applied, field encryption works, the newest backups are verified and every scheduled job ran in the last day.</p>
                <div class="actions"><a class="btn btn-primary" href="#health-jobs">Scheduled jobs <?= icon('arrow-right') ?></a></div>
            </div>
            <div class="focus-media"><?= illustration('result-verified') ?></div>
        </section>
    <?php else: ?>
        <section class="focus-panel span-12" aria-labelledby="health-focus-title">
            <div class="focus-copy">
                <p class="eyebrow">Needs attention</p>
                <?php if (count($failing) === 1): ?>
                    <h2 class="focus-title" id="health-focus-title"><?= e($failing[0]['title']) ?></h2>
                    <p class="focus-lead"><?= e($failing[0]['why']) ?></p>
                <?php else: ?>
                    <h2 class="focus-title" id="health-focus-title"><?= e(count($failing)) ?> checks need attention.</h2>
                    <p class="focus-lead"><?= e(implode(' ', array_column($failing, 'title'))) ?></p>
                <?php endif; ?>
                <div class="actions">
                    <a class="btn btn-primary" href="#health-checks">See the checks <?= icon('arrow-right') ?></a>
                    <?php if (in_array('jobs', array_column($failing, 'key'), true)): ?>
                        <a class="btn" href="#health-jobs">Scheduled jobs</a>
                    <?php endif; ?>
                </div>
                <p class="kv-inline"><span><strong><?= e(count($checks) - count($failing)) ?></strong> of <strong><?= e(count($checks)) ?></strong> checks pass</span></p>
            </div>
            <div class="focus-media"><?= illustration('feature-audit') ?></div>
        </section>
    <?php endif; ?>

    <div class="kpi-row span-12">
        <?= Chart::statTile('Database size', $dbFigure, [
            'suffix' => $dbUnit,
            'hint' => $database['tables'] . ' tables · ' . $health['database_version'],
            'zero' => false,
        ]) ?>
        <?= Chart::statTile('Stored files', $fileFigure, [
            'suffix' => $fileUnit,
            'hint' => Chart::number($fileCount) . ' documents and certificate PDFs',
            'zero' => false,
        ]) ?>
        <?php if ($backup !== null && $capacity['age'] !== null): ?>
            <?= Chart::statTile('Newest backup', $capacity['age']['value'], [
                'suffix' => $capacity['age']['unit'],
                'hint' => 'old · ' . ($backup['verified'] ? 'verified' : 'not verified')
                    . ($capacity['age']['overdue'] ? ' · due daily' : ''),
                'zero' => false,
            ]) ?>
        <?php else: ?>
            <?= Chart::statTile('Newest backup', 'None', ['hint' => 'no encrypted dump found']) ?>
        <?php endif; ?>
        <?= Chart::statTile('Migrations applied', $applied, [
            'hint' => $pending === 0 ? 'of ' . count($migrations['files']) . ' · none pending' : 'of ' . count($migrations['files']) . ' · ' . $pending . ' pending',
            'zero' => false,
        ]) ?>
    </div>

    <section class="span-7" aria-labelledby="health-checks">
        <div class="section-head">
            <div>
                <h2 id="health-checks">Checks</h2>
                <p class="muted">Run afresh on every visit to this page.</p>
            </div>
        </div>
        <ul class="queue-list">
            <?php foreach ($checks as $check): ?>
                <li class="<?= $check['ok'] ? 'is-zero' : 'is-attention' ?>">
                    <div class="queue-row">
                        <span class="queue-icon"><?= icon($check['icon']) ?></span>
                        <span class="queue-text"><strong><?= e($check['label']) ?></strong><span class="queue-hint"><?= e($check['hint']) ?></span></span>
                        <span class="queue-count"><?= e($check['state']) ?></span>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <section class="card span-5" aria-labelledby="health-capacity">
        <div class="section-head">
            <div>
                <h2 id="health-capacity">Capacity</h2>
                <p class="muted">Space, retention and the job schedule, as of now.</p>
            </div>
        </div>
        <div class="meter-list mb-0">
            <?php if ($capacity['disk'] !== null): ?>
                <?php $disk = $capacity['disk']; ?>
                <?= Chart::meter('Disk used on the storage volume', round($disk['used'] / 1073741824, 1), round($disk['total'] / 1073741824, 1), array_filter([
                    'hint' => $size($disk['free']) . ' free of ' . $size($disk['total'])
                        . ' · warns at ' . SystemHealthService::DISK_WARNING_PERCENT . '%',
                    'status' => $disk['status'],
                    'statusLabel' => $disk['label'],
                    'id' => 'health-disk',
                ], static fn ($v): bool => $v !== null)) ?>
            <?php endif; ?>
            <?php if ($capacity['jobs']['installed'] > 0): ?>
                <?php $jobs = $capacity['jobs']; ?>
                <?= Chart::meter('Jobs that ran in the last day', $jobs['ran'], $jobs['installed'], [
                    'hint' => $jobs['ran'] . ' of ' . $jobs['installed'] . ' jobs · cron runs every 15 minutes',
                    'status' => $jobs['status'],
                    'statusLabel' => $jobs['label'],
                    'valueText' => $jobs['ran'] . ' of ' . $jobs['installed'],
                    'id' => 'health-jobs-ran',
                ]) ?>
            <?php endif; ?>
            <?php $kept = $capacity['backups']; ?>
            <div class="ws-admin-capstat" id="health-retention">
                <p class="ws-admin-capstat-head">
                    <span class="ws-admin-capstat-label">Database backups kept</span>
                    <span class="ws-admin-capstat-value"><?= e(Chart::number($kept['kept'])) ?></span>
                </p>
                <p class="ws-admin-capstat-hint">
                    <?php if ($kept['keep_days'] > 0): ?>
                        Up to <?= e($kept['keep_days']) ?> at a time: one dump a day, each kept for <?= e($kept['keep_days']) ?> days.
                    <?php else: ?>
                        Every dump is kept: no retention period is set.
                    <?php endif; ?>
                </p>
            </div>
        </div>
    </section>

    <?php // Two stacks, a chart over a card each: both take the row's height, so their cards end level. ?>
    <div class="span-6 ws-admin-stack">
        <section aria-label="Largest tables">
            <?= Chart::bars($tablesTitle, $tableRows, [
                'subtitle' => 'Data and indexes of the ' . count($tableRows) . ' largest tables, server estimate',
                'orientation' => 'horizontal',
                'format' => 'bytes',
                'summary' => ['value' => $size($database['bytes']), 'label' => 'in ' . $database['tables'] . ' tables'],
                'xLabel' => 'Table',
                'valueLabel' => 'Size',
                'panel' => true,
                'heading' => 'h2',
                'id' => 'health-tables',
                'empty' => 'The server reports no table sizes.',
            ]) ?>
        </section>

        <section class="card" aria-labelledby="health-platform">
            <h2 id="health-platform">Platform</h2>
            <dl class="record-facts">
                <div><dt>Database server</dt><dd><?= e($health['database_version']) ?></dd></div>
                <div><dt>PHP</dt><dd><?= e($health['php_version']) ?></dd></div>
                <div>
                    <dt>Environment</dt>
                    <dd><?= e($health['environment']) ?><?= $health['debug'] ? ' <span class="badge badge-warning">debug on</span>' : '' ?></dd>
                </div>
            </dl>
        </section>
    </div>

    <div class="span-6 ws-admin-stack">
        <section aria-label="Private storage by area">
            <?= Chart::bars($storageTitle, $storageTotal > 0 ? $areaRows : [], [
                'subtitle' => 'Files under storage/, above the web root, largest first',
                'orientation' => 'horizontal',
                'format' => 'bytes',
                'summary' => ['value' => $size($storageTotal), 'label' => 'in total'],
                'xLabel' => 'Area',
                'valueLabel' => 'Size',
                'panel' => true,
                'heading' => 'h2',
                'id' => 'health-storage',
                'empty' => 'Nothing is stored yet.',
            ]) ?>
        </section>

        <section class="card" aria-labelledby="health-backups">
            <h2 id="health-backups">Backups</h2>
            <h3 class="ws-admin-subhead">Database dump</h3>
            <?= $backupFacts($backup, 'No encrypted backup found in storage/backups.') ?>
            <h3 class="ws-admin-subhead">Documents and certificates</h3>
            <?= $backupFacts($filesBackup, 'No encrypted file archive found in storage/backups.') ?>
        </section>
    </div>

    <section class="card span-12" aria-labelledby="health-jobs">
        <div class="section-head">
            <div>
                <h2 id="health-jobs">Scheduled jobs</h2>
                <p class="muted">The last <code>cron.run</code> audit entry of each job (run by <code>php bin/cron.php</code>).</p>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table ws-admin-jobs">
                <thead>
                <tr><th scope="col">Job</th><th scope="col">Last run</th></tr>
                </thead>
                <tbody>
                <?php foreach ($health['jobs'] as $job): ?>
                    <tr>
                        <td>
                            <span class="mono ws-admin-job-name"><?= e($job['name']) ?></span>
                            <span class="ws-admin-cell-sub"><?= e($job['description']) ?></span>
                        </td>
                        <td>
                            <span class="ws-admin-run">
                                <?= $jobState($job) ?>
                                <?php if ($job['last'] !== null): ?>
                                    <time datetime="<?= e(str_replace(' ', 'T', substr((string) $job['last']['at'], 0, 19))) ?>" title="<?= e(format_date((string) $job['last']['at'], true)) ?>"><?= e((string) $job['ago']) ?></time>
                                <?php endif; ?>
                            </span>
                            <?php if ($job['last'] !== null && $job['last']['summary'] !== ''): ?>
                                <span class="ws-admin-cell-sub"><?= e($job['last']['summary']) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="span-12" aria-labelledby="health-migrations">
        <details class="card ws-admin-details">
            <summary><h2 id="health-migrations">Migrations</h2><span class="muted"><?= e($applied) ?> of <?= e(count($migrations['files'])) ?> applied<?= $pending > 0 ? ' · ' . e($pending) . ' pending or edited' : '' ?></span></summary>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">File</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($migrations['files'] as $file => $status): ?>
                        <tr>
                            <td class="mono"><?= e($file) ?></td>
                            <td><span class="badge <?= $status === 'applied' ? 'badge-success' : 'badge-danger' ?>"><?= e(label($status)) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </details>
    </section>
</div>
