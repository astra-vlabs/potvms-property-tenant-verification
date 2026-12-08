<?php
/**
 * Illustration "step-verify-scan" (320x240): step 4: a verifier scans the QR block with a phone.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('step-verify-scan', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><rect class="il-paper" x="56" y="56" width="96" height="128" rx="8"/><path class="il-text-ink" d="M72 80h40"/><path class="il-text" d="M72 96h64"/><path class="il-text" d="M72 108h48"/><path class="il-text" d="M72 120h56"/><path class="il-ink" d="M72 140h12v12h-12zM74 142v8h8v-8zM76 144h4v4h-4zM88 140h12v12h-12zM90 142v8h8v-8zM92 144h4v4h-4zM72 156h12v12h-12zM74 158v8h8v-8zM76 160h4v4h-4zM84 140h4v4h-4zM84 148h4v4h-4zM72 152h4v4h-4zM80 152h4v4h-4zM84 152h4v4h-4zM92 152h4v4h-4zM88 156h4v4h-4zM96 156h4v4h-4zM84 160h4v4h-4zM92 160h4v4h-4zM96 160h4v4h-4zM88 164h4v4h-4zM96 164h4v4h-4zM84 164h4v4h-4zM76 152h4v4h-4z"/>
<g class="il-pop"><path class="il-stroke il-gold" d="M152 75.4Q155.99 73.12 158.3 77.09Q162.89 77.11 162.91 81.7Q166.88 84.01 164.6 88Q166.88 91.99 162.91 94.3Q162.89 98.89 158.3 98.91Q155.99 102.88 152 100.6Q148.01 102.88 145.7 98.91Q141.11 98.89 141.09 94.3Q137.12 91.99 139.4 88Q137.12 84.01 141.09 81.7Q141.11 77.11 145.7 77.09Q148.01 73.12 152 75.4Z"/><path class="il-stroke il-stroke-ink" d="M146.71 88.25L150.49 92.03L157.54 84.22"/></g>
<g class="il-shift-x"><rect class="il-ink" x="192" y="44" width="80" height="152" rx="16"/><rect class="il-white" x="198" y="50" width="68" height="140" rx="10"/><rect class="il-ink" x="220" y="56" width="24" height="6" rx="3"/><path class="il-ink" d="M218 88h12v12h-12zM220 90v8h8v-8zM222 92h4v4h-4zM234 88h12v12h-12zM236 90v8h8v-8zM238 92h4v4h-4zM218 104h12v12h-12zM220 106v8h8v-8zM222 108h4v4h-4zM230 88h4v4h-4zM230 96h4v4h-4zM218 100h4v4h-4zM226 100h4v4h-4zM230 100h4v4h-4zM238 100h4v4h-4zM234 104h4v4h-4zM242 104h4v4h-4zM230 108h4v4h-4zM238 108h4v4h-4zM242 108h4v4h-4zM234 112h4v4h-4zM242 112h4v4h-4zM230 112h4v4h-4zM222 100h4v4h-4z"/><path class="il-stroke il-stroke-green" d="M210 88V80H218M246 80H254V88M254 116V124H246M218 124H210V116"/><path class="il-stroke il-stroke-green il-draw" d="M206 102H258" pathLength="1"/><path class="il-text-ink" d="M216 148h32"/><path class="il-text" d="M212 164h40"/></g>
</svg>
