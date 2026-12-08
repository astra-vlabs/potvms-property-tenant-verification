<?php
/**
 * Illustration "step-issue-certificate" (320x240): step 3: the certificate is issued: QR block and gold seal are added.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('step-issue-certificate', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><rect class="il-shade" x="108" y="60" width="96" height="128" rx="8"/>
<g class="il-shift"><rect class="il-paper" x="100" y="52" width="96" height="128" rx="8"/><path class="il-text-ink" d="M116 76h40"/><path class="il-text" d="M116 92h64"/><path class="il-text" d="M116 104h48"/><path class="il-text" d="M116 116h56"/><path class="il-ink" d="M116 136h12v12h-12zM118 138v8h8v-8zM120 140h4v4h-4zM132 136h12v12h-12zM134 138v8h8v-8zM136 140h4v4h-4zM116 152h12v12h-12zM118 154v8h8v-8zM120 156h4v4h-4zM128 136h4v4h-4zM128 144h4v4h-4zM116 148h4v4h-4zM124 148h4v4h-4zM128 148h4v4h-4zM136 148h4v4h-4zM132 152h4v4h-4zM140 152h4v4h-4zM128 156h4v4h-4zM136 156h4v4h-4zM140 156h4v4h-4zM132 160h4v4h-4zM140 160h4v4h-4zM128 160h4v4h-4zM120 148h4v4h-4z"/>
<g class="il-pop il-d2"><path class="il-stroke il-gold" d="M196 71.4Q199.99 69.12 202.3 73.09Q206.89 73.11 206.91 77.7Q210.88 80.01 208.6 84Q210.88 87.99 206.91 90.3Q206.89 94.89 202.3 94.91Q199.99 98.88 196 96.6Q192.01 98.88 189.7 94.91Q185.11 94.89 185.09 90.3Q181.12 87.99 183.4 84Q181.12 80.01 185.09 77.7Q185.11 73.11 189.7 73.09Q192.01 69.12 196 71.4Z"/><path class="il-stroke il-stroke-ink" d="M190.71 84.25L194.49 88.03L201.54 80.22"/></g></g><path class="il-stroke il-draw il-d3" d="M207 64.95L212 56.29M216.67 76.48L226.07 73.06M216.67 91.52L226.07 94.94" pathLength="1"/>
</svg>
