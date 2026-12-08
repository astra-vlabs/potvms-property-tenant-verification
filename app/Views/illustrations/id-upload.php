<?php
/**
 * Illustration "id-upload" (320x240): an identity copy uploaded and waiting for its check: an ID card over an upload tray, a gold clock.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('id-upload', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><rect class="il-shade" x="80" y="172" width="176" height="32" rx="8"/><path class="il-paper" d="M72 164H248V188a8 8 0 0 1-8 8H80a8 8 0 0 1-8-8Z"/><path class="il-stroke" d="M100 164V172a4 4 0 0 0 4 4H212a4 4 0 0 0 4-4V164"/>
<g class="il-float"><rect class="il-shade" x="104" y="64" width="120" height="80" rx="8"/><rect class="il-paper" x="96" y="56" width="120" height="80" rx="8"/><rect class="il-shade" x="108" y="68" width="32" height="40" rx="4"/><circle class="il-stroke" cx="124" cy="83" r="6"/><path class="il-stroke" d="M113 108V104a11 9 0 0 1 22 0V108"/><path class="il-text-ink" d="M152 72h40"/><path class="il-text" d="M152 88h48"/><path class="il-text" d="M152 100h32"/><path class="il-text" d="M108 122h96"/></g>
<path class="il-stroke il-draw" d="M156 158V144M148 151L156 143L164 151" pathLength="1"/>
<g class="il-pop il-d2"><circle class="il-stroke il-gold" cx="214" cy="58" r="18"/><path class="il-stroke il-stroke-ink" d="M214 48V58L221 63"/></g>
</svg>
