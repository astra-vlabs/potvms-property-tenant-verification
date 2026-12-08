<?php
/**
 * Illustration "result-verified" (320x240): the result: the certificate is verified in seconds.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('result-verified', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><rect class="il-paper" x="76" y="52" width="96" height="128" rx="8"/><path class="il-text-ink" d="M92 76h40"/><path class="il-text" d="M92 92h64"/><path class="il-text" d="M92 104h48"/><path class="il-text" d="M92 116h56"/><path class="il-ink" d="M92 136h12v12h-12zM94 138v8h8v-8zM96 140h4v4h-4zM108 136h12v12h-12zM110 138v8h8v-8zM112 140h4v4h-4zM92 152h12v12h-12zM94 154v8h8v-8zM96 156h4v4h-4zM104 136h4v4h-4zM104 144h4v4h-4zM92 148h4v4h-4zM100 148h4v4h-4zM104 148h4v4h-4zM112 148h4v4h-4zM108 152h4v4h-4zM116 152h4v4h-4zM104 156h4v4h-4zM112 156h4v4h-4zM116 156h4v4h-4zM108 160h4v4h-4zM116 160h4v4h-4zM104 160h4v4h-4zM96 148h4v4h-4z"/>
<g class="il-pop"><path class="il-stroke il-gold" d="M172 71.4Q175.99 69.12 178.3 73.09Q182.89 73.11 182.91 77.7Q186.88 80.01 184.6 84Q186.88 87.99 182.91 90.3Q182.89 94.89 178.3 94.91Q175.99 98.88 172 96.6Q168.01 98.88 165.7 94.91Q161.11 94.89 161.09 90.3Q157.12 87.99 159.4 84Q157.12 80.01 161.09 77.7Q161.11 73.11 165.7 73.09Q168.01 69.12 172 71.4Z"/><path class="il-stroke il-stroke-ink" d="M166.71 84.25L170.49 88.03L177.54 80.22"/></g>
<g class="il-pop il-d1"><circle class="il-green" cx="204" cy="168" r="28"/><path class="il-stroke il-stroke-paper" d="M192.24 168.56L200.64 176.96L216.32 159.6"/></g><path class="il-stroke il-draw il-d3" d="M204 130L204 120M228.43 138.89L234.85 131.23M241.42 161.4L251.27 159.66" pathLength="1"/>
</svg>
