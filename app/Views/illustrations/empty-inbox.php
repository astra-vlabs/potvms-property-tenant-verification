<?php
/**
 * Illustration "empty-inbox" (240x180): empty inbox: the tray is clear.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('empty-inbox', ['title' => …]).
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
<rect class="il-canvas" x="32" y="64" width="176" height="88" rx="8"/><path class="il-grid" d="M56 64V152M80 64V152M104 64V152M128 64V152M152 64V152M176 64V152M32 88H208M32 112H208M32 136H208"/><path class="il-paper" d="M64 104L80 64H160L176 104V136a8 8 0 0 1-8 8H72a8 8 0 0 1-8-8Z"/><path class="il-stroke" d="M64 104H96L104 116H136L144 104H176"/>
<g class="il-pop il-d2"><circle class="il-stroke il-gold" cx="176" cy="64" r="10"/></g>
</svg>
