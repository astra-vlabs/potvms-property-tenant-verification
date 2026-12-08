<?php
/**
 * Illustration "feature-notice" (320x240): notices: the tenant is told when their record was accessed.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('feature-notice', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><rect class="il-paper" x="92" y="116" width="128" height="80" rx="4"/>
<g class="il-shift"><rect class="il-paper" x="108" y="64" width="96" height="96" rx="4"/><path class="il-text-ink" d="M124 88h40"/><path class="il-text" d="M124 104h64"/><path class="il-text" d="M124 116h48"/></g><path class="il-paper" d="M92 120L156 160L220 120V192a4 4 0 0 1-4 4H96a4 4 0 0 1-4-4Z"/>
<g class="il-pop il-d2"><circle class="il-red" cx="220" cy="112" r="10"/></g>
</svg>
