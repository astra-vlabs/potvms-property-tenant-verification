<?php
/**
 * Illustration "role-tenant" (320x240): tenant: a person and the residence certificate they hold.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('role-tenant', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><circle class="il-paper" cx="104" cy="96" r="20"/><path class="il-paper" d="M60 208V168a40 40 0 0 1 40 -40h8a40 40 0 0 1 40 40V208"/><rect class="il-shade" x="160" y="68" width="96" height="128" rx="8"/>
<g class="il-shift"><rect class="il-paper" x="152" y="60" width="96" height="128" rx="8"/><path class="il-text-ink" d="M168 84h40"/><path class="il-text" d="M168 100h64"/><path class="il-text" d="M168 112h48"/><path class="il-text" d="M168 124h56"/><path class="il-ink" d="M168 144h12v12h-12zM170 146v8h8v-8zM172 148h4v4h-4zM184 144h12v12h-12zM186 146v8h8v-8zM188 148h4v4h-4zM168 160h12v12h-12zM170 162v8h8v-8zM172 164h4v4h-4zM180 144h4v4h-4zM180 152h4v4h-4zM168 156h4v4h-4zM176 156h4v4h-4zM180 156h4v4h-4zM188 156h4v4h-4zM184 160h4v4h-4zM192 160h4v4h-4zM180 164h4v4h-4zM188 164h4v4h-4zM192 164h4v4h-4zM184 168h4v4h-4zM192 168h4v4h-4zM180 168h4v4h-4zM172 156h4v4h-4z"/>
<g class="il-pop"><path class="il-stroke il-gold" d="M248 79.4Q251.99 77.12 254.3 81.09Q258.89 81.11 258.91 85.7Q262.88 88.01 260.6 92Q262.88 95.99 258.91 98.3Q258.89 102.89 254.3 102.91Q251.99 106.88 248 104.6Q244.01 106.88 241.7 102.91Q237.11 102.89 237.09 98.3Q233.12 95.99 235.4 92Q233.12 88.01 237.09 85.7Q237.11 81.11 241.7 81.09Q244.01 77.12 248 79.4Z"/><path class="il-stroke il-stroke-ink" d="M242.71 92.25L246.49 96.03L253.54 88.22"/></g></g>
</svg>
