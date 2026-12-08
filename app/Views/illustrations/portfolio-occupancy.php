<?php
/**
 * Illustration "portfolio-occupancy" (320x240): a landlord's portfolio: a house, a block of flats and a cottage, occupied windows filled in, one vacant.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('portfolio-occupancy', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><path class="il-stroke il-draw" d="M52 192H268" pathLength="1"/><path class="il-paper il-draw" d="M60 132L100 100L140 132V192H60Z" pathLength="1"/><rect class="il-paper il-draw" x="152" y="84" width="60" height="108" rx="4" pathLength="1"/><path class="il-paper il-draw" d="M224 156L246 138L268 156V192H224Z" pathLength="1"/>
<g class="il-fade"><rect class="il-ink" x="72" y="140" width="16" height="16" rx="2"/><rect class="il-ink" x="112" y="140" width="16" height="16" rx="2"/><path class="il-stroke" d="M92 192V176a4 4 0 0 1 4-4h8a4 4 0 0 1 4 4V192"/><rect class="il-ink" x="164" y="100" width="14" height="12" rx="2"/><rect class="il-ink" x="186" y="100" width="14" height="12" rx="2"/><rect class="il-ink" x="164" y="124" width="14" height="12" rx="2"/><rect class="il-paper" x="186" y="124" width="14" height="12" rx="2"/><rect class="il-ink" x="164" y="148" width="14" height="12" rx="2"/><rect class="il-ink" x="186" y="148" width="14" height="12" rx="2"/><path class="il-stroke" d="M176 192V180a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4V192"/><rect class="il-paper" x="238" y="162" width="16" height="14" rx="2"/></g>
<g class="il-pop il-d2"><circle class="il-green" cx="212" cy="84" r="14"/><path class="il-stroke il-stroke-paper" d="M206.12 84.35L210.32 88.55L218.16 79.87"/></g>
</svg>
