<?php
/**
 * Illustration "problem-affidavit" (320x240): the problem: paper affidavits, stamped and signed, easy to copy and impossible to check.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('problem-affidavit', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/>
<g transform="rotate(8 188 120)"><path class="il-paper" d="M144 56H216L236 76V180a4 4 0 0 1 -4 4H144a4 4 0 0 1 -4 -4V60a4 4 0 0 1 4 -4Z"/><path class="il-stroke" d="M216 56V72a4 4 0 0 0 4 4H236"/></g>
<g class="il-shift">
<g transform="rotate(-6 140 116)"><path class="il-paper" d="M96 52H168L188 72V176a4 4 0 0 1 -4 4H96a4 4 0 0 1 -4 -4V56a4 4 0 0 1 4 -4Z"/><path class="il-stroke" d="M168 52V68a4 4 0 0 0 4 4H188"/><path class="il-text-ink" d="M108 76h40"/><path class="il-text" d="M108 92h64"/><path class="il-text" d="M108 104h48"/><path class="il-text" d="M108 116h56"/><path class="il-stroke il-draw" d="M106 160c4-4 7-12 5-15s-6 3-3 11 7 5 9 1 2-6 4-4 1 5 4 5 5-3 8-3 5 2 7 2" pathLength="1"/><circle class="il-stroke il-stroke-red" cx="162" cy="150" r="14"/><circle class="il-stroke il-stroke-red" cx="162" cy="150" r="9"/></g></g>
<g class="il-pop"><circle class="il-ink" cx="224" cy="60" r="16"/><path class="il-stroke il-stroke-knock" d="M219 54A5 5 0 1 1 227.2 57.6Q224 59.2 224 61.5"/><circle class="il-white" cx="224" cy="66" r="1.75"/></g>
</svg>
