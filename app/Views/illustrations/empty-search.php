<?php
/**
 * Illustration "empty-search" (240x180): no results: the magnifier finds nothing.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('empty-search', ['title' => …]).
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
<rect class="il-canvas" x="32" y="64" width="176" height="88" rx="8"/><path class="il-grid" d="M56 64V152M80 64V152M104 64V152M128 64V152M152 64V152M176 64V152M32 88H208M32 112H208M32 136H208"/><rect class="il-shade" x="56" y="100" width="56" height="8" rx="4"/><rect class="il-shade" x="56" y="116" width="40" height="8" rx="4"/><rect class="il-shade" x="56" y="132" width="48" height="8" rx="4"/>
<g class="il-shift"><path class="il-ink" d="M163.8 118.87L187.84 142.91A5 5 0 0 0 194.91 135.84L170.87 111.8Z"/><circle class="il-stroke il-white" cx="144" cy="92" r="32"/><circle class="il-stroke il-gold" cx="144" cy="92" r="5"/></g>
</svg>
