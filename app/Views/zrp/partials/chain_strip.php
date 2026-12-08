<?php
/**
 * One grant's chain state on its card (the supervisor's grants list and review queue; docs/CHAIN-ZRP.md): the
 * state the InvestigativeAccess contract holds as the indexer last saw it, the scope bits, the chain's expiry,
 * and whether the viewer has a step to sign or POTVMS and the chain disagree.
 *
 * MARKUP CONTRACT for the grant monitor (stage 7, the live countdown ring): div[data-zrp-grant] carries
 * data-zrp-key (the request key), data-zrp-state (not_on_chain | pending | active | suspended | denied | revoked |
 * expired), data-zrp-expires and data-zrp-start (unix seconds of the chain's expiry and of the decision; empty
 * when none), data-zrp-now (the server's unix time at render) and data-zrp-scope (the scope bits). The slot
 * [data-zrp-ring] is where the ring is drawn; it is empty (and takes no space) until a script fills it.
 *
 * @var array<string, mixed> $strip ZrpChainService::states() entry
 * @var bool|null $stripCompact a single line for a table cell (no expiry, no scope)
 */
[$stripText, $stripTone] = $strip['badge'];
$stripCompact ??= false;
?>
<div class="zrp-chain-strip<?= $stripCompact ? ' is-compact' : '' ?>" data-zrp-grant
     data-zrp-key="<?= e($strip['record_key']) ?>"
     data-zrp-state="<?= e($strip['state']) ?>"
     data-zrp-expires="<?= e($strip['expires_unix'] ?? '') ?>"
     data-zrp-start="<?= e($strip['start_unix'] ?? '') ?>"
     data-zrp-now="<?= e($strip['now_unix']) ?>"
     data-zrp-scope="<?= e($strip['scope_mask'] ?? '') ?>">
    <span class="zrp-ring-slot" data-zrp-ring></span>
    <span class="zrp-chain-strip-label" title="The InvestigativeAccess contract, as the indexer last saw it"><?= icon('nodes') ?><span class="sr-only">Blockchain:</span></span>
    <span class="badge badge-<?= e($stripTone) ?>"><?= e($stripText) ?></span>
    <?php if (!$stripCompact && $strip['scope_mask'] !== null): ?>
        <?php $maskBits = $strip['scope_bits']; require __DIR__ . '/chain_mask.php'; ?>
    <?php endif; ?>
    <?php if (!$stripCompact && $strip['expires_unix'] !== null && in_array($strip['state'], ['active', 'suspended'], true)): ?>
        <span class="zrp-chain-strip-until">until <?= e(format_date(date('Y-m-d H:i:s', (int) $strip['expires_unix']), true)) ?></span>
    <?php endif; ?>
    <?php if ($strip['awaiting_me']): ?>
        <span class="badge badge-warning">Awaiting your signature</span>
    <?php elseif ($strip['in_flight']): ?>
        <span class="badge badge-info">Step on its way</span>
    <?php endif; ?>
    <?php if ($strip['mismatch'] !== null): ?>
        <span class="zrp-chain-strip-warn<?= $strip['mismatch']['tone'] === 'danger' ? ' is-bad' : '' ?>"><?= icon('alert-triangle') ?><span>Disagrees with POTVMS</span><span class="sr-only">: <?= e($strip['mismatch']['text']) ?></span></span>
    <?php endif; ?>
</div>
