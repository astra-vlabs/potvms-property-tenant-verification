<?php
/**
 * Illustration "certificate-valid" (320x240): a valid certificate, checked.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('certificate-valid', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><rect class="il-shade" x="120" y="60" width="96" height="128" rx="8"/>
<g class="il-shift"><rect class="il-paper" x="112" y="52" width="96" height="128" rx="8"/><path class="il-text-ink" d="M128 76h40"/><path class="il-text" d="M128 92h64"/><path class="il-text" d="M128 104h48"/><path class="il-text" d="M128 116h56"/><path class="il-ink" d="M128 136h12v12h-12zM130 138v8h8v-8zM132 140h4v4h-4zM144 136h12v12h-12zM146 138v8h8v-8zM148 140h4v4h-4zM128 152h12v12h-12zM130 154v8h8v-8zM132 156h4v4h-4zM140 136h4v4h-4zM140 144h4v4h-4zM128 148h4v4h-4zM136 148h4v4h-4zM140 148h4v4h-4zM148 148h4v4h-4zM144 152h4v4h-4zM152 152h4v4h-4zM140 156h4v4h-4zM148 156h4v4h-4zM152 156h4v4h-4zM144 160h4v4h-4zM152 160h4v4h-4zM140 160h4v4h-4zM132 148h4v4h-4z"/>
<g class="il-pop"><path class="il-stroke il-gold" d="M208 71.4Q211.99 69.12 214.3 73.09Q218.89 73.11 218.91 77.7Q222.88 80.01 220.6 84Q222.88 87.99 218.91 90.3Q218.89 94.89 214.3 94.91Q211.99 98.88 208 96.6Q204.01 98.88 201.7 94.91Q197.11 94.89 197.09 90.3Q193.12 87.99 195.4 84Q193.12 80.01 197.09 77.7Q197.11 73.11 201.7 73.09Q204.01 69.12 208 71.4Z"/><path class="il-stroke il-stroke-ink" d="M202.71 84.25L206.49 88.03L213.54 80.22"/></g></g>
<g class="il-pop il-d2"><circle class="il-green" cx="204" cy="172" r="20"/><path class="il-stroke il-stroke-paper" d="M195.6 172.4L201.6 178.4L212.8 166"/></g>
</svg>
