<?php
/**
 * Illustration "error-404" (240x180): page not found: the route ends and the pin has nowhere to land.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('error-404', ['title' => …]).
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
<rect class="il-canvas" x="32" y="64" width="176" height="88" rx="8"/><path class="il-grid" d="M56 64V152M80 64V152M104 64V152M128 64V152M152 64V152M176 64V152M32 88H208M32 112H208M32 136H208"/><path class="il-paper" d="M40 112L54 100L68 112V132H40Z"/><circle class="il-ink" cx="80" cy="124" r="2"/><circle class="il-ink" cx="92" cy="127" r="2"/><circle class="il-ink" cx="104" cy="129" r="2"/><circle class="il-ink" cx="116" cy="130" r="2"/><circle class="il-ink" cx="128" cy="130" r="2"/><path class="il-stroke" d="M146 124l12 12M158 124l-12 12"/>
<g class="il-float"><path class="il-stroke il-gold" d="M152 104C148 88.6 136 68.8 136 60A16 16 0 0 1 168 60C168 68.8 156 88.6 152 104Z"/><circle class="il-paper" cx="152" cy="60" r="6.08"/></g>
</svg>
