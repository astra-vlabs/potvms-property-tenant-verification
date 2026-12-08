<?php
/**
 * Supervisor: active grants of the institution, soonest end first, with revocation.
 *
 * @var list<array<string, mixed>> $grants each with window (ZrpGrantWindow): value, max, unit, left_text, window_text, soon;
 *      and chain (ZrpChainService::states() entry, null with the blockchain layer off)
 * @var list<array<string, mixed>> $awaiting the supervisor's chain steps prepared but never signed (blockchain layer on)
 * @var string $generated_at
 */

$count = count($grants);
$soon = count(array_filter($grants, static fn (array $g): bool => $g['window']['soon']));
$awaiting ??= [];
$actionIcons = ['decide_access' => 'gavel', 'extend_access' => 'calendar', 'revoke_access' => 'x-circle', 'request_access' => 'file-text'];
?>
<div class="page-header">
    <div>
        <h1>Active grants</h1>
        <p class="muted">Approved access that is in use now, soonest end first. Revoking ends it immediately. As of <?= e(format_date($generated_at, true)) ?>.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/zrp/review')) ?>">Pending requests</a>
        <a class="btn" href="<?= e(url('/zrp/monitor')) ?>"><?= icon('clock') ?>Grant monitor</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if ($awaiting !== []): ?>
    <section class="zrp-chain-awaiting" aria-labelledby="zrp-awaiting-title">
        <div class="section-head">
            <div>
                <h2 id="zrp-awaiting-title">Awaiting your signature</h2>
                <p class="muted">Steps you prepared but have not signed on chain yet. A decision or an extension takes effect only once the chain confirms your signature.</p>
            </div>
        </div>
        <ul class="queue-list">
            <?php foreach ($awaiting as $step): ?>
                <li class="is-attention">
                    <a href="<?= e(url('/zrp/requests/' . $step['request_id'])) ?>">
                        <span class="queue-icon"><?= icon($actionIcons[$step['action']] ?? 'nodes') ?></span>
                        <span class="queue-text"><strong><?= e($step['label']) ?> on <?= e($step['reference']) ?></strong><span class="queue-hint">Prepared <?= e(format_date($step['created_at'], true)) ?></span></span>
                        <span class="queue-count">Sign</span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<?php if ($grants === []): ?>
    <section class="card">
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-inbox') ?></div>
            <p>No active grants. Approved requests of your institution appear here until they end.</p>
            <div class="actions"><a class="btn btn-small" href="<?= e(url('/zrp/review')) ?>">Pending requests</a></div>
        </div>
    </section>
<?php else: ?>
    <p class="kv-inline ws-zrp-summary">
        <span><strong><?= e($count) ?></strong> active <?= $count === 1 ? 'grant' : 'grants' ?></span>
        <span><strong><?= e($soon) ?></strong> ending within 72 hours</span>
    </p>
    <div class="dash">
        <?php foreach ($grants as $grant): ?>
            <?php $window = $grant['window']; ?>
            <?php // Each grant as a compact record (the request page's document, smaller): the green edge of an active grant. ?>
            <article class="record-hero record-hero-compact is-valid ws-zrp-grant <?= $count === 1 ? 'span-12' : 'span-6' ?>" aria-labelledby="grant-<?= e($grant['reference']) ?>">
                <div class="record-main">
                    <div class="record-head">
                        <h2 id="grant-<?= e($grant['reference']) ?>">
                            <a class="record-ref" href="<?= e(url('/zrp/requests/' . $grant['id'])) ?>"><?= e($grant['reference']) ?></a>
                        </h2>
                        <?= status_badge('zrp', 'approved', 'Active') ?>
                    </div>
                    <dl class="record-facts ws-zrp-facts ws-zrp-facts-3">
                        <div><dt>Officer</dt><dd><?= e($grant['officer_name']) ?></dd></div>
                        <div><dt>Docket</dt><dd class="mono"><?= e($grant['docket']) ?></dd></div>
                        <div><dt>Subjects</dt><dd><?= e($grant['approved_subject_count']) ?> of <?= e($grant['subject_count']) ?> approved</dd></div>
                        <div class="record-fact-wide"><dt>Approved scope</dt><dd>
                            <?php foreach ($grant['approved_scope'] as $scope): ?><span class="badge badge-plain"><?= e(label($scope)) ?></span> <?php endforeach; ?>
                        </dd></div>
                    </dl>
                    <?php
                    $meterWindow = $window;
                    $meterLabel = 'Time left';
                    $meterHint = ucfirst($window['window_text']) . ' · ends ' . format_date($grant['expires_at'], true);
                    $meterClass = 'ws-zrp-grant-meter';
                    require __DIR__ . '/../partials/grant_meter.php';
                    ?>
                    <?php if (($grant['chain'] ?? null) !== null): ?>
                        <?php $strip = $grant['chain']; $stripCompact = false; require __DIR__ . '/../partials/chain_strip.php'; ?>
                    <?php endif; ?>
                    <div class="actions">
                        <a class="btn btn-small" href="<?= e(url('/zrp/requests/' . $grant['id'])) ?>">Request details</a>
                        <?php if ($grant['can_revoke']): ?>
                            <details class="details-flush ws-zrp-revoke">
                                <summary>Revoke…</summary>
                                <form method="post" action="<?= e(url('/zrp/grants/' . $grant['id'] . '/revoke')) ?>"
                                      data-confirm="Revoke <?= e($grant['reference']) ?> now? The officer loses access immediately." novalidate>
                                    <?= csrf_field() ?>
                                    <div class="field">
                                        <label for="reason-<?= e($grant['reference']) ?>">Reason <span class="req" aria-hidden="true">*</span></label>
                                        <textarea id="reason-<?= e($grant['reference']) ?>" name="reason" required maxlength="1000"></textarea>
                                        <span class="hint">At least 10 characters. The officer sees this reason.<?php if (($grant['chain']['state'] ?? null) === 'active'): ?> Access ends in POTVMS at once; you then sign the revocation on chain.<?php endif; ?></span>
                                    </div>
                                    <button type="submit" class="btn btn-small btn-danger">Confirm revocation</button>
                                </form>
                            </details>
                        <?php else: ?>
                            <p class="muted small mb-0">Your own request: another supervisor must revoke it.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php // Stage 7 (network-zrp): zrp-monitor.js draws a live countdown ring into each active grant's [data-zrp-ring] slot. ?>
<script src="<?= e(asset('js/chain/zrp-monitor.js')) ?>?v=<?= e((string) @filemtime(dirname(__DIR__, 4) . '/public/assets/js/chain/zrp-monitor.js')) ?>" defer></script>
