<?php
/**
 * Illustration "identity-check" (320x240): identity check: an identity card under review, confirmed.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('identity-check', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><rect class="il-shade" x="64" y="76" width="160" height="104" rx="8"/>
<g><rect class="il-paper" x="56" y="68" width="160" height="104" rx="8"/><rect class="il-shade" x="72" y="84" width="48" height="60" rx="4"/><circle class="il-stroke" cx="96" cy="104" r="8"/><path class="il-stroke" d="M82 144V136a14 12 0 0 1 28 0V144"/><path class="il-text-ink" d="M136 92h48"/><path class="il-text" d="M136 108h64"/><path class="il-text" d="M136 120h48"/><path class="il-text" d="M136 132h56"/><path class="il-text" d="M72 158h128"/></g>
<g class="il-shift"><path class="il-ink" d="M226.14 177.21L244.53 195.6A5 5 0 0 0 251.6 188.53L233.21 170.14Z"/><circle class="il-stroke il-white" cx="212" cy="156" r="24"/>
<g class="il-pop il-d2"><circle class="il-green" cx="212" cy="156" r="16"/><path class="il-stroke il-stroke-paper" d="M205.28 156.32L210.08 161.12L219.04 151.2"/></g></g>
</svg>
