<?php
/**
 * One grant on the monitor (prompt feature 9): the countdown ring, what the contract answers now, the scope as a
 * bitmask badge, who it covers, every on-chain step with its block, and the supervisor's actions (revoke, sign the
 * prepared step). A grant the contract no longer confirms is drawn greyed out (.is-lapsed): no job had to run.
 *
 * @var array<string, mixed> $grant a ZrpGrantMonitorService grant
 */
$chain = $grant['chain'];
$live = $grant['live_state'];
$contractStatus = $grant['live']['status'];
$short = static fn (?string $hex): string => $hex === null ? '—' : substr($hex, 0, 10) . '…' . substr($hex, -6);
$anchorId = 'grant-' . strtolower($grant['reference']);
[$liveText, $liveTone, $liveIcon] = match (true) {
    $live === 'active' => ['Active on chain', 'success', 'check-circle'],
    $live === 'unknown' => ['Chain not answering', 'muted', 'info'],
    $contractStatus === 'EXPIRED' => ['Expired on chain', 'muted', 'clock'],
    $contractStatus === 'REVOKED' => ['Revoked on chain', 'danger', 'x-circle'],
    $contractStatus === 'NONE' => ['Not on chain', 'muted', 'info'],
    $contractStatus === 'APPROVED' => ['Suspended on chain', 'danger', 'alert-triangle'],
    default => ['Not active on chain', 'muted', 'info'],
};
$liveLine = match (true) {
    $live === 'active' => 'The contract confirms this grant right now: isAccessActive(key, ' . (int) ($chain['scope_mask'] ?? 0) . ') returned true.',
    $live === 'unknown' => 'The chain did not answer, so this grant is unconfirmed: the officer\'s case data is withheld until it does.',
    $contractStatus === 'EXPIRED' => 'The contract stopped confirming it at its expiry, '
        . format_date($grant['countdown']['end'] === null ? null : date('Y-m-d H:i:s', (int) $grant['countdown']['end']), true)
        . '. No transaction and no job were needed.',
    $contractStatus === 'REVOKED' => 'Revoked on chain: the contract refuses it for good.',
    $contractStatus === 'NONE' => 'The chain never recorded this grant, so the gate releases nothing for it.',
    $contractStatus === 'APPROVED' => 'Approved on chain, but the contract does not confirm it: the officer\'s wallet no longer holds the officer role, or the registry is paused.',
    default => 'The contract does not confirm this grant.',
};
$cardClass = $live === 'active' ? ($grant['countdown']['soon'] ? 'is-live is-soon' : 'is-live') : ($live === 'unknown' ? 'is-unknown' : 'is-lapsed');
$stageTone = static fn (string $stage): string => match ($stage) {
    'applied', 'confirmed' => 'is-done',
    'failed' => 'is-failed',
    'pending' => 'is-busy',
    default => 'is-waiting',
};
// A revocation is signed on chain only while the contract still confirms the grant.
$onChain = $live === 'active';
$covered = array_map(static fn (array $s): string => $s['display'], array_filter($grant['subjects'], static fn (array $s): bool => $s['status'] === 'approved'));
?>
<article class="zrp-mon-card <?= e($cardClass) ?>" id="<?= e($anchorId) ?>" aria-labelledby="<?= e($anchorId) ?>-ref" data-zrp-card data-zrp-id="<?= e($grant['id']) ?>">
    <div class="zrp-mon-top">
        <?php $ringGrant = $grant; $ringSmall = $live !== 'active'; require __DIR__ . '/_ring.php'; ?>
        <div class="zrp-mon-head">
            <div class="zrp-mon-title">
                <h3 class="zrp-mon-ref" id="<?= e($anchorId) ?>-ref"><a href="<?= e(url('/zrp/requests/' . $grant['id'])) ?>"><?= e($grant['reference']) ?></a></h3>
                <span class="badge badge-<?= e($liveTone) ?>" data-zrp-badge><?= e($liveText) ?></span>
                <?php if ($grant['countdown']['soon']): ?>
                    <span class="badge badge-warning"><?= icon('alert-triangle', 'icon-sm') ?>Ends within 72 hours</span>
                <?php endif; ?>
            </div>
            <p class="zrp-mon-live" data-zrp-live-line><?= icon($liveIcon, 'icon-sm') ?><span data-zrp-live-text><?= e($liveLine) ?></span></p>
            <dl class="zrp-mon-facts">
                <div>
                    <dt>Scope on chain</dt>
                    <dd>
                        <?php if (($chain['scope_mask'] ?? null) !== null): ?>
                            <?php $maskBits = $chain['scope_bits']; require __DIR__ . '/../partials/chain_mask.php'; ?>
                            <span class="zrp-mon-note" aria-hidden="true"><?= e(ucfirst(implode(', ', $maskWords))) ?></span>
                        <?php else: ?>
                            <span class="zrp-mon-note">Not recorded on chain</span>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>Covers</dt>
                    <dd>
                        <?= e($grant['approved_subject_count'] === 1 ? '1 person' : $grant['approved_subject_count'] . ' people') ?>
                        <?php if ($grant['subject_count'] > $grant['approved_subject_count']): ?><span class="zrp-mon-note">of <?= e($grant['subject_count']) ?> named</span><?php endif; ?>
                        <?php if ($covered !== []): ?><span class="zrp-mon-note zrp-mon-names"><?= e(implode(', ', $covered)) ?></span><?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>Officer</dt>
                    <dd><?= e($grant['officer_name']) ?></dd>
                </div>
                <div>
                    <dt><?= $live === 'active' ? 'Ends on chain' : 'Window' ?></dt>
                    <dd class="zrp-mon-num">
                        <?php if ($grant['countdown']['end'] !== null): ?>
                            <?= e(format_date(date('Y-m-d H:i:s', (int) $grant['countdown']['end']), true)) ?>
                        <?php else: ?>—<?php endif; ?>
                        <?php if (($chain['extended'] ?? 0) > 0): ?><span class="zrp-mon-note">extended <?= e($chain['extended']) ?>×</span><?php endif; ?>
                    </dd>
                </div>
            </dl>
        </div>
    </div>

    <?php if (($chain['mismatch'] ?? null) !== null): ?>
        <p class="chain-message zrp-mon-mismatch<?= $chain['mismatch']['tone'] === 'danger' ? ' is-bad' : '' ?>" role="note">
            <?= icon('alert-triangle') ?><span><strong>POTVMS and the chain disagree.</strong> <?= e($chain['mismatch']['text']) ?></span>
        </p>
    <?php endif; ?>

    <?php if ($chain['history'] !== []): ?>
        <details class="details-flush zrp-mon-steps"<?= $live === 'active' ? ' open' : '' ?>>
            <summary>On-chain steps <span class="zrp-mon-count"><?= e(count($chain['history'])) ?></span></summary>
            <ol class="zrp-chain-history" aria-label="On-chain steps of <?= e($grant['reference']) ?>, newest first">
                <?php foreach ($chain['history'] as $chainStep): ?>
                    <li class="<?= e($stageTone((string) $chainStep['stage'])) ?>">
                        <span class="zrp-chain-history-label"><?= e($chainStep['label']) ?></span>
                        <span class="zrp-chain-history-meta">
                            <?php if ($chainStep['block'] !== null): ?><span>block <?= e(number_format((int) $chainStep['block'])) ?></span><?php endif; ?>
                            <?php if ($chainStep['tx_hash'] !== null): ?><span class="chain-hash zrp-chain-tx" title="<?= e($chainStep['tx_hash']) ?>"><?= e($short($chainStep['tx_hash'])) ?></span><?php endif; ?>
                            <?php if ($chainStep['at'] !== null): ?><span><?= e(format_date(date('Y-m-d H:i:s', (int) $chainStep['at']), true)) ?></span><?php endif; ?>
                            <?php if ($chainStep['actor_name'] !== null): ?><span><?= e($chainStep['actor_name']) ?></span><?php endif; ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ol>
        </details>
    <?php endif; ?>

    <?php if ($grant['step'] !== null): ?>
        <div class="zrp-mon-sign">
            <?php $chainAction = $grant['step']; require __DIR__ . '/../../partials/chain-action.php'; ?>
        </div>
    <?php endif; ?>

    <div class="zrp-mon-actions">
        <?php if ($grant['can_revoke'] && $grant['step'] === null): ?>
            <details class="details-flush zrp-mon-revoke">
                <summary><?= icon('x-circle', 'icon-sm') ?><?= $onChain ? 'Revoke on chain' : 'Revoke' ?></summary>
                <form method="post" action="<?= e(url('/zrp/monitor/' . $grant['id'] . '/revoke')) ?>"
                      data-confirm="Revoke <?= e($grant['reference']) ?> now? The officer loses access at once<?= $onChain ? '; you then sign the revocation on chain' : '' ?>." novalidate>
                    <?= csrf_field() ?>
                    <div class="field">
                        <label for="<?= e($anchorId) ?>-reason">Reason <span class="req" aria-hidden="true">*</span></label>
                        <textarea id="<?= e($anchorId) ?>-reason" name="reason" required minlength="10" maxlength="1000" rows="2"></textarea>
                        <span class="hint">At least 10 characters; the officer sees it.<?= $onChain ? ' It stays in POTVMS: only the revocation goes on chain.' : '' ?></span>
                    </div>
                    <button type="submit" class="btn btn-small btn-danger"><?= icon($onChain ? 'key' : 'x-circle') ?><?= $onChain ? 'Revoke and sign on chain' : 'Revoke now' ?></button>
                </form>
            </details>
        <?php elseif ($grant['can_chain_revoke'] && $grant['step'] === null): ?>
            <form method="post" action="<?= e(url('/zrp/monitor/' . $grant['id'] . '/chain-revoke')) ?>" class="inline">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-small btn-danger"><?= icon('key') ?>Revoke on chain</button>
            </form>
        <?php elseif ($grant['own_request'] && $grant['db_status'] === 'approved'): ?>
            <p class="zrp-mon-note mb-0">Your own request: another supervisor must revoke it. The contract refuses your wallet too.</p>
        <?php endif; ?>
        <a class="btn btn-small btn-ghost" href="<?= e(url('/zrp/requests/' . $grant['id'])) ?>">Request details <?= icon('arrow-right') ?></a>
    </div>
</article>
