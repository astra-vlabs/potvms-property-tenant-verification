<?php
/**
 * Illustration "solution-certificate" (320x240): the solution: the paper affidavit becomes a crisp digital certificate with a QR block and a gold seal.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('solution-certificate', ['title' => …]).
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
<g transform="rotate(-6 112 132)"><path class="il-shade" d="M68 68H140L160 88V192a4 4 0 0 1 -4 4H68a4 4 0 0 1 -4 -4V72a4 4 0 0 1 4 -4Z"/></g><rect class="il-shade" x="132" y="60" width="96" height="128" rx="8"/>
<g class="il-shift"><rect class="il-paper" x="124" y="52" width="96" height="128" rx="8"/><path class="il-text-ink" d="M140 76h40"/><path class="il-text" d="M140 92h64"/><path class="il-text" d="M140 104h48"/><path class="il-text" d="M140 116h56"/><path class="il-ink" d="M140 136h12v12h-12zM142 138v8h8v-8zM144 140h4v4h-4zM156 136h12v12h-12zM158 138v8h8v-8zM160 140h4v4h-4zM140 152h12v12h-12zM142 154v8h8v-8zM144 156h4v4h-4zM152 136h4v4h-4zM152 144h4v4h-4zM140 148h4v4h-4zM148 148h4v4h-4zM152 148h4v4h-4zM160 148h4v4h-4zM156 152h4v4h-4zM164 152h4v4h-4zM152 156h4v4h-4zM160 156h4v4h-4zM164 156h4v4h-4zM156 160h4v4h-4zM164 160h4v4h-4zM152 160h4v4h-4zM144 148h4v4h-4z"/>
<g class="il-pop"><path class="il-stroke il-gold" d="M220 71.4Q223.99 69.12 226.3 73.09Q230.89 73.11 230.91 77.7Q234.88 80.01 232.6 84Q234.88 87.99 230.91 90.3Q230.89 94.89 226.3 94.91Q223.99 98.88 220 96.6Q216.01 98.88 213.7 94.91Q209.11 94.89 209.09 90.3Q205.12 87.99 207.4 84Q205.12 80.01 209.09 77.7Q209.11 73.11 213.7 73.09Q216.01 69.12 220 71.4Z"/><path class="il-stroke il-stroke-ink" d="M214.71 84.25L218.49 88.03L225.54 80.22"/></g></g>
</svg>
