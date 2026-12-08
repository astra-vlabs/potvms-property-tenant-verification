<?php
/**
 * Illustration "hero-verify" (640x480): the landing hero: a home standing on the four-colour brand stripe (the
 * logo's house-on-stripe, the one sanctioned stripe on the hero surface), its floating digital certificate
 * (QR block, gold seal) and a phone, drawn in the same 2px line, that has just verified it, on a grid ground.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('hero-verify', ['title' => …]).
 *
 * @var string|null $title    accessible name; null or '' = decorative
 * @var string      $class    extra classes for the <svg>
 * @var bool        $animate  false = no reveal or float motion
 */
$title = isset($title) && $title !== '' ? (string) $title : null;
$classes = trim('il il-hero ' . ($class ?? '') . (($animate ?? true) ? '' : ' il-static'));
?>
<svg class="<?= e($classes) ?>" viewBox="0 0 640 480" xmlns="http://www.w3.org/2000/svg" <?= $title !== null ? 'role="img" aria-label="' . e($title) . '"' : 'aria-hidden="true" focusable="false"' ?>>
<?php if ($title !== null): ?><title><?= e($title) ?></title><?php endif; ?>
<rect class="il-canvas" x="48" y="112" width="544" height="304" rx="8"/><path class="il-grid" d="M80 112V416M112 112V416M144 112V416M176 112V416M208 112V416M240 112V416M272 112V416M304 112V416M336 112V416M368 112V416M400 112V416M432 112V416M464 112V416M496 112V416M528 112V416M560 112V416M48 144H592M48 176H592M48 208H592M48 240H592M48 272H592M48 304H592M48 336H592M48 368H592"/><path class="il-stroke il-draw" d="M56 384H72M344 384H584" pathLength="1"/><rect class="il-paper il-draw" x="256" y="72" width="24" height="112" rx="2" pathLength="1"/><path class="il-paper il-draw" d="M80 168L208 56L336 168V384H80Z" pathLength="1"/>
<g class="il-fade il-flag"><rect class="il-green" x="72" y="384" width="68" height="8"/><rect class="il-gold" x="140" y="384" width="68" height="8"/><rect class="il-red" x="208" y="384" width="68" height="8"/><rect class="il-ink" x="276" y="384" width="68" height="8"/></g>
<g class="il-fade"><path class="il-stroke" d="M224 384V300a4 4 0 0 1 4 -4H268a4 4 0 0 1 4 4V384"/><rect class="il-stroke" x="112" y="216" width="48" height="48" rx="2"/><path class="il-stroke" d="M136 216v48M112 240h48"/><circle class="il-stroke" cx="208" cy="128" r="12"/></g>
<g class="il-pop il-d1">
<g class="il-float-alt"><rect class="il-paper" x="32" y="288" width="152" height="48" rx="24"/><circle class="il-stroke il-gold" cx="60" cy="312" r="12"/><path class="il-stroke il-stroke-ink" d="M54 314l6-6 6 6v4H54Z"/><path class="il-text-ink" d="M84 304h56"/><path class="il-text" d="M84 320h76"/></g></g><rect class="il-shade" x="320" y="112" width="168" height="224" rx="8"/>
<g class="il-float"><rect class="il-paper" x="304" y="96" width="168" height="224" rx="8"/><path class="il-text-ink il-text-lg" d="M332 138h70"/><path class="il-text il-text-lg" d="M332 166h112"/><path class="il-text il-text-lg" d="M332 187h84"/><path class="il-text il-text-lg" d="M332 208h98"/><path class="il-ink" d="M332 243h21v21h-21zM335.5 246.5v14h14v-14zM339 250h7v7h-7zM360 243h21v21h-21zM363.5 246.5v14h14v-14zM367 250h7v7h-7zM332 271h21v21h-21zM335.5 274.5v14h14v-14zM339 278h7v7h-7zM353 243h7v7h-7zM353 257h7v7h-7zM332 264h7v7h-7zM346 264h7v7h-7zM353 264h7v7h-7zM367 264h7v7h-7zM360 271h7v7h-7zM374 271h7v7h-7zM353 278h7v7h-7zM367 278h7v7h-7zM374 278h7v7h-7zM360 285h7v7h-7zM374 285h7v7h-7zM353 285h7v7h-7zM339 264h7v7h-7z"/>
<g class="il-pop il-d2"><path class="il-stroke il-gold" d="M472 124.44Q480.73 119.46 485.79 128.12Q495.82 128.18 495.88 138.22Q504.54 143.28 499.56 152Q504.54 160.72 495.88 165.79Q495.82 175.82 485.79 175.88Q480.73 184.54 472 179.56Q463.27 184.54 458.23 175.88Q448.18 175.82 448.12 165.79Q439.46 160.72 444.44 152Q439.46 143.28 448.12 138.22Q448.18 128.18 458.23 128.12Q463.27 119.46 472 124.44Z"/><path class="il-stroke il-stroke-ink" d="M460.43 152.55L468.69 160.82L484.12 143.74"/></g><path class="il-stroke il-stroke-green" d="M324 247V235H336M377 235H389V247M389 288V300H377M336 300H324V288"/></g>
<g><rect class="il-paper" x="452" y="220" width="120" height="224" rx="18"/><rect class="il-ink" x="500" y="232" width="24" height="6" rx="3"/>
<g class="il-pop il-d3"><circle class="il-green" cx="512" cy="296" r="28"/><path class="il-stroke il-stroke-paper" d="M500.24 296.56L508.64 304.96L524.32 287.6"/></g><path class="il-text-ink" d="M484 348h56"/><path class="il-text" d="M476 364h72"/><rect class="il-ink" x="472" y="392" width="80" height="24" rx="12"/></g>
</svg>
