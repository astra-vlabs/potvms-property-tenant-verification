<?php
/**
 * Illustration "household" (320x240): a home standing on its ground line with the people who live
 * in it (two adults, a child and a dependant) and the household's member list above, checked.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('household', ['title' => …]).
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
<rect class="il-canvas" x="24" y="72" width="272" height="136" rx="8"/><path class="il-grid" d="M48 72V208M72 72V208M96 72V208M120 72V208M144 72V208M168 72V208M192 72V208M216 72V208M240 72V208M264 72V208M24 96H296M24 120H296M24 144H296M24 168H296"/>
<rect class="il-shade" x="132" y="124" width="72" height="64" rx="4"/>
<rect class="il-paper" x="124" y="116" width="72" height="68" rx="4"/><path class="il-stroke" d="M116 122L160 84L204 122"/><rect class="il-gold" x="150" y="152" width="20" height="32" rx="2"/><rect class="il-shade" x="134" y="128" width="16" height="12" rx="2"/><rect class="il-shade" x="170" y="128" width="16" height="12" rx="2"/>
<circle class="il-paper" cx="64" cy="132" r="12"/><path class="il-paper" d="M44 184v-12a20 20 0 0 1 20 -20a20 20 0 0 1 20 20v12"/>
<circle class="il-paper" cx="104" cy="150" r="8"/><path class="il-paper" d="M92 184v-8a12 12 0 0 1 12 -12a12 12 0 0 1 12 12v8"/>
<circle class="il-paper" cx="232" cy="132" r="12"/><path class="il-paper" d="M212 184v-12a20 20 0 0 1 20 -20a20 20 0 0 1 20 20v12"/>
<circle class="il-paper" cx="272" cy="144" r="10"/><path class="il-paper" d="M256 184v-10a16 16 0 0 1 16 -16a16 16 0 0 1 16 16v10"/>
<path class="il-stroke il-draw" d="M32 184H288" pathLength="1"/>
<g class="il-shift"><rect class="il-paper" x="40" y="36" width="72" height="56" rx="4"/><path class="il-text-ink" d="M52 50h32"/><path class="il-text" d="M52 62h48"/><path class="il-text" d="M52 72h40"/><path class="il-text" d="M52 82h44"/></g>
<g class="il-pop il-d3"><circle class="il-green" cx="204" cy="96" r="10"/><path class="il-stroke il-stroke-paper" d="M199.8 96.2L202.8 99.2L208.4 93"/></g>
</svg>
