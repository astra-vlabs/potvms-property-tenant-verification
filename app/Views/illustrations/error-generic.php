<?php
/**
 * Illustration "error-generic" (240x180): something went wrong: the link between landlord and tenant is broken.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('error-generic', ['title' => …]).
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
<rect class="il-canvas" x="32" y="64" width="176" height="88" rx="8"/><path class="il-grid" d="M56 64V152M80 64V152M104 64V152M128 64V152M152 64V152M176 64V152M32 88H208M32 112H208M32 136H208"/><path class="il-stroke" d="M92 108H104M136 108H148"/><circle class="il-paper" cx="72" cy="108" r="20"/><path class="il-stroke" d="M63 111L72 103L81 111V118H63Z"/><circle class="il-paper" cx="168" cy="108" r="20"/><circle class="il-stroke" cx="168" cy="102" r="4"/><path class="il-stroke" d="M161 117a7 6 0 0 1 14 0"/>
<g class="il-pop il-d1"><circle class="il-red" cx="120" cy="108" r="12"/><path class="il-stroke il-stroke-paper" d="M120 102.6v6"/><circle class="il-fill-paper" cx="120" cy="113.4" r="1.75"/></g>
</svg>
