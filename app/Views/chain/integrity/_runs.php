<?php
/**
 * The recent integrity_checks runs as a table (chain/integrity/index.php).
 *
 * @var list<array<string, mixed>> $checks
 * @var array<string, mixed> $labels
 */
?>
<div class="table-wrap">
    <table class="table chain-integrity-runs">
        <thead>
        <tr>
            <th scope="col">Run</th>
            <th scope="col">Kind</th>
            <th scope="col" class="text-right">Records</th>
            <th scope="col" class="text-right">Problems</th>
            <th scope="col" class="text-right">Waiting</th>
            <th scope="col">Result</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($checks as $check): ?>
            <?php [$runText, $runTone] = $labels['runs'][$check['status']] ?? [(string) $check['status'], 'muted']; ?>
            <tr>
                <td class="nowrap"><?= e(format_date((string) $check['run_at'], true)) ?></td>
                <td><?= e($labels['triggers'][$check['trigger_source']] ?? (string) $check['trigger_source']) ?></td>
                <td class="text-right"><?= e(number_format((int) $check['records_checked'])) ?></td>
                <td class="text-right"><?= e(number_format((int) $check['mismatches_found'])) ?></td>
                <td class="text-right"><?= e(number_format((int) $check['pending_anchors'])) ?></td>
                <td><span class="badge badge-<?= e($runTone) ?>"><?= e($runText) ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
