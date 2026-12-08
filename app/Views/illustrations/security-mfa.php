<?php
/**
 * Illustration "security-mfa" (320x240): two-step sign-in: a phone showing a one-time code, guarded by a shield.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('security-mfa', ['title' => …]).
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
<g><rect class="il-ink" x="92" y="44" width="96" height="164" rx="16"/><rect class="il-white" x="98" y="50" width="84" height="152" rx="10"/><rect class="il-ink" x="128" y="56" width="24" height="6" rx="3"/><path class="il-text-ink" d="M116 84h32"/><rect class="il-stroke" x="107" y="100" width="18" height="20" rx="4"/><circle class="il-ink" cx="116" cy="110" r="3"/><rect class="il-stroke" x="129" y="100" width="18" height="20" rx="4"/><circle class="il-ink" cx="138" cy="110" r="3"/><rect class="il-stroke" x="151" y="100" width="18" height="20" rx="4"/><circle class="il-ink" cx="160" cy="110" r="3"/><rect class="il-stroke" x="107" y="126" width="18" height="20" rx="4"/><circle class="il-ink" cx="116" cy="136" r="3"/><rect class="il-stroke" x="129" y="126" width="18" height="20" rx="4"/><rect class="il-stroke" x="151" y="126" width="18" height="20" rx="4"/><rect class="il-ink" x="108" y="164" width="62" height="16" rx="8"/></g>
<g class="il-pop il-d2"><path class="il-green" d="M212 112L240 122.88V143.28C240 162.32 226 173.2 212 180C198 173.2 184 162.32 184 143.28V122.88Z"/><path class="il-stroke il-stroke-paper" d="M202.12 143.75L209.18 150.81L222.35 136.22"/></g>
</svg>
