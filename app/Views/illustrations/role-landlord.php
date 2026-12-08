<?php
/**
 * Illustration "role-landlord" (320x240): landlord: a property and its key.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('role-landlord', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><path class="il-stroke il-draw" d="M56 192H264" pathLength="1"/><rect class="il-paper il-draw" x="144" y="72" width="12" height="52" rx="2" pathLength="1"/><path class="il-paper il-draw" d="M64 116L124 64L184 116V192H64Z" pathLength="1"/>
<g class="il-fade"><path class="il-stroke" d="M112 192V156a4 4 0 0 1 4 -4H132a4 4 0 0 1 4 4V192"/><rect class="il-stroke" x="80" y="124" width="20" height="20" rx="2"/><path class="il-stroke" d="M90 124v20M80 134h20"/><rect class="il-stroke" x="148" y="124" width="20" height="20" rx="2"/><path class="il-stroke" d="M158 124v20M148 134h20"/></g>
<g class="il-shift">
<g transform="rotate(-28 208 156)"><rect class="il-paper" x="252" y="156" width="6" height="12" rx="2"/><rect class="il-paper" x="240" y="156" width="6" height="10" rx="2"/><rect class="il-paper" x="216" y="152" width="48" height="8" rx="4"/><circle class="il-stroke il-gold" cx="208" cy="156" r="14"/><circle class="il-paper" cx="208" cy="156" r="5"/></g></g>
</svg>
