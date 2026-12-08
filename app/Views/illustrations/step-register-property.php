<?php
/**
 * Illustration "step-register-property" (320x240): step 1: a landlord registers the property; a map pin fixes its address.
 * The house stands on the four-colour brand stripe, as in hero-verify.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('step-register-property', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><path class="il-stroke il-draw" d="M56 192H68M204 192H264" pathLength="1"/><rect class="il-paper il-draw" x="156" y="68" width="12" height="52" rx="2" pathLength="1"/><path class="il-paper il-draw" d="M76 112L136 60L196 112V192H76Z" pathLength="1"/>
<g class="il-fade il-flag"><rect class="il-green" x="68" y="192" width="34" height="4"/><rect class="il-gold" x="102" y="192" width="34" height="4"/><rect class="il-red" x="136" y="192" width="34" height="4"/><rect class="il-ink" x="170" y="192" width="34" height="4"/></g>
<g class="il-fade"><path class="il-stroke" d="M124 192V156a4 4 0 0 1 4 -4H144a4 4 0 0 1 4 4V192"/><rect class="il-stroke" x="92" y="124" width="20" height="20" rx="2"/><path class="il-stroke" d="M102 124v20M92 134h20"/><rect class="il-stroke" x="160" y="124" width="20" height="20" rx="2"/><path class="il-stroke" d="M170 124v20M160 134h20"/></g>
<g class="il-pop">
<g class="il-float"><path class="il-stroke il-gold" d="M228 120C224 104.6 212 84.8 212 76A16 16 0 0 1 244 76C244 84.8 232 104.6 228 120Z"/><circle class="il-paper" cx="228" cy="76" r="6.08"/></g></g>
</svg>
