<?php
/**
 * Admin: one anchored record against the chain, live (docs/CHAIN-ARCHITECTURE.md §9; docs/CHAIN-INTEGRITY.md §7;
 * TC30). The tamper-detection panel (_panel.php) is the page: the verdict, the commitment recomputed from the register
 * now against the one anchored and the one the chain holds, the field-level diff when they differ (values shown only
 * here, to the platform administrator), and in demo mode "Simulate tampering" and "Restore".
 *
 * Live: public/assets/js/chain/integrity-live.js asks the check endpoint every few seconds whether the register side
 * changed (a fingerprint; no values), and swaps the panel in place when it did, so an edit made anywhere (the demo
 * control, or a SQL console) turns the panel red within seconds, and a restore turns it green. Without JavaScript the
 * page is the same panel, and the demo controls are plain forms that come back here.
 *
 * @var array<string, mixed> $record IntegrityChecker::inspect() + label
 * @var array<string, mixed> $panel IntegrityPanelService::panel()
 * @var bool $demo
 */

$labels = require __DIR__ . '/_labels.php';
$r = $record;
$type = (string) $r['type'];
$typeName = $labels['types'][$type] ?? $type;
$name = (string) ($r['label'] ?? '—');
$short = static fn (?string $hash): string => $hash === null ? '—' : substr($hash, 0, 10) . '…' . substr($hash, -8);
$anchorTone = ['pending' => 'warning', 'submitted' => 'warning', 'confirmed' => 'success', 'failed' => 'danger', 'reverted' => 'danger', 'orphaned' => 'muted'];
$checkUrl = url('/admin/chain/integrity/' . $type . '/' . $r['id'] . '/check');
$script = static function (string $path): string {
    $file = dirname(__DIR__, 4) . '/public/assets/' . $path;

    return asset($path) . (is_file($file) ? '?v=' . filemtime($file) : '');
};
?>
<div class="page-header">
    <div>
        <h1><?= e($typeName) ?> <span class="ref"><?= e($name) ?></span></h1>
        <p class="muted mb-0">Recomputed from the register and compared with the chain, live.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/chain/integrity')) ?>"><?= icon('arrow-left') ?>All anchored records</a>
    </div>
</div>

<!--flash-->
<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<div class="iv-live" data-iv-live data-iv-check-url="<?= e($checkUrl) ?>" data-iv-fingerprint="<?= e((string) $panel['fingerprint']) ?>"
     data-iv-block="<?= e((string) ($r['block_number'] ?? '')) ?>" data-iv-anchored="<?= e((string) ($r['content_hash'] ?? '')) ?>">
    <div class="iv-live-bar" data-iv-live-bar hidden>
        <span class="iv-live-dot" aria-hidden="true"></span>
        <span class="iv-live-text" data-iv-live-text>Live: re-checked against the register every 3 seconds</span>
        <button type="button" class="btn btn-small iv-live-toggle" data-iv-live-toggle aria-pressed="false">Pause</button>
    </div>
    <div class="iv-live-panel" data-iv-slot>
        <?php require __DIR__ . '/_panel.php'; ?>
    </div>
    <ol class="iv-log" data-iv-log aria-live="polite" aria-label="What the live check saw" hidden></ol>
</div>

<section class="card" aria-labelledby="integrity-anchors">
    <div class="section-head">
        <div>
            <h2 id="integrity-anchors">Chain writes about this record</h2>
            <p class="muted">Every anchor, newest first.</p>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table chain-integrity-anchors">
            <thead>
            <tr>
                <th scope="col">Write</th>
                <th scope="col">Status</th>
                <th scope="col">Signed by</th>
                <th scope="col">Block</th>
                <th scope="col">Transaction</th>
                <th scope="col">Prepared</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($r['anchors'] as $anchor): ?>
                <tr>
                    <td><?= e(ucfirst(str_replace('_', ' ', (string) $anchor['action']))) ?></td>
                    <td>
                        <span class="badge badge-<?= e($anchorTone[$anchor['status']] ?? 'muted') ?>"><?= e(ucfirst((string) $anchor['status'])) ?></span>
                        <?php if (($anchor['last_error'] ?? null) !== null && in_array($anchor['status'], ['failed', 'reverted', 'pending'], true)): ?>
                            <span class="chain-code"><?= e((string) $anchor['last_error']) ?></span>
                        <?php endif; ?>
                    </td>
                    <?php $signer = strtolower((string) ($anchor['signer_address'] ?? '')); ?>
                    <td><?= e($r['signers'][$signer] ?? ($anchor['signing_path'] === 'A' ? 'A personal wallet (not signed yet)' : 'POTVMS system')) ?></td>
                    <td class="nowrap"><?= $anchor['block_number'] !== null ? e(number_format((int) $anchor['block_number'])) : '—' ?></td>
                    <td class="chain-hash" title="<?= e((string) ($anchor['tx_hash'] ?? '')) ?>"><?= e($short($anchor['tx_hash'] === null ? null : (string) $anchor['tx_hash'])) ?></td>
                    <td class="nowrap"><?= e(format_date((string) $anchor['created_at'], true)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<script src="<?= e($script('js/chain/integrity-live.js')) ?>" defer></script>
