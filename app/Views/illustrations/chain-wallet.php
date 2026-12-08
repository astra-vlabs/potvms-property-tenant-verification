<?php
/**
 * Illustration "chain-wallet" (320x240): a wallet linked to two blocks of a ledger, the linked block checked:
 * a person's wallet bound to their account so their attestations are theirs (the wallet binding page).
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('chain-wallet', ['title' => …]).
 *
 * @var string|null $title    accessible name; null or '' = decorative
 * @var string      $class    extra classes for the <svg>
 * @var bool        $animate  false = no reveal or float motion
 */
$title = isset($title) && $title !== '' ? (string) $title : null;
$classes = trim('il il-spot ' . ($class ?? '') . (($animate ?? true) ? '' : ' il-static'));
?>
<svg class="<?= e($classes) ?>" viewBox="0 0 320 240" xmlns="http://www.w3.org/2000/svg" <?= $title !== null ? 'role="img" aria-label="' . e($title) . '"' : 'aria-hidden="true" focusable="false"' ?>>
<?php if ($title !== null): ?><title><?= e($title) ?></title><?php endif; ?>
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/>
<g><rect class="il-paper" x="76" y="96" width="72" height="28" rx="4"/><path class="il-text" d="M84 106h32"/><rect class="il-shade" x="68" y="120" width="104" height="72" rx="8"/><rect class="il-paper" x="64" y="116" width="104" height="72" rx="8"/><path class="il-stroke" d="M64 132H168"/><rect class="il-paper" x="136" y="140" width="40" height="28" rx="8"/><circle class="il-gold il-stroke" cx="152" cy="154" r="5"/></g>
<path class="il-stroke il-draw" pathLength="1" d="M176 154H200"/>
<g class="il-fade il-d1"><rect class="il-paper" x="200" y="84" width="52" height="40" rx="4"/><path class="il-text-ink" d="M208 96h28"/><path class="il-text" d="M208 108h20"/><path class="il-stroke" d="M226 124V136"/><rect class="il-paper" x="200" y="136" width="52" height="40" rx="4"/><path class="il-text-ink" d="M208 148h28"/><path class="il-text" d="M208 160h20"/></g>
<g class="il-pop il-d2"><circle class="il-green" cx="252" cy="136" r="12"/><path class="il-stroke il-stroke-paper" d="M246.5 136.5l4 4 7.5-8"/></g>
</svg>
