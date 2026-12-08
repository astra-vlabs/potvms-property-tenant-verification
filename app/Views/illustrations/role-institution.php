<?php
/**
 * Illustration "role-institution" (320x240): institution: a bank, employer or school that checks a certificate.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('role-institution', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><path class="il-stroke il-draw" d="M56 192H264" pathLength="1"/><path class="il-paper" d="M52 91.04L112 64L172 91.04Z"/><rect class="il-paper" x="56" y="91.04" width="112" height="8"/><rect class="il-paper" x="71.2" y="99.04" width="12" height="76.96"/><rect class="il-paper" x="94.4" y="99.04" width="12" height="76.96"/><rect class="il-paper" x="117.6" y="99.04" width="12" height="76.96"/><rect class="il-paper" x="140.8" y="99.04" width="12" height="76.96"/><rect class="il-paper" x="56" y="176" width="112" height="8"/><rect class="il-paper" x="48" y="184" width="128" height="8"/><rect class="il-shade" x="192" y="84" width="72" height="96" rx="8"/>
<g class="il-shift"><rect class="il-paper" x="184" y="76" width="72" height="96" rx="8"/><path class="il-text-ink" d="M196 94h30"/><path class="il-text" d="M196 106h48"/><path class="il-text" d="M196 115h36"/><path class="il-text" d="M196 124h42"/><path class="il-ink" d="M196 139h9v9h-9zM197.5 140.5v6h6v-6zM199 142h3v3h-3zM208 139h9v9h-9zM209.5 140.5v6h6v-6zM211 142h3v3h-3zM196 151h9v9h-9zM197.5 152.5v6h6v-6zM199 154h3v3h-3zM205 139h3v3h-3zM205 145h3v3h-3zM196 148h3v3h-3zM202 148h3v3h-3zM205 148h3v3h-3zM211 148h3v3h-3zM208 151h3v3h-3zM214 151h3v3h-3zM205 154h3v3h-3zM211 154h3v3h-3zM214 154h3v3h-3zM208 157h3v3h-3zM214 157h3v3h-3zM205 157h3v3h-3zM199 148h3v3h-3z"/>
<g class="il-pop il-d2"><circle class="il-green" cx="256" cy="168" r="16"/><path class="il-stroke il-stroke-paper" d="M249.28 168.32L254.08 173.12L263.04 163.2"/></g></g>
</svg>
