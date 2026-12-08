<?php
/**
 * Admin: chain integrity (docs/CHAIN-ARCHITECTURE.md §9; docs/CHAIN-INTEGRITY.md §4 and §7; TC30). One focal answer,
 * read from across the room: does the register still say what was anchored? The verdict is recomputed from the
 * register just now (every anchored record against its commitment), next to what the latest full check (register,
 * audit batches, anomalies and the chain itself) found. Then every anchored record as one square, grouped by type (a
 * red cross is a record that no longer matches), the latest check's findings and the recent runs, and the records
 * themselves, what needs a person first. In demo mode a spotlight opens the live tamper demonstration.
 *
 * Codes, keys, references and field NAMES only: values appear only on a record's own page.
 *
 * @var bool $enabled
 * @var string|null $guard_problem
 * @var bool $demo
 * @var list<array<string, mixed>> $checks
 * @var array<string, mixed>|null $latest
 * @var array<string, mixed>|null $latest_any
 * @var list<array<string, mixed>> $records
 * @var array<string, int> $counts
 * @var array<string, int> $filter_counts
 * @var array<string, array<string, int>> $types
 * @var list<array{type: string, cells: list<string>}> $grid
 * @var array{id: string, label: string|null, state: string}|null $demo_record
 * @var array{count: int, records: list<array<string, mixed>>, record_count: int, batches: int, anomalies: int, resolved: int} $open
 *      what the latest full run found that the live list cannot re-check (IntegrityPanelService::openFindings)
 * @var list<array<string, mixed>> $mismatched
 * @var array<string, int> $anchors
 * @var string $filter
 * @var string $type
 * @var int $page
 * @var int $per_page
 * @var int $total
 */

use App\Core\Chart;

$labels = require __DIR__ . '/_labels.php';
$short = static fn (?string $hash): string => $hash === null ? '—' : substr($hash, 0, 10) . '…' . substr($hash, -6);
$recordUrl = static fn (array $r): string => url('/admin/chain/integrity/' . $r['type'] . '/' . $r['id']);
$recordName = static fn (array $r): string => $labels['types'][$r['type']] . ' ' . ($r['label'] ?? '');
$report = $latest['report'] ?? null;
$plural = ['property' => 'Properties', 'tenancy' => 'Tenancies', 'certificate' => 'Certificates', 'zrp_request' => 'ZRP requests', 'institution' => 'Institutions'];
$filters = [
    'all' => 'All',
    'mismatch' => 'Tampered',
    'pending' => 'Awaiting anchor',
    'failed' => 'Not anchored',
    'match' => 'Matching',
];
$typeQuery = $type === 'all' ? [] : ['type' => $type];
?>
<div class="page-header">
    <div>
        <h1>Chain integrity</h1>
        <p class="muted mb-0">Every anchored record, recomputed from the register and compared with what the chain holds.</p>
    </div>
    <?php if ($enabled): ?>
        <div class="actions">
            <form method="post" action="<?= e(url('/admin/chain/integrity/run')) ?>" class="inline">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-primary"><?= icon('refresh') ?>Run the full check now</button>
            </form>
        </div>
    <?php endif; ?>
</div>

<!--flash-->
<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if (!$enabled): ?>
    <section class="focus-panel focus-panel-canvas" aria-labelledby="integrity-off-title">
        <div class="focus-copy">
            <p class="eyebrow eyebrow-plain">Blockchain layer</p>
            <h2 class="focus-title" id="integrity-off-title">The blockchain layer is switched off.</h2>
            <p class="focus-lead">Nothing is being anchored, so there is nothing to compare. When the layer is on, every anchored property, tenancy, certificate and audit batch is checked here against the chain.</p>
            <?php if ($guard_problem !== null): ?>
                <p class="chain-message is-bad mt-3"><?= icon('alert-triangle') ?><span><?= e($guard_problem) ?></span></p>
            <?php endif; ?>
        </div>
        <div class="focus-media"><?= illustration('ledger-audit') ?></div>
    </section>
    <?php if ($checks !== []): ?>
        <section class="card mt-3" aria-labelledby="integrity-runs-off">
            <div class="section-head"><div><h2 id="integrity-runs-off">Earlier integrity checks</h2></div></div>
            <?php require __DIR__ . '/_runs.php'; ?>
        </section>
    <?php endif; ?>
    <?php return; ?>
<?php endif; ?>

<?php
// The verdict is the worse of the register now (live) and what the latest full run found that only a run with the
// chain can re-check (a record's status or commitment on chain, the batches, the anomalies): 'drift'.
$verdict = match (true) {
    $counts['mismatch'] > 0 => 'mismatch',
    $open['count'] > 0 => 'drift',
    $counts['all'] === 0 => 'empty',
    $counts['pending'] + $counts['failed'] > 0 => 'pending',
    default => 'match',
};
$latestCounts = $report['counts'] ?? null;
// The last full run found records altered that match again now (a demo restore, a fix): say so, and that a new run
// records it. Only for record findings: batches and anomalies are not re-checked by the live list.
$resolvedSince = $latest !== null && $latest['status'] === 'mismatch' && $open['count'] === 0 && $open['resolved'] > 0
    && $verdict !== 'mismatch';
$openName = static fn (array $item): string => ($labels['types'][$item['type']] ?? $item['type']) . ' ' . ($item['label'] ?? '');
?>
<div class="dash">
    <section class="focus-panel focus-panel-ink span-12 iv-verdict is-<?= e($verdict) ?>" aria-labelledby="integrity-focus-title">
        <div class="focus-copy">
            <?php if ($verdict === 'mismatch'): ?>
                <?php $first = $mismatched[0]; $finding = $first['findings'][0] ?? ['code' => 'commitment_mismatch']; ?>
                <p class="eyebrow eyebrow-plain">Tamper detected</p>
                <h2 class="focus-title" id="integrity-focus-title">
                    <?= $counts['mismatch'] === 1 ? '1 anchored record no longer matches the chain.' : e($counts['mismatch']) . ' anchored records no longer match the chain.' ?>
                </h2>
                <p class="focus-lead">
                    <strong><?= e($recordName($first)) ?></strong>: <?= e($labels['finding']($finding)) ?>
                    <?php if ($first['block_number'] !== null): ?>
                        The chain still holds the commitment anchored in block <?= e(number_format((int) $first['block_number'])) ?>, so the edit is provable.
                    <?php endif; ?>
                </p>
                <div class="actions">
                    <a class="btn btn-primary" href="<?= e($recordUrl($first)) ?>">Compare with the chain <?= icon('arrow-right') ?></a>
                    <?php if ($counts['mismatch'] > 1): ?>
                        <a class="btn" href="<?= e(url('/admin/chain/integrity', ['filter' => 'mismatch'])) ?>#integrity-records">Show every tampered record</a>
                    <?php endif; ?>
                </div>
            <?php elseif ($verdict === 'drift'): ?>
                <p class="eyebrow eyebrow-plain">Last full check · <?= e(format_date((string) $latest['run_at'], true)) ?></p>
                <h2 class="focus-title" id="integrity-focus-title">
                    <?= $open['count'] === 1 ? 'The last full check found 1 problem with the chain.' : 'The last full check found ' . e(number_format($open['count'])) . ' problems with the chain.' ?>
                </h2>
                <p class="focus-lead">
                    <?php if ($open['records'] !== []): ?>
                        <strong><?= e($openName($open['records'][0])) ?></strong>: <?= e($labels['finding']($open['records'][0]['finding'])) ?>
                    <?php endif; ?>
                    Every record still hashes to its anchored commitment; these disagree with what the chain itself holds, and stand until the next full check.
                </p>
                <div class="actions">
                    <form method="post" action="<?= e(url('/admin/chain/integrity/run')) ?>" class="inline">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-primary"><?= icon('refresh') ?>Run the full check again</button>
                    </form>
                    <a class="btn" href="#integrity-last">What it found</a>
                </div>
            <?php else: ?>
                <p class="eyebrow eyebrow-plain">Register integrity · recomputed just now</p>
                <?php if ($verdict === 'empty'): ?>
                    <h2 class="focus-title" id="integrity-focus-title">Nothing has been anchored yet.</h2>
                    <p class="focus-lead">Records appear here as soon as their commitment is queued for the chain.</p>
                <?php elseif ($verdict === 'pending'): ?>
                    <h2 class="focus-title" id="integrity-focus-title">Nothing has been altered.</h2>
                    <p class="focus-lead">
                        <?= e(number_format($counts['match'])) ?> of <?= e(number_format($counts['all'])) ?> anchored records hash to what the chain holds;
                        <?= e(number_format($counts['pending'] + $counts['failed'])) ?> are not on chain yet<?= $counts['failed'] > 0 ? ', ' . e(number_format($counts['failed'])) . ' of them because the chain did not take them' : '' ?>.
                    </p>
                <?php else: ?>
                    <h2 class="focus-title" id="integrity-focus-title">Every anchored record matches its commitment.</h2>
                    <p class="focus-lead">All <?= e(number_format($counts['all'])) ?> records were recomputed from the register just now, and each hashes to the commitment the chain holds. An edit made anywhere but through POTVMS would show here as a red cross.</p>
                <?php endif; ?>
            <?php endif; ?>

            <dl class="iv-verdict-facts">
                <div>
                    <dt>Recomputed just now</dt>
                    <dd><?= e(number_format($counts['match'])) ?> <span>of <?= e(number_format($counts['all'])) ?> match</span></dd>
                </div>
                <div>
                    <dt>Last full check</dt>
                    <dd>
                        <?php if ($latest !== null): ?>
                            <?php [$runText, $runTone] = $labels['runs'][$latest['status']] ?? [(string) $latest['status'], 'muted']; ?>
                            <span class="iv-run is-<?= e($runTone) ?>"><?= e($runText) ?></span>
                            <span><?= e(format_date((string) $latest['run_at'], true)) ?></span>
                        <?php else: ?>
                            <span>Not run yet</span>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>Chain read at the last full check</dt>
                    <dd>
                        <?php if (($report['chain']['complete'] ?? false) && ($report['chain']['head_block'] ?? null) !== null): ?>
                            Block <?= e(number_format((int) $report['chain']['head_block'])) ?>
                        <?php elseif ($report !== null): ?>
                            <span>Not read (<?= e(str_replace('_', ' ', (string) ($report['chain']['problem'] ?? 'unavailable'))) ?>)</span>
                        <?php else: ?>
                            <span>—</span>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>Audit batch roots at the last full check</dt>
                    <dd><?= $latestCounts !== null ? e(number_format((int) $latestCounts['batches'])) . ' <span>recomputed then</span>' : '<span>—</span>' ?></dd>
                </div>
            </dl>
            <?php if ($resolvedSince): ?>
                <p class="iv-verdict-note"><?= icon('info') ?><span>That run found <?= $open['resolved'] === 1 ? 'a record altered in the register; it matches its commitment' : e($open['resolved']) . ' records altered in the register; they match their commitments' ?> again now. Run the full check to record it.</span></p>
            <?php endif; ?>
        </div>
        <div class="focus-media iv-verdict-media">
            <?php $seal = ['state' => $verdict === 'drift' ? 'mismatch' : $verdict, 'size' => 'lg']; require __DIR__ . '/_seal.php'; ?>
        </div>
    </section>

    <?php if ($demo && $demo_record !== null): ?>
        <section class="span-12 iv-spotlight" aria-labelledby="iv-spotlight-title">
            <div class="iv-spotlight-copy">
                <p class="iv-spotlight-kicker"><span class="iv-demo-tag">Demo mode</span>Live tamper demonstration</p>
                <h2 id="iv-spotlight-title">Edit the database behind POTVMS's back, and watch it get caught.</h2>
                <p>
                    Tenancy <span class="ref"><?= e($demo_record['label'] ?? '—') ?></span>
                    <?= $demo_record['state'] === 'mismatch' ? 'is tampered right now: restore it and its panel turns green.' : 'matches the chain. “Simulate tampering” moves its start date with a raw SQL UPDATE, and its panel turns red within seconds; “Restore” turns it green again. The chain never changes.' ?>
                </p>
            </div>
            <div class="actions">
                <a class="btn btn-primary" href="<?= e(url('/admin/chain/integrity/tenancy/' . $demo_record['id'])) ?>">Open the live demonstration <?= icon('arrow-right') ?></a>
            </div>
        </section>
    <?php endif; ?>

    <section class="span-8 iv-grid" aria-label="Every anchored record by type">
        <?php
        $groups = [];
        foreach ($grid as $group) {
            $groups[] = [
                'label' => $plural[$group['type']],
                'href' => url('/admin/chain/integrity', ['type' => $group['type']]) . '#integrity-records',
                'cells' => $group['cells'],
            ];
        }
        ?>
        <?= Chart::waffle('Every anchored record, one square each', $groups, [
            'states' => [
                'mismatch' => ['label' => 'Tampered', 'status' => 'critical', 'glyph' => 'cross'],
                'pending' => ['label' => 'Awaiting anchor', 'status' => 'warning', 'glyph' => 'partial'],
                'failed' => ['label' => 'Not anchored', 'status' => 'none', 'glyph' => 'hollow'],
                'match' => ['label' => 'Matches the chain', 'status' => 'good'],
            ],
            'unit' => 'records',
            'unitOne' => 'record',
            'columns' => 16,
            'groupLabel' => 'Record type',
            'subtitle' => 'Recomputed from the register just now. Open a type to list its records.',
            'summary' => ['value' => number_format($counts['mismatch']), 'label' => $counts['mismatch'] === 1 ? 'tampered record' : 'tampered records'],
            'empty' => 'No record has a commitment on chain yet.',
            'heading' => 'h2',
            'panel' => true,
            'id' => 'iv-grid',
        ]) ?>
    </section>

    <section class="card span-4 iv-lastrun" aria-labelledby="integrity-last">
        <div class="section-head">
            <div>
                <h2 id="integrity-last">Last full check</h2>
                <p class="muted"><?= $latest !== null ? e(($labels['triggers'][$latest['trigger_source']] ?? (string) $latest['trigger_source']) . ' · ' . format_date((string) $latest['run_at'], true)) : 'Register, audit batches, anomalies and the chain' ?></p>
            </div>
        </div>
        <?php if ($report === null || !isset($report['counts'])): ?>
            <p class="muted mb-0">Not run yet. It recomputes every audit batch root and looks for wallets, senders and events POTVMS cannot account for. The nightly job runs one; “Run the full check now” runs one at once.</p>
        <?php else: ?>
            <ul class="iv-lastrun-list">
                <li class="<?= (int) $report['counts']['mismatch'] > 0 ? 'is-bad' : 'is-good' ?>">
                    <?= icon((int) $report['counts']['mismatch'] > 0 ? 'x-circle' : 'check-circle') ?>
                    <span><strong><?= e(number_format((int) $report['counts']['records'])) ?> records</strong> checked, <?= e((int) $report['counts']['mismatch']) ?> with problems</span>
                </li>
                <li class="<?= (int) $report['counts']['batch_problems'] > 0 ? 'is-bad' : 'is-good' ?>">
                    <?= icon((int) $report['counts']['batch_problems'] > 0 ? 'x-circle' : 'check-circle') ?>
                    <span><strong><?= e(number_format((int) $report['counts']['batches'])) ?> audit batches</strong> recomputed, <?= e((int) $report['counts']['batch_problems']) ?> with problems</span>
                </li>
                <li class="<?= (int) $report['counts']['anomalies'] > 0 ? 'is-bad' : 'is-good' ?>">
                    <?= icon((int) $report['counts']['anomalies'] > 0 ? 'x-circle' : 'check-circle') ?>
                    <span><strong><?= e((int) $report['counts']['anomalies']) ?> anomalies</strong> in wallets, senders and events</span>
                </li>
                <li class="<?= $report['chain']['complete'] ? 'is-good' : 'is-muted' ?>">
                    <?= icon($report['chain']['complete'] ? 'check-circle' : 'minus') ?>
                    <span><?= $report['chain']['complete'] ? '<strong>Chain read</strong> at block ' . e(number_format((int) ($report['chain']['head_block'] ?? 0))) : '<strong>Chain not read</strong> (' . e(str_replace('_', ' ', (string) ($report['chain']['problem'] ?? 'unavailable'))) . ')' ?></span>
                </li>
            </ul>
            <?php foreach ($open['records'] as $item): ?>
                <p class="chain-message is-bad"><?= icon('alert-triangle') ?><span><a href="<?= e(url('/admin/chain/integrity/' . $item['type'] . '/' . $item['id'])) ?>"><?= e($openName($item)) ?></a>: <?= e($labels['finding']($item['finding'])) ?></span></p>
            <?php endforeach; ?>
            <?php if ($open['record_count'] > count($open['records'])): ?>
                <p class="muted small"><?= e(number_format($open['record_count'] - count($open['records']))) ?> more records disagree with the chain.</p>
            <?php endif; ?>
            <?php foreach (array_slice($report['batches'] ?? [], 0, 3) as $batch): ?>
                <p class="chain-message is-bad"><?= icon('alert-triangle') ?><span>Audit batch <?= e((int) $batch['from_seq']) ?>–<?= e((int) $batch['to_seq']) ?>: <?= e($labels['problem']((string) ($batch['problems'][0] ?? ''))) ?></span></p>
            <?php endforeach; ?>
            <?php foreach (array_slice($report['anomalies'] ?? [], 0, 4) as $anomaly): ?>
                <p class="chain-message is-bad"><?= icon('alert-triangle') ?><span><?= e($labels['anomaly']($anomaly)) ?></span></p>
            <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($checks !== []): ?>
            <h3 class="iv-runs-title">Recent runs</h3>
            <ol class="iv-runs">
                <?php foreach ($checks as $check): ?>
                    <?php [$runText, $runTone] = $labels['runs'][$check['status']] ?? [(string) $check['status'], 'muted']; ?>
                    <li class="is-<?= e($runTone) ?>">
                        <span class="iv-runs-mark" aria-hidden="true"></span>
                        <span class="iv-runs-when"><?= e(format_date((string) $check['run_at'], true)) ?></span>
                        <span class="iv-runs-kind"><?= e($labels['triggers'][$check['trigger_source']] ?? (string) $check['trigger_source']) ?> · <?= e(number_format((int) $check['records_checked'])) ?> checked</span>
                        <span class="iv-runs-result"><?= e($runText) ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>

    <section class="card span-12" aria-labelledby="integrity-records" id="integrity-records">
        <div class="section-head">
            <div>
                <h2 id="integrity-records"><?= $type === 'all' ? 'Anchored records' : e($plural[$type]) . ' on chain' ?></h2>
                <p class="muted">What needs a person first. Each row is recomputed from the register; open one to compare it with the chain, live.</p>
            </div>
            <?php if ($type !== 'all'): ?>
                <a class="section-link" href="<?= e(url('/admin/chain/integrity', $filter === 'all' ? [] : ['filter' => $filter])) ?>#integrity-records">Every record type <?= icon('arrow-right') ?></a>
            <?php endif; ?>
        </div>
        <nav class="chip-group chain-integrity-chips" aria-label="Filter records by state">
            <?php foreach ($filters as $value => $text): ?>
                <a class="chip" href="<?= e(url('/admin/chain/integrity', ($value === 'all' ? [] : ['filter' => $value]) + $typeQuery)) ?>#integrity-records"<?= $filter === $value ? ' aria-current="true"' : '' ?>><?= e($text) ?> <span class="count"><?= e(number_format($filter_counts[$value] ?? 0)) ?></span></a>
            <?php endforeach; ?>
        </nav>
        <?php if ($records === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-search') ?></div>
                <p><?= $filter === 'all' && $type === 'all' ? 'No record has a commitment on chain yet.' : 'No record is in this state.' ?></p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table chain-integrity-table">
                    <thead>
                    <tr>
                        <th scope="col">Record</th>
                        <th scope="col">State</th>
                        <th scope="col">Commitment</th>
                        <th scope="col">Anchored</th>
                        <th scope="col"><span class="sr-only">Action</span></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($records as $r): ?>
                        <?php [$stateText, $stateTone] = $labels['states'][$r['state']] ?? [$r['state'], 'muted']; ?>
                        <tr class="chain-integrity-row is-<?= e($r['state']) ?>">
                            <td>
                                <a class="chain-integrity-ref" href="<?= e($recordUrl($r)) ?>"><span class="ref"><?= e($r['label'] ?? '—') ?></span></a>
                                <span class="chain-integrity-type"><?= e($labels['types'][$r['type']]) ?></span>
                            </td>
                            <td>
                                <span class="badge badge-<?= e($stateTone) ?>"><?= e($stateText) ?></span>
                                <?php if ($r['findings'] !== []): ?>
                                    <span class="chain-integrity-why"><?= e($labels['finding']($r['findings'][0])) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="chain-hash" title="<?= e((string) $r['content_hash']) ?>"><?= e($short($r['content_hash'])) ?></td>
                            <td class="nowrap"><?= $r['block_number'] !== null ? 'Block ' . e(number_format((int) $r['block_number'])) : '<span class="muted">Not yet</span>' ?></td>
                            <td class="text-right"><a class="btn btn-small" href="<?= e($recordUrl($r)) ?>">Compare</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $perPage = $per_page;
            $path = '/admin/chain/integrity';
            $query = ($filter === 'all' ? [] : ['filter' => $filter]) + $typeQuery;
            require __DIR__ . '/../../partials/pagination.php';
            ?>
        <?php endif; ?>
    </section>
</div>
