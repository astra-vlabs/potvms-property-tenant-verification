<?php
/**
 * One grant's countdown ring (prompt feature 9): the part of the grant's window still open, from the decision to the
 * expiry the contract holds, drawn server-side as SVG attributes (pathLength 100: the arc's dash is the percentage
 * left). zrp-monitor.js ticks it down from the data attributes; without JavaScript it shows the state at render.
 *
 * MARKUP CONTRACT (zrp-monitor.js): .zrp-ring-wrap[data-zrp-countdown] with data-zrp-id, data-zrp-start,
 * data-zrp-end, data-zrp-now (unix seconds, the server's clock at render), data-zrp-live (1 while the contract
 * confirms the grant); inside it circle[data-zrp-arc], text[data-zrp-figure], text[data-zrp-unit].
 *
 * @var array<string, mixed> $ringGrant a ZrpGrantMonitorService grant
 * @var bool|null $ringSmall the compact ring of an ended grant
 */
$cd = $ringGrant['countdown'];
$ringSmall ??= false;
$ringSpan = (int) $cd['total'] >= 86400 ? max(1, (int) round($cd['total'] / 86400)) . '-day' : max(1, (int) round($cd['total'] / 3600)) . '-hour';
$ringLabel = $cd['tone'] === 'lapsed' ? 'Not active on chain' : ucfirst($cd['words']) . ' of a ' . $ringSpan . ' window';
?>
<div class="zrp-ring-wrap tone-<?= e($cd['tone']) ?><?= $ringSmall ? ' is-small' : '' ?>" data-zrp-countdown
     data-zrp-id="<?= e($ringGrant['id']) ?>" data-zrp-start="<?= e($cd['start'] ?? '') ?>" data-zrp-end="<?= e($cd['end'] ?? '') ?>"
     data-zrp-now="<?= e($cd['now']) ?>" data-zrp-live="<?= $cd['tone'] === 'lapsed' ? '0' : '1' ?>">
    <svg class="zrp-ring" viewBox="0 0 120 120" role="img" aria-label="<?= e($ringLabel) ?>" data-zrp-ring-svg focusable="false">
        <circle class="zrp-ring-track" cx="60" cy="60" r="52"/>
        <circle class="zrp-ring-arc<?= $cd['dash'] <= 0 ? ' is-empty' : '' ?>" cx="60" cy="60" r="52" pathLength="100"
                stroke-dasharray="<?= e($cd['dash']) ?> 100" transform="rotate(-90 60 60)" data-zrp-arc/>
        <text class="zrp-ring-figure<?= strlen($cd['text']) >= 7 ? ' is-long' : '' ?>" x="60" y="<?= $cd['unit'] === '' ? '66' : '61' ?>" text-anchor="middle" data-zrp-figure><?= e($cd['text']) ?></text>
        <text class="zrp-ring-unit" x="60" y="82" text-anchor="middle" data-zrp-unit><?= e($cd['unit']) ?></text>
    </svg>
</div>
