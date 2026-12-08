<?php
/**
 * Illustration "error-403" (240x180): access denied: a locked door.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('error-403', ['title' => …]).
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
<rect class="il-canvas" x="32" y="64" width="176" height="88" rx="8"/><path class="il-grid" d="M56 64V152M80 64V152M104 64V152M128 64V152M152 64V152M176 64V152M32 88H208M32 112H208M32 136H208"/><rect class="il-paper" x="84" y="36" width="72" height="116" rx="4"/><rect class="il-stroke" x="96" y="48" width="48" height="104" rx="2"/><path class="il-stroke" d="M72 152H168"/>
<g class="il-shift"><path class="il-paper" d="M106.4 100V86.48A13.6 13.6 0 0 1 133.6 86.48V100H125.6V86.48A5.6 5.6 0 0 0 114.4 86.48V100Z"/><rect class="il-stroke il-red" x="100" y="96" width="40" height="36" rx="8"/><circle class="il-fill-paper" cx="120" cy="111.12" r="3.6"/><rect class="il-fill-paper" x="118.2" y="111.12" width="3.6" height="10.8" rx="1.8"/></g>
</svg>
