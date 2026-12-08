<?php
/**
 * Illustration "empty-chart" (240x180): no data yet: an empty chart waiting for figures.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('empty-chart', ['title' => …]).
 *
 * @var string|null $title    accessible name; null or '' = decorative
 * @var string      $class    extra classes for the <svg>
 * @var bool        $animate  false = no reveal or float motion
 */
$title = isset($title) && $title !== '' ? (string) $title : null;
$classes = trim('il il-small ' . ($class ?? '') . (($animate ?? true) ? '' : ' il-static'));
?>
<svg class="<?= e($classes) ?>" viewBox="0 0 240 180" xmlns="http://www.w3.org/2000/svg" <?= $title !== null ? 'role="img" aria-label="' . e($title) . '"' : 'aria-hidden="true" focusable="false"' ?>>
<?php if ($title !== null): ?><title><?= e($title) ?></title><?php endif; ?>
<rect class="il-canvas" x="32" y="64" width="176" height="88" rx="8"/><path class="il-grid" d="M56 64V152M80 64V152M104 64V152M128 64V152M152 64V152M176 64V152M32 88H208M32 112H208M32 136H208"/><path class="il-shade" d="M76 144V112a4 4 0 0 1 4-4h8a4 4 0 0 1 4 4V144ZM100 144V96a4 4 0 0 1 4-4h8a4 4 0 0 1 4 4V144ZM124 144V120a4 4 0 0 1 4-4h8a4 4 0 0 1 4 4V144ZM148 144V84a4 4 0 0 1 4-4h8a4 4 0 0 1 4 4V144Z"/><path class="il-stroke" d="M60 56V144H188"/>
<g class="il-pop il-d2"><circle class="il-stroke il-gold" cx="60" cy="144" r="6"/></g>
</svg>
