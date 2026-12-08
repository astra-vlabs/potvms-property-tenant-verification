<?php
/**
 * Illustration "step-invite-tenant" (320x240): step 2: landlord and tenant are linked; the tenant confirms the tenancy and the record takes their names.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('step-invite-tenant', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><path class="il-stroke il-draw" d="M96 128H224" pathLength="1"/><circle class="il-paper" cx="72" cy="128" r="24"/><path class="il-stroke" d="M62 131L72 122L82 131V139H62Z"/><circle class="il-paper" cx="248" cy="128" r="24"/><circle class="il-stroke" cx="248" cy="121" r="5"/><path class="il-stroke" d="M239 139a9 7 0 0 1 18 0"/>
<g class="il-shift"><rect class="il-paper" x="112" y="64" width="96" height="128" rx="8"/><path class="il-text-ink" d="M128 88h40"/><path class="il-text" d="M128 104h64"/><path class="il-text" d="M128 116h48"/><path class="il-text" d="M128 128h56"/><rect class="il-shade" x="128" y="148" width="28" height="28" rx="2"/></g>
<g class="il-pop il-d3"><circle class="il-green" cx="266" cy="108" r="10"/><path class="il-stroke il-stroke-paper" d="M261.8 108.2L264.8 111.2L270.4 105"/></g>
</svg>
