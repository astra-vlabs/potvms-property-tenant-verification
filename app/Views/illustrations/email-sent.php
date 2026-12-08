<?php
/**
 * Illustration "email-sent" (320x240): email sent: a letter on its way, confirmed.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('email-sent', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><path class="il-stroke il-draw" d="M52 112h36M64 132h28M48 152h40" pathLength="1"/>
<g class="il-shift-x">
<g transform="rotate(-6 172 128)"><rect class="il-paper" x="108" y="84" width="128" height="88" rx="4"/><path class="il-stroke" d="M112 88L172 132.4L232 88"/></g></g>
<g class="il-pop il-d2"><circle class="il-green" cx="236" cy="88" r="18"/><path class="il-stroke il-stroke-paper" d="M228.44 88.36L233.84 93.76L243.92 82.6"/></g>
</svg>
